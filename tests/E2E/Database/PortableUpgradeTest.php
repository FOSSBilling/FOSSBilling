<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManager;
use FOSSBilling\Core\Doctrine\EntityManagerFactory;
use FOSSBilling\Core\Doctrine\InstallDatabase;
use FOSSBilling\Core\Doctrine\InstallSeeder;
use FOSSBilling\Core\Doctrine\SchemaInstaller;
use FOSSBilling\Core\Update\Patcher;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

use function Tests\Helpers\copyDatabaseTestApp;

function seedPortableDatabase(Connection $connection, DateTimeImmutable $now): EntityManager
{
    $em = EntityManagerFactory::create($connection);
    SchemaInstaller::createSchema($em);
    $content = (new Filesystem())->readFile(PATH_ROOT . '/install/sql/content.sql');
    InstallSeeder::seedContent($connection, $em, $content, $now);

    return $em;
}

beforeEach(function (): void {
    $driver = getenv('UPGRADE_TEST_DRIVER') ?: 'pdo_sqlite';
    if ($driver === 'pdo_sqlite') {
        $this->databaseDirectory = sys_get_temp_dir() . '/fb-upgrade-test-' . bin2hex(random_bytes(6));
        (new Filesystem())->mkdir($this->databaseDirectory);
        $this->databaseConfig = ['driver' => $driver, 'path' => $this->databaseDirectory . '/nested/billing.sqlite'];

        return;
    }

    $port = getenv('UPGRADE_TEST_PORT');
    if (!$port) {
        $this->markTestSkipped('Set UPGRADE_TEST_PORT for an isolated database server.');
    }

    $params = [
        'driver' => $driver,
        'host' => '127.0.0.1',
        'port' => (int) $port,
        'user' => $driver === 'pdo_pgsql' ? 'postgres' : 'root',
        'password' => getenv('UPGRADE_TEST_PASSWORD') ?: '',
    ];
    $name = 'fb_upgrade_test_' . bin2hex(random_bytes(6));
    $this->adminConnection = DriverManager::getConnection($driver === 'pdo_pgsql' ? $params + ['dbname' => 'postgres'] : $params);
    $this->quotedDatabaseName = $this->adminConnection->quoteSingleIdentifier($name);
    $this->databaseConfig = $params + ['name' => $name];
});

afterEach(function (): void {
    if (isset($this->connection)) {
        $this->connection->close();
    }
    if (isset($this->quotedDatabaseName)) {
        $this->adminConnection->executeStatement('DROP DATABASE IF EXISTS ' . $this->quotedDatabaseName);
        $this->adminConnection->close();
    }
    if (isset($this->databaseDirectory)) {
        (new Filesystem())->remove($this->databaseDirectory);
    }
});

test('the installer prepares, seeds and reconnects to the target database', function (): void {
    $config = $this->databaseConfig;
    $driver = $config['driver'];
    $invalid = $driver === 'pdo_sqlite' ? ['path' => $this->databaseDirectory] : ['user' => $config['name']];
    expect(fn () => InstallDatabase::connect(array_replace($config, $invalid)))->toThrow(DriverException::class);

    $connection = $this->connection = InstallDatabase::connect($config);
    expect($connection->createSchemaManager()->tablesExist(['setting']))->toBeFalse();
    if ($driver === 'pdo_sqlite') {
        expect((new Filesystem())->exists($config['path']))->toBeTrue();
    } elseif ($driver === 'pdo_mysql') {
        expect($connection->fetchOne('SELECT default_collation_name FROM information_schema.schemata WHERE schema_name = DATABASE()'))
            ->toBe('utf8mb4_unicode_ci');
    }

    $now = new DateTimeImmutable('2026-01-01 00:00:00');
    seedPortableDatabase($connection, $now);
    $adminId = InstallSeeder::seedAdmin($connection, 'Test admin', 'admin@example.test', 'test-password-hash', null, $now);
    expect((int) $connection->fetchOne('SELECT admin_group_id FROM admin_group_member WHERE admin_id = ?', [$adminId]))->toBe(1);
    $existing = InstallDatabase::connect($config);

    try {
        expect($existing->fetchOne('SELECT email FROM admin WHERE id = ?', [$adminId]))->toBe('admin@example.test');
    } finally {
        $existing->close();
    }
});

