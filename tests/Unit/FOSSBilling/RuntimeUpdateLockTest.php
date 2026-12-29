<?php

declare(strict_types=1);

use FOSSBilling\Core\Update\RuntimeLock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

require_once PATH_ROOT . '/core/Update/RuntimeLock.php';

function awaitRuntimeBarrier(string $path, Process $process): void
{
    $deadline = microtime(true) + 5;
    while (!is_file($path)) {
        if (!$process->isRunning() || microtime(true) > $deadline) {
            throw new RuntimeException('Missing barrier ' . $path . ': ' . $process->getErrorOutput());
        }
        usleep(1000);
    }
}

test('extraction drains active readers and prevents new readers entering', function (string $kind): void {
    $root = sys_get_temp_dir() . '/fb-runtime-update-' . bin2hex(random_bytes(6));
    $filesystem = new Filesystem();
    $filesystem->mkdir($root . '/data/uploads');
    $worker = PATH_TESTS . '/Fixtures/runtime-update-lock.php';
    $reader = new Process([PHP_BINARY, $worker, $root, $kind, 'reader']);
    $updater = new Process([PHP_BINARY, $worker, $root, 'updater', 'updater']);
    $newReader = new Process([PHP_BINARY, $worker, $root, 'reader', 'new']);

    try {
        $reader->start();
        awaitRuntimeBarrier($root . '/reader.ready', $reader);
        $updater->start();
        awaitRuntimeBarrier($root . '/updater.entering', $updater);
        usleep(100000);
        expect($updater->isRunning())->toBeTrue()->and(is_file($root . '/updater.ready'))->toBeFalse();
        $filesystem->touch($root . '/reader.release');
        awaitRuntimeBarrier($root . '/updater.ready', $updater);
        $newReader->start();
        awaitRuntimeBarrier($root . '/new.entering', $newReader);
        usleep(100000);
        expect($newReader->isRunning())->toBeTrue()->and(is_file($root . '/new.ready'))->toBeFalse();
        $filesystem->touch($root . '/updater.release');
        awaitRuntimeBarrier($root . '/new.ready', $newReader);
        $filesystem->touch($root . '/new.release');
        foreach ([$reader, $updater, $newReader] as $process) {
            $process->wait();
            expect($process->isSuccessful())->toBeTrue()->and($process->getOutput())->toBe('complete');
        }
    } finally {
        foreach ([$reader, $updater, $newReader] as $process) {
            $process->stop();
        }
        $filesystem->remove($root);
    }
})->with(['request', 'cron']);

