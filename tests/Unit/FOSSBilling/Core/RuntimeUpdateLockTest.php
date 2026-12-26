<?php

declare(strict_types=1);

use FOSSBilling\Core\Update\RuntimeLock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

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

function copyUpdateLockProvisioner(Filesystem $filesystem, string $root): string
{
    $directory = $root . '/core/Update';
    $filesystem->mkdir($directory);
    $filesystem->copy(PATH_ROOT . '/core/Update/RuntimeLock.php', $directory . '/RuntimeLock.php');
    $filesystem->copy(PATH_ROOT . '/core/Update/provision-lock.php', $directory . '/provision-lock.php');

    return $directory . '/provision-lock.php';
}

test('deployment provisioning keeps coordinating with an active legacy reader', function (bool $differentRootLock): void {
    $root = sys_get_temp_dir() . '/fb-provision-update-' . bin2hex(random_bytes(6));
    $filesystem = new Filesystem();
    $script = copyUpdateLockProvisioner($filesystem, $root);
    $filesystem->mkdir($root . '/data/uploads');
    $reader = fopen($root . '/' . RuntimeLock::FILENAME, 'c');
    flock($reader, LOCK_SH);
    if ($differentRootLock) {
        $filesystem->touch($root . '/' . RuntimeLock::ROOT_FILENAME);
    }

    try {
        $process = new Process([PHP_BINARY, $script], timeout: 5);
        $process->mustRun();
        $filename = $differentRootLock ? RuntimeLock::FILENAME : RuntimeLock::ROOT_FILENAME;
        expect($process->getOutput())->toContain($filename . ' for the bootstrap lock')
            ->and(RuntimeLock::filename($root))->toBe($filename)
            ->and(stat($root . '/' . $filename)['ino'])->toBe(fstat($reader)['ino'])
            ->and(fn () => RuntimeLock::exclusively($root, static fn () => throw new LogicException('Must drain the legacy reader'), 0.02))
            ->toThrow(RuntimeException::class, 'still finishing');

        flock($reader, LOCK_UN);
        expect(RuntimeLock::exclusively($root, static fn () => 'drained'))->toBe('drained');
    } finally {
        fclose($reader);
        $filesystem->remove($root);
    }
})->with(['can hard-link' => [false], 'root already has a different inode' => [true]]);

test('a missing legacy lock requires permission to provision a separate root lock', function (bool $removedLock): void {
    $root = sys_get_temp_dir() . '/fb-provision-update-' . bin2hex(random_bytes(6));
    $filesystem = new Filesystem();
    $script = copyUpdateLockProvisioner($filesystem, $root);
    $reader = null;

    try {
        if ($removedLock) {
            $filesystem->mkdir($root . '/data/uploads');
            $legacy = $root . '/' . RuntimeLock::FILENAME;
            $reader = fopen($legacy, 'c');
            flock($reader, LOCK_SH);
            $filesystem->remove($legacy);
        }
        $process = new Process([PHP_BINARY, $script], timeout: 5);
        expect($process->run())->toBe(1)
            ->and($process->getErrorOutput())->toContain('legacy update lock is missing')
            ->and($filesystem->exists($root . '/' . RuntimeLock::ROOT_FILENAME))->toBeFalse()
            ->and($filesystem->exists($root . '/' . RuntimeLock::LOCATION_MARKER))->toBeFalse();

        if (is_resource($reader)) {
            fclose($reader);
            $reader = null;
        }
        $process = new Process([PHP_BINARY, $script, '--allow-standalone'], timeout: 5);
        $process->mustRun();
        expect(RuntimeLock::filename($root))->toBe(RuntimeLock::ROOT_FILENAME)
            ->and($filesystem->exists($root . '/' . RuntimeLock::FILENAME))->toBeFalse()
            ->and(RuntimeLock::exclusively($root, static fn () => 'provisioned'))->toBe('provisioned');
    } finally {
        if (is_resource($reader)) {
            fclose($reader);
        }
        $filesystem->remove($root);
    }
})->with(['missing directory' => [false], 'legacy inode still held' => [true]]);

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
})->with(['reader', 'legacy-cron']);

test('drain timeouts leave the application lock usable', function (): void {
    $root = sys_get_temp_dir() . '/fb-runtime-timeout-' . bin2hex(random_bytes(6));
    $filesystem = new Filesystem();
    $filesystem->mkdir($root . '/data/uploads');
    $reader = fopen($root . '/' . RuntimeLock::FILENAME, 'c');
    flock($reader, LOCK_SH);

    try {
        expect(fn () => RuntimeLock::exclusively($root, fn () => throw new LogicException('Must not extract'), 0.02))
            ->toThrow(RuntimeException::class, 'still finishing');
        flock($reader, LOCK_UN);
        expect(RuntimeLock::exclusively($root, fn () => 'recovered'))->toBe('recovered');
    } finally {
        RuntimeLock::release($root);
        fclose($reader);
        $filesystem->remove($root);
    }
});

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
                ->and(fn () => RuntimeLock::exclusively($root, fn () => throw new LogicException('Must drain the legacy reader'), 0.02))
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
                ->and($process->getErrorOutput())->toContain('/' . RuntimeLock::ROOT_FILENAME)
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

