<?php

declare(strict_types=1);

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\HttpClient;

use function Tests\Helpers\copyDatabaseTestApp;
use function Tests\Helpers\startDatabaseTestServer;

test('the SQLite installer completes a real HTTP submission', function (): void {
    $root = sys_get_temp_dir() . '/fb-installer-test-' . bin2hex(random_bytes(6));
    $app = $root . '/src';
    $filesystem = new Filesystem();
    $server = null;

    try {
        copyDatabaseTestApp($root);
        [$server, $port] = startDatabaseTestServer($root);

        $databasePath = $app . '/data/database/billing.sqlite';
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

        $config = require $app . '/config.php';
        $state = json_decode($filesystem->readFile($app . '/data/update-finalization.json'), true, flags: JSON_THROW_ON_ERROR);
        $pdo = new PDO('sqlite:' . $databasePath);
        expect($config['db'])->toBe(['driver' => 'pdo_sqlite', 'path' => $databasePath])
            ->and($pdo->query('SELECT email FROM admin')->fetchColumn())->toBe('installer@example.test')
            ->and((int) $pdo->query('SELECT COUNT(*) FROM email_template')->fetchColumn())->toBeGreaterThan(0)
            ->and($state['status'])->toBe('complete')
            ->and($filesystem->exists($app . '/install/install.php'))->toBeFalse();
    } finally {
        $server?->stop(0);
        $filesystem->remove($root);
    }
});
