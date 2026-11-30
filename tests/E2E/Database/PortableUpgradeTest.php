<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Types\Types;
use FOSSBilling\Core\Doctrine\EntityManagerFactory;
use FOSSBilling\Core\Doctrine\InstallDatabase;
use FOSSBilling\Core\Doctrine\InstallSeeder;
use FOSSBilling\Core\Doctrine\SchemaInstaller;
use FOSSBilling\Core\Update\Patch\PatchRegistry;
use FOSSBilling\Core\Update\Patcher;
use Symfony\Component\Filesystem\Filesystem;
use Tests\Helpers\TestLogger;

test('portable installation, upgrades and schema drift preserve database behavior', function (): void {
    $driver = getenv('UPGRADE_TEST_DRIVER') ?: 'pdo_sqlite';
    $adminConnection = null;
    $database = null;
    $connection = null;
    $di = null;
    $directory = null;
    $filesystem = new Filesystem();

    try {
        if ($driver !== 'pdo_sqlite') {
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
            $adminConnection = DriverManager::getConnection($driver === 'pdo_pgsql' ? $params + ['dbname' => 'postgres'] : $params);
            $name = 'fb_upgrade_test_' . bin2hex(random_bytes(6));
            $database = $adminConnection->quoteSingleIdentifier($name);
            $config = $params + ['name' => $name];
            expect(fn () => InstallDatabase::connect(array_replace($config, ['user' => $name])))->toThrow(DriverException::class);
        } else {
            $directory = sys_get_temp_dir() . '/fb-upgrade-test-' . bin2hex(random_bytes(6));
            $config = ['driver' => $driver, 'path' => $directory . '/nested/billing.sqlite'];
            $filesystem->mkdir($directory);
            expect(fn () => InstallDatabase::connect(['driver' => $driver, 'path' => $directory]))->toThrow(DriverException::class);
        }

        $connection = InstallDatabase::connect($config);
        expect($connection->createSchemaManager()->tablesExist(['setting']))->toBeFalse();
        if ($driver === 'pdo_sqlite') {
            expect($filesystem->exists($config['path']))->toBeTrue();
        } elseif ($driver === 'pdo_mysql') {
            expect($connection->fetchOne('SELECT default_collation_name FROM information_schema.schemata WHERE schema_name = DATABASE()'))
                ->toBe('utf8mb4_unicode_ci');
        }
        $em = EntityManagerFactory::create($connection);
        $schema = $connection->createSchemaManager();
        SchemaInstaller::createSchema($em);
        $now = new DateTimeImmutable('2026-01-01 00:00:00');
        $content = $filesystem->readFile(PATH_ROOT . '/install/sql/content.sql');
        InstallSeeder::seedContent($connection, $em, $content, $now);
        $adminId = InstallSeeder::seedAdmin($connection, 'Test admin', 'admin@example.test', 'test-password-hash', null, $now);
        expect((int) $connection->fetchOne('SELECT admin_group_id FROM admin_group_member WHERE admin_id = ?', [$adminId]))->toBe(1);
        $existing = InstallDatabase::connect($config);

        try {
            expect($existing->fetchOne('SELECT email FROM admin WHERE id = ?', [$adminId]))->toBe('admin@example.test');
        } finally {
            $existing->close();
        }

        $logger = new TestLogger();
        $di = new Pimple\Container(['em' => $em, 'pdo' => $connection->getNativeConnection(), 'logger' => $logger]);
        $patcher = new class($connection) extends Patcher {
            public function __construct(private readonly Connection $connection)
            {
                parent::__construct();
            }

            public function isLegacyPatchDriver(): bool
            {
                return $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
            }

            public function applyJsonMigrations(): void
            {
            }
        };
        $patcher->setDi($di);
        $patcher->setPatchLevel(max(array_keys(PatchRegistry::MAP)));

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

        $patcher->applyCorePatches(force: true);
        $this->assertFalse($patcher->schemaSyncFailed(), json_encode($logger->calls, JSON_THROW_ON_ERROR));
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
        $patcher->applyCorePatches(force: true);
        expect($connection->fetchOne('SELECT client_group_id FROM client_group_members WHERE client_id = 80'))->toBeFalse()
            ->and($categoryPriorities())->toBe([700, 99]);

        $connection->executeStatement("DELETE FROM setting WHERE param IN ('invoice_dn_starting_number', 'schema_metadata_hash')");
        $connection->executeStatement('UPDATE product_category SET priority = NULL WHERE id = 70');
        expect($connection->fetchOne('SELECT priority FROM product_category WHERE id = 70'))->toBeNull();
        expect($patcher->ensureSchemaInSync())->toBeTrue()
            ->and($patcher->ensureSchemaInSync())->toBeFalse()
            ->and($categoryPriorities())->toBe([700, 99]);
        $assertPrivateSetting('invoice_dn_series', 'CUSTOM-');
        $assertPrivateSetting('invoice_dn_starting_number', '1');
        $assertPrivateSetting('schema_metadata_hash', EntityManagerFactory::entityDefinitionsHash());
    } finally {
        if ($di !== null) {
            unset($di['pdo']);
        }
        $connection?->close();
        if ($database !== null) {
            $adminConnection->executeStatement('DROP DATABASE IF EXISTS ' . $database);
        }
        $adminConnection?->close();
        if ($directory !== null) {
            $filesystem->remove($directory);
        }
    }
});