test('read-only code can bootstrap with either lock layout and cannot update in place', function (bool $rootLockSelected): void {
    $root = sys_get_temp_dir() . '/fb-read-only-update-' . bin2hex(random_bytes(6));
    $lockFilename = $rootLockSelected ? RuntimeLock::ROOT_FILENAME : RuntimeLock::FILENAME;
    $lockPath = $root . '/' . $lockFilename;
    $filesystem = new Filesystem();
    $filesystem->mkdir([$root . '/vendor', dirname($lockPath)]);
    $filesystem->copy(PATH_ROOT . '/load.php', $root . '/load.php');
    $script = copyUpdateLockProvisioner($filesystem, $root);
    if ($rootLockSelected) {
        (new Process([PHP_BINARY, $script, '--allow-standalone'], timeout: 5))->mustRun();
    } else {
        $filesystem->touch($lockPath);
    }
    $filesystem->dumpFile($root . '/config.php', '<?php throw new LogicException("Config was loaded before Composer");');
    $filesystem->dumpFile($root . '/vendor/autoload.php', <<<'PHP'
        <?php
        require $GLOBALS['argv'][2];

        echo "booted\n";
        $check = new FOSSBilling\Core\Update\ReadinessCheck(PATH_ROOT, PATH_ROOT . '/data', PATH_ROOT . '/config.php');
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
        if ($rootLockSelected) {
            $inode = stat($lockPath)['ino'];
            (new Process([PHP_BINARY, $script], timeout: 5))->mustRun();
            expect(stat($lockPath)['ino'])->toBe($inode);
        }
        $process->mustRun();
        expect($process->getOutput())->toBe("booted\nin-place update blocked\nUnable to open the application update lock for writing.")
            ->and($filesystem->exists($root . '/' . RuntimeLock::LOCATION_MARKER))->toBe($rootLockSelected)
            ->and($filesystem->exists($root . '/' . ($rootLockSelected ? RuntimeLock::FILENAME : RuntimeLock::ROOT_FILENAME)))->toBeFalse();
    } finally {
        $filesystem->chmod($root, 0o755);
        $filesystem->remove($root);
    }
})->with(['legacy lock fallback' => [false], 'root lock provisioned by deployment' => [true]]);

test('stale marker takeover preserves its inode and excludes competing updaters', function (): void {
    $root = sys_get_temp_dir() . '/fb-marker-takeover-' . bin2hex(random_bytes(6));
    $filesystem = new Filesystem();
    $filesystem->mkdir($root);
    $path = $root . '/.update-lock';
    $filesystem->touch($path, time() - 700);
    $original = stat($path);
    $owner = false;

    try {
        $owner = RuntimeLock::claimMarker($path, 600);
        expect(is_resource($owner))->toBeTrue()
            ->and(fstat($owner)['ino'])->toBe($original['ino']);
        $contender = new Process([PHP_BINARY, '-r', 'require $argv[1]; $handle = FOSSBilling\Core\Update\RuntimeLock::claimMarker($argv[2], 600); echo is_resource($handle) ? "claimed" : "busy"; if (is_resource($handle)) { fclose($handle); }', PATH_ROOT . '/vendor/autoload.php', $path]);
        $contender->mustRun();
        expect($contender->getOutput())->toBe('busy');
        // Age alone must not let a second updater displace the live owner.
        $probe = fopen($path, 'r');

        try {
            expect(flock($probe, LOCK_SH | LOCK_NB))->toBeFalse();
        } finally {
            fclose($probe);
        }
    } finally {
        if (is_resource($owner)) {
            fclose($owner);
        }
        $filesystem->remove($root);
    }
});

test('an unlocked fresh marker retains the legacy recovery window', function (): void {
    $root = sys_get_temp_dir() . '/fb-marker-fresh-' . bin2hex(random_bytes(6));
    $filesystem = new Filesystem();
    $filesystem->mkdir($root);
    $path = $root . '/.update-lock';
    $owner = RuntimeLock::claimMarker($path, 600);

    try {
        expect(is_resource($owner))->toBeTrue();
        fclose($owner);
        $owner = false;
        expect(RuntimeLock::claimMarker($path, 600))->toBeFalse();
        $filesystem->touch($path, time() - 700);
        $owner = RuntimeLock::claimMarker($path, 600);
        expect(is_resource($owner))->toBeTrue();
    } finally {
        if (is_resource($owner)) {
            fclose($owner);
        }
        $filesystem->remove($root);
    }
});

test('updater restores its finalization reader before reopening bootstrap', function (string $mode): void {
    $root = sys_get_temp_dir() . '/fb-finalization-gate-' . bin2hex(random_bytes(6));
    $filesystem = new Filesystem();
    $filesystem->mkdir($root . '/data/uploads');
    $process = new Process([PHP_BINARY, PATH_TESTS . '/Fixtures/runtime-update-lock.php', $root, $mode, 'handoff']);
    $bootstrap = fopen($root . '/' . RuntimeLock::FILENAME, 'c');
    $finalization = fopen($root . '/data/update-finalization.lock', 'c');

    try {
        $process->start();
        awaitRuntimeBarrier($root . '/handoff.ready', $process);
        // A new request must not enter while the old updater restores its
        // schema reader: otherwise it can migrate before old session cleanup.
        expect(flock($bootstrap, LOCK_SH | LOCK_NB))->toBeFalse();
        $filesystem->touch($root . '/handoff.release');
        awaitRuntimeBarrier($root . '/tail.ready', $process);
        expect(flock($bootstrap, LOCK_SH | LOCK_NB))->toBeTrue()
            ->and(flock($finalization, LOCK_EX | LOCK_NB))->toBeFalse();
        $filesystem->touch($root . '/tail.release');
        $process->wait();
        expect($process->getExitCode())->toBe(0)
            ->and($process->getOutput())->toBe('complete')
            ->and(flock($finalization, LOCK_EX | LOCK_NB))->toBeTrue();
    } finally {
        $process->stop();
        fclose($bootstrap);
        fclose($finalization);
        $filesystem->remove($root);
    }
})->with(['handoff-success', 'handoff-failure']);