test('bootstrap cannot load application classes while extraction owns the selected lock', function (bool $rootLockSelected): void {
    $root = sys_get_temp_dir() . '/fb-bootstrap-update-' . bin2hex(random_bytes(6));
    $filesystem = new Filesystem();
    $filesystem->mkdir([$root . '/vendor', $root . '/core/Update']);
    if ($rootLockSelected) {
        $filesystem->touch($root . '/' . RuntimeLock::ROOT_FILENAME);
        $filesystem->touch($root . '/' . RuntimeLock::LOCATION_MARKER);
    } else {
        $filesystem->mkdir($root . '/data/uploads');
    }
    $filesystem->copy(PATH_ROOT . '/load.php', $root . '/load.php');
    $helperSource = $filesystem->readFile(PATH_ROOT . '/core/Update/RuntimeLock.php');
    $filesystem->dumpFile($root . '/core/Update/RuntimeLock.php', $helperSource . PHP_EOL . 'file_put_contents(__DIR__ . "/../../helper-loaded", "old");');
    $filesystem->dumpFile($root . '/vendor/autoload.php', '<?php file_put_contents(__DIR__ . "/../autoloaded", "ready"); exit(0);');
    $process = new Process([PHP_BINARY, '-d', 'display_errors=stderr', '-r', 'file_put_contents($argv[1] . "/entering", "ready"); require $argv[1] . "/load.php";', $root], env: ['APP_ENV' => 'prod']);

    $process->setTimeout(5);
    $legacyReader = null;

    try {
        RuntimeLock::exclusively($root, function () use ($process, $root, $helperSource, $filesystem): void {
            $process->start();
            awaitRuntimeBarrier($root . '/entering', $process);
            $process->wait();
            expect($process->getExitCode())->toBe(1)
                ->and($process->getErrorOutput())->toContain('currently applying a core update')
                ->and(is_file($root . '/autoloaded'))->toBeFalse()
                ->and(is_file($root . '/helper-loaded'))->toBeFalse();
            $filesystem->dumpFile($root . '/core/Update/RuntimeLock.php', $helperSource . PHP_EOL . 'file_put_contents(__DIR__ . "/../../helper-loaded", "new");');
        });
        if (!$rootLockSelected) {
            $legacyReader = fopen($root . '/' . RuntimeLock::FILENAME, 'c');
            expect(flock($legacyReader, LOCK_SH))->toBeTrue();
        }
        $process->mustRun();
        expect($process->isSuccessful())->toBeTrue()->and(is_file($root . '/autoloaded'))->toBeTrue()
            ->and($filesystem->readFile($root . '/helper-loaded'))->toBe('new');

        if (is_resource($legacyReader)) {
            expect(RuntimeLock::filename($root))->toBe(RuntimeLock::ROOT_FILENAME)
                ->and(fn (): mixed => RuntimeLock::exclusively($root, fn () => throw new LogicException('Must drain the legacy reader'), 0.02))
                ->toThrow(RuntimeException::class, 'still finishing');
            flock($legacyReader, LOCK_UN);
            RuntimeLock::exclusively($root, function () use ($legacyReader): void {
                expect(flock($legacyReader, LOCK_SH | LOCK_NB))->toBeFalse();
            });
        }

        if ($rootLockSelected) {
            expect($filesystem->exists($root . '/' . RuntimeLock::FILENAME))->toBeFalse();
            $filesystem->remove([$root . '/' . RuntimeLock::ROOT_FILENAME, $root . '/autoloaded']);
            $filesystem->mkdir($root . '/data/uploads');
            $filesystem->touch($root . '/' . RuntimeLock::FILENAME);
            expect($process->run())->not->toBe(0)
                ->and($process->getErrorOutput())->toContain('update lock at ' . RuntimeLock::ROOT_FILENAME)
                ->and($filesystem->exists($root . '/autoloaded'))->toBeFalse();
        }
    } finally {
        $process->stop();
        if (is_resource($legacyReader)) {
            fclose($legacyReader);
        }
        $filesystem->remove($root);
    }
})->with(['automatic promotion' => [false], 'root lock already selected' => [true]]);

test('promotion publishes the selector only when bootstrap can open the root lock', function (bool $readable): void {
    $root = sys_get_temp_dir() . '/fb-lock-promotion-' . bin2hex(random_bytes(6));
    $filesystem = new Filesystem();
    $filesystem->mkdir($root . '/data/uploads');
    // Simulate a path-based policy without affecting other tests or changing the inode.
    $code = <<<'PHP'
        namespace FOSSBilling\Core\Update;

        function fopen(string $path, string $mode) {
            if ($path === $GLOBALS['argv'][2] . '/' . RuntimeLock::ROOT_FILENAME
                && ($mode !== 'r' || $GLOBALS['argv'][3] === 'blocked')) {
                return false;
            }

            return \fopen($path, $mode);
        }

        require $argv[1];
        $root = $argv[2];
        $legacy = \fopen($root . '/' . RuntimeLock::FILENAME, 'c');
        flock($legacy, LOCK_SH);
        RuntimeLock::promoteLegacyLock($root, $legacy);
        fclose($legacy);
        PHP;

    try {
        (new Process([PHP_BINARY, '-r', $code, PATH_ROOT . '/core/Update/RuntimeLock.php', $root, $readable ? 'read-only' : 'blocked']))->mustRun();
        expect(fileinode($root . '/' . RuntimeLock::ROOT_FILENAME))->toBe(fileinode($root . '/' . RuntimeLock::FILENAME))
            ->and(RuntimeLock::filename($root))->toBe($readable ? RuntimeLock::ROOT_FILENAME : RuntimeLock::FILENAME);
    } finally {
        $filesystem->remove($root);
    }
})->with(['root path blocked' => [false], 'root path read-only' => [true]]);

