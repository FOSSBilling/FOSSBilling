<?php

declare(strict_types=1);

namespace Tests\Helpers;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use FOSSBilling\Core\Doctrine\PaymentFenceMiddleware;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\Process;

function fencedConfiguration(string $driver = 'pdo_sqlite'): Configuration
{
    $configuration = new Configuration();
    $configuration->setMiddlewares([new PaymentFenceMiddleware($driver)]);

    return $configuration;
}

function fencedConnection(array $params): Connection
{
    return DriverManager::getConnection($params, fencedConfiguration($params['driver']));
}

function copyDatabaseTestApp(string $root): void
{
    $app = $root . '/src';
    $filesystem = new Filesystem();
    $files = (new Finder())->in(PATH_ROOT)->ignoreDotFiles(false)
        ->exclude(['data', 'vendor'])->notPath('/^config(?:\.old)?\.php$/');
    $filesystem->mirror(PATH_ROOT, $app, $files);
    $filesystem->mkdir([$app . '/data/cache', $app . '/data/log', $app . '/data/uploads']);

    // Keep the paths in Composer's generated class map relative to the copied source.
    $filesystem->mirror(PATH_VENDOR . '/composer', $app . '/vendor/composer');
    $filesystem->copy(PATH_VENDOR . '/autoload.php', $app . '/vendor/autoload.php');
    foreach ((new Finder())->directories()->depth(0)->in(PATH_VENDOR)->notName('composer') as $package) {
        $filesystem->symlink($package->getPathname(), $app . '/vendor/' . $package->getFilename());
    }
}

/** @return array{Process, int} */
function startDatabaseTestServer(string $root): array
{
    $app = $root . '/src';
    $server = new Process([
        PHP_BINARY, '-d', 'session.save_path=' . $app . '/data', '-d', 'sys_temp_dir=' . $root,
        '-S', '127.0.0.1:0', '-t', $app,
    ], $app, ['APP_ENV' => 'test'], timeout: 30);
    $port = null;

    try {
        $server->start();
        $server->waitUntil(static function (string $type, string $output) use (&$port): bool {
            if (preg_match('/127\.0\.0\.1:(\d+)\) started/', $output, $match) !== 1) {
                return false;
            }
            $port = (int) $match[1];

            return true;
        });

        if ($port === null) {
            throw new \RuntimeException('PHP test server did not start. ' . $server->getErrorOutput());
        }

        return [$server, $port];
    } catch (\Throwable $e) {
        $server->stop(0);

        throw $e;
    }
}
