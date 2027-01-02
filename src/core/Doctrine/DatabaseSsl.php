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

/**
 * SSL/TLS settings for database server connections (the `db.ssl` config block).
 *
 * The same three settings apply to MySQL/MariaDB and PostgreSQL:
 * - enabled: connect over SSL/TLS, failing rather than falling back to plaintext;
 * - ca: CA certificate (PEM) used to verify the server, or empty for the system trust store;
 * - verify_server_cert: verify the certificate chain and that it matches the hostname.
 *
 * SQLite has no network connection, so the settings are ignored for it.
 */
final class DatabaseSsl
{
    /**
     * Normalizes a `db.ssl` config block.
     *
     * Booleans may be real booleans, integers, or strings such as environment
     * variable values ("1"/"0", "true"/"false", "on"/"off", "yes"/"no").
     *
     * @return array{enabled: bool, ca: string, verify_server_cert: bool}
     */
    public static function normalize(mixed $ssl): array
    {
        if (!is_array($ssl)) {
            $ssl = ['enabled' => $ssl];
        }

        return [
            'enabled' => self::toBool($ssl['enabled'] ?? false, false),
            'ca' => is_string($ssl['ca'] ?? null) ? trim($ssl['ca']) : '',
            'verify_server_cert' => self::toBool($ssl['verify_server_cert'] ?? true, true),
        ];
    }

    /**
     * Adds the SSL settings to a DBAL connection parameter array, based on its `driver`.
     *
     * Parameters the caller already set are kept.
     *
     * @throws \InvalidArgumentException if SSL is enabled but no usable CA certificate can be found
     * @throws \RuntimeException         if the PDO extension for the driver is not available
     */
    public static function applyToConnectionParams(array $params, mixed $ssl): array
    {
        return match (Driver::tryFrom((string) ($params['driver'] ?? ''))) {
            Driver::PdoMysql => ['driverOptions' => ($params['driverOptions'] ?? []) + self::getMysqlDriverOptions($ssl)] + $params,
            Driver::PdoPgsql => $params + self::getPgsqlParams($ssl),
            default => $params,
        };
    }

    /**
     * PDO MySQL attributes that open an SSL/TLS connection.
     *
     * Setting a CA (file or directory) is what makes the PDO MySQL driver
     * negotiate SSL, so one is always set: the configured CA, or the system
     * trust store known to OpenSSL.
     *
     * @return array<int, string|bool> an empty array when SSL is disabled
     *
     * @throws \InvalidArgumentException if no usable CA certificate can be found
     * @throws \RuntimeException         if the pdo_mysql extension is not available
     */
    public static function getMysqlDriverOptions(mixed $ssl): array
    {
        $ssl = self::normalize($ssl);
        if (!$ssl['enabled']) {
            return [];
        }

        if ($ssl['ca'] !== '') {
            $options = [self::getPdoMysqlAttribute('SSL_CA') => self::assertReadableCa($ssl['ca'])];
        } elseif (($caFile = self::findSystemCaFile()) !== null) {
            $options = [self::getPdoMysqlAttribute('SSL_CA') => $caFile];
        } elseif (($caPath = self::findSystemCaPath()) !== null) {
            $options = [self::getPdoMysqlAttribute('SSL_CAPATH') => $caPath];
        } else {
            throw new \InvalidArgumentException('Database SSL is enabled but no CA certificate is configured and the system trust store could not be found. Set the path to the CA certificate in db.ssl.ca.');
        }

        $options[self::getPdoMysqlAttribute('SSL_VERIFY_SERVER_CERT')] = $ssl['verify_server_cert'];

        return $options;
    }

    /**
     * PostgreSQL (libpq) connection parameters for an SSL/TLS connection.
     *
     * With verification, `sslmode=verify-full` checks the chain and hostname
     * against the configured CA or the system CA bundle. Without it,
     * `sslmode=require` encrypts without checking the certificate.
     *
     * @return array{sslmode?: string, sslrootcert?: string} an empty array when SSL is disabled
     *
     * @throws \InvalidArgumentException if verification is on and no usable CA certificate can be found
     */
    public static function getPgsqlParams(mixed $ssl): array
    {
        $ssl = self::normalize($ssl);
        if (!$ssl['enabled']) {
            return [];
        }

        if (!$ssl['verify_server_cert']) {
            return ['sslmode' => 'require'];
        }

        // libpq reads a CA file only: it has no CA directory option.
        $caFile = $ssl['ca'] !== '' ? self::assertReadableCa($ssl['ca']) : self::findSystemCaFile();
        if ($caFile === null) {
            throw new \InvalidArgumentException('Database SSL is enabled but no CA certificate is configured and the system CA bundle could not be found. Set the path to the CA certificate in db.ssl.ca.');
        }

        return ['sslmode' => 'verify-full', 'sslrootcert' => $caFile];
    }

    private static function assertReadableCa(string $ca): string
    {
        if (!is_file($ca) || !is_readable($ca)) {
            throw new \InvalidArgumentException(sprintf('The database SSL CA certificate "%s" does not exist or is not readable.', $ca));
        }

        return $ca;
    }

    /**
     * Returns the value of a PDO MySQL attribute constant.
     *
     * PHP 8.4 introduced `Pdo\Mysql::ATTR_*` and PHP 8.5 deprecates the
     * `PDO::MYSQL_ATTR_*` constants, while PHP 8.3 only knows the latter.
     */
    private static function getPdoMysqlAttribute(string $name): int
    {
        foreach ([\Pdo\Mysql::class . '::ATTR_' . $name, 'PDO::MYSQL_ATTR_' . $name] as $constant) {
            if (defined($constant)) {
                return constant($constant);
            }
        }

        throw new \RuntimeException('The pdo_mysql PHP extension is required to connect to the database over SSL.');
    }

    /**
     * The system CA bundle OpenSSL uses: php.ini `openssl.cafile`, the
     * SSL_CERT_FILE environment variable, then OpenSSL's built-in default.
     */
    private static function findSystemCaFile(): ?string
    {
        if (!function_exists('openssl_get_cert_locations')) {
            return null;
        }

        $locations = openssl_get_cert_locations();
        $env = $locations['default_cert_file_env'] ?? '';

        return self::firstReadable([
            ini_get('openssl.cafile'),
            $env !== '' ? getenv($env) : false,
            $locations['default_cert_file'] ?? null,
        ], is_file(...));
    }

    /**
     * The system CA directory OpenSSL uses: php.ini `openssl.capath`, the
     * SSL_CERT_DIR environment variable, then OpenSSL's built-in default.
     */
    private static function findSystemCaPath(): ?string
    {
        if (!function_exists('openssl_get_cert_locations')) {
            return null;
        }

        $locations = openssl_get_cert_locations();
        $env = $locations['default_cert_dir_env'] ?? '';

        return self::firstReadable([
            ini_get('openssl.capath'),
            $env !== '' ? getenv($env) : false,
            $locations['default_cert_dir'] ?? null,
        ], is_dir(...));
    }

    /**
     * @param array<mixed>           $candidates
     * @param callable(string): bool $isRightType
     */
    private static function firstReadable(array $candidates, callable $isRightType): ?string
    {
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && $candidate !== '' && $isRightType($candidate) && is_readable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private static function toBool(mixed $value, bool $default): bool
    {
        return match (true) {
            is_bool($value) => $value,
            is_int($value) => $value !== 0,
            is_string($value) => filter_var(trim($value), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? $default,
            default => $default,
        };
    }
}