test('read-only code can bootstrap with either lock layout and cannot update in place', function (bool $rootLockSelected): void {
    $root = sys_get_temp_dir() . '/fb-read-only-update-' . bin2hex(random_bytes(6));
    $lockFilename = $rootLockSelected ? RuntimeLock::ROOT_FILENAME : RuntimeLock::FILENAME;
    $lockPath = $root . '/' . $lockFilename;
    $filesystem = new Filesystem();
    $filesystem->mkdir([$root . '/core/Update', $root . '/vendor', dirname($lockPath)]);
    $filesystem->copy(PATH_ROOT . '/load.php', $root . '/load.php');
    $filesystem->copy(PATH_ROOT . '/core/Update/RuntimeLock.php', $root . '/core/Update/RuntimeLock.php');
    $filesystem->touch($lockPath);
    if ($rootLockSelected) {
        $filesystem->touch($root . '/' . RuntimeLock::LOCATION_MARKER);
    }
    $filesystem->dumpFile($root . '/config.php', '<?php throw new LogicException("Config was loaded before Composer");');
    $filesystem->dumpFile($root . '/vendor/autoload.php', <<<'PHP'
        <?php
        require $GLOBALS['argv'][2];

        echo "booted\n";
        $check = new FOSSBilling\UpdateReadinessCheck(PATH_ROOT, PATH_ROOT . '/data', PATH_ROOT . '/config.php');
        $blockedPaths = array_column($check->check()['issues'], 'path');
        $lockFilename = FOSSBilling\Core\Update\RuntimeLock::filename(PATH_ROOT);
        if (in_array(PATH_ROOT, $blockedPaths, true) && in_array(PATH_ROOT . '/' . $lockFilename, $blockedPaths, true)) {
            echo "in-place update blocked\n";
        }
        try {
            FOSSBilling\Core\Update\RuntimeLock::exclusively(PATH_ROOT, static fn () => exit('unexpected extraction'));
        } catch (RuntimeException $e) {
            echo $e->getMessage();
        }
        exit(0);
        PHP);
    $code = <<<'PHP'
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $user = posix_getpwnam('nobody');
            if ($user === false || !posix_setgid($user['gid']) || !posix_setuid($user['uid'])) {
                throw new RuntimeException('Unable to run the bootstrap as an unprivileged user.');
            }
        }
        require $argv[1];
        PHP;
    $process = new Process([PHP_BINARY, '-r', $code, $root . '/load.php', PATH_ROOT . '/vendor/autoload.php'], env: ['APP_ENV' => 'prod'], timeout: 5);

    try {
        $filesystem->chmod($lockPath, 0o444);
        $filesystem->chmod($root, 0o555);
        $process->mustRun();
        expect($process->getOutput())->toBe("booted\nin-place update blocked\nUnable to open the application update lock for writing.")
            ->and($filesystem->exists($root . '/' . RuntimeLock::LOCATION_MARKER))->toBe($rootLockSelected)
            ->and($filesystem->exists($root . '/' . ($rootLockSelected ? RuntimeLock::FILENAME : RuntimeLock::ROOT_FILENAME)))->toBeFalse();
    } finally {
        $filesystem->chmod($root, 0o755);
        $filesystem->remove($root);
    }
})->with(['legacy lock fallback' => [false], 'root lock provisioned by deployment' => [true]]);