test('upgrades and drift repair preserve customized settings and priorities', function (): void {
    $connection = $this->connection = InstallDatabase::connect($this->databaseConfig);
    $schema = $connection->createSchemaManager();
    $filesystem = new Filesystem();
    $root = sys_get_temp_dir() . '/fb-upgrade-app-' . bin2hex(random_bytes(6));
    $app = $root . '/src';

    try {
        copyDatabaseTestApp($root);
        $config = require $app . '/config-sample.php';
        $config['db'] = $this->databaseConfig;
        $filesystem->dumpFile($app . '/config.php', '<?php return ' . var_export($config, true) . ';');

        $runUpgrade = function (string $mode) use ($root, $app, $filesystem): void {
            $process = new Process(
                [PHP_BINARY, '-d', 'sys_temp_dir=' . $root, PATH_TESTS . '/Fixtures/portable-upgrade.php', $mode],
                $app,
                ['APP_ENV' => 'test'],
            );
            $status = $process->run();
            if ($status !== 0) {
                $log = $root . '/fossbilling_test_data/log/php_error.log';
                $this->fail("Database fixture mode $mode exited with status $status.\n"
                    . $process->getErrorOutput() . ($filesystem->exists($log) ? $filesystem->readFile($log) : ''));
            }
        };

        $runUpgrade('probe-empty');
        seedPortableDatabase($connection, new DateTimeImmutable('2026-01-01 00:00:00'));
        $connection->update('setting', ['value' => 'CUSTOM-'], ['param' => 'invoice_dn_series']);
        $connection->executeStatement("DELETE FROM setting WHERE param IN ('invoice_dn_starting_number', 'invoice_auto_issue', 'invoice_immutability')");
        $connection->insert('setting', ['param' => 'invoice_auto_approval', 'value' => '0']);
        $connection->insert('setting', ['param' => 'invoice_allow_edit_unpaid', 'value' => '1']);
        $schema->dropTable('invoice_event');
        $connection->executeStatement('ALTER TABLE client ADD COLUMN client_group_id BIGINT DEFAULT NULL');
        $connection->insert('client_group', ['id' => 70, 'title' => 'Legacy group']);
        $connection->insert('client', ['id' => 80, 'client_group_id' => 70]);
        $connection->executeStatement('ALTER TABLE product_category DROP COLUMN priority');
        $connection->insert('product_category', ['id' => 70, 'title' => 'First']);
        $connection->insert('product_category', ['id' => 80, 'title' => 'Second']);
        $categoryPriorities = static fn (): array => array_map(intval(...), $connection->fetchFirstColumn(
            'SELECT priority FROM product_category WHERE id IN (70, 80) ORDER BY id'
        ));

        $assertPrivateSetting = static function (string $param, string $value) use ($connection): void {
            $row = $connection->fetchAssociative('SELECT value, public FROM setting WHERE param = ?', [$param]);
            expect($row)->not->toBeFalse()
                ->and($row['value'])->toBe($value)
                ->and($connection->getDatabasePlatform()->convertFromBoolean($row['public']))->toBeFalse();
        };

        $runUpgrade('upgrade');
        $priority = $schema->introspectTableByUnquotedName('product_category')->getColumn('priority');
        expect($priority->getTypeName())->toBe(Types::BIGINT)
            ->and($categoryPriorities())->toBe([700, 800]);
        expect($schema->tablesExist(['invoice_event']))->toBeTrue()
            ->and((int) $connection->fetchOne('SELECT client_group_id FROM client_group_members WHERE client_id = 80'))->toBe(70)
            ->and($connection->fetchOne("SELECT param FROM setting WHERE param IN ('invoice_auto_approval', 'invoice_allow_edit_unpaid')"))->toBeFalse();
        $assertPrivateSetting('schema_metadata_hash', EntityManagerFactory::entityDefinitionsHash());
        $assertPrivateSetting('client_group_memberships_migrated', '1');
        $assertPrivateSetting('invoice_item_order_id_backfill_done', Patcher::INVOICE_ITEM_ORDER_BACKFILL_RULE_VERSION);
        $assertPrivateSetting('invoice_auto_issue', '0');
        $assertPrivateSetting('invoice_immutability', 'relaxed');
        $assertPrivateSetting('invoice_dn_series', 'CUSTOM-');
        $assertPrivateSetting('invoice_dn_starting_number', '1');

        $connection->delete('client_group_members', ['client_id' => 80]);
        $connection->update('product_category', ['priority' => 99], ['id' => 80]);
        $runUpgrade('upgrade');
        expect($connection->fetchOne('SELECT client_group_id FROM client_group_members WHERE client_id = 80'))->toBeFalse()
            ->and($categoryPriorities())->toBe([700, 99]);

        $connection->executeStatement("DELETE FROM setting WHERE param IN ('invoice_dn_starting_number', 'schema_metadata_hash')");
        $connection->executeStatement('UPDATE product_category SET priority = NULL WHERE id = 70');
        expect($connection->fetchOne('SELECT priority FROM product_category WHERE id = 70'))->toBeNull();
        $runUpgrade('drift');
        expect($categoryPriorities())->toBe([700, 99]);
        $assertPrivateSetting('invoice_dn_series', 'CUSTOM-');
        $assertPrivateSetting('invoice_dn_starting_number', '1');
        $assertPrivateSetting('schema_metadata_hash', EntityManagerFactory::entityDefinitionsHash());
    } finally {
        $filesystem->remove($root);
    }
});
