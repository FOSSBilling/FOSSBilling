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
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\DatabaseDoesNotExist;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

final class InstallDatabase
{
    /**
     * @param array{driver: string, host: string, port: int, name: string, user: string, password: string, ssl?: array{enabled: bool, ca: string, verify_server_cert: bool}}|array{driver: string, path: string} $config
     */
    public static function connect(#[\SensitiveParameter] array $config): Connection
    {
        if (isset($config['path'])) {
            self::prepareSqliteDirectory($config['path']);

            return self::open($config);
        }

        if ($config['name'] === '' || str_contains($config['name'], "\0")) {
            throw new \InvalidArgumentException('The database name is invalid.');
        }

        try {
            return self::open($config);
        } catch (DriverException $failure) {
            $mayBeMissing = match ($config['driver']) {
                Driver::PdoMysql->value => $failure->getCode() === 1049,
                Driver::PdoPgsql->value => $failure instanceof DatabaseDoesNotExist
                    || ($failure instanceof ConnectionException && $failure->getSQLState() === '08006'),
                default => false,
            };
            if (!$mayBeMissing) {
                throw $failure;
            }

            self::createServerDatabase($config, $failure);
        }

        return self::open($config);
    }

    private static function open(#[\SensitiveParameter] array $config): Connection
    {
        $connection = DriverManagerFactory::getConnection([], $config);
        $connection->fetchOne('SELECT 1');

        return $connection;
    }

    /** @param array{driver: string, host: string, port: int, name: string, user: string, password: string, ssl?: array{enabled: bool, ca: string, verify_server_cert: bool}} $config */
    private static function createServerDatabase(#[\SensitiveParameter] array $config, DriverException $targetFailure): void
    {
        $mysql = $config['driver'] === Driver::PdoMysql->value;
        $params = [
            'driver' => $config['driver'],
            'host' => $config['host'],
            'port' => $config['port'],
            'user' => $config['user'],
            'password' => $config['password'],
        ];
        // PostgreSQL requires a maintenance database; MySQL can connect without a database.
        $params += $mysql ? ['charset' => 'utf8mb4'] : ['dbname' => 'postgres'];
        $maintenance = DriverManager::getConnection(DatabaseSsl::applyToConnectionParams($params, $config['ssl'] ?? []));

        try {
            if (!$mysql) {
                // PDO PostgreSQL reports connection failures, including a missing database,
                // as 08006. Check the catalog before attempting to create anything.
                try {
                    $exists = $maintenance->fetchOne('SELECT 1 FROM pg_catalog.pg_database WHERE datname = ?', [$config['name']]) !== false;
                } catch (DriverException) {
                    throw $targetFailure;
                }
                if ($exists) {
                    return;
                }
            }

            $name = $maintenance->quoteSingleIdentifier($config['name']);
            $sql = 'CREATE DATABASE ' . $name;
            if ($mysql) {
                $sql .= ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
            }

            try {
                $maintenance->executeStatement($sql);
            } catch (DriverException $failure) {
                // Another installer can create the database before our CREATE runs.
                if ($mysql ? $failure->getCode() !== 1007 : $failure->getSQLState() !== '42P04') {
                    throw $failure;
                }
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
