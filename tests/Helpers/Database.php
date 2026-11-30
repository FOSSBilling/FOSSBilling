<?php

declare(strict_types=1);

namespace Tests\Helpers;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use FOSSBilling\Core\Doctrine\PaymentFenceMiddleware;
use FOSSBilling\Core\System\Config;
use Symfony\Component\Filesystem\Filesystem;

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

function withDbDriverConfig(array $dbConfig, \Closure $callback): void
{
    $filesystem = new Filesystem();
    $original = $filesystem->readFile(PATH_CONFIG);
    $config = Config::getConfig();
    $config['db'] = $dbConfig;
    $filesystem->dumpFile(PATH_CONFIG, '<?php return ' . var_export($config, true) . ';');
    clearstatcache(true, PATH_CONFIG);
    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate(PATH_CONFIG, true);
    }

    try {
        $callback();
    } finally {
        $filesystem->dumpFile(PATH_CONFIG, $original);
        clearstatcache(true, PATH_CONFIG);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate(PATH_CONFIG, true);
        }
    }
}
