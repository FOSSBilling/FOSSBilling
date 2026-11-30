<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace FOSSBilling\Core\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

final class InstallDatabase
{
    /**
     * @param array{driver: string, host: string, port: int, name: string, user: string, password: string}|array{driver: string, path: string} $config
     */
    public static function connect(#[\SensitiveParameter] array $config): Connection
    {
        if (isset($config['path'])) {
            self::prepareSqliteDirectory($config['path']);
        } else {
            self::prepareServerDatabase($config);
        }

        $connection = DriverManagerFactory::getConnection([], $config);
        $connection->fetchOne('SELECT 1');

        return $connection;
    }

    /** @param array{driver: string, host: string, port: int, name: string, user: string, password: string} $config */
    private static function prepareServerDatabase(#[\SensitiveParameter] array $config): void
    {
        if ($config['name'] === '' || str_contains($config['name'], "\0")) {
            throw new \InvalidArgumentException('The database name is invalid.');
        }

        $mysql = $config['driver'] === Driver::PdoMysql->value;
        $params = [
            'driver' => $config['driver'],
            'host' => $config['host'],
            'port' => $config['port'],
            'user' => $config['user'],
            'password' => $config['password'],
        ];
        // PostgreSQL requires a maintenance database; MySQL can connect without a database.
        $maintenance = DriverManager::getConnection($params + ($mysql ? ['charset' => 'utf8mb4'] : ['dbname' => 'postgres']));

        try {
            $name = $maintenance->quoteSingleIdentifier($config['name']);
            $sql = 'CREATE DATABASE ' . $name;
            if ($mysql) {
                $sql .= ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
            }

            try {
                $maintenance->executeStatement($sql);
            } catch (DriverException) {
                // The target connection checks access even when the database already exists
                // or the installer account lacks permission to create it.
            }
        } finally {
            $maintenance->close();
        }
    }

    private static function prepareSqliteDirectory(string $path): void
    {
        if ($path === '') {
            throw new \Exception('The SQLite database file path is required.');
        }

        $directory = Path::getDirectory($path);
        $filesystem = new Filesystem();
        if ($directory !== '' && !$filesystem->exists($directory)) {
            try {
                $filesystem->mkdir($directory);
            } catch (IOException) {
                throw new \Exception('Unable to create the SQLite database directory at ' . $directory . '. Check file and folder permissions.');
            }
        }
    }
}
