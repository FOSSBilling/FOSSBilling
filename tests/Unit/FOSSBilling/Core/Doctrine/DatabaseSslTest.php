<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

use FOSSBilling\Core\Doctrine\DatabaseSsl;
use FOSSBilling\Core\Doctrine\DriverManagerFactory;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

function databaseSslMysqlAttribute(string $name): int
{
    return defined(Pdo\Mysql::class . '::ATTR_' . $name) ? constant(Pdo\Mysql::class . '::ATTR_' . $name) : constant('PDO::MYSQL_ATTR_' . $name);
}

/**
 * Points OpenSSL's CA bundle environment variable at $caFile while $callback runs.
 */
function withSystemCaFile(string $caFile, callable $callback): mixed
{
    $envName = openssl_get_cert_locations()['default_cert_file_env'] ?: 'SSL_CERT_FILE';
    $previous = getenv($envName);
    putenv($envName . '=' . $caFile);

    try {
        return $callback();
    } finally {
        putenv($previous === false ? $envName : $envName . '=' . $previous);
    }
}

beforeEach(function (): void {
    $this->filesystem = new Filesystem();
    $this->caFile = Path::join(sys_get_temp_dir(), 'fb-db-ssl-ca-' . bin2hex(random_bytes(6)) . '.pem');
    $this->filesystem->dumpFile($this->caFile, "-----BEGIN CERTIFICATE-----\n-----END CERTIFICATE-----\n");
});

afterEach(function (): void {
    $this->filesystem->remove($this->caFile);
});

test('SSL is off by default and adds nothing', function (mixed $ssl): void {
    expect(DatabaseSsl::normalize($ssl)['enabled'])->toBeFalse()
        ->and(DatabaseSsl::getPgsqlParams($ssl))->toBe([])
        ->and(DatabaseSsl::applyToConnectionParams(['driver' => 'pdo_pgsql'], $ssl))->toBe(['driver' => 'pdo_pgsql']);
})->with([[[]], [null], [['enabled' => false, 'ca' => '/does/not/exist.pem']], [['enabled' => '0']]]);

test('SSL settings accept booleans given as environment variable strings', function (mixed $value, bool $expected): void {
    $ssl = DatabaseSsl::normalize(['enabled' => $value, 'verify_server_cert' => $value]);

    expect($ssl['enabled'])->toBe($expected)
        ->and($ssl['verify_server_cert'])->toBe($expected);
})->with([
    [true, true], ['1', true], ['true', true], ['on', true], ['yes', true], [1, true],
    [false, false], ['0', false], ['false', false], ['off', false], ['no', false], [0, false],
]);

test('server certificate verification defaults to on', function (mixed $verify): void {
    expect(DatabaseSsl::normalize(['enabled' => true, 'verify_server_cert' => $verify])['verify_server_cert'])->toBeTrue();
})->with([null, 'garbage']);

test('a missing CA file is rejected instead of connecting without verification', function (string $driver): void {
    DatabaseSsl::applyToConnectionParams(['driver' => $driver], ['enabled' => true, 'ca' => '/does/not/exist.pem']);
})->with(['pdo_mysql', 'pdo_pgsql'])->throws(InvalidArgumentException::class, 'does not exist or is not readable');

test('SSL is ignored for pdo_sqlite', function (): void {
    $params = ['driver' => 'pdo_sqlite', 'memory' => true];

    expect(DatabaseSsl::applyToConnectionParams($params, ['enabled' => true, 'ca' => '/does/not/exist.pem']))->toBe($params);
});

describe('pdo_mysql', function (): void {
    beforeEach(function (): void {
        if (!extension_loaded('pdo_mysql')) {
            $this->markTestSkipped('The pdo_mysql extension is required.');
        }
    });

    test('a configured CA is passed to PDO with the verification setting', function (bool $verify): void {
        expect(DatabaseSsl::getMysqlDriverOptions(['enabled' => true, 'ca' => $this->caFile, 'verify_server_cert' => $verify]))->toBe([
            databaseSslMysqlAttribute('SSL_CA') => $this->caFile,
            databaseSslMysqlAttribute('SSL_VERIFY_SERVER_CERT') => $verify,
        ]);
    })->with([true, false]);

    test('without a CA the system trust store is used', function (): void {
        $options = withSystemCaFile($this->caFile, fn (): array => DatabaseSsl::getMysqlDriverOptions(['enabled' => true]));

        // php.ini openssl.cafile takes precedence over the environment variable.
        if ((string) ini_get('openssl.cafile') === '') {
            expect($options[databaseSslMysqlAttribute('SSL_CA')])->toBe($this->caFile);
        }
        expect($options[databaseSslMysqlAttribute('SSL_VERIFY_SERVER_CERT')])->toBeTrue();
    });

    test('connection params keep caller driver options and add SSL ones', function (): void {
        $params = DatabaseSsl::applyToConnectionParams(
            ['driver' => 'pdo_mysql', 'driverOptions' => [PDO::ATTR_TIMEOUT => 5]],
            ['enabled' => true, 'ca' => $this->caFile],
        );

        expect($params['driverOptions'])->toBe([
            PDO::ATTR_TIMEOUT => 5,
            databaseSslMysqlAttribute('SSL_CA') => $this->caFile,
            databaseSslMysqlAttribute('SSL_VERIFY_SERVER_CERT') => true,
        ]);
    });

    test('DriverManagerFactory applies the ssl block of the db config', function (): void {
        $method = new ReflectionMethod(DriverManagerFactory::class, 'buildConnectionParams');
        $params = $method->invoke(null, [
            'driver' => 'pdo_mysql', 'host' => '127.0.0.1', 'port' => 3306, 'name' => 'db', 'user' => 'u', 'password' => 'p',
            'ssl' => ['enabled' => true, 'ca' => $this->caFile],
        ], []);

        expect($params['driverOptions'][databaseSslMysqlAttribute('SSL_CA')])->toBe($this->caFile);
    });
});

describe('pdo_pgsql', function (): void {
    test('verification maps to sslmode=verify-full with the configured CA', function (): void {
        expect(DatabaseSsl::getPgsqlParams(['enabled' => true, 'ca' => $this->caFile]))
            ->toBe(['sslmode' => 'verify-full', 'sslrootcert' => $this->caFile]);
    });

    test('verification uses the system CA bundle when no CA is configured', function (): void {
        $params = withSystemCaFile($this->caFile, fn (): array => DatabaseSsl::getPgsqlParams(['enabled' => true]));

        expect($params['sslmode'])->toBe('verify-full');
        if ((string) ini_get('openssl.cafile') === '') {
            expect($params['sslrootcert'])->toBe($this->caFile);
        }
    });

    test('without verification sslmode=require encrypts without checking the certificate', function (): void {
        expect(DatabaseSsl::getPgsqlParams(['enabled' => true, 'ca' => $this->caFile, 'verify_server_cert' => false]))
            ->toBe(['sslmode' => 'require']);
    });

    test('DriverManagerFactory applies the ssl block of the db config', function (): void {
        $method = new ReflectionMethod(DriverManagerFactory::class, 'buildConnectionParams');
        $params = $method->invoke(null, [
            'driver' => 'pdo_pgsql', 'host' => '127.0.0.1', 'port' => 5432, 'name' => 'db', 'user' => 'u', 'password' => 'p',
            'ssl' => ['enabled' => true, 'ca' => $this->caFile],
        ], []);

        expect($params['sslmode'])->toBe('verify-full')
            ->and($params['sslrootcert'])->toBe($this->caFile);
    });
});
