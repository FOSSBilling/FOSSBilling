<?php

declare(strict_types=1);

use Box\Mod\Cart\Entity\Cart;
use Box\Mod\Client\Entity\Client;
use Box\Mod\Client\ServiceBalance;
use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Invoice\Entity\PayGateway;
use Box\Mod\Invoice\Event\AfterInvoiceIsDueEvent;
use Box\Mod\Invoice\Event\BeforeInvoiceIsDueEvent;
use Box\Mod\Staff\Entity\Admin;
use Box\Mod\Support\Entity\Helpdesk;
use Box\Mod\Support\Entity\SupportTicket;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Tools\SchemaTool;
use FOSSBilling\Core\Doctrine\EntityManagerFactory;
use FOSSBilling\Core\Doctrine\InstallDatabase;
use FOSSBilling\Core\Doctrine\InstallSeeder;
use FOSSBilling\Core\Doctrine\SchemaInstaller;
use FOSSBilling\Core\Pagination\Options;
use FOSSBilling\Core\Pagination\Service as Pager;
use FOSSBilling\Core\Security\Crypt;
use FOSSBilling\Core\Update\Patcher;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Process\Process;

use function Tests\Helpers\copyDatabaseTestApp;
use function Tests\Helpers\startDatabaseTestServer;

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

if (getenv('UPGRADE_TEST_DRIVER') === 'pdo_pgsql' && getenv('UPGRADE_TEST_RESTRICTED_POSTGRES') === '1') {
    test('the PostgreSQL installer can use a target when its role cannot connect to the maintenance database', function (): void {
        $config = $this->databaseConfig;
        InstallDatabase::connect($config)->close();

        $admin = $this->adminConnection;
        $role = $config['name'] . '_installer';
        $password = bin2hex(random_bytes(16));
        $quotedRole = $admin->quoteSingleIdentifier($role);
        $quotedPassword = $admin->getDatabasePlatform()->quoteStringLiteral($password);
        $admin->executeStatement('CREATE ROLE ' . $quotedRole . ' LOGIN PASSWORD ' . $quotedPassword);

        try {
            $admin->executeStatement('GRANT CONNECT ON DATABASE ' . $this->quotedDatabaseName . ' TO ' . $quotedRole);

            $restricted = array_replace($config, ['user' => $role, 'password' => $password]);
            $maintenance = DriverManager::getConnection($restricted + ['dbname' => 'postgres']);
            expect(fn () => $maintenance->fetchOne('SELECT 1'))->toThrow(ConnectionException::class);

            $connection = InstallDatabase::connect($restricted);

            try {
                expect($connection->fetchOne('SELECT current_database()'))->toBe($config['name'])
                    ->and($connection->fetchOne('SELECT current_user'))->toBe($role);
            } finally {
                $connection->close();
            }
        } finally {
            $admin->executeStatement('REVOKE CONNECT ON DATABASE ' . $this->quotedDatabaseName . ' FROM ' . $quotedRole);
            $admin->executeStatement('DROP ROLE ' . $quotedRole);
        }
    });
}

