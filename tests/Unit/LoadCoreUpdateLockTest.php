<?php

declare(strict_types=1);

use FOSSBilling\Core\Update\RuntimeLock;
use FOSSBilling\Core\Update\Updater;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Process\Process;

/**
 * isCoreUpdateLockActive() reads a real, fixed path (PATH_ROOT/.update-lock) rather than
 * anything injectable: it has to run in load.php before the Composer autoloader (and any
 * config/DI) is available. These tests write/remove that one file directly and always clean
 * up, mirroring how LoadCheckInstallerTest exercises load.php's other bootstrap guards.
 */
function lockFilePath(): string
{
    return PATH_ROOT . DIRECTORY_SEPARATOR . '.update-lock';
}

function withCoreUpdateLock(?int $mtime, Closure $callback): void
{
    $filesystem = new Filesystem();
    $path = lockFilePath();
    $existed = $filesystem->exists($path);
    $originalMtime = $existed ? filemtime($path) : null;

    try {
        if ($mtime === null) {
            $filesystem->remove($path);
        } else {
            $filesystem->touch($path, $mtime);
        }

        $callback();
    } finally {
        if ($existed) {
            $filesystem->touch($path, (int) $originalMtime);
        } else {
            $filesystem->remove($path);
        }
    }
}

test('the lock filename load.php checks for matches Updater::LOCK_FILENAME', function (): void {
    expect(basename(lockFilePath()))->toBe(Updater::LOCK_FILENAME);
});

test('isCoreUpdateLockActive is false when no lock file exists', function (): void {
    withCoreUpdateLock(null, function (): void {
        expect(isCoreUpdateLockActive())->toBeFalse();
    });
});

test('isCoreUpdateLockActive is true for a freshly written lock file', function (): void {
    withCoreUpdateLock(time(), function (): void {
        expect(isCoreUpdateLockActive())->toBeTrue();
    });
});

test('isCoreUpdateLockActive is true just under the staleness window', function (): void {
    withCoreUpdateLock(time() - 599, function (): void {
        expect(isCoreUpdateLockActive())->toBeTrue();
    });
});

test('isCoreUpdateLockActive is true exactly at the staleness boundary', function (): void {
    // The boundary is exact (<=600), so this asserts a fixed reference time
    // against a fixed mtime instead of two separate time() calls - otherwise a
    // clock tick between writing the lock and checking it could flip a
    // legitimately-600-second-old lock to 601 and fail this on production code
    // that's still correct.
    $now = time();

    withCoreUpdateLock($now - 600, function () use ($now): void {
        expect(isCoreUpdateLockActive($now))->toBeTrue();
    });
});

test('isCoreUpdateLockActive treats a lock past the staleness window as abandoned', function (): void {
    withCoreUpdateLock(time() - 601, function (): void {
        expect(isCoreUpdateLockActive())->toBeFalse();
    });
});

test('a live updater never expires merely because extraction is slow', function (): void {
    withCoreUpdateLock(time() - 700, function (): void {
        $handle = fopen(lockFilePath(), 'r');
        flock($handle, LOCK_EX);

        try {
            expect(isCoreUpdateLockActive())->toBeTrue();
        } finally {
            fclose($handle);
        }
        expect(isCoreUpdateLockActive())->toBeFalse();
    });
});

test('the missing bootstrap lock gives hosting-panel recovery steps before loading the application', function (bool $rootSelected, bool $legacyExists): void {
    $root = sys_get_temp_dir() . '/fb-bootstrap-lock-recovery-' . bin2hex(random_bytes(6));
    $filesystem = new Filesystem();
    $server = new Process([PHP_BINARY, '-d', 'display_errors=0', '-S', '127.0.0.1:0', '-t', $root], env: ['APP_ENV' => 'prod'], timeout: 5);
    $filename = $rootSelected ? RuntimeLock::ROOT_FILENAME : RuntimeLock::FILENAME;
    $legacyPath = $root . '/' . RuntimeLock::FILENAME;

    try {
        $filesystem->mkdir([$root . '/vendor', $root . '/core/Update']);
        $filesystem->copy(PATH_ROOT . '/index.php', $root . '/index.php');
        $filesystem->copy(PATH_ROOT . '/load.php', $root . '/load.php');
        $filesystem->copy(PATH_ROOT . '/core/Update/RuntimeLock.php', $root . '/core/Update/RuntimeLock.php');
        $filesystem->dumpFile($root . '/vendor/autoload.php', '<?php echo "Application loaded"; exit;');
        if ($rootSelected) {
            $filesystem->touch($root . '/' . RuntimeLock::LOCATION_MARKER);
        }
        $legacyInode = null;
        if ($legacyExists) {
            $filesystem->dumpFile($legacyPath, '');
            $legacyInode = fileinode($legacyPath);
        }

        $server->start();
        $address = null;
        $server->waitUntil(static function (string $type, string $output) use (&$address): bool {
            if (preg_match('/(127\.0\.0\.1:\d+)\) started/', $output, $matches) !== 1) {
                return false;
            }
            $address = $matches[1];

            return true;
        });
        expect($address)->not->toBeNull();
        $client = HttpClient::create(['timeout' => 5]);
        $response = $client->request('GET', "http://$address/");
        $body = $response->getContent(false);
        expect($response->getStatusCode())->toBe(503)
            ->and($response->getHeaders(false)['cache-control'])->toContain('no-store')
            ->and($response->getHeaders(false)['content-type'])->toContain('text/plain; charset=utf-8')
            ->and($body)->toContain('update lock at ' . $filename, 'File Manager', 'scheduled cron jobs', 'data/uploads')
            ->and($body)->not->toContain($root, 'Application loaded')
            ->and($filesystem->exists($root . '/' . $filename))->toBeFalse()
            ->and($filesystem->exists($root . '/' . RuntimeLock::LOCATION_MARKER))->toBe($rootSelected);

        $filesystem->mkdir($root . '/data/uploads');
        if ($rootSelected) {
            expect($body)->toContain('remove .update-lock-location');
            $filesystem->remove($root . '/' . RuntimeLock::LOCATION_MARKER);
        } else {
            expect($body)->not->toContain('remove .update-lock-location');
        }

        $response = $client->request('GET', "http://$address/");
        expect($response->getStatusCode())->toBe(200)
            ->and($response->getContent())->toBe('Application loaded')
            ->and($filesystem->exists($legacyPath))->toBeTrue();
        if ($legacyExists) {
            expect(fileinode($legacyPath))->toBe($legacyInode);
        }
    } finally {
        $server->stop();
        $filesystem->remove($root);
    }
})->with([
    'missing legacy uploads' => [false, false],
    'missing selected root lock' => [true, false],
    'missing selected root lock with a surviving legacy lock' => [true, true],
]);
