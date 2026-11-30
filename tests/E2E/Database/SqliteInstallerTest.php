<?php

declare(strict_types=1);

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Process\Process;

test('the SQLite installer completes a real HTTP submission', function (): void {
    $root = sys_get_temp_dir() . '/fb-installer-test-' . bin2hex(random_bytes(6));
    $filesystem = new Filesystem();
    $server = new Process([
        PHP_BINARY, '-d', 'session.save_path=' . $root . '/data', '-S', '127.0.0.1:0', '-t', $root,
    ], $root, ['APP_ENV' => 'test'], timeout: 20);

    try {
        $files = (new Finder())->in(PATH_ROOT)->ignoreDotFiles(false)
            ->exclude(['data', 'vendor'])->notPath('/^config(?:\.old)?\.php$/');
        $filesystem->mirror(PATH_ROOT, $root, $files);
        $filesystem->symlink(PATH_VENDOR, $root . '/vendor');
        $filesystem->mkdir([$root . '/data/cache', $root . '/data/log', $root . '/data/uploads']);

        $port = null;
        $server->start();
        $ready = $server->waitUntil(static function (string $type, string $output) use (&$port): bool {
            if (!preg_match('/127\.0\.0\.1:(\d+)\) started/', $output, $match)) {
                return false;
            }
            $port = $match[1];

            return true;
        });
        expect($ready)->toBeTrue($server->getErrorOutput());

        $databasePath = $root . '/data/database/billing.sqlite';
        $response = HttpClient::create()->request('POST', "http://127.0.0.1:$port/install/install.php?a=install", [
            'body' => [
                'database_driver' => 'pdo_sqlite',
                'database_path' => $databasePath,
                'admin_name' => 'Installer Test',
                'admin_email' => 'installer@example.test',
                'admin_password' => 'Installer-Test-2026!',
                'currency_code' => 'USD',
            ],
            'timeout' => 15,
        ]);
        $body = $response->getContent(false);
        expect($response->getStatusCode())->toBe(200, $body)
            ->and($body)->toContain('Installation Completed');

        $config = require $root . '/config.php';
        $state = json_decode($filesystem->readFile($root . '/data/update-finalization.json'), true, flags: JSON_THROW_ON_ERROR);
        $pdo = new PDO('sqlite:' . $databasePath);
        expect($config['db'])->toBe(['driver' => 'pdo_sqlite', 'path' => $databasePath])
            ->and($pdo->query('SELECT email FROM admin')->fetchColumn())->toBe('installer@example.test')
            ->and((int) $pdo->query('SELECT COUNT(*) FROM email_template')->fetchColumn())->toBeGreaterThan(0)
            ->and($state['status'])->toBe('complete')
            ->and($filesystem->exists($root . '/install/install.php'))->toBeFalse();
    } finally {
        $server->stop(0);
        $filesystem->remove($root);
    }
});