test('shared database listings preserve filters and response data', function (): void {
    $connection = $this->connection = InstallDatabase::connect($this->databaseConfig);
    $em = EntityManagerFactory::create($connection);
    SchemaInstaller::createSchema($em);
    $pager = new Pager();
    $di = new Pimple\Container(['em' => $em, 'pager' => $pager, 'logger' => new NullLogger()]);
    $pager->setDi($di);

    $connection->insert('cart', ['id' => 1, 'session_id' => 'cart-one']);
    $connection->insert('cart', ['id' => 2, 'session_id' => 'cart-two']);
    $cartQuery = $em->getRepository(Cart::class)->getSearchQueryBuilder(['sort' => 'id', 'direction' => 'desc']);
    $carts = $pager->paginateMappedQuery($cartQuery, Options::fromArray(['per_page' => 1]), fn (Cart $cart): int => $cart->getId());
    expect($carts['list'])->toBe([2])->and($carts['total'])->toBe(2);

    $connection->insert('admin', ['id' => 1, 'name' => 'Test', 'email' => 'test@example.test', 'status' => 'active']);
    $connection->insert('admin', ['id' => 2, 'name' => 'Test', 'system_name' => Admin::SYSTEM_CRON, 'status' => 'active']);
    $connection->insert('admin', ['id' => 3, 'name' => 'Test', 'email' => 'other@example.test', 'status' => 'active']);
    $staff = new Box\Mod\Staff\Service();
    $staff->setDi($di);
    $filters = ['search' => 'Test', 'status' => 'active', 'sort' => 'name', 'direction' => 'desc', 'per_page' => 1];
    $staffPage = $staff->getList($filters);
    expect(array_column($staffPage['list'], 'id'))->toBe([3])->and($staffPage['total'])->toBe(2)
        ->and($staff->getList($filters + ['no_cron' => false])['total'])->toBe(3);

    $connection->insert('client', ['id' => 1, 'currency' => 'USD']);
    $connection->insert('client', ['id' => 2, 'currency' => 'EUR']);
    $connection->insert('client_balance', ['id' => 1, 'client_id' => 1, 'amount' => '3.25', 'description' => 'Client entry', 'created_at' => '2026-01-02 12:00:00']);
    $connection->insert('client_balance', ['id' => 2, 'client_id' => 2, 'amount' => '2.50', 'created_at' => '2026-01-02 12:00:00']);
    $connection->insert('client_balance', ['id' => 3, 'amount' => '3.25', 'created_at' => '2026-01-02 12:00:00']);
    $connection->insert('client_balance', ['id' => 4, 'client_id' => 1, 'amount' => '1.50', 'created_at' => '2026-01-01 12:00:00']);
    $balance = new ServiceBalance();
    $balance->setDi($di);
    $filters = ['date_from' => '2026-01-02', 'date_to' => '2026-01-03', 'sort' => 'amount', 'direction' => 'desc'];
    $adminPage = $balance->getList($filters);
    expect(array_map(intval(...), array_column($adminPage['list'], 'id')))->toBe([3, 1, 2])
        ->and($adminPage['list'][0]['currency'])->toBeNull();
    $clientPage = $balance->getList($filters + ['client_id' => 2], $em->find(Client::class, 1));
    expect($clientPage['list'])->toBe([[
        'id' => 1, 'description' => 'Client entry', 'amount' => '3.25', 'currency' => 'USD', 'created_at' => '2026-01-02 12:00:00',
    ]])->and($clientPage['total'])->toBe(1);
    expect($connection->transactional(fn (): float => $balance->getClientBalanceForUpdate(1)))->toBe(4.75);

    $connection->insert('client_order', ['id' => 1, 'title' => 'Main order', 'group_master' => true, 'price' => '3.25', 'quantity' => 2, 'notes' => 'Staff only'], ['group_master' => ParameterType::BOOLEAN]);
    $connection->insert('client_order', ['id' => 2, 'title' => 'Addon', 'group_master' => false], ['group_master' => ParameterType::BOOLEAN]);
    $order = new Box\Mod\Order\Service();
    $order->setDi($di);
    $orderPage = $order->getPaginatedList(['hide_addons' => true], $em->find(Client::class, 1));
    expect($orderPage['total'])->toBe(1)
        ->and($orderPage['list'][0]['title'])->toBe('Main order')
        ->and($orderPage['list'][0])->not->toHaveKey('notes');
    expect($order->getPaginatedList(['hide_addons' => true], $em->find(Admin::class, 1))['list'][0]['notes'])->toBe('Staff only');

    $connection->insert('client_order', ['id' => 3, 'title' => 'Another order']);
    foreach ([
        [2, 'region', 'eu-west'],
        [2, 'region', 'eu-central'],
        [2, 'plan', 'standard'],
        [1, 'region', 'eu-south'],
    ] as [$orderId, $name, $value]) {
        $connection->insert('client_order_meta', ['client_order_id' => $orderId, 'name' => $name, 'value' => $value]);
    }

    $firstPage = $order->getPaginatedList(['per_page' => 2], null);
    $secondPage = $order->getPaginatedList(['per_page' => 2, 'page' => 2], null);
    expect($firstPage['total'])->toBe(3)
        ->and(array_column($firstPage['list'], 'title'))->toBe(['Another order', 'Addon'])
        ->and(array_column($secondPage['list'], 'title'))->toBe(['Main order']);

    $matchingIds = $order->getPaginatedList(['ids' => [2, '1', 2]], null);
    expect($matchingIds['total'])->toBe(2)
        ->and(array_column($matchingIds['list'], 'title'))->toBe(['Addon', 'Main order']);
    expect(array_column($order->getPaginatedList(['ids' => ['02', '1.0', '9223372036854775808']], null)['list'], 'title'))
        ->toBe(['Addon'])
        ->and($order->getPaginatedList(['ids' => ['1.0']], null)['total'])->toBe(0)
        ->and($order->getPaginatedList(['id' => '1.0'], null)['total'])->toBe(0)
        ->and($order->getPaginatedList(['search' => '1.0'], null)['total'])->toBe(0)
        ->and($order->getPaginatedList(['search' => 1.0], null)['total'])->toBe(0)
        ->and(array_column($order->getPaginatedList(['search' => '0001'], null)['list'], 'title'))->toBe(['Main order']);

    expect(array_column($order->getPaginatedList(['search' => 'oRdEr'], null)['list'], 'title'))
        ->toBe(['Another order', 'Main order'])
        ->and(array_column($order->getPaginatedList(['title' => 'mAiN', 'search' => 'oRdEr'], null)['list'], 'title'))
        ->toBe(['Main order']);

    $matchingRegion = $order->getPaginatedList(['meta' => ['region' => 'eu-']], null);
    expect($matchingRegion['total'])->toBe(2)
        ->and(array_column($matchingRegion['list'], 'title'))->toBe(['Addon', 'Main order']);
    $matchingBoth = $order->getPaginatedList(['meta' => ['region' => 'eu-', 'plan' => 'stan']], null);
    expect($matchingBoth['total'])->toBe(1)
        ->and(array_column($matchingBoth['list'], 'title'))->toBe(['Addon']);
});

test('the authenticated HTTP API returns order counters, activity and the client dashboard', function (): void {
    $connection = $this->connection = InstallDatabase::connect($this->databaseConfig);
    $now = new DateTimeImmutable('2026-01-01 00:00:00');
    seedPortableDatabase($connection, $now);
    $adminToken = bin2hex(random_bytes(32));
    $clientToken = bin2hex(random_bytes(32));
    InstallSeeder::seedAdmin($connection, 'Test admin', 'admin@example.test', 'unused-password', $adminToken, $now);
    $connection->insert('client', [
        'id' => 1, 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'status' => Client::ACTIVE,
        'currency' => 'USD', 'api_token' => $clientToken,
    ]);
    $connection->insert('client', ['id' => 2, 'last_name' => 'Hopper']);
    $expiresAt = (new DateTimeImmutable('tomorrow noon'))->format('Y-m-d H:i:s');
    foreach ([[1, 1, true], [2, 1, false], [3, 2, true]] as [$id, $owner, $groupMaster]) {
        $connection->insert('client_order', [
            'id' => $id, 'client_id' => $owner, 'group_master' => $groupMaster,
            'status' => 'active', 'period' => '1M', 'invoice_option' => 'issue-invoice',
            'expires_at' => $groupMaster ? $expiresAt : null,
        ], ['group_master' => ParameterType::BOOLEAN]);
    }
    $connection->insert('activity_system', ['id' => 1, 'client_id' => 1, 'priority' => 6, 'message' => 'Portability activity']);
    $connection->insert('activity_system', ['id' => 2, 'client_id' => 2, 'priority' => 6, 'message' => 'Portability activity']);

    $filesystem = new Filesystem();
    $root = sys_get_temp_dir() . '/fb-api-test-' . bin2hex(random_bytes(6));
    $server = null;

    try {
        copyDatabaseTestApp($root);
        [$server, $port] = startDatabaseTestServer($root);
        $config = require $root . '/src/config-sample.php';
        $config['db'] = $this->databaseConfig;
        $config['url'] = "127.0.0.1:$port/";
        $config['security']['force_https'] = false;
        $filesystem->dumpFile($root . '/src/config.php', '<?php return ' . var_export($config, true) . ';');

        $http = HttpClient::create([
            'max_redirects' => 0,
            'timeout' => 15,
        ]);
        $request = static function (string $route, array $auth, array $query = []) use ($http, $port): array {
            $response = $http->request('GET', "http://127.0.0.1:$port/index.php", [
                'auth_basic' => $auth,
                'query' => ['_url' => $route] + $query,
            ]);
            $body = $response->getContent(false);
            expect($response->getStatusCode())->toBe(200, $body);
            $data = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            expect($data['error'] ?? null)->toBeNull($body);

            return $data['result'];
        };

        $adminAuth = ['admin', $adminToken];
        $counts = $request('/api/admin/order/get_statuses', $adminAuth);
        expect((int) $counts['total'])->toBe(2)->and((int) $counts['active'])->toBe(2);
        $activity = $request('/api/admin/activity/log_get_list', $adminAuth, [
            'search' => 'Portability activity', 'sort' => 'id', 'direction' => 'asc',
        ]);
        expect(array_column($activity['list'], 'client_name'))->toBe(['Ada Lovelace', 'Hopper'])
            ->and($activity['list'][0]['client']['name'])->toBe('Ada Lovelace');

        $clientAuth = ['client', $clientToken];
        $dashboard = $request('/api/client/index/get_dashboard', $clientAuth);
        expect($dashboard['orders'])->toBe(['total' => 1, 'active' => 1, 'expiring' => 1, 'needs_review' => 1])
            ->and(array_map(intval(...), array_column($dashboard['recent_orders'], 'id')))->toBe([1]);

        $orders = $request('/api/client/order/get_list', $clientAuth);
        $expiring = $request('/api/client/order/get_list', $clientAuth, ['expiring' => 1]);
        $review = $request('/api/client/order/get_list', $clientAuth, ['review' => 1, 'with_actions' => 1]);
        expect(array_map(intval(...), array_column($orders['list'], 'id')))->toBe([2, 1])
            ->and($orders['total'])->toBe(2)
            ->and(array_map(intval(...), array_column($expiring['list'], 'id')))->toBe([1])
            ->and($expiring['total'])->toBe(1)
            ->and($review['total'])->toBe($dashboard['orders']['needs_review'])
            ->and(array_map(intval(...), array_column($review['list'], 'id')))->toBe([1])
            ->and($review['list'][0]['renewal_due'])->toBeTrue();
    } finally {
        $server?->stop(0);
        $filesystem->remove($root);
    }
});

test('support expiry and invoice due events preserve calendar arithmetic', function (): void {
    $connection = $this->connection = InstallDatabase::connect($this->databaseConfig);
    $em = EntityManagerFactory::create($connection);
    (new SchemaTool($em))->createSchema(array_map($em->getClassMetadata(...), [Helpdesk::class, SupportTicket::class, PayGateway::class, Invoice::class]));

    $now = new DateTimeImmutable('2026-01-01 12:00:00');
    foreach ([1 => -5, 2 => 5, 3 => null] as $id => $offset) {
        $connection->insert('support_helpdesk', ['id' => $id, 'close_after' => $offset]);
        $connection->insert('support_ticket', [
            'id' => $id, 'support_helpdesk_id' => $id, 'status' => SupportTicket::STATUS_ONHOLD,
            'updated_at' => $now->format('Y-m-d H:i:s'),
        ]);
    }
    $expired = $em->getRepository(SupportTicket::class)->findExpiredOnHold($now);
    expect(array_map(intval(...), array_column($expired, 'id')))->toBe([1]);

    $today = $now->setTime(0, 0);
    foreach ([1 => '-2 days', 2 => '+0 days', 3 => '+2 days'] as $id => $offset) {
        $connection->insert('invoice', [
            'id' => $id, 'status' => 'unpaid', 'issued' => true, 'due_at' => $today->modify($offset)->format('Y-m-d H:i:s'),
        ], ['issued' => ParameterType::BOOLEAN]);
    }

    $before = $after = [];
    $events = new EventDispatcher();
    $events->addListener(BeforeInvoiceIsDueEvent::class, static function (BeforeInvoiceIsDueEvent $event) use (&$before): void {
        $before[$event->invoiceId] = $event->daysLeft;
    });
    $events->addListener(AfterInvoiceIsDueEvent::class, static function (AfterInvoiceIsDueEvent $event) use (&$after): void {
        $after[$event->invoiceId] = $event->daysPassed;
    });
    $settings = new class {
        public function getParamValue(string $key, mixed $default = null): mixed
        {
            return $default;
        }

        public function setParamValue(string $key, string $value): void
        {
        }
    };
    $di = new Pimple\Container(['em' => $em, 'event_dispatcher' => $events, 'logger' => new NullLogger()]);
    $di['mod_service'] = $di->protect(static fn () => $settings);
    $invoice = new Box\Mod\Invoice\Service();
    $invoice->setDi($di);
    $invoice->doBatchInvokeDueEvent(['once_per_day' => false], $now);

    expect($before)->toBe([3 => 2])->and($after)->toEqual([1 => 2, 2 => 0]);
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
        $connection->executeStatement('ALTER TABLE invoice RENAME COLUMN issued TO approved');
        $schema->dropIndex('invoice_status_issued_due_at_idx', 'invoice');
        $schema->createIndex(new Index('invoice_status_approved_due_at_idx', ['status', 'approved', 'due_at']), 'invoice');
        $connection->executeStatement('ALTER TABLE invoice ADD COLUMN buyer_phone_cc VARCHAR(8)');
        $transaction = $connection->quoteSingleIdentifier('transaction');
        $connection->executeStatement("ALTER TABLE $transaction ADD COLUMN validate_ipn BOOLEAN");
        $connection->insert('invoice', ['id' => 70, 'status' => 'paid', 'approved' => true, 'nr' => 42], ['approved' => ParameterType::BOOLEAN]);
        $connection->insert('pay_gateway', ['id' => 70, 'gateway' => 'Stripe', 'config' => '{"api_key":"fixture-key","pub_key":"fixture-public"}']);
        $connection->insert('extension', ['type' => 'mod', 'name' => 'legacy-module', 'status' => 'deactivated']);
        $connection->insert('extension_meta', ['extension' => 'mod_theme', 'rel_type' => 'settings', 'rel_id' => 'huraga', 'meta_key' => 'legacy-theme-setting']);
        $schema->dropTable('invoice_event');
        $connection->executeStatement('ALTER TABLE promo_redemption DROP COLUMN required_product_ids');
        $connection->executeStatement('ALTER TABLE promo_redemption DROP COLUMN free_setup');
        $connection->insert('promo_redemption', ['id' => 70, 'phase' => 'checkout', 'status' => 'reserved']);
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
        expect($connection->fetchAssociative('SELECT required_product_ids, free_setup FROM promo_redemption WHERE id = 70'))
            ->toBe(['required_product_ids' => null, 'free_setup' => null]);
        $invoice = $schema->introspectTableByUnquotedName('invoice');
        expect($invoice->hasColumn('approved'))->toBeFalse()
            ->and($invoice->hasColumn('buyer_phone_cc'))->toBeFalse()
            ->and($invoice->hasIndex('invoice_status_approved_due_at_idx'))->toBeFalse()
            ->and($invoice->hasIndex('invoice_status_issued_due_at_idx'))->toBeTrue()
            ->and($connection->getDatabasePlatform()->convertFromBoolean($connection->fetchOne('SELECT issued FROM invoice WHERE id = 70')))->toBeTrue()
            ->and($schema->introspectTableByUnquotedName('transaction')->hasColumn('validate_ipn'))->toBeFalse()
            ->and($connection->fetchOne("SELECT type FROM extension WHERE name = 'legacy-module'"))->toBe('module')
            ->and($connection->fetchOne("SELECT rel_id FROM extension_meta WHERE meta_key = 'legacy-theme-setting'"))->toBe('default/client');
        $gatewayConfig = json_decode($connection->fetchOne('SELECT config FROM pay_gateway WHERE id = 70'), true, flags: JSON_THROW_ON_ERROR);
        $ciphertext = $gatewayConfig['api_key']['_fossbilling_encrypted'] ?? null;
        expect((new Crypt())->decrypt($ciphertext, $config['info']['salt']))->toBe('fixture-key')
            ->and($gatewayConfig['pub_key'])->toBe('fixture-public');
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
