<?php

declare(strict_types=1);

use Box\Mod\Client\Entity\ClientBalance;
use Box\Mod\Order\Entity\Order;
use Box\Mod\System\Entity\Session;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use FOSSBilling\Core\Update\Patch\Patch129;
use FOSSBilling\Core\Update\Patch\Patch134;
use FOSSBilling\Core\Update\Patch\Patch135;
use FOSSBilling\Core\Update\Patch\Patch136;
use FOSSBilling\Core\Update\Patch\Patch137;
use FOSSBilling\Core\Update\Patch\Patch138;
use FOSSBilling\Core\Update\Patch\Patch166;
use FOSSBilling\Core\Update\Patch\Patch167;
use FOSSBilling\Core\Update\Patcher;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

function patcherWithoutJsonMigration(): Patcher
{
    return new class extends Patcher {
        public function applyJsonMigrations(): void
        {
        }
    };
}

test('currency formatting patch follows the client balance gateway repair', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 89);

    expect($patches)->toHaveKey(90)
        ->and($patches[90][1])->toBe('apply')
        ->and($patches)->toHaveKey(91)
        ->and($patches[91][1])->toBe('apply')
        ->and($patches)->not->toHaveKey(92)
        ->and($patches)->toHaveKey(93)
        ->and($patches[93][1])->toBe('apply');
});

test('branding filename migration runs for installs past the original branding patch', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 129);

    expect($patches)->toHaveKey(130)->and($patches[130][1])->toBe('apply');
});

test('branding migration updates default paths and preserves custom settings on repeated upgrades', function (string $param, string $oldValue, string $expected): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE setting (param TEXT PRIMARY KEY, value TEXT)');
    $pdo->prepare('INSERT INTO setting (param, value) VALUES (?, ?)')->execute([$param, $oldValue]);
    $filesystem = Mockery::mock(Filesystem::class);
    foreach (['logo.svg', 'favicon.ico'] as $filename) {
        $path = Path::join(PATH_ROOT, 'public', 'branding', $filename);
        if ($expected === 'public/branding/' . $filename) {
            $filesystem->shouldNotReceive('exists')->with($path);
            $filesystem->shouldNotReceive('remove')->with($path);

            continue;
        }

        $filesystem->shouldReceive('exists')->with($path)->andReturn(true, false);
        $filesystem->expects('remove')->with($path)->once();
    }
    $patcher = new Patcher();
    $patcher->setDi(new Pimple\Container(['pdo' => $pdo, 'filesystem' => $filesystem]));

    for ($run = 0; $run < 2; ++$run) {
        (new FOSSBilling\Core\Update\Patch\Patch130())->apply($patcher);
        expect($pdo->query('SELECT value FROM setting')->fetchColumn())->toBe($expected);
    }
})->with([
    'public logo' => ['company_logo', 'public/branding/logo.svg', 'public/branding/logo-light.svg'],
    'legacy logo' => ['company_logo', 'themes/huraga/assets/img/logo.svg', 'public/branding/logo-light.svg'],
    'built legacy logo' => ['company_logo', 'themes/huraga/assets/build/img/logo.svg', 'public/branding/logo-light.svg'],
    'public favicon' => ['company_favicon', 'public/branding/favicon.ico', 'public/branding/favicon.svg'],
    'legacy favicon' => ['company_favicon', 'themes/huraga/assets/favicon.ico', 'public/branding/favicon.svg'],
    'built legacy favicon' => ['company_favicon', 'themes/huraga/assets/build/favicon.ico', 'public/branding/favicon.svg'],
    'current logo' => ['company_logo', 'public/branding/logo-light.svg', 'public/branding/logo-light.svg'],
    'current favicon' => ['company_favicon', 'public/branding/favicon.svg', 'public/branding/favicon.svg'],
    'dark logo' => ['company_logo_dark', 'public/branding/logo-dark.svg', 'public/branding/logo-dark.svg'],
    'old logo used in dark mode' => ['company_logo_dark', 'public/branding/logo.svg', 'public/branding/logo.svg'],
    'old favicon used as a logo' => ['company_logo_dark', 'public/branding/favicon.ico', 'public/branding/favicon.ico'],
    'custom logo' => ['company_logo', 'data/uploads/logo.svg', 'data/uploads/logo.svg'],
    'custom favicon' => ['company_favicon', 'https://example.com/favicon.ico', 'https://example.com/favicon.ico'],
    'unrelated setting' => ['custom_asset', 'public/branding/logo.svg', 'public/branding/logo.svg'],
]);

test('branding migration runs during non-MySQL update finalization', function (): void {
    withNonMysqlDbDriver(function (): void {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE setting (param TEXT PRIMARY KEY, value TEXT, public INTEGER, created_at TEXT, updated_at TEXT)');
        $pdo->exec('CREATE TABLE extension_meta (extension TEXT, rel_type TEXT, rel_id TEXT, meta_key TEXT)');
        $pdo->exec('CREATE TABLE extension (type TEXT)');
        $pdo->exec("INSERT INTO setting (param, value) VALUES ('company_logo', 'public/branding/logo.svg'), ('company_favicon', 'public/branding/favicon.ico')");
        $filesystem = Mockery::mock(Filesystem::class);
        $filesystem->shouldReceive('exists')->andReturn(false);
        $patcher = patcherWithoutJsonMigration();
        $patcher->setDi(new Pimple\Container(['pdo' => $pdo, 'filesystem' => $filesystem]));

        $patcher->applyCorePatches(force: true);

        expect($pdo->query("SELECT value FROM setting WHERE param = 'company_logo'")->fetchColumn())->toBe('public/branding/logo-light.svg')
            ->and($pdo->query("SELECT value FROM setting WHERE param = 'company_favicon'")->fetchColumn())->toBe('public/branding/favicon.svg');
    });
});

test('upgrade checks report invalid invoice counters without changing stored values', function (?string $counter, bool $warning): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE setting (param TEXT PRIMARY KEY, value TEXT)');
    if ($counter !== null) {
        $pdo->prepare('INSERT INTO setting (param, value) VALUES (?, ?)')->execute(['invoice_starting_number', $counter]);
    }

    $logger = Mockery::mock(FOSSBilling\Core\Logging\Logger::class);
    if ($warning) {
        $logger->shouldReceive('withChannel')->once()->with('update')->andReturnSelf();
        $logger->shouldReceive('log')->once()->with('warning', Mockery::pattern('/Review invoice history and set an unused positive whole number/'), []);
    } else {
        $logger->shouldNotReceive('log');
    }
    $patcher = new Patcher();
    $patcher->setDi(new Pimple\Container(['pdo' => $pdo, 'logger' => $logger]));
    $before = $pdo->query('SELECT * FROM setting')->fetchAll(PDO::FETCH_ASSOC);

    (new ReflectionMethod($patcher, 'checkInvoiceNumberCounter'))->invoke($patcher);

    expect($pdo->query('SELECT * FROM setting')->fetchAll(PDO::FETCH_ASSOC))->toBe($before);
})->with([
    'missing' => [null, true],
    'empty' => ['', true],
    'fraction' => ['5.5', true],
    'text' => ['INV-1', true],
    'zero' => ['0', true],
    'maximum' => [(string) PHP_INT_MAX, true],
    'valid' => ['42', false],
    'largest valid' => [(string) (PHP_INT_MAX - 1), false],
]);

test('stock reservation backfill patch follows the TLD periods patch', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 99);

    expect($patches)->toHaveKey(100)
        ->and($patches[100][1])->toBe('apply');
});

test('legacy payment adapter cleanup follows the latest migration', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 164);

    expect($patches)->toHaveKey(165)
        ->and($patches[165][1])->toBe('apply')
        ->and($patches)->toHaveKey(166)
        ->and($patches[166][1])->toBe('apply')
        ->and($patches)->toHaveKey(167)
        ->and($patches[167][1])->toBe('apply');
});

test('legacy payment adapter cleanup deletes the superseded bundle sources', function (): void {
    $patcher = new Patcher();
    $filesystem = Mockery::mock(Filesystem::class);
    foreach (['Stripe.php', 'PayPalEmail.php'] as $file) {
        $path = Path::join(PATH_LIBRARY, 'Payment', 'Adapter', $file);
        $filesystem->expects('exists')->with($path)->andReturnTrue();
        $filesystem->expects('remove')->with($path);
    }
    $patcher->filesystem = $filesystem;
    (new Patch166())->apply($patcher);
});

test('client balance gateway removal patch deletes the gateway row and its files', function (): void {
    $patcher = Mockery::mock(Patcher::class)->makePartial();
    $patcher->shouldReceive('executeSql')->once()->with('DELETE FROM pay_gateway WHERE gateway = :gateway', ['gateway' => 'ClientBalance']);
    $patcher->shouldReceive('executeFileActions')->once()->with([Path::join(PATH_EXTENSIONS, 'gateways', 'ClientBalance') => 'unlink']);

    (new Patch167())->apply($patcher);
});
test('manual currency rate patch follows the currency formatting patch', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 93);

    expect($patches)->toHaveKey(94)
        ->and($patches[94][1])->toBe('apply');
});

test('client balance unique credit patch follows the manual currency rate patch, skipping the removed number 95', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 94);

    expect($patches)->not->toHaveKey(95)
        ->and($patches)->toHaveKey(96)
        ->and($patches[96][1])->toBe('apply');
});

test('client balance unique credit patch is still offered to installs already at patch level 95', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 95);

    expect($patches)->toHaveKey(96)
        ->and($patches[96][1])->toBe('apply');
});

test('invoice item attempts patch follows the client balance credit patch', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 96);

    expect($patches)->toHaveKey(97)
        ->and($patches[97][1])->toBe('apply');
});

test('invoice item attempts patch adds the column for existing installs', function (): void {
    $columns = Mockery::mock(PDOStatement::class);
    $columns->expects('execute')->with([])->andReturnTrue();
    $columns->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([]);

    $addColumn = Mockery::mock(PDOStatement::class);
    $addColumn->expects('execute')->with([])->andReturnTrue();

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')->with('SHOW COLUMNS FROM `invoice_item`')->andReturn($columns);
    $pdo->expects('prepare')
        ->with('ALTER TABLE `invoice_item` ADD COLUMN `attempts` INT NOT NULL DEFAULT \'0\' AFTER `taxed`')
        ->andReturn($addColumn);

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch97())->apply($patcher);
});

test('invoice item attempts patch is a no-op when the column already exists', function (): void {
    $columns = Mockery::mock(PDOStatement::class);
    $columns->expects('execute')->with([])->andReturnTrue();
    $columns->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([['Field' => 'attempts']]);

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')->with('SHOW COLUMNS FROM `invoice_item`')->andReturn($columns);
    $pdo->shouldNotReceive('prepare')->with('ALTER TABLE `invoice_item` ADD COLUMN `attempts` INT NOT NULL DEFAULT \'0\' AFTER `taxed`');

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch97())->apply($patcher);
});

test('fresh installs start at the latest patch level', function (): void {
    $content = file_get_contents(Path::join(PATH_ROOT, 'install', 'sql', 'content.sql'));
    expect($content)->toBeString();

    preg_match("/\\(1,'last_patch','(\\d+)'/", $content, $matches);

    expect((int) ($matches[1] ?? 0))->toBe((new Patcher())->latestPatchLevel());
});

test('secret encryption migration encrypts stored gateway and registrar secrets', function (bool $hasDbal): void {
    $dbal = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $pdo = $dbal->getNativeConnection();
    $pdo->exec('CREATE TABLE pay_gateway (id INTEGER PRIMARY KEY, gateway TEXT, config TEXT)');
    $pdo->exec('CREATE TABLE tld_registrar (id INTEGER PRIMARY KEY, registrar TEXT, config TEXT)');
    $insertGateway = $pdo->prepare('INSERT INTO pay_gateway (gateway, config) VALUES (?, ?)');
    $insertGateway->execute(['Stripe', json_encode(['api_key' => 'sk_live_secret', 'pub_key' => 'pk_live_visible'])]);
    $insertGateway->execute(['Custom', json_encode(['label' => 'Manual approval'])]);
    $insertGateway->execute(['MissingAdapter', json_encode(['api_key' => 'unmigrated-secret'])]);
    $insertGateway->execute(['Unknown', null]);
    $insertRegistrar = $pdo->prepare('INSERT INTO tld_registrar (registrar, config) VALUES (?, ?)');
    $insertRegistrar->execute(['Namecheap', json_encode(['api-key' => 'registrar-secret', 'username' => 'reseller'])]);
    $insertRegistrar->execute(['Custom', json_encode(['note' => 'nothing secret here'])]);

    $crypt = new FOSSBilling\Core\Security\Crypt();
    $payGatewayService = new Box\Mod\Invoice\ServicePayGateway();
    $payGatewayDi = Tests\Helpers\container();
    $payGatewayDi['crypt'] = $crypt;
    $payGatewayService->setDi($payGatewayDi);
    $registrarService = new Box\Mod\Servicedomain\Service();
    $registrarDi = Tests\Helpers\container();
    $registrarDi['crypt'] = $crypt;
    $registrarService->setDi($registrarDi);

    $di = new Pimple\Container(['crypt' => $crypt, 'filesystem' => new Filesystem()]);
    if ($hasDbal) {
        $di['em'] = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($dbal);
    } else {
        $di['pdo'] = $pdo;
    }
    $di['mod_service'] = $di->protect(
        static fn (string $mod, string $sub = ''): object => match ([$mod, $sub]) {
            ['invoice', 'PayGateway'] => $payGatewayService,
            ['servicedomain', ''] => $registrarService,
            default => throw new RuntimeException("Unexpected mod_service call: {$mod}/{$sub}"),
        }
    );
    $patcher = new Patcher();
    $patcher->setDi($di);

    for ($run = 0; $run < 2; ++$run) {
        (new Patch136())->apply($patcher);
    }

    $gatewayRows = $pdo->query('SELECT gateway, config FROM pay_gateway ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $stripe = json_decode($gatewayRows[0]['config'], true);
    expect($stripe['api_key'])->toStartWith(FOSSBilling\Core\Security\Crypt::CURRENT_FORMAT_PREFIX)
        ->and($gatewayRows[0]['config'])->not->toContain('sk_live_secret')
        ->and($stripe['pub_key'])->toBe('pk_live_visible')
        ->and($crypt->decrypt($stripe['api_key'], FOSSBilling\Core\System\Config::getProperty('info.salt')))->toBe('sk_live_secret');

    $custom = json_decode($gatewayRows[1]['config'], true);
    expect($custom)->toBe(['label' => 'Manual approval']);
    expect(json_decode($gatewayRows[2]['config'], true))->toBe(['api_key' => 'unmigrated-secret']);
    expect($gatewayRows[3]['config'])->toBeNull();

    $registrarRows = $pdo->query('SELECT registrar, config FROM tld_registrar ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $namecheap = json_decode($registrarRows[0]['config'], true);
    expect($namecheap['api-key'])->toStartWith(FOSSBilling\Core\Security\Crypt::CURRENT_FORMAT_PREFIX)
        ->and($registrarRows[0]['config'])->not->toContain('registrar-secret')
        ->and($namecheap['username'])->toBe('reseller');

    expect(json_decode($registrarRows[1]['config'], true))->toBe(['note' => 'nothing secret here']);
})->with(['early PDO' => false, 'shared DBAL' => true]);

test('fresh installs index order suspension candidates', function (): void {
    $indexes = updatePatcherEntityIndexes(Order::class);

    expect($indexes)->toHaveKey('client_order_status_expires_at_idx')
        ->and($indexes['client_order_status_expires_at_idx'])->toBe(['status', 'expires_at']);
});

test('fresh installs index unpaid invoice lookups', function (): void {
    $indexes = updatePatcherEntityIndexes(Order::class);

    expect($indexes)->toHaveKey('client_order_unpaid_invoice_id_idx')
        ->and($indexes['client_order_unpaid_invoice_id_idx'])->toBe(['unpaid_invoice_id']);
});

test('fresh installs constrain client balance to one credit per invoice item', function (): void {
    $columns = [];
    foreach ((new ReflectionClass(ClientBalance::class))->getAttributes(ORM\UniqueConstraint::class) as $attribute) {
        $constraint = $attribute->newInstance();
        $columns[$constraint->name] = $constraint->columns ?? [];
    }

    expect($columns)->toHaveKey('uniq_invoice_item_credit');
    expect($columns['uniq_invoice_item_credit'])->toBe(['invoice_item_id']);
    expect(updatePatcherEntityColumnType(ClientBalance::class, 'invoiceItemId'))->toBe(Types::BIGINT);
});

test('fresh installs use Symfony session storage', function (): void {
    $indexes = updatePatcherEntityIndexes(Session::class);

    expect($indexes)->toHaveKey('session_lifetime_idx')
        ->and($indexes['session_lifetime_idx'])->toBe(['lifetime']);
    expect(updatePatcherEntityColumnType(Session::class, 'id'))->toBe(Types::BINARY);
    expect(updatePatcherEntityColumnType(Session::class, 'content'))->toBe(Types::BLOB);
    expect(updatePatcherEntityColumnType(Session::class, 'lifetime'))->toBe(Types::INTEGER);
});

/**
 * Index name => columns declared on an entity class. Fresh-install schema
 * is generated from this metadata, so these assertions test what new
 * installs actually get.
 *
 * @param class-string $class
 *
 * @return array<string, list<string>>
 */
function updatePatcherEntityIndexes(string $class): array
{
    $indexes = [];
    foreach ((new ReflectionClass($class))->getAttributes(ORM\Index::class) as $attribute) {
        $index = $attribute->newInstance();
        $indexes[$index->name] = $index->columns ?? [];
    }

    return $indexes;
}

/**
 * Doctrine column type declared on an entity property.
 *
 * @param class-string $class
 */
function updatePatcherEntityColumnType(string $class, string $property): ?string
{
    $attributes = (new ReflectionClass($class))->getProperty($property)->getAttributes(ORM\Column::class);
    if ($attributes === []) {
        return null;
    }

    return $attributes[0]->newInstance()->type;
}

test('session storage migration follows the obsolete core file cleanup', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 104);

    expect($patches)->toHaveKey(105)
        ->and($patches[105][1])->toBe('apply')
        ->and($patches)->toHaveKey(106)
        ->and($patches[106][1])->toBe('apply');
});

test('obsolete empty directories are removed without deleting hidden files', function (): void {
    $filesystem = new Filesystem();
    $root = Path::join(sys_get_temp_dir(), 'fossbilling-update-patcher-' . bin2hex(random_bytes(8)));
    $emptyDirectory = Path::join($root, 'empty');
    $hiddenFileDirectory = Path::join($root, 'hidden-file');
    $hiddenFile = Path::join($hiddenFileDirectory, '.keep');

    $filesystem->mkdir([$emptyDirectory, $hiddenFileDirectory]);
    $filesystem->dumpFile($hiddenFile, 'keep');

    try {
        $patcher = new Patcher();
        (new ReflectionMethod($patcher, 'removeEmptyDirectories'))->invoke($patcher, [$emptyDirectory, $hiddenFileDirectory]);

        expect($filesystem->exists($emptyDirectory))->toBeFalse()
            ->and($filesystem->exists($hiddenFileDirectory))->toBeTrue()
            ->and($filesystem->exists($hiddenFile))->toBeTrue();
    } finally {
        $filesystem->remove($root);
    }
});

test('client balance unique credit patch adds column and index for existing installs', function (): void {
    $balanceColumns = Mockery::mock(PDOStatement::class);
    $balanceColumns->expects('execute')->with([])->andReturnTrue();
    $balanceColumns->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([]);

    $balanceIndexes = Mockery::mock(PDOStatement::class);
    $balanceIndexes->expects('execute')->with([])->andReturnTrue();
    $balanceIndexes->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([]);

    $addColumn = Mockery::mock(PDOStatement::class);
    $addColumn->expects('execute')->with([])->andReturnTrue();

    $addIndex = Mockery::mock(PDOStatement::class);
    $addIndex->expects('execute')->with([])->andReturnTrue();

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')->with('SHOW COLUMNS FROM `client_balance`')->andReturn($balanceColumns);
    $pdo->expects('prepare')->with('SHOW INDEX FROM `client_balance`')->andReturn($balanceIndexes);
    $pdo->expects('prepare')
        ->with('ALTER TABLE `client_balance` ADD COLUMN `invoice_item_id` BIGINT DEFAULT NULL AFTER `rel_id`')
        ->andReturn($addColumn);
    $pdo->expects('prepare')
        ->with('ALTER TABLE `client_balance` ADD UNIQUE INDEX `uniq_invoice_item_credit` (`invoice_item_id`)')
        ->andReturn($addIndex);

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch96())->apply($patcher);
});

test('merge renewals patch follows the multi-group membership patch', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 125);

    expect($patches)->toHaveKey(126)
        ->and($patches[126][0])->toBeInstanceOf(FOSSBilling\Core\Update\Patch\Patch126::class)
        ->and($patches[126][1])->toBe('apply');
});

test('merge renewals patch adds the client preference column', function (): void {
    $clientColumns = Mockery::mock(PDOStatement::class);
    $clientColumns->expects('execute')->with([])->andReturnTrue();
    $clientColumns->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([['Field' => 'id']]);

    $addColumn = Mockery::mock(PDOStatement::class);
    $addColumn->expects('execute')->with([])->andReturnTrue();

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')->with('SHOW COLUMNS FROM `client`')->andReturn($clientColumns);
    $pdo->expects('prepare')
        ->with('ALTER TABLE `client` ADD COLUMN `merge_renewals` TINYINT(1) DEFAULT NULL')
        ->andReturn($addColumn);

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch126())->apply($patcher);
});

test('merge renewals patch is a no-op once migrated', function (): void {
    $clientColumns = Mockery::mock(PDOStatement::class);
    $clientColumns->expects('execute')->with([])->andReturnTrue();
    $clientColumns->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['Field' => 'id'],
        ['Field' => 'merge_renewals'],
    ]);

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')->with('SHOW COLUMNS FROM `client`')->andReturn($clientColumns);
    $pdo->shouldNotReceive('prepare')->with(Mockery::pattern('/^ALTER TABLE `client` ADD COLUMN `merge_renewals`/'));

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch126())->apply($patcher);
});

test('multi-group membership patch follows the invoice journal baseline patch', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 124);

    expect($patches)->toHaveKey(125)
        ->and($patches[125][0])->toBeInstanceOf(FOSSBilling\Core\Update\Patch\Patch125::class)
        ->and($patches[125][1])->toBe('apply');
});

test('multi-group membership patch copies assignments then drops the column', function (): void {
    $tableExists = Mockery::mock(PDOStatement::class);
    $tableExists->expects('execute')->with(['table' => 'client_group_members'])->andReturnTrue();
    $tableExists->expects('fetchColumn')->andReturn(false);

    $createTable = Mockery::mock(PDOStatement::class);
    $createTable->expects('execute')->with([])->andReturnTrue();

    $clientColumns = Mockery::mock(PDOStatement::class);
    $clientColumns->expects('execute')->with([])->andReturnTrue();
    $clientColumns->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['Field' => 'id'],
        ['Field' => 'client_group_id'],
    ]);

    $copyAssignments = Mockery::mock(PDOStatement::class);
    $copyAssignments->expects('execute')->with([])->andReturnTrue();

    $legacyForeignKeys = Mockery::mock(PDOStatement::class);
    $legacyForeignKeys->expects('execute')->with(['table' => 'client', 'column' => 'client_group_id'])->andReturnTrue();
    $legacyForeignKeys->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([]);

    $dropColumn = Mockery::mock(PDOStatement::class);
    $dropColumn->expects('execute')->with([])->andReturnTrue();

    $deleteOrphanClients = Mockery::mock(PDOStatement::class);
    $deleteOrphanClients->expects('execute')->with([])->andReturnTrue();

    $deleteOrphanGroups = Mockery::mock(PDOStatement::class);
    $deleteOrphanGroups->expects('execute')->with([])->andReturnTrue();

    $missingClientFk = Mockery::mock(PDOStatement::class);
    $missingClientFk->expects('execute')->with(['table' => 'client_group_members', 'constraint' => 'client_group_members_client_fk', 'type' => 'FOREIGN KEY'])->andReturnTrue();
    $missingClientFk->expects('fetchColumn')->andReturn(false);

    $missingGroupFk = Mockery::mock(PDOStatement::class);
    $missingGroupFk->expects('execute')->with(['table' => 'client_group_members', 'constraint' => 'client_group_members_group_fk', 'type' => 'FOREIGN KEY'])->andReturnTrue();
    $missingGroupFk->expects('fetchColumn')->andReturn(false);

    $addClientFk = Mockery::mock(PDOStatement::class);
    $addClientFk->expects('execute')->with([])->andReturnTrue();

    $addGroupFk = Mockery::mock(PDOStatement::class);
    $addGroupFk->expects('execute')->with([])->andReturnTrue();

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')
        ->with('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table LIMIT 1')
        ->andReturn($tableExists);
    $pdo->expects('prepare')
        ->with(Mockery::pattern('/^CREATE TABLE `client_group_members` .*UNIQUE KEY `client_group_members_client_group`/'))
        ->andReturn($createTable);
    $pdo->expects('prepare')->with('SHOW COLUMNS FROM `client`')->andReturn($clientColumns);
    $pdo->expects('prepare')
        ->with('INSERT IGNORE INTO `client_group_members` (`client_id`, `client_group_id`) SELECT c.`id`, c.`client_group_id` FROM `client` c INNER JOIN `client_group` g ON g.`id` = c.`client_group_id`')
        ->andReturn($copyAssignments);
    $pdo->expects('prepare')
        ->with('SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = :column AND REFERENCED_TABLE_NAME IS NOT NULL')
        ->andReturn($legacyForeignKeys);
    $pdo->expects('prepare')
        ->with('ALTER TABLE `client` DROP COLUMN `client_group_id`')
        ->andReturn($dropColumn);
    $pdo->expects('prepare')
        ->with('DELETE FROM `client_group_members` WHERE `client_id` NOT IN (SELECT `id` FROM `client`)')
        ->andReturn($deleteOrphanClients);
    $pdo->expects('prepare')
        ->with('DELETE FROM `client_group_members` WHERE `client_group_id` NOT IN (SELECT `id` FROM `client_group`)')
        ->andReturn($deleteOrphanGroups);
    $pdo->expects('prepare')
        ->twice()
        ->with('SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND CONSTRAINT_NAME = :constraint AND CONSTRAINT_TYPE = :type LIMIT 1')
        ->andReturn($missingClientFk, $missingGroupFk);
    $pdo->expects('prepare')
        ->with('ALTER TABLE `client_group_members` ADD CONSTRAINT `client_group_members_client_fk` FOREIGN KEY (`client_id`) REFERENCES `client` (`id`) ON DELETE CASCADE')
        ->andReturn($addClientFk);
    $pdo->expects('prepare')
        ->with('ALTER TABLE `client_group_members` ADD CONSTRAINT `client_group_members_group_fk` FOREIGN KEY (`client_group_id`) REFERENCES `client_group` (`id`) ON DELETE CASCADE')
        ->andReturn($addGroupFk);

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch125())->apply($patcher);
});

test('multi-group membership patch drops legacy foreign keys before dropping the column', function (): void {
    $tableExists = Mockery::mock(PDOStatement::class);
    $tableExists->expects('execute')->with(['table' => 'client_group_members'])->andReturnTrue();
    $tableExists->expects('fetchColumn')->andReturn('1');

    $clientColumns = Mockery::mock(PDOStatement::class);
    $clientColumns->expects('execute')->with([])->andReturnTrue();
    $clientColumns->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['Field' => 'id'],
        ['Field' => 'client_group_id'],
    ]);

    $copyAssignments = Mockery::mock(PDOStatement::class);
    $copyAssignments->expects('execute')->with([])->andReturnTrue();

    $legacyForeignKeys = Mockery::mock(PDOStatement::class);
    $legacyForeignKeys->expects('execute')->with(['table' => 'client', 'column' => 'client_group_id'])->andReturnTrue();
    $legacyForeignKeys->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['CONSTRAINT_NAME' => 'legacy_client_group_fk'],
    ]);

    $dropForeignKey = Mockery::mock(PDOStatement::class);
    $dropForeignKey->expects('execute')->with([])->andReturnTrue();

    $dropColumn = Mockery::mock(PDOStatement::class);
    $dropColumn->expects('execute')->with([])->andReturnTrue();

    $deleteOrphanClients = Mockery::mock(PDOStatement::class);
    $deleteOrphanClients->expects('execute')->with([])->andReturnTrue();

    $deleteOrphanGroups = Mockery::mock(PDOStatement::class);
    $deleteOrphanGroups->expects('execute')->with([])->andReturnTrue();

    $presentClientFk = Mockery::mock(PDOStatement::class);
    $presentClientFk->expects('execute')->with(['table' => 'client_group_members', 'constraint' => 'client_group_members_client_fk', 'type' => 'FOREIGN KEY'])->andReturnTrue();
    $presentClientFk->expects('fetchColumn')->andReturn('1');

    $presentGroupFk = Mockery::mock(PDOStatement::class);
    $presentGroupFk->expects('execute')->with(['table' => 'client_group_members', 'constraint' => 'client_group_members_group_fk', 'type' => 'FOREIGN KEY'])->andReturnTrue();
    $presentGroupFk->expects('fetchColumn')->andReturn('1');

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')
        ->with('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table LIMIT 1')
        ->andReturn($tableExists);
    $pdo->expects('prepare')->with('SHOW COLUMNS FROM `client`')->andReturn($clientColumns);
    $pdo->expects('prepare')
        ->with('INSERT IGNORE INTO `client_group_members` (`client_id`, `client_group_id`) SELECT c.`id`, c.`client_group_id` FROM `client` c INNER JOIN `client_group` g ON g.`id` = c.`client_group_id`')
        ->andReturn($copyAssignments);
    $pdo->expects('prepare')
        ->with('SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = :column AND REFERENCED_TABLE_NAME IS NOT NULL')
        ->andReturn($legacyForeignKeys);
    $pdo->expects('prepare')
        ->with('ALTER TABLE `client` DROP FOREIGN KEY `legacy_client_group_fk`')
        ->ordered()
        ->andReturn($dropForeignKey);
    $pdo->expects('prepare')
        ->with('ALTER TABLE `client` DROP COLUMN `client_group_id`')
        ->ordered()
        ->andReturn($dropColumn);
    $pdo->expects('prepare')
        ->with('DELETE FROM `client_group_members` WHERE `client_id` NOT IN (SELECT `id` FROM `client`)')
        ->andReturn($deleteOrphanClients);
    $pdo->expects('prepare')
        ->with('DELETE FROM `client_group_members` WHERE `client_group_id` NOT IN (SELECT `id` FROM `client_group`)')
        ->andReturn($deleteOrphanGroups);
    $pdo->expects('prepare')
        ->twice()
        ->with('SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND CONSTRAINT_NAME = :constraint AND CONSTRAINT_TYPE = :type LIMIT 1')
        ->andReturn($presentClientFk, $presentGroupFk);
    $pdo->shouldNotReceive('prepare')->with(Mockery::pattern('/^CREATE TABLE `client_group_members`/'));
    $pdo->shouldNotReceive('prepare')->with(Mockery::pattern('/^ALTER TABLE `client_group_members` ADD CONSTRAINT/'));

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch125())->apply($patcher);
});

test('multi-group membership patch is a no-op once migrated', function (): void {
    $tableExists = Mockery::mock(PDOStatement::class);
    $tableExists->expects('execute')->with(['table' => 'client_group_members'])->andReturnTrue();
    $tableExists->expects('fetchColumn')->andReturn('1');

    $clientColumns = Mockery::mock(PDOStatement::class);
    $clientColumns->expects('execute')->with([])->andReturnTrue();
    $clientColumns->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([['Field' => 'id']]);

    $deleteOrphanClients = Mockery::mock(PDOStatement::class);
    $deleteOrphanClients->expects('execute')->with([])->andReturnTrue();

    $deleteOrphanGroups = Mockery::mock(PDOStatement::class);
    $deleteOrphanGroups->expects('execute')->with([])->andReturnTrue();

    $presentClientFk = Mockery::mock(PDOStatement::class);
    $presentClientFk->expects('execute')->with(['table' => 'client_group_members', 'constraint' => 'client_group_members_client_fk', 'type' => 'FOREIGN KEY'])->andReturnTrue();
    $presentClientFk->expects('fetchColumn')->andReturn('1');

    $presentGroupFk = Mockery::mock(PDOStatement::class);
    $presentGroupFk->expects('execute')->with(['table' => 'client_group_members', 'constraint' => 'client_group_members_group_fk', 'type' => 'FOREIGN KEY'])->andReturnTrue();
    $presentGroupFk->expects('fetchColumn')->andReturn('1');

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')
        ->with('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table LIMIT 1')
        ->andReturn($tableExists);
    $pdo->expects('prepare')->with('SHOW COLUMNS FROM `client`')->andReturn($clientColumns);
    $pdo->expects('prepare')
        ->with('DELETE FROM `client_group_members` WHERE `client_id` NOT IN (SELECT `id` FROM `client`)')
        ->andReturn($deleteOrphanClients);
    $pdo->expects('prepare')
        ->with('DELETE FROM `client_group_members` WHERE `client_group_id` NOT IN (SELECT `id` FROM `client_group`)')
        ->andReturn($deleteOrphanGroups);
    $pdo->expects('prepare')
        ->twice()
        ->with('SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND CONSTRAINT_NAME = :constraint AND CONSTRAINT_TYPE = :type LIMIT 1')
        ->andReturn($presentClientFk, $presentGroupFk);
    $pdo->shouldNotReceive('prepare')->with(Mockery::pattern('/^CREATE TABLE `client_group_members`/'));
    $pdo->shouldNotReceive('prepare')->with(Mockery::pattern('/^INSERT IGNORE INTO `client_group_members`/'));
    $pdo->shouldNotReceive('prepare')->with(Mockery::pattern('/^ALTER TABLE `client` DROP/'));
    $pdo->shouldNotReceive('prepare')->with(Mockery::pattern('/^ALTER TABLE `client_group_members` ADD CONSTRAINT/'));

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch125())->apply($patcher);
});

test('suspension grace patch indexes existing order tables', function (): void {
    $productColumns = Mockery::mock(PDOStatement::class);
    $productColumns->expects('execute')->with([])->andReturnTrue();
    $productColumns->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['Field' => 'suspension_grace_days'],
    ]);

    $orderColumns = Mockery::mock(PDOStatement::class);
    $orderColumns->expects('execute')->with([])->andReturnTrue();
    $orderColumns->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['Field' => 'suspension_grace_days'],
    ]);

    $orderIndexes = Mockery::mock(PDOStatement::class);
    $orderIndexes->expects('execute')->with([])->andReturnTrue();
    $orderIndexes->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([]);

    $addIndex = Mockery::mock(PDOStatement::class);
    $addIndex->expects('execute')->with([])->andReturnTrue();

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')->with('SHOW COLUMNS FROM `product`')->andReturn($productColumns);
    $pdo->expects('prepare')->with('SHOW COLUMNS FROM `client_order`')->andReturn($orderColumns);
    $pdo->expects('prepare')->with('SHOW INDEX FROM `client_order`')->andReturn($orderIndexes);
    $pdo->expects('prepare')
        ->with('ALTER TABLE `client_order` ADD INDEX `client_order_status_expires_at_idx` (`status`, `expires_at`)')
        ->andReturn($addIndex);

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch109())->apply($patcher);
});

test('client balance gateway patch restores one-time payments', function (): void {
    $statement = Mockery::mock(PDOStatement::class);
    $statement->expects('execute')
        ->with(['gateway' => 'ClientBalance'])
        ->andReturnTrue();

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')
        ->with('UPDATE pay_gateway SET allow_single = 1 WHERE gateway = :gateway AND allow_single = 0')
        ->andReturn($statement);

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch91())->apply($patcher);
});

test('legacy email patch restores untouched 0.7.2 defaults without replacing customizations', function (): void {
    $filesystem = new Filesystem();
    $template = $filesystem->readFile(Path::join(PATH_TESTS, 'Fixtures', 'Email', 'mod_invoice_created_0.7.2.html.twig'));

    preg_match('#{%\s*block subject\s*%}(.*?){%\s*endblock\s*%}#s', $template, $subjectMatches);
    preg_match('/{%.?block content.?%}((.*?\n)+){%.?endblock.?%}/m', $template, $contentMatches);

    $subject = $subjectMatches[1] ?? '';
    $legacyContent = $contentMatches[1] ?? '';
    expect(hash('sha256', $legacyContent))->toBe('3b9677641c2eb3e8b34abae05596593a66d7014cd5ad40220c1a1ea8614e5b43');

    $selectStatement = Mockery::mock(PDOStatement::class);
    $selectStatement->expects('execute')->with([])->andReturnTrue();
    $selectStatement->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['id' => 1, 'action_code' => 'mod_invoice_created', 'subject' => $subject, 'content' => $legacyContent],
        ['id' => 2, 'action_code' => 'mod_invoice_created', 'subject' => $subject, 'content' => $legacyContent . '<p>Custom footer</p>'],
    ]);

    $updateStatement = Mockery::mock(PDOStatement::class);
    $updateStatement->expects('execute')->with(Mockery::on(function (array $params): bool {
        expect($params['id'])->toBe(1)
            ->and($params['content'])->not->toMatch('/\|\s*link\b/')
            ->and($params['content'])->not->toMatch('/\|\s*money\b/');

        return true;
    }))->andReturnTrue();

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')
        ->with('SELECT id, action_code, subject, content FROM email_template WHERE is_overridden = 1 AND is_custom = 0')
        ->andReturn($selectStatement);
    $pdo->expects('prepare')
        ->with('UPDATE email_template SET is_overridden = 0, subject = :subject, content = :content WHERE id = :id')
        ->andReturn($updateStatement);

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch90())->apply($patcher);
});

test('stock reservation backfill patch is a no-op when there is nothing to backfill', function (): void {
    $selectOrders = Mockery::mock(PDOStatement::class);
    $selectOrders->expects('execute')->with([])->andReturnTrue();
    $selectOrders->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([]);

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')
        ->with(Mockery::on(fn (string $sql): bool => str_contains($sql, 'NOT EXISTS')))
        ->andReturn($selectOrders);

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch100())->apply($patcher);
});

test('stock reservation backfill patch orders candidates by creation time, not id', function (): void {
    // An order's id doesn't necessarily reflect when it was created (e.g. an imported or
    // manually restored order), so "oldest first" has to mean created_at, with id only as a
    // deterministic tie-breaker for orders created at the same instant.
    $selectOrders = Mockery::mock(PDOStatement::class);
    $selectOrders->expects('execute')->with([])->andReturnTrue();
    $selectOrders->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([]);

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')
        ->with(Mockery::on(fn (string $sql): bool => str_contains($sql, 'ORDER BY co.product_id ASC, co.created_at ASC, co.id ASC')))
        ->andReturn($selectOrders);

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch100())->apply($patcher);
});

test('stock reservation backfill patch reserves stock for a pending order and decrements it', function (): void {
    $selectOrders = Mockery::mock(PDOStatement::class);
    $selectOrders->expects('execute')->with([])->andReturnTrue();
    $selectOrders->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['order_id' => 5, 'product_id' => 1, 'quantity' => 2],
    ]);

    $decrementStock = Mockery::mock(PDOStatement::class);
    $decrementStock->expects('execute')->with(Mockery::on(function (array $params): bool {
        expect($params[0])->toBe(5)
            ->and($params[1])->toBe(2)
            ->and($params[2])->toBeString()
            ->and($params[3])->toBe(1)
            ->and($params[4])->toBe(2);

        return true;
    }))->andReturnTrue();
    $decrementStock->expects('rowCount')->andReturn(1);

    $insertMeta = Mockery::mock(PDOStatement::class);
    $insertMeta->expects('execute')->with(Mockery::on(function (array $params): bool {
        expect($params['order_id'])->toBe(5)
            ->and($params['name'])->toBe('stock_reserved_qty')
            ->and($params['value'])->toBe('2');

        return true;
    }))->andReturnTrue();

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('beginTransaction')->once()->andReturnTrue();
    $pdo->expects('commit')->once()->andReturnTrue();
    $pdo->expects('prepare')
        ->with(Mockery::on(fn (string $sql): bool => str_contains($sql, 'NOT EXISTS') && !str_contains($sql, 'UPDATE')))
        ->andReturn($selectOrders);
    $pdo->expects('prepare')
        ->with(Mockery::on(fn (string $sql): bool => str_contains($sql, 'UPDATE product p')))
        ->andReturn($decrementStock);
    $pdo->expects('prepare')
        ->with(Mockery::on(fn (string $sql): bool => str_contains($sql, 'INSERT INTO client_order_meta')))
        ->andReturn($insertMeta);

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch100())->apply($patcher);
});

test('stock reservation backfill patch skips orders with a non-positive quantity', function (): void {
    // Matches Product\Service::reserveStockForOrder(): a zero/negative quantity is never
    // reserved, not rounded up to one unit. Skipped before a transaction is even opened.
    $selectOrders = Mockery::mock(PDOStatement::class);
    $selectOrders->expects('execute')->with([])->andReturnTrue();
    $selectOrders->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['order_id' => 5, 'product_id' => 1, 'quantity' => 0],
    ]);

    $pdo = Mockery::mock(PDO::class);
    $pdo->shouldNotReceive('beginTransaction');
    $pdo->expects('prepare')
        ->with(Mockery::on(fn (string $sql): bool => str_contains($sql, 'NOT EXISTS') && !str_contains($sql, 'UPDATE')))
        ->andReturn($selectOrders);
    $pdo->shouldNotReceive('prepare')->with(Mockery::on(fn (string $sql): bool => str_contains($sql, 'UPDATE product p')));
    $pdo->shouldNotReceive('prepare')->with(Mockery::on(fn (string $sql): bool => str_contains($sql, 'INSERT INTO client_order_meta')));

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch100())->apply($patcher);
});

test('stock reservation backfill patch rolls back if a statement fails partway through', function (): void {
    $selectOrders = Mockery::mock(PDOStatement::class);
    $selectOrders->expects('execute')->with([])->andReturnTrue();
    $selectOrders->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['order_id' => 5, 'product_id' => 1, 'quantity' => 2],
    ]);

    $decrementStock = Mockery::mock(PDOStatement::class);
    $decrementStock->expects('execute')->andThrow(new PDOException('gone away'));

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('beginTransaction')->once()->andReturnTrue();
    $pdo->expects('rollBack')->once()->andReturnTrue();
    $pdo->shouldNotReceive('commit');
    $pdo->expects('prepare')
        ->with(Mockery::on(fn (string $sql): bool => str_contains($sql, 'NOT EXISTS') && !str_contains($sql, 'UPDATE')))
        ->andReturn($selectOrders);
    $pdo->expects('prepare')
        ->with(Mockery::on(fn (string $sql): bool => str_contains($sql, 'UPDATE product p')))
        ->andReturn($decrementStock);

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);

    expect(fn (): mixed => (new FOSSBilling\Core\Update\Patch\Patch100())->apply($patcher))
        ->toThrow(PDOException::class, 'gone away');
});

test('stock reservation backfill patch stops once a product is already oversold', function (): void {
    // Two pending orders for the same product, but only one unit left. Order 6 has the higher
    // id but was actually created first (e.g. an imported order) - the ORDER BY created_at
    // clause means it's the one processed first and granted the reservation via a guarded
    // decrement; order 5's decrement affects zero rows once stock is gone, so it's rolled back
    // and left exactly as it was pre-patch.
    $selectOrders = Mockery::mock(PDOStatement::class);
    $selectOrders->expects('execute')->with([])->andReturnTrue();
    $selectOrders->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['order_id' => 6, 'product_id' => 1, 'quantity' => 1],
        ['order_id' => 5, 'product_id' => 1, 'quantity' => 1],
    ]);

    $firstDecrement = Mockery::mock(PDOStatement::class);
    $firstDecrement->expects('execute')->with(Mockery::on(function (array $params): bool {
        expect($params[0])->toBe(6)->and($params[3])->toBe(1);

        return true;
    }))->andReturnTrue();
    $firstDecrement->expects('rowCount')->andReturn(1);

    $secondDecrement = Mockery::mock(PDOStatement::class);
    $secondDecrement->expects('execute')->with(Mockery::on(function (array $params): bool {
        expect($params[0])->toBe(5)->and($params[3])->toBe(1);

        return true;
    }))->andReturnTrue();
    $secondDecrement->expects('rowCount')->andReturn(0);

    $insertMeta = Mockery::mock(PDOStatement::class);
    $insertMeta->expects('execute')->with(Mockery::on(function (array $params): bool {
        // Only order 6 may be reserved; order 5's decrement never succeeded.
        expect($params['order_id'])->toBe(6);

        return true;
    }))->andReturnTrue();

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('beginTransaction')->twice()->andReturnTrue();
    $pdo->expects('commit')->once()->andReturnTrue();
    $pdo->expects('rollBack')->once()->andReturnTrue();
    $pdo->expects('prepare')
        ->with(Mockery::on(fn (string $sql): bool => str_contains($sql, 'NOT EXISTS') && !str_contains($sql, 'UPDATE')))
        ->andReturn($selectOrders);
    $pdo->expects('prepare')
        ->with(Mockery::on(fn (string $sql): bool => str_contains($sql, 'UPDATE product p')))
        ->twice()
        ->andReturn($firstDecrement, $secondDecrement);
    $pdo->expects('prepare')
        ->with(Mockery::on(fn (string $sql): bool => str_contains($sql, 'INSERT INTO client_order_meta')))
        ->andReturn($insertMeta);

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch100())->apply($patcher);
});

test('custom pages slug unique patch follows the stock reservation backfill patch', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 100);

    expect($patches)->toHaveKey(102)
        ->and($patches[102][1])->toBe('apply');
});

test('custom pages slug unique patch is a no-op when the table does not exist', function (): void {
    $tableExists = Mockery::mock(PDOStatement::class);
    $tableExists->expects('execute')->with(['table' => 'custom_pages'])->andReturnTrue();
    $tableExists->expects('fetchColumn')->andReturn(false);

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')
        ->with('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table LIMIT 1')
        ->andReturn($tableExists);
    $pdo->shouldNotReceive('prepare')->with('ALTER TABLE `custom_pages` ADD UNIQUE INDEX `uniq_custom_pages_slug` (`slug`)');

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch102())->apply($patcher);
});

test('custom pages slug unique patch reconciles duplicates then adds the index', function (): void {
    $tableExists = Mockery::mock(PDOStatement::class);
    $tableExists->expects('execute')->with(['table' => 'custom_pages'])->andReturnTrue();
    $tableExists->expects('fetchColumn')->andReturn('1');

    $duplicates = Mockery::mock(PDOStatement::class);
    $duplicates->expects('execute')->with([])->andReturnTrue();
    $duplicates->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['id' => 1, 'slug' => 'about'],
        ['id' => 2, 'slug' => 'about'],
    ]);

    // The first suffixed candidate ("about-2") is free, so a single probe resolves it.
    $probe = Mockery::mock(PDOStatement::class);
    $probe->expects('execute')->with(['slug' => 'about-2'])->andReturnTrue();
    $probe->expects('fetchColumn')->andReturn(false);

    $update2 = Mockery::mock(PDOStatement::class);
    $update2->expects('execute')->with(['slug' => 'about-2', 'id' => 2])->andReturnTrue();

    $indexes = Mockery::mock(PDOStatement::class);
    $indexes->expects('execute')->with([])->andReturnTrue();
    $indexes->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([]);

    $addIndex = Mockery::mock(PDOStatement::class);
    $addIndex->expects('execute')->with([])->andReturnTrue();

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')
        ->with('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table LIMIT 1')
        ->andReturn($tableExists);
    $pdo->expects('prepare')
        ->with(Mockery::on(fn (string $sql): bool => str_contains($sql, 'SELECT c.id, c.slug')))
        ->andReturn($duplicates);
    $pdo->expects('prepare')
        ->with('SELECT id FROM custom_pages WHERE slug = :slug LIMIT 1')
        ->andReturn($probe);
    $pdo->expects('prepare')
        ->with('UPDATE custom_pages SET slug = :slug WHERE id = :id')
        ->andReturn($update2);
    $pdo->expects('prepare')->with('SHOW INDEX FROM `custom_pages`')->andReturn($indexes);
    $pdo->expects('prepare')
        ->with('ALTER TABLE `custom_pages` ADD UNIQUE INDEX `uniq_custom_pages_slug` (`slug`)')
        ->andReturn($addIndex);

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch102())->apply($patcher);
});

test('custom pages slug unique patch skips an occupied suffix before renaming', function (): void {
    $tableExists = Mockery::mock(PDOStatement::class);
    $tableExists->expects('execute')->with(['table' => 'custom_pages'])->andReturnTrue();
    $tableExists->expects('fetchColumn')->andReturn('1');

    $duplicates = Mockery::mock(PDOStatement::class);
    $duplicates->expects('execute')->with([])->andReturnTrue();
    $duplicates->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['id' => 1, 'slug' => 'about'],
        ['id' => 2, 'slug' => 'about'],
    ]);

    // "about-2" is already owned by a non-duplicate row (id 4), so reconciliation
    // must probe it as taken and move on to "about-3".
    $probeTaken = Mockery::mock(PDOStatement::class);
    $probeTaken->expects('execute')->with(['slug' => 'about-2'])->andReturnTrue();
    $probeTaken->expects('fetchColumn')->andReturn('4');

    $probeFree = Mockery::mock(PDOStatement::class);
    $probeFree->expects('execute')->with(['slug' => 'about-3'])->andReturnTrue();
    $probeFree->expects('fetchColumn')->andReturn(false);

    $update = Mockery::mock(PDOStatement::class);
    $update->expects('execute')->with(['slug' => 'about-3', 'id' => 2])->andReturnTrue();

    $indexes = Mockery::mock(PDOStatement::class);
    $indexes->expects('execute')->with([])->andReturnTrue();
    $indexes->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([]);

    $addIndex = Mockery::mock(PDOStatement::class);
    $addIndex->expects('execute')->with([])->andReturnTrue();

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')
        ->with('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table LIMIT 1')
        ->andReturn($tableExists);
    $pdo->expects('prepare')
        ->with(Mockery::on(fn (string $sql): bool => str_contains($sql, 'SELECT c.id, c.slug')))
        ->andReturn($duplicates);
    $pdo->expects('prepare')
        ->with('SELECT id FROM custom_pages WHERE slug = :slug LIMIT 1')
        ->twice()
        ->andReturn($probeTaken, $probeFree);
    $pdo->expects('prepare')
        ->with('UPDATE custom_pages SET slug = :slug WHERE id = :id')
        ->andReturn($update);
    $pdo->expects('prepare')->with('SHOW INDEX FROM `custom_pages`')->andReturn($indexes);
    $pdo->expects('prepare')
        ->with('ALTER TABLE `custom_pages` ADD UNIQUE INDEX `uniq_custom_pages_slug` (`slug`)')
        ->andReturn($addIndex);

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch102())->apply($patcher);
});

test('custom pages slug unique patch truncates long duplicate slugs to fit varchar 255', function (): void {
    $longSlug = str_repeat('a', 255);

    $tableExists = Mockery::mock(PDOStatement::class);
    $tableExists->expects('execute')->with(['table' => 'custom_pages'])->andReturnTrue();
    $tableExists->expects('fetchColumn')->andReturn('1');

    $duplicates = Mockery::mock(PDOStatement::class);
    $duplicates->expects('execute')->with([])->andReturnTrue();
    $duplicates->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['id' => 1, 'slug' => $longSlug],
        ['id' => 2, 'slug' => $longSlug],
    ]);

    // Candidate is the base truncated to leave room for "-2": 253 a's + "-2" = 255 chars.
    $expectedSlug = str_repeat('a', 253) . '-2';

    $probe = Mockery::mock(PDOStatement::class);
    $probe->expects('execute')->with(['slug' => $expectedSlug])->andReturnTrue();
    $probe->expects('fetchColumn')->andReturn(false);

    $update = Mockery::mock(PDOStatement::class);
    $update->expects('execute')->with(['slug' => $expectedSlug, 'id' => 2])->andReturnTrue();

    $indexes = Mockery::mock(PDOStatement::class);
    $indexes->expects('execute')->with([])->andReturnTrue();
    $indexes->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([]);

    $addIndex = Mockery::mock(PDOStatement::class);
    $addIndex->expects('execute')->with([])->andReturnTrue();

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')
        ->with('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table LIMIT 1')
        ->andReturn($tableExists);
    $pdo->expects('prepare')
        ->with(Mockery::on(fn (string $sql): bool => str_contains($sql, 'SELECT c.id, c.slug')))
        ->andReturn($duplicates);
    $pdo->expects('prepare')
        ->with('SELECT id FROM custom_pages WHERE slug = :slug LIMIT 1')
        ->andReturn($probe);
    $pdo->expects('prepare')
        ->with('UPDATE custom_pages SET slug = :slug WHERE id = :id')
        ->andReturn($update);
    $pdo->expects('prepare')->with('SHOW INDEX FROM `custom_pages`')->andReturn($indexes);
    $pdo->expects('prepare')
        ->with('ALTER TABLE `custom_pages` ADD UNIQUE INDEX `uniq_custom_pages_slug` (`slug`)')
        ->andReturn($addIndex);

    expect(strlen($expectedSlug))->toBe(255);

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch102())->apply($patcher);
});

test('custom pages slug unique patch is a no-op when the index already exists', function (): void {
    $tableExists = Mockery::mock(PDOStatement::class);
    $tableExists->expects('execute')->with(['table' => 'custom_pages'])->andReturnTrue();
    $tableExists->expects('fetchColumn')->andReturn('1');

    $duplicates = Mockery::mock(PDOStatement::class);
    $duplicates->expects('execute')->with([])->andReturnTrue();
    $duplicates->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([]);

    $indexes = Mockery::mock(PDOStatement::class);
    $indexes->expects('execute')->with([])->andReturnTrue();
    $indexes->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['Key_name' => 'uniq_custom_pages_slug'],
    ]);

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')
        ->with('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table LIMIT 1')
        ->andReturn($tableExists);
    $pdo->expects('prepare')
        ->with(Mockery::on(fn (string $sql): bool => str_contains($sql, 'SELECT c.id, c.slug')))
        ->andReturn($duplicates);
    $pdo->expects('prepare')->with('SHOW INDEX FROM `custom_pages`')->andReturn($indexes);
    $pdo->shouldNotReceive('prepare')->with('ALTER TABLE `custom_pages` ADD UNIQUE INDEX `uniq_custom_pages_slug` (`slug`)');

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch102())->apply($patcher);
});

test('client group patch follows the money column decimal patch', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 103);

    expect($patches)->toHaveKey(104)
        ->and($patches[104][1])->toBe('apply');
});

test('client group patch normalizes legacy zero group ids to null', function (): void {
    $statement = Mockery::mock(PDOStatement::class);
    $statement->expects('execute')->with([])->andReturnTrue();

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')
        ->with('UPDATE `client` SET `client_group_id` = NULL WHERE `client_group_id` = 0;')
        ->andReturn($statement);

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch104())->apply($patcher);
});

test('custom recurring billing periods patch is numbered 107, out of sequence', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 106);

    expect($patches)->toHaveKey(107)
        ->and($patches[107][1])->toBe('apply');
});

test('custom recurring billing periods patch is not skipped by 0.8-next installs already at patch level 98', function (): void {
    // 0.8-next independently used patch number 98 for an unrelated migration (tld.periods),
    // which never touched product_payment. An install coming from that lineage already has
    // last_patch = 98, so the migration must live at a number above 98 (not 98 itself) or it
    // would silently never run here. See https://github.com/FOSSBilling/FOSSBilling/issues/4188.
    $allPatches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 0);
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 98);

    expect($allPatches)->not->toHaveKey(98)
        ->and($patches)->toHaveKey(107)
        ->and($patches[107][1])->toBe('apply');
});

test('downloadable file and suspension grace patches are numbered 108 and 109, out of sequence', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 107);

    expect($patches)->toHaveKey(108)
        ->and($patches[108][1])->toBe('apply')
        ->and($patches)->toHaveKey(109)
        ->and($patches[109][1])->toBe('apply');
});

test('downloadable file and suspension grace patches are not skipped by 0.8-next installs already at patch level 98', function (): void {
    // Same collision as patch107 (see above), found auditing the rest of the sequence: 0.8-next
    // reused numbers 92 and 95 for unrelated migrations, but never ported the downloadable-file
    // table or suspension-grace-days columns at all. An install coming from that lineage already
    // has last_patch = 98, so both migrations must live above 98 or they'd never run here.
    $allPatches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 0);
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 98);

    expect($allPatches)->not->toHaveKey(92)
        ->and($allPatches)->not->toHaveKey(95)
        ->and($patches)->toHaveKey(108)
        ->and($patches[108][1])->toBe('apply')
        ->and($patches)->toHaveKey(109)
        ->and($patches[109][1])->toBe('apply');
});

test('foreign key width patch is numbered 110', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 109);

    expect($patches)->toHaveKey(110)
        ->and($patches[110][1])->toBe('apply');
});

test('foreign key width patch widens narrow gateway_id columns but leaves already-wide columns alone', function (): void {
    // invoice.gateway_id and transaction.gateway_id were int(11) in the pre-cutover schema
    // while pay_gateway.id (which they reference) is bigint(20). email_queue.client_id and
    // email_queue.admin_id have the same mismatch against client.id/admin.id. This patch
    // widens any column still typed int and is a no-op for columns already bigint.
    $invoiceLength = Mockery::mock(PDOStatement::class);
    $invoiceLength->expects('execute')->with(['column' => 'gateway_id'])->andReturnTrue();
    $invoiceLength->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['Field' => 'gateway_id', 'Type' => 'int(11)'],
    ]);

    $invoiceAlter = Mockery::mock(PDOStatement::class);
    $invoiceAlter->expects('execute')->with([])->andReturnTrue();

    $transactionLength = Mockery::mock(PDOStatement::class);
    $transactionLength->expects('execute')->with(['column' => 'gateway_id'])->andReturnTrue();
    $transactionLength->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['Field' => 'gateway_id', 'Type' => 'int(11)'],
    ]);

    $transactionAlter = Mockery::mock(PDOStatement::class);
    $transactionAlter->expects('execute')->with([])->andReturnTrue();

    $emailQueueClientLength = Mockery::mock(PDOStatement::class);
    $emailQueueClientLength->expects('execute')->with(['column' => 'client_id'])->andReturnTrue();
    $emailQueueClientLength->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['Field' => 'client_id', 'Type' => 'bigint(20)'],
    ]);

    $emailQueueAdminLength = Mockery::mock(PDOStatement::class);
    $emailQueueAdminLength->expects('execute')->with(['column' => 'admin_id'])->andReturnTrue();
    $emailQueueAdminLength->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['Field' => 'admin_id', 'Type' => 'bigint(20)'],
    ]);

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')->with('SHOW COLUMNS FROM `invoice` LIKE :column')->andReturn($invoiceLength);
    $pdo->expects('prepare')
        ->with('ALTER TABLE `invoice` MODIFY COLUMN `gateway_id` bigint(20) DEFAULT NULL')
        ->andReturn($invoiceAlter);

    $pdo->expects('prepare')->with('SHOW COLUMNS FROM `transaction` LIKE :column')->andReturn($transactionLength);
    $pdo->expects('prepare')
        ->with('ALTER TABLE `transaction` MODIFY COLUMN `gateway_id` bigint(20) DEFAULT NULL')
        ->andReturn($transactionAlter);

    $pdo->expects('prepare')
        ->with('SHOW COLUMNS FROM `email_queue` LIKE :column')
        ->twice()
        ->andReturn($emailQueueClientLength, $emailQueueAdminLength);

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch110())->apply($patcher);
});

test('foreign key width patch widens a narrow column even when MySQL omits the display width', function (): void {
    // MySQL 8.0.19+ deprecates (and 8.4+ drops) integer display widths, so SHOW COLUMNS can
    // report a bare "int" with no "(11)" suffix. The patch must key off the base type name,
    // not a parsed display-width digit, or it would silently skip widening on newer servers.
    $invoiceLength = Mockery::mock(PDOStatement::class);
    $invoiceLength->expects('execute')->with(['column' => 'gateway_id'])->andReturnTrue();
    $invoiceLength->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['Field' => 'gateway_id', 'Type' => 'int'],
    ]);

    $invoiceAlter = Mockery::mock(PDOStatement::class);
    $invoiceAlter->expects('execute')->with([])->andReturnTrue();

    $transactionLength = Mockery::mock(PDOStatement::class);
    $transactionLength->expects('execute')->with(['column' => 'gateway_id'])->andReturnTrue();
    $transactionLength->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['Field' => 'gateway_id', 'Type' => 'bigint'],
    ]);

    $emailQueueClientLength = Mockery::mock(PDOStatement::class);
    $emailQueueClientLength->expects('execute')->with(['column' => 'client_id'])->andReturnTrue();
    $emailQueueClientLength->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['Field' => 'client_id', 'Type' => 'bigint'],
    ]);

    $emailQueueAdminLength = Mockery::mock(PDOStatement::class);
    $emailQueueAdminLength->expects('execute')->with(['column' => 'admin_id'])->andReturnTrue();
    $emailQueueAdminLength->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['Field' => 'admin_id', 'Type' => 'bigint'],
    ]);

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')->with('SHOW COLUMNS FROM `invoice` LIKE :column')->andReturn($invoiceLength);
    $pdo->expects('prepare')
        ->with('ALTER TABLE `invoice` MODIFY COLUMN `gateway_id` bigint(20) DEFAULT NULL')
        ->andReturn($invoiceAlter);

    $pdo->expects('prepare')->with('SHOW COLUMNS FROM `transaction` LIKE :column')->andReturn($transactionLength);
    $pdo->shouldNotReceive('prepare')->with('ALTER TABLE `transaction` MODIFY COLUMN `gateway_id` bigint(20) DEFAULT NULL');

    $pdo->expects('prepare')
        ->with('SHOW COLUMNS FROM `email_queue` LIKE :column')
        ->twice()
        ->andReturn($emailQueueClientLength, $emailQueueAdminLength);

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch110())->apply($patcher);
});

test('service apikey table patch is numbered 111', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 110);

    expect($patches)->toHaveKey(111)
        ->and($patches[111][1])->toBe('apply');
});

test('service apikey table patch is a no-op when the table already exists', function (): void {
    // The Serviceapikey module (PR #4055) added the ServiceApiKey Doctrine entity but never
    // added it to the pre-cutover schema definition, so service_apikey was never created on any MySQL
    // install. This patch backfills it for existing installs, guarded so it never overwrites
    // a table that's somehow already there (e.g. an install that already ran this patch).
    $tableExists = Mockery::mock(PDOStatement::class);
    $tableExists->expects('execute')->with(['table' => 'service_apikey'])->andReturnTrue();
    $tableExists->expects('fetchColumn')->andReturn('1');

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')
        ->with('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table LIMIT 1')
        ->andReturn($tableExists);
    $pdo->shouldNotReceive('prepare')->with(Mockery::on(fn (string $sql): bool => str_contains($sql, 'CREATE TABLE `service_apikey`')));

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch111())->apply($patcher);
});

test('service apikey table patch creates the table when it is missing', function (): void {
    $tableExists = Mockery::mock(PDOStatement::class);
    $tableExists->expects('execute')->with(['table' => 'service_apikey'])->andReturnTrue();
    $tableExists->expects('fetchColumn')->andReturn(false);

    $createTable = Mockery::mock(PDOStatement::class);
    $createTable->expects('execute')->with([])->andReturnTrue();

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')
        ->with('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table LIMIT 1')
        ->andReturn($tableExists);
    $pdo->expects('prepare')
        ->with(Mockery::on(fn (string $sql): bool => str_contains($sql, 'CREATE TABLE `service_apikey`')
            && str_contains($sql, '`client_id` BIGINT DEFAULT NULL')
            && str_contains($sql, 'KEY `client_id_idx` (`client_id`)')))
        ->andReturn($createTable);

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch111())->apply($patcher);
});

test('require transfer code patch is numbered 112', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 111);

    expect($patches)->toHaveKey(112)
        ->and($patches[112][1])->toBe('apply');
});

test('require transfer code patch adds the column for existing installs', function (): void {
    $columns = Mockery::mock(PDOStatement::class);
    $columns->expects('execute')->with([])->andReturnTrue();
    $columns->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([]);

    $addColumn = Mockery::mock(PDOStatement::class);
    $addColumn->expects('execute')->with([])->andReturnTrue();

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')->with('SHOW COLUMNS FROM `tld`')->andReturn($columns);
    $pdo->expects('prepare')
        ->with('ALTER TABLE `tld` ADD COLUMN `require_transfer_code` tinyint(1) DEFAULT NULL AFTER `allow_transfer`')
        ->andReturn($addColumn);

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch112())->apply($patcher);
});

test('require transfer code patch is a no-op when the column already exists', function (): void {
    $columns = Mockery::mock(PDOStatement::class);
    $columns->expects('execute')->with([])->andReturnTrue();
    $columns->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([['Field' => 'require_transfer_code']]);

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')->with('SHOW COLUMNS FROM `tld`')->andReturn($columns);
    $pdo->shouldNotReceive('prepare')->with('ALTER TABLE `tld` ADD COLUMN `require_transfer_code` tinyint(1) DEFAULT NULL AFTER `allow_transfer`');

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch112())->apply($patcher);
});

test('admin salt column drop patch is numbered 113', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 112);

    expect($patches)->toHaveKey(113)
        ->and($patches[113][1])->toBe('apply');
});

test('admin salt column drop patch is a no-op when the column is already gone', function (): void {
    $columns = Mockery::mock(PDOStatement::class);
    $columns->expects('execute')->with([])->andReturnTrue();
    $columns->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([]);

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')->with('SHOW COLUMNS FROM `admin`')->andReturn($columns);
    $pdo->shouldNotReceive('prepare')->with('ALTER TABLE `admin` DROP COLUMN `salt`');

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch113())->apply($patcher);
});

test('admin salt column drop patch drops the column when it still exists', function (): void {
    $columns = Mockery::mock(PDOStatement::class);
    $columns->expects('execute')->with([])->andReturnTrue();
    $columns->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([['Field' => 'salt']]);

    $dropColumn = Mockery::mock(PDOStatement::class);
    $dropColumn->expects('execute')->with([])->andReturnTrue();

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')->with('SHOW COLUMNS FROM `admin`')->andReturn($columns);
    $pdo->expects('prepare')->with('ALTER TABLE `admin` DROP COLUMN `salt`')->andReturn($dropColumn);

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch113())->apply($patcher);
});

test('cart unique session_id patch is numbered 114', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 113);

    expect($patches)->toHaveKey(114)
        ->and($patches[114][1])->toBe('apply');
});

test('cart unique session_id patch is a no-op when the index is already unique and there are no duplicates', function (): void {
    $duplicates = Mockery::mock(PDOStatement::class);
    $duplicates->expects('execute')->with([])->andReturnTrue();
    $duplicates->expects('fetchAll')->with(PDO::FETCH_COLUMN)->andReturn([]);

    $indexes = Mockery::mock(PDOStatement::class);
    $indexes->expects('execute')->with([])->andReturnTrue();
    $indexes->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['Key_name' => 'session_id_idx', 'Non_unique' => '0'],
    ]);

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')
        ->with(Mockery::on(fn (string $sql): bool => str_contains($sql, 'SELECT c.id FROM cart c')))
        ->andReturn($duplicates);
    $pdo->expects('prepare')->with('SHOW INDEX FROM `cart`')->andReturn($indexes);
    $pdo->shouldNotReceive('prepare')->with('ALTER TABLE `cart` DROP INDEX `session_id_idx`');
    $pdo->shouldNotReceive('prepare')->with('ALTER TABLE `cart` ADD UNIQUE INDEX `session_id_idx` (`session_id`)');

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch114())->apply($patcher);
});

test('cart unique session_id patch reconciles duplicate sessions then converts the index to unique', function (): void {
    // Two carts (ids 5 and 9) share a session_id; id 9 is the newer one and is kept.
    $duplicates = Mockery::mock(PDOStatement::class);
    $duplicates->expects('execute')->with([])->andReturnTrue();
    $duplicates->expects('fetchAll')->with(PDO::FETCH_COLUMN)->andReturn([5]);

    $deleteCartProduct = Mockery::mock(PDOStatement::class);
    $deleteCartProduct->expects('execute')->with([5])->andReturnTrue();

    $deleteCart = Mockery::mock(PDOStatement::class);
    $deleteCart->expects('execute')->with([5])->andReturnTrue();

    $indexes = Mockery::mock(PDOStatement::class);
    $indexes->expects('execute')->with([])->andReturnTrue();
    $indexes->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['Key_name' => 'session_id_idx', 'Non_unique' => '1'],
    ]);

    $dropIndex = Mockery::mock(PDOStatement::class);
    $dropIndex->expects('execute')->with([])->andReturnTrue();

    $addIndex = Mockery::mock(PDOStatement::class);
    $addIndex->expects('execute')->with([])->andReturnTrue();

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')
        ->with(Mockery::on(fn (string $sql): bool => str_contains($sql, 'SELECT c.id FROM cart c')))
        ->andReturn($duplicates);
    $pdo->expects('prepare')
        ->with(Mockery::on(fn (string $sql): bool => str_contains($sql, 'DELETE FROM `cart_product` WHERE `cart_id` IN (?)')))
        ->andReturn($deleteCartProduct);
    $pdo->expects('prepare')
        ->with(Mockery::on(fn (string $sql): bool => str_contains($sql, 'DELETE FROM `cart` WHERE `id` IN (?)')))
        ->andReturn($deleteCart);
    $pdo->expects('prepare')->with('SHOW INDEX FROM `cart`')->andReturn($indexes);
    $pdo->expects('prepare')->with('ALTER TABLE `cart` DROP INDEX `session_id_idx`')->andReturn($dropIndex);
    $pdo->expects('prepare')->with('ALTER TABLE `cart` ADD UNIQUE INDEX `session_id_idx` (`session_id`)')->andReturn($addIndex);

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch114())->apply($patcher);
});

/**
 * These patches are raw MySQL/MariaDB DDL with no PostgreSQL/SQLite equivalent - see
 * {@see Patcher::isLegacyPatchDriver()}. Swaps the real config.php's `db.driver`, mirroring
 * DriverManagerFactoryTest's config-swap pattern, since getDatabaseConfig() reads it directly.
 */
function withNonMysqlDbDriver(Closure $callback): void
{
    withDbDriverConfig(['driver' => 'pdo_sqlite', 'path' => '/tmp/does-not-matter.sqlite'], $callback);
}

/**
 * Same config-swap as {@see withNonMysqlDbDriver()}, but forcing `pdo_mysql` regardless of what
 * the ambient test config already has - so a test doesn't silently depend on that.
 */
function withMysqlDbDriver(Closure $callback): void
{
    withDbDriverConfig(['driver' => 'pdo_mysql', 'host' => '127.0.0.1', 'port' => 3306, 'name' => 'does_not_matter', 'user' => 'root', 'password' => ''], $callback);
}

function withDbDriverConfig(array $dbConfig, Closure $callback): void
{
    $filesystem = new Filesystem();
    $original = $filesystem->readFile(PATH_CONFIG);
    $config = FOSSBilling\Core\System\Config::getConfig();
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

/**
 * A PDOStatement stub whose execute() always succeeds, for tests that don't care about the
 * theme-migration calls' specific SQL/params - only that they don't blow up an otherwise
 * unrelated PDO mock, since migrateThemePackageLayout() now runs unconditionally regardless of
 * driver (see the dedicated tests above asserting its exact SQL/params).
 *
 * Also tolerates seedInvoiceNoteSettings(), migrateInvoiceImmutabilitySetting(), and
 * storeSchemaMetadataHash() bookkeeping: all run unconditionally on every platform (portable
 * check-then-write SQL, no MySQL-only syntax), so any applyCorePatches() test would trip over
 * them otherwise. fetchColumn() reports "missing" so the seed/migration paths exercise their
 * INSERT branches and the legacy-key deletes run as no-ops.
 */
function mockPdoAllowingThemeMigrationCalls(): Mockery\MockInterface
{
    $statement = Mockery::mock(PDOStatement::class);
    $statement->shouldReceive('execute')->andReturnTrue();
    $statement->shouldReceive('fetchColumn')->andReturn(false);

    $pdo = Mockery::mock(PDO::class);
    $pdo->shouldReceive('prepare')
        ->with(Mockery::on(fn (string $sql): bool => str_starts_with($sql, 'UPDATE setting')
            || str_starts_with($sql, 'DELETE FROM setting')
            || str_starts_with($sql, 'UPDATE extension_meta')
            || str_starts_with($sql, 'UPDATE extension SET version')
            || str_starts_with($sql, 'SELECT 1 FROM extension WHERE type')
            || str_starts_with($sql, 'DELETE FROM extension WHERE type = :')
            || $sql === 'UPDATE extension SET type = :new WHERE type = :old'
            || $sql === "DELETE FROM extension_meta WHERE extension = 'mod_hook' AND meta_key = 'listener'"
            || $sql === "DELETE FROM extension WHERE type = 'hook'"))
        ->andReturn($statement);
    $pdo->shouldReceive('prepare')
        ->with(Mockery::on(fn (string $sql): bool => str_starts_with($sql, 'SELECT value FROM setting') || str_starts_with($sql, 'INSERT INTO setting') || $sql === 'SELECT version FROM extension LIMIT 1'))
        ->andReturn($statement);
    // Portable product_category.priority heal probes the table before adding
    // the column; the minimal harness has no such table, so report it missing
    // and let the heal no-op. Anything else (backticks, ALTER, SHOW COLUMNS)
    // still means a legacy MySQL-only patch ran.
    $pdo->shouldReceive('prepare')
        ->with("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :table LIMIT 1")
        ->andReturn($statement);

    return $pdo;
}

/**
 * Allow the seeded-module version sync statements in otherwise strict
 * applyCorePatches() PDO mocks. The probe SELECT and the version UPDATEs are
 * plain portable SQL, answered here as no-ops; the SQLite tests below cover
 * the sync's behavior and SQL.
 */
function allowSeededModuleVersionSyncCalls(Mockery\MockInterface $pdo): void
{
    $statement = Mockery::mock(PDOStatement::class);
    $statement->shouldReceive('execute')->andReturnTrue();
    $statement->shouldReceive('fetchColumn')->andReturn(false);

    $pdo->shouldReceive('prepare')
        ->with('SELECT version FROM extension LIMIT 1')
        ->andReturn($statement);
    $pdo->shouldReceive('prepare')
        ->with(Mockery::on(fn (string $sql): bool => str_starts_with($sql, 'UPDATE extension SET version')))
        ->andReturn($statement);
}

/**
 * Allow the portable extension type migration statements in otherwise strict
 * applyCorePatches() PDO mocks. The SQLite and strict-mock tests above cover
 * the migration's behavior and SQL.
 */
function allowExtensionTypeMigrationCalls(Mockery\MockInterface $pdo): void
{
    $statement = Mockery::mock(PDOStatement::class);
    $statement->shouldReceive('execute')->andReturnTrue();
    $statement->shouldReceive('fetchColumn')->andReturn(false);

    $pdo->shouldReceive('prepare')
        ->with(Mockery::on(fn (string $sql): bool => str_starts_with($sql, 'SELECT 1 FROM extension WHERE type')))
        ->andReturn($statement);
    $pdo->shouldReceive('prepare')
        ->with(Mockery::on(fn (string $sql): bool => str_starts_with($sql, 'DELETE FROM extension WHERE type = :')))
        ->andReturn($statement);
    $pdo->shouldReceive('prepare')
        ->with('UPDATE extension SET type = :new WHERE type = :old')
        ->andReturn($statement);
    $pdo->shouldReceive('prepare')
        ->with('UPDATE extension_meta SET rel_type = :new WHERE rel_type = :old')
        ->andReturn($statement);
}

/**
 * Allow the portable retired-hook cleanup statements in otherwise strict applyCorePatches()
 * PDO mocks. The SQLite and strict-mock tests below cover the cleanup's behavior and SQL.
 */
function allowRetiredHookCleanupCalls(Mockery\MockInterface $pdo): void
{
    $statement = Mockery::mock(PDOStatement::class);
    $statement->shouldReceive('execute')->with([])->andReturnTrue();

    $pdo->shouldReceive('prepare')
        ->with("DELETE FROM extension_meta WHERE extension = 'mod_hook' AND meta_key = 'listener'")
        ->andReturn($statement);
    $pdo->shouldReceive('prepare')
        ->with("DELETE FROM extension WHERE type = 'hook'")
        ->andReturn($statement);
}

/**
 * Allow the portable product_category.priority heal probe in otherwise strict
 * applyCorePatches() PDO mocks. The heal checks table existence first and
 * no-ops when the table is absent; report it missing here.
 */
function allowProductCategoryPriorityHealProbe(Mockery\MockInterface $pdo): void
{
    $statement = Mockery::mock(PDOStatement::class);
    $statement->shouldReceive('execute')->andReturnTrue();
    $statement->shouldReceive('fetchColumn')->andReturn(false);

    $pdo->shouldReceive('prepare')
        ->with("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :table LIMIT 1")
        ->andReturn($statement);
}

test('applyCorePatches never runs a legacy MySQL patch on a non-MySQL driver, even if the patch level looks stale', function (): void {
    withNonMysqlDbDriver(function (): void {
        // mockPdoAllowingThemeMigrationCalls() accepts the portable migrations and retired-hook
        // cleanup; anything else (backtick-quoted identifiers, ALTER TABLE, SHOW COLUMNS, ...) would
        // mean a legacy MySQL-only patch ran, which this test exists to catch.
        $pdo = mockPdoAllowingThemeMigrationCalls();
        $pdo->shouldNotReceive('query');

        $di = new Pimple\Container();
        $di['pdo'] = $pdo;
        $di['logger'] = new Tests\Helpers\TestLogger();

        $patcher = patcherWithoutJsonMigration();
        $patcher->setDi($di);

        // force: true is exactly the path finalizeUpdateLocked() calls unconditionally on every
        // request when finalization state is missing/stale - this must never touch the database
        // via a legacy MySQL-only patch. With no entity manager in $di, there is also nothing for
        // the portable schema sync to run against, so this is a full no-op end to end beyond the
        // portable theme-migration calls asserted above.
        $patcher->applyCorePatches(force: true);
    });
});

test('applyCorePatches removes retired hook data on non-MySQL drivers and remains idempotent', function (): void {
    withNonMysqlDbDriver(function (): void {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE setting (param TEXT PRIMARY KEY, value TEXT, public INTEGER, created_at TEXT, updated_at TEXT)');
        $pdo->exec('CREATE TABLE extension_meta (id INTEGER PRIMARY KEY, extension TEXT, rel_type TEXT, rel_id TEXT, meta_key TEXT, meta_value TEXT)');
        $pdo->exec('CREATE TABLE extension (id INTEGER PRIMARY KEY, type TEXT, name TEXT, status TEXT, version TEXT)');
        $pdo->exec("INSERT INTO extension_meta (extension, rel_type, rel_id, meta_key, meta_value) VALUES
            ('mod_hook', 'listener', 'legacy-listener', 'listener', '{}'),
            ('mod_hook', 'config', '', 'config', '{}'),
            ('mod_invoice', 'listener', 'unrelated-listener', 'listener', '{}')");
        $pdo->exec("INSERT INTO extension (type, name, status, version) VALUES
            ('hook', 'legacy-hook-package', 'installed', '1.0.0'),
            ('mod', 'invoice', 'installed', '1.0.0')");

        $di = new Pimple\Container();
        $di['pdo'] = $pdo;
        $di['logger'] = new Tests\Helpers\TestLogger();

        $patcher = patcherWithoutJsonMigration();
        $patcher->setDi($di);

        // The portable cleanup runs from applyCorePatches on every driver. Running the
        // upgrade twice also proves the deletes are safe when no retired rows remain.
        $patcher->applyCorePatches(force: true);
        $patcher->applyCorePatches(force: true);

        expect((int) $pdo->query("SELECT COUNT(*) FROM extension_meta WHERE extension = 'mod_hook' AND meta_key = 'listener'")->fetchColumn())->toBe(0)
            ->and((int) $pdo->query("SELECT COUNT(*) FROM extension WHERE type = 'hook'")->fetchColumn())->toBe(0)
            ->and((int) $pdo->query("SELECT COUNT(*) FROM extension_meta WHERE extension = 'mod_hook' AND meta_key = 'config'")->fetchColumn())->toBe(1)
            ->and((int) $pdo->query("SELECT COUNT(*) FROM extension_meta WHERE extension = 'mod_invoice' AND meta_key = 'listener'")->fetchColumn())->toBe(1)
            ->and((int) $pdo->query("SELECT COUNT(*) FROM extension WHERE type = 'module' AND name = 'invoice'")->fetchColumn())->toBe(1);
    });
});

test('migrateInvoiceImmutabilitySetting folds legacy toggles into the single setting', function (): void {
    withNonMysqlDbDriver(function (): void {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE setting (param TEXT PRIMARY KEY, value TEXT, public INTEGER, created_at TEXT, updated_at TEXT)');
        $pdo->exec("INSERT INTO setting (param, value, public, created_at, updated_at) VALUES ('invoice_allow_edit_unpaid', '1', 0, '2026-01-01 00:00:00', '2026-01-01 00:00:00')");

        $di = new Pimple\Container();
        $di['pdo'] = $pdo;
        $di['logger'] = new Tests\Helpers\TestLogger();

        $patcher = new Patcher();
        $patcher->setDi($di);
        $migrate = fn (): mixed => (new ReflectionMethod($patcher, 'migrateInvoiceImmutabilitySetting'))->invoke($patcher);

        // Either legacy opt-in maps to relaxed, and the legacy rows are removed.
        $migrate();
        expect($pdo->query("SELECT value FROM setting WHERE param = 'invoice_immutability'")->fetchColumn())->toBe('relaxed')
            ->and((int) $pdo->query("SELECT COUNT(*) FROM setting WHERE param IN ('invoice_allow_edit_unpaid', 'invoice_allow_delete_approved')")->fetchColumn())->toBe(0);

        // Idempotent: a second run keeps the migrated value.
        $migrate();
        expect($pdo->query("SELECT value FROM setting WHERE param = 'invoice_immutability'")->fetchColumn())->toBe('relaxed');

        // Legacy rows left at off converge to strict.
        $pdo->exec("INSERT INTO setting (param, value, public, created_at, updated_at) VALUES ('invoice_allow_delete_approved', '0', 0, '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $pdo->exec("DELETE FROM setting WHERE param = 'invoice_immutability'");
        $migrate();
        expect($pdo->query("SELECT value FROM setting WHERE param = 'invoice_immutability'")->fetchColumn())->toBe('strict')
            ->and((int) $pdo->query("SELECT COUNT(*) FROM setting WHERE param IN ('invoice_allow_edit_unpaid', 'invoice_allow_delete_approved')")->fetchColumn())->toBe(0);

        // Fresh installs without any legacy rows get nothing (strict is the code default).
        $pdo->exec("DELETE FROM setting WHERE param = 'invoice_immutability'");
        $migrate();
        expect((int) $pdo->query("SELECT COUNT(*) FROM setting WHERE param = 'invoice_immutability'")->fetchColumn())->toBe(0);
    });
});

test('the invoice auto-issue setting migrates on the shared DBAL connection', function (): void {
    $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $connection->executeStatement('CREATE TABLE setting (param TEXT PRIMARY KEY, value TEXT, public BOOLEAN, created_at TEXT, updated_at TEXT)');
    $connection->insert('setting', ['param' => 'invoice_auto_approval', 'value' => '0']);

    $patcher = new Patcher();
    $patcher->setDi(new Pimple\Container(['em' => FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection)]));
    $migrate = fn (): mixed => (new ReflectionMethod($patcher, 'migrateInvoiceAutoIssueSetting'))->invoke($patcher);
    $settings = static fn (): array => $connection->fetchAllKeyValue('SELECT param, value FROM setting');

    $migrate();
    expect($settings())->toBe(['invoice_auto_issue' => '0']);

    $migrate();
    expect($settings())->toBe(['invoice_auto_issue' => '0']);

    $connection->update('setting', ['value' => null], ['param' => 'invoice_auto_issue']);
    $connection->insert('setting', ['param' => 'invoice_auto_approval', 'value' => '1']);
    $migrate();
    expect($settings())->toBe(['invoice_auto_issue' => null]);
});

test('renameInvoiceApprovedColumn renames the flag while preserving values', function (): void {
    withNonMysqlDbDriver(function (): void {
        $path = Path::join(sys_get_temp_dir(), 'fossbilling-invoice-rename-' . bin2hex(random_bytes(8)) . '.sqlite');

        try {
            $pdo = new PDO('sqlite:' . $path);
            $pdo->exec('CREATE TABLE invoice (id INTEGER PRIMARY KEY, status TEXT, approved TINYINT(1) NOT NULL DEFAULT 0, due_at TEXT)');
            $pdo->exec('CREATE INDEX invoice_status_approved_due_at_idx ON invoice (status, approved, due_at)');
            $pdo->exec('INSERT INTO invoice (id, approved) VALUES (1, 1)');

            $di = new Pimple\Container();
            $di['pdo'] = $pdo;
            $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
            $em->shouldReceive('getConnection')->andReturn(Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]));
            $di['em'] = $em;
            $di['logger'] = new Tests\Helpers\TestLogger();

            $patcher = new Patcher();
            $patcher->setDi($di);
            $rename = fn (): mixed => (new ReflectionMethod($patcher, 'renameInvoiceApprovedColumn'))->invoke($patcher);

            $rename();
            expect((int) $pdo->query("SELECT COUNT(*) FROM pragma_table_info('invoice') WHERE name = 'issued'")->fetchColumn())->toBe(1)
                ->and((int) $pdo->query("SELECT COUNT(*) FROM pragma_table_info('invoice') WHERE name = 'approved'")->fetchColumn())->toBe(0)
                ->and((int) $pdo->query('SELECT issued FROM invoice WHERE id = 1')->fetchColumn())->toBe(1);

            // Idempotent: a second run and a fresh install (no approved column) are no-ops.
            $rename();
            expect((int) $pdo->query('SELECT issued FROM invoice WHERE id = 1')->fetchColumn())->toBe(1);
        } finally {
            (new Filesystem())->remove($path);
        }
    });
});

test('renameInvoiceStatusIndex swaps the legacy composite index name', function (): void {
    withNonMysqlDbDriver(function (): void {
        $path = Path::join(sys_get_temp_dir(), 'fossbilling-invoice-index-' . bin2hex(random_bytes(8)) . '.sqlite');

        try {
            $pdo = new PDO('sqlite:' . $path);
            $pdo->exec('CREATE TABLE invoice (id INTEGER PRIMARY KEY, status TEXT, issued TINYINT(1) NOT NULL DEFAULT 0, due_at TEXT)');
            $pdo->exec('CREATE INDEX invoice_status_approved_due_at_idx ON invoice (status, issued, due_at)');

            $di = new Pimple\Container();
            $di['pdo'] = $pdo;
            $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
            $em->shouldReceive('getConnection')->andReturn(Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]));
            $di['em'] = $em;
            $di['logger'] = new Tests\Helpers\TestLogger();

            $patcher = new Patcher();
            $patcher->setDi($di);
            $rename = fn (): mixed => (new ReflectionMethod($patcher, 'renameInvoiceStatusIndex'))->invoke($patcher);

            $rename();
            $indexes = $pdo->query("SELECT name FROM pragma_index_list('invoice')")->fetchAll(PDO::FETCH_COLUMN);
            expect($indexes)->toContain('invoice_status_issued_due_at_idx')
                ->and($indexes)->not->toContain('invoice_status_approved_due_at_idx');

            // Idempotent: a second run is a no-op.
            $rename();
            $indexes = $pdo->query("SELECT name FROM pragma_index_list('invoice')")->fetchAll(PDO::FETCH_COLUMN);
            expect($indexes)->toContain('invoice_status_issued_due_at_idx')
                ->and($indexes)->not->toContain('invoice_status_approved_due_at_idx');
        } finally {
            (new Filesystem())->remove($path);
        }
    });
});

test('retired hook cleanup uses both portable delete statements without parameters', function (): void {
    withNonMysqlDbDriver(function (): void {
        $listenerStatement = Mockery::mock(PDOStatement::class);
        $listenerStatement->expects('execute')->with([])->andReturnTrue();
        $packageStatement = Mockery::mock(PDOStatement::class);
        $packageStatement->expects('execute')->with([])->andReturnTrue();

        $pdo = Mockery::mock(PDO::class);
        $pdo->expects('prepare')
            ->with("DELETE FROM extension_meta WHERE extension = 'mod_hook' AND meta_key = 'listener'")
            ->andReturn($listenerStatement);
        $pdo->expects('prepare')
            ->with("DELETE FROM extension WHERE type = 'hook'")
            ->andReturn($packageStatement);

        $di = new Pimple\Container();
        $di['pdo'] = $pdo;

        $patcher = new Patcher();
        $patcher->setDi($di);
        (new ReflectionMethod($patcher, 'removeRetiredHookData'))->invoke($patcher);
    });
});

test('migrateExtensionTypeValues drops a legacy duplicate that shadows a module row', function (string $modStatus, string $moduleStatus, string $expectedStatus, string $expectedVersion): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE extension (id INTEGER PRIMARY KEY, type TEXT, name TEXT, status TEXT, version TEXT)');
    $pdo->exec('CREATE TABLE extension_meta (id INTEGER PRIMARY KEY, extension TEXT, rel_type TEXT, meta_key TEXT)');
    $pdo->exec('CREATE UNIQUE INDEX type_name ON extension (type, name)');
    $insert = $pdo->prepare('INSERT INTO extension (type, name, status, version) VALUES (?, ?, ?, ?)');
    $insert->execute(['mod', 'news', $modStatus, '1.0.0']);
    $insert->execute(['module', 'news', $moduleStatus, '0.8.9']);
    $insert->execute(['mod', 'custom', 'installed', '2.0.0']);

    $patcher = new Patcher();
    $patcher->setDi(new Pimple\Container(['pdo' => $pdo]));

    (new ReflectionMethod($patcher, 'migrateExtensionTypeValues'))->invoke($patcher);

    // Exactly one row per name survives, with the status that keeps the
    // extension active (installed wins over type; otherwise the canonical row).
    expect($pdo->query("SELECT COUNT(*) FROM extension WHERE type = 'mod'")->fetchColumn())->toBe(0)
        ->and($pdo->query("SELECT COUNT(*) FROM extension WHERE name = 'news'")->fetchColumn())->toBe(1)
        ->and($pdo->query("SELECT status FROM extension WHERE name = 'news'")->fetchColumn())->toBe($expectedStatus)
        ->and($pdo->query("SELECT version FROM extension WHERE name = 'news'")->fetchColumn())->toBe($expectedVersion)
        ->and($pdo->query("SELECT type FROM extension WHERE name = 'custom'")->fetchColumn())->toBe('module');
})->with([
    'both installed keeps canonical' => ['installed', 'installed', 'installed', '0.8.9'],
    'installed legacy beats non-installed canonical' => ['installed', 'deactivated', 'installed', '1.0.0'],
    'canonical installed beats non-installed legacy' => ['deactivated', 'installed', 'installed', '0.8.9'],
    'neither installed keeps canonical' => ['deactivated', 'deactivated', 'deactivated', '0.8.9'],
]);

test('healSchemaDrift converts legacy type rows on a same-version deploy', function (): void {
    $patcher = Mockery::mock(Patcher::class)->makePartial();
    $patcher->shouldReceive('migrateExtensionTypeValues')->once();
    $patcher->shouldReceive('syncSeededModuleVersions')->once();
    $patcher->shouldReceive('backfillInvoiceItemOrderIds')->once()->with(1);
    $patcher->shouldReceive('isSchemaOutOfSync')->once()->andReturnFalse();

    $finalization = new class($patcher) extends FOSSBilling\Core\Update\Finalization {
        public function __construct(private readonly Patcher $stubPatcher)
        {
            parent::__construct();
        }

        protected function createPatcher(): Patcher
        {
            return $this->stubPatcher;
        }
    };

    $finalization->healSchemaDrift();
});

test('migrateExtensionTypeValues converts legacy mod rows to module and is idempotent', function (): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE extension (id INTEGER PRIMARY KEY, type TEXT, name TEXT, status TEXT)');
    $pdo->exec('CREATE TABLE extension_meta (id INTEGER PRIMARY KEY, extension TEXT, rel_type TEXT, meta_key TEXT)');
    $pdo->exec("INSERT INTO extension (type, name, status) VALUES ('mod', 'news', 'installed'), ('mod', 'custom', 'deactivated'), ('theme', 'huraga', 'installed')");
    $pdo->exec("INSERT INTO extension_meta (extension, rel_type, meta_key) VALUES ('mod_hook', 'mod', 'listener'), ('mod_theme', 'settings', 'x')");

    $patcher = new Patcher();
    $patcher->setDi(new Pimple\Container(['pdo' => $pdo]));

    for ($run = 0; $run < 2; ++$run) {
        (new ReflectionMethod($patcher, 'migrateExtensionTypeValues'))->invoke($patcher);
    }

    expect($pdo->query("SELECT COUNT(*) FROM extension WHERE type = 'mod'")->fetchColumn())->toBe(0)
        ->and($pdo->query("SELECT name FROM extension WHERE type = 'module' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN))->toBe(['custom', 'news'])
        ->and($pdo->query("SELECT COUNT(*) FROM extension WHERE type = 'theme'")->fetchColumn())->toBe(1)
        ->and($pdo->query("SELECT COUNT(*) FROM extension_meta WHERE rel_type = 'mod'")->fetchColumn())->toBe(0)
        ->and($pdo->query("SELECT COUNT(*) FROM extension_meta WHERE rel_type = 'module'")->fetchColumn())->toBe(1)
        ->and($pdo->query("SELECT COUNT(*) FROM extension_meta WHERE rel_type = 'settings'")->fetchColumn())->toBe(1);
});

test('migrateThemePackageLayout renames admin_default/huraga when only the old directory exists', function (): void {
    $adminDefault = Path::join(PATH_THEMES, 'admin_default');
    $huraga = Path::join(PATH_THEMES, 'huraga');
    $defaultAdmin = Path::join(PATH_THEMES, 'default', 'admin');
    $defaultClient = Path::join(PATH_THEMES, 'default', 'client');

    $filesystem = Mockery::mock(Filesystem::class);
    $filesystem->shouldReceive('exists')->with($adminDefault)->andReturnTrue();
    $filesystem->shouldReceive('exists')->with($huraga)->andReturnTrue();
    $filesystem->shouldReceive('exists')->with($defaultAdmin)->andReturnFalse();
    $filesystem->shouldReceive('exists')->with($defaultClient)->andReturnFalse();
    $filesystem->expects('mkdir')->with(Path::join(PATH_THEMES, 'default'))->twice();
    $filesystem->expects('rename')->with($adminDefault, $defaultAdmin)->once();
    $filesystem->expects('rename')->with($huraga, $defaultClient)->once();
    $filesystem->shouldNotReceive('remove');

    $di = new Pimple\Container();
    $di['pdo'] = mockPdoAllowingThemeMigrationCalls();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['filesystem'] = $filesystem;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new ReflectionMethod($patcher, 'migrateThemePackageLayout'))->invoke($patcher);
});

test('migrateThemePackageLayout mirrors leftover old directories into the new one before discarding them', function (): void {
    $adminDefault = Path::join(PATH_THEMES, 'admin_default');
    $huraga = Path::join(PATH_THEMES, 'huraga');
    $defaultAdmin = Path::join(PATH_THEMES, 'default', 'admin');
    $defaultClient = Path::join(PATH_THEMES, 'default', 'client');

    // Simulates a `git pull`/checkout deploy: the tracked files already moved via the checkout
    // itself, so both old and new paths exist. What's left at the old path is mostly gitignored
    // leftovers (rebuilt assets/build/, huraga's settings_data.json cache, which regenerates on
    // its own), but can also be genuinely untracked local customizations - an `html_custom`
    // override directory, extra files dropped into `custom-icons` - that a checkout never
    // touches. mirror() must copy anything still at the old path over (without clobbering what
    // the checkout already placed at the new path) before the old directory is discarded.
    $filesystem = Mockery::mock(Filesystem::class);
    $filesystem->shouldReceive('exists')->with($adminDefault)->andReturnTrue();
    $filesystem->shouldReceive('exists')->with($huraga)->andReturnTrue();
    $filesystem->shouldReceive('exists')->with($defaultAdmin)->andReturnTrue();
    $filesystem->shouldReceive('exists')->with($defaultClient)->andReturnTrue();
    $filesystem->shouldNotReceive('mkdir');
    $filesystem->shouldNotReceive('rename');
    $filesystem->expects('mirror')->with($adminDefault, $defaultAdmin, null, ['override' => false])->once()->ordered();
    $filesystem->expects('remove')->with($adminDefault)->once()->ordered();
    $filesystem->expects('mirror')->with($huraga, $defaultClient, null, ['override' => false])->once()->ordered();
    $filesystem->expects('remove')->with($huraga)->once()->ordered();

    $di = new Pimple\Container();
    $di['pdo'] = mockPdoAllowingThemeMigrationCalls();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['filesystem'] = $filesystem;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new ReflectionMethod($patcher, 'migrateThemePackageLayout'))->invoke($patcher);
});

test('migrateThemePackageLayout does nothing on a fresh install where neither old directory ever existed', function (): void {
    $filesystem = Mockery::mock(Filesystem::class);
    $filesystem->shouldReceive('exists')->andReturnFalse();
    $filesystem->shouldNotReceive('mkdir');
    $filesystem->shouldNotReceive('rename');
    $filesystem->shouldNotReceive('remove');

    $di = new Pimple\Container();
    $di['pdo'] = mockPdoAllowingThemeMigrationCalls();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['filesystem'] = $filesystem;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new ReflectionMethod($patcher, 'migrateThemePackageLayout'))->invoke($patcher);
});

test('applyCorePatches migrates the theme setting values on a non-MySQL driver, since patch115 never runs there', function (): void {
    withNonMysqlDbDriver(function (): void {
        $settingStatement = Mockery::mock(PDOStatement::class);
        $settingStatement->expects('execute')
            ->with(['new_value' => 'default/admin', 'param' => 'admin_theme', 'old_value' => 'admin_default'])
            ->andReturnTrue();
        $settingStatement->expects('execute')
            ->with(['new_value' => 'default/client', 'param' => 'theme', 'old_value' => 'huraga'])
            ->andReturnTrue();
        $settingStatement->shouldReceive('execute')
            ->with(Mockery::on(fn (array $params): bool => in_array($params['param'], ['company_logo', 'company_logo_dark', 'company_favicon'], true)))
            ->andReturnTrue();
        $extensionMetaStatement = Mockery::mock(PDOStatement::class);
        $extensionMetaStatement->shouldReceive('execute')->andReturnTrue();

        $pdo = Mockery::mock(PDO::class);
        $pdo->shouldReceive('prepare')
            ->with('UPDATE setting SET value = :new_value WHERE param = :param AND value = :old_value')
            ->andReturn($settingStatement);
        $pdo->shouldReceive('prepare')
            ->with(Mockery::on(fn (string $sql): bool => str_starts_with($sql, 'UPDATE extension_meta')))
            ->andReturn($extensionMetaStatement);

        // seedInvoiceNoteSettings() and migrateInvoiceImmutabilitySetting() also run
        // unconditionally from applyCorePatches() - allow their check-then-write
        // bookkeeping without asserting on it here. fetchColumn() reports "missing"
        // so the migration takes its skip-INSERT path and the legacy-key deletes
        // run as no-ops.
        $seedStatement = Mockery::mock(PDOStatement::class);
        $seedStatement->shouldReceive('execute')->andReturnTrue();
        $seedStatement->shouldReceive('fetchColumn')->andReturn(false);
        $pdo->shouldReceive('prepare')
            ->with(Mockery::on(fn (string $sql): bool => str_starts_with($sql, 'SELECT value FROM setting') || str_starts_with($sql, 'INSERT INTO setting') || str_starts_with($sql, 'DELETE FROM setting')))
            ->andReturn($seedStatement);
        allowRetiredHookCleanupCalls($pdo);
        allowSeededModuleVersionSyncCalls($pdo);
        allowExtensionTypeMigrationCalls($pdo);
        allowProductCategoryPriorityHealProbe($pdo);

        $di = new Pimple\Container();
        $di['pdo'] = $pdo;
        $di['logger'] = new Tests\Helpers\TestLogger();

        $patcher = patcherWithoutJsonMigration();
        $patcher->setDi($di);

        $patcher->applyCorePatches(force: true);
    });
});

test('applyCorePatches migrates saved theme settings/presets in extension_meta on a non-MySQL driver', function (): void {
    withNonMysqlDbDriver(function (): void {
        // rel_id/meta_key rename runs once per theme (admin_default, then huraga), so each SQL
        // text is prepared twice - once per code pair, each with its own params.
        $settingsAdmin = Mockery::mock(PDOStatement::class);
        $settingsAdmin->expects('execute')->with(['new_code' => 'default/admin', 'old_code' => 'admin_default'])->andReturnTrue();
        $settingsClient = Mockery::mock(PDOStatement::class);
        $settingsClient->expects('execute')->with(['new_code' => 'default/client', 'old_code' => 'huraga'])->andReturnTrue();
        $presetAdmin = Mockery::mock(PDOStatement::class);
        $presetAdmin->expects('execute')->with(['new_code' => 'default/admin', 'old_code' => 'admin_default'])->andReturnTrue();
        $presetClient = Mockery::mock(PDOStatement::class);
        $presetClient->expects('execute')->with(['new_code' => 'default/client', 'old_code' => 'huraga'])->andReturnTrue();
        $otherStatement = Mockery::mock(PDOStatement::class);
        $otherStatement->shouldReceive('execute')->andReturnTrue();

        $pdo = Mockery::mock(PDO::class);
        $pdo->expects('prepare')
            ->with("UPDATE extension_meta SET rel_id = :new_code WHERE extension = 'mod_theme' AND rel_type = 'settings' AND rel_id = :old_code")
            ->twice()
            ->andReturn($settingsAdmin, $settingsClient);
        $pdo->expects('prepare')
            ->with("UPDATE extension_meta SET meta_key = :new_code WHERE extension = 'mod_theme' AND rel_type = 'preset' AND rel_id = 'current' AND meta_key = :old_code")
            ->twice()
            ->andReturn($presetAdmin, $presetClient);
        $pdo->shouldReceive('prepare')
            ->with(Mockery::on(fn (string $sql): bool => str_starts_with($sql, 'UPDATE setting')))
            ->andReturn($otherStatement);

        // seedInvoiceNoteSettings() and migrateInvoiceImmutabilitySetting() also run
        // unconditionally from applyCorePatches() - allow their check-then-write
        // bookkeeping without asserting on it here.
        $seedStatement = Mockery::mock(PDOStatement::class);
        $seedStatement->shouldReceive('execute')->andReturnTrue();
        $seedStatement->shouldReceive('fetchColumn')->andReturn(false);
        $pdo->shouldReceive('prepare')
            ->with(Mockery::on(fn (string $sql): bool => str_starts_with($sql, 'SELECT value FROM setting') || str_starts_with($sql, 'INSERT INTO setting') || str_starts_with($sql, 'DELETE FROM setting')))
            ->andReturn($seedStatement);
        allowRetiredHookCleanupCalls($pdo);
        allowSeededModuleVersionSyncCalls($pdo);
        allowExtensionTypeMigrationCalls($pdo);
        allowProductCategoryPriorityHealProbe($pdo);

        $di = new Pimple\Container();
        $di['pdo'] = $pdo;
        $di['logger'] = new Tests\Helpers\TestLogger();

        $patcher = patcherWithoutJsonMigration();
        $patcher->setDi($di);

        $patcher->applyCorePatches(force: true);
    });
});

test('applyCorePatches runs a portable schema sync instead of legacy patches on a non-MySQL driver', function (): void {
    withNonMysqlDbDriver(function (): void {
        $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $entityManager = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection);
        FOSSBilling\Core\Doctrine\SchemaInstaller::createSchema($entityManager);

        // Simulate a PostgreSQL/SQLite install that predates a table current entity metadata
        // knows about - the same situation a real upgrade would hit. `currency` is a core-module
        // table (see ModuleEntityScope), so it's always in scope for the ambient sync below,
        // unlike an extension's own table - see the gating tests further down.
        $connection->executeStatement('DROP TABLE currency');

        $pdo = mockPdoAllowingThemeMigrationCalls();

        $di = new Pimple\Container();
        $di['pdo'] = $pdo;
        $di['em'] = $entityManager;
        $di['logger'] = new Tests\Helpers\TestLogger();

        $patcher = patcherWithoutJsonMigration();
        $patcher->setDi($di);

        $patcher->applyCorePatches(force: true);

        expect($connection->createSchemaManager()->tablesExist(['currency']))->toBeTrue();
    });
});

test('non-MySQL upgrades copy legacy groups after creating the membership table', function (): void {
    withNonMysqlDbDriver(function (): void {
        $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $entityManager = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection);
        FOSSBilling\Core\Doctrine\SchemaInstaller::createSchema($entityManager);
        $connection->executeStatement('DROP TABLE client_group_members');
        $connection->executeStatement('ALTER TABLE client ADD COLUMN client_group_id BIGINT DEFAULT NULL');
        $connection->executeStatement("INSERT INTO client_group (id, title) VALUES (7, 'Legacy')");
        $connection->executeStatement('INSERT INTO client (id, client_group_id) VALUES (1, 7), (2, 99), (3, NULL)');

        $di = new Pimple\Container();
        $di['pdo'] = mockPdoAllowingThemeMigrationCalls();
        $di['em'] = $entityManager;
        $di['logger'] = new Tests\Helpers\TestLogger();
        $patcher = patcherWithoutJsonMigration();
        $patcher->setDi($di);
        $patcher->applyCorePatches(force: true);

        expect($connection->fetchAllAssociative('SELECT client_id, client_group_id FROM client_group_members'))
            ->toBe([['client_id' => 1, 'client_group_id' => 7]])
            ->and($entityManager->find(Box\Mod\Client\Entity\Client::class, 1)->getGroupIds())->toBe([7]);

        // The retained legacy column must not undo deliberate membership removal.
        $connection->executeStatement('DELETE FROM client_group_members');
        $patcher->applyCorePatches(force: true);
        expect($connection->fetchOne('SELECT COUNT(*) FROM client_group_members'))->toBe(0)
            ->and($connection->fetchOne('SELECT client_group_id FROM client WHERE id = 1'))->toBe(7);
    });
});

test('client group migration rolls back and retries without duplicating memberships', function (): void {
    $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $connection->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, client_group_id BIGINT)');
    $connection->executeStatement('CREATE TABLE client_group (id INTEGER PRIMARY KEY)');
    $connection->executeStatement('CREATE TABLE client_group_members (client_id BIGINT, client_group_id BIGINT, UNIQUE (client_id, client_group_id))');
    $connection->executeStatement('CREATE TABLE setting (param TEXT UNIQUE, value TEXT, public INTEGER, created_at TEXT, updated_at TEXT)');
    $connection->executeStatement('INSERT INTO client_group VALUES (7), (8)');
    $connection->executeStatement('INSERT INTO client VALUES (1, 7), (2, 8)');
    $connection->executeStatement('INSERT INTO client_group_members VALUES (1, 7), (1, 8)');
    $connection->executeStatement("CREATE TRIGGER fail_marker BEFORE INSERT ON setting BEGIN SELECT RAISE(ABORT, 'marker failure'); END");

    $patcher = new Patcher();
    $migrate = (new ReflectionMethod($patcher, 'migrateClientGroupMemberships'))->getClosure($patcher);
    expect(fn () => $migrate($connection))->toThrow('marker failure');
    expect($connection->fetchOne('SELECT COUNT(*) FROM client_group_members'))->toBe(2)
        ->and($connection->fetchOne('SELECT COUNT(*) FROM setting'))->toBe(0);

    $connection->executeStatement('DROP TRIGGER fail_marker');
    $migrate($connection);
    expect($connection->fetchAllAssociative('SELECT client_id, client_group_id FROM client_group_members ORDER BY client_id, client_group_id'))
        ->toBe([
            ['client_id' => 1, 'client_group_id' => 7],
            ['client_id' => 1, 'client_group_id' => 8],
            ['client_id' => 2, 'client_group_id' => 8],
        ])
        ->and($connection->fetchOne('SELECT value FROM setting WHERE param = :param', ['param' => 'client_group_memberships_migrated']))->toBe('1');
});

test('applyCorePatches also runs a portable schema sync after legacy patches on a MySQL driver', function (): void {
    withMysqlDbDriver(function (): void {
        $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $entityManager = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection);
        FOSSBilling\Core\Doctrine\SchemaInstaller::createSchema($entityManager);
        $connection->executeStatement('DROP TABLE currency');

        // The legacy patch loop still needs a patch level to compare against - report the latest
        // one so getPatches() finds nothing pending and the loop body never runs. That isolates
        // this test to proving the sync step runs afterward, not re-testing the patches themselves.
        // A bare mock (not mockPdoAllowingThemeMigrationCalls(), whose matchers would shadow it)
        // answers every prepare with the same stub: fetchColumn() always reports the patch level
        // (truthy), so the unconditional seedInvoiceNoteSettings() skips its inserts and
        // storeSchemaMetadataHash() takes its UPDATE branch - all harmless here.
        $latestPatchLevel = (new Patcher())->latestPatchLevel();
        $statement = Mockery::mock(PDOStatement::class);
        $statement->shouldReceive('execute')->andReturn(true);
        $statement->shouldReceive('fetchColumn')->andReturn((string) $latestPatchLevel);
        // The portable category priority heal probes SHOW COLUMNS on the MySQL
        // path; the em schema above already has the column, so report it here
        // too and let the heal no-op.
        $statement->shouldReceive('fetchAll')->andReturn([['Field' => 'priority']]);

        $pdo = Mockery::mock(PDO::class);
        $pdo->shouldReceive('prepare')->andReturn($statement);

        $di = new Pimple\Container();
        $di['pdo'] = $pdo;
        $di['em'] = $entityManager;
        $di['logger'] = new Tests\Helpers\TestLogger();

        $patcher = patcherWithoutJsonMigration();
        $patcher->setDi($di);

        $patcher->applyCorePatches(force: true);

        expect($connection->createSchemaManager()->tablesExist(['currency']))->toBeTrue();
    });
});

/*
 * Regression coverage for the gating ModuleEntityScope adds: the ambient sync above must not undo
 * SchemaInstaller's fresh-install gating by unconditionally recreating an inactive extension's
 * table on every request, as if it had been activated.
 */
test('applyCorePatches never recreates an inactive extension\'s table via the ambient schema sync', function (): void {
    withNonMysqlDbDriver(function (): void {
        $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $entityManager = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection);
        FOSSBilling\Core\Doctrine\SchemaInstaller::createSchema($entityManager);

        // custompages is neither a core module nor one of content.sql's default-active
        // extensions, so a fresh install never creates its table - nothing here to "predate".
        expect($connection->createSchemaManager()->tablesExist(['custom_pages']))->toBeFalse();

        $pdo = mockPdoAllowingThemeMigrationCalls();
        $pdo->shouldNotReceive('query');

        $di = new Pimple\Container();
        $di['pdo'] = $pdo;
        $di['em'] = $entityManager;
        $di['logger'] = new Tests\Helpers\TestLogger();

        $patcher = patcherWithoutJsonMigration();
        $patcher->setDi($di);

        $patcher->applyCorePatches(force: true);

        expect($connection->createSchemaManager()->tablesExist(['custom_pages']))->toBeFalse();
    });
});

test('applyCorePatches does resync an extension\'s table once it is marked installed', function (): void {
    withNonMysqlDbDriver(function (): void {
        $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $entityManager = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection);
        FOSSBilling\Core\Doctrine\SchemaInstaller::createSchema($entityManager);

        // Simulate the module having been activated (its own install() hook already ran once,
        // creating its table) and then predating a later metadata change - the same situation
        // a currently-installed extension's table missing a new column would hit.
        FOSSBilling\Core\Doctrine\SchemaSynchronizer::syncEntities($entityManager, [Box\Mod\Custompages\Entity\CustomPage::class]);
        $connection->executeStatement("INSERT INTO extension (type, name, status, version) VALUES ('module', 'custompages', 'installed', '1.0.0')");
        $connection->executeStatement('DROP TABLE custom_pages');

        $pdo = mockPdoAllowingThemeMigrationCalls();
        $pdo->shouldNotReceive('query');

        $di = new Pimple\Container();
        $di['pdo'] = $pdo;
        $di['em'] = $entityManager;
        $di['logger'] = new Tests\Helpers\TestLogger();

        $patcher = patcherWithoutJsonMigration();
        $patcher->setDi($di);

        $patcher->applyCorePatches(force: true);

        expect($connection->createSchemaManager()->tablesExist(['custom_pages']))->toBeTrue();
    });
});

test('a portable settings connection failure stops the upgrade without retrying over PDO', function (): void {
    withNonMysqlDbDriver(function (): void {
        $connection = Doctrine\DBAL\DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'path' => '/definitely-not-a-real-directory-987654321/db.sqlite',
        ]);
        $pdo = Mockery::mock(PDO::class);
        $pdo->shouldNotReceive('prepare');
        $patcher = new Patcher();
        $patcher->setDi(new Pimple\Container([
            'em' => FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection),
            'pdo' => $pdo,
        ]));

        expect(fn () => $patcher->applyCorePatches(force: true))->toThrow(Doctrine\DBAL\Exception\ConnectionException::class);
    });
});

test('availablePatches reports 0 on a non-MySQL driver regardless of the last_patch value', function (): void {
    withNonMysqlDbDriver(function (): void {
        $pdo = Mockery::mock(PDO::class);
        $pdo->shouldNotReceive('prepare');
        $pdo->shouldNotReceive('query');

        $di = new Pimple\Container();
        $di['pdo'] = $pdo;

        $patcher = new Patcher();
        $patcher->setDi($di);

        expect($patcher->availablePatches())->toBe(0);
    });
});

test('patch status reports the database level against the code level on a MySQL driver', function (): void {
    withMysqlDbDriver(function (): void {
        $statement = Mockery::mock(PDOStatement::class);
        $statement->shouldReceive('execute')->andReturnTrue();
        $statement->shouldReceive('fetchColumn')->andReturn('120');

        $pdo = Mockery::mock(PDO::class);
        $pdo->shouldReceive('prepare')->andReturn($statement);

        $di = new Pimple\Container();
        $di['pdo'] = $pdo;

        $patcher = new Patcher();
        $patcher->setDi($di);

        $expectedPending = count((new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 120));

        expect($patcher->patchStatus())->toBe([
            'current' => 120,
            'latest' => $patcher->latestPatchLevel(),
            'pending' => $expectedPending,
        ])->and($expectedPending)->toBeGreaterThan(0);
    });
});

test('patch status reports unknown levels on a non-MySQL driver without touching the database', function (): void {
    withNonMysqlDbDriver(function (): void {
        $pdo = Mockery::mock(PDO::class);
        $pdo->shouldNotReceive('prepare');
        $pdo->shouldNotReceive('query');

        $di = new Pimple\Container();
        $di['pdo'] = $pdo;

        $patcher = new Patcher();
        $patcher->setDi($di);

        expect($patcher->patchStatus())->toBe([
            'current' => null,
            'latest' => $patcher->latestPatchLevel(),
            'pending' => null,
        ]);
    });
});

test('patch status reports unknown levels when the database cannot be read', function (): void {
    withMysqlDbDriver(function (): void {
        $pdo = Mockery::mock(PDO::class);
        $pdo->shouldReceive('prepare')->andThrow(new Exception('database unreachable'));

        $di = new Pimple\Container();
        $di['pdo'] = $pdo;

        $patcher = new Patcher();
        $patcher->setDi($di);

        expect($patcher->patchStatus()['pending'])->toBeNull();
    });
});

test('legacy entity decode patch follows the theme package layout patch', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 115);

    expect($patches)->toHaveKey(116)
        ->and($patches[116][0])->toBeInstanceOf(FOSSBilling\Core\Update\Patch\Patch116::class)
        ->and($patches[116][1])->toBe('apply');
});

test('legacy entity decode repair restores raw invoice and notification values', function (): void {
    // Regression test for issue #4305. Uses real SQLite to prove the repair is
    // portable SQL. patch116 runs exactly once per install, so rows written
    // raw afterwards are never scanned.
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE invoice (id INTEGER PRIMARY KEY, seller_company TEXT, seller_company_vat TEXT, seller_company_number TEXT, seller_address TEXT, seller_phone TEXT, seller_email TEXT)');
    $pdo->exec("INSERT INTO invoice (seller_company, seller_company_vat, seller_company_number, seller_address, seller_phone, seller_email) VALUES ('A &amp; B Ltd', 'GB&amp;123', NULL, '5 &lt;Main&gt; St', 'O&#039;Brien', 'a&amp;b@example.com')");
    $pdo->exec("INSERT INTO invoice (seller_company) VALUES ('Plain Company')");
    $pdo->exec('CREATE TABLE extension_meta (id INTEGER PRIMARY KEY, extension TEXT, rel_type TEXT, rel_id TEXT, meta_key TEXT, meta_value TEXT)');
    $pdo->exec("INSERT INTO extension_meta (extension, rel_type, rel_id, meta_key, meta_value) VALUES ('mod_notification', 'staff', '1', 'message', 'Call A &amp; B about the invoice')");
    $pdo->exec("INSERT INTO extension_meta (extension, rel_type, rel_id, meta_key, meta_value) VALUES ('mod_notification', 'staff', '1', 'message', 'Plain note')");

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    // Invoke the repair directly: patch116's setPatchLevel() bookkeeping is
    // MySQL-only SQL (`ON DUPLICATE KEY UPDATE`), so the data assertions run
    // here while the mocked rollback test below covers the patch wiring.
    $repairPatch = new FOSSBilling\Core\Update\Patch\Patch116();
    $repair = new ReflectionMethod($repairPatch, 'decodeLegacyServiceEscapedEntities');

    $repair->invoke($repairPatch, $patcher);

    $invoice = $pdo->query('SELECT * FROM invoice WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
    expect($invoice['seller_company'])->toBe('A & B Ltd')
        ->and($invoice['seller_company_vat'])->toBe('GB&123')
        ->and($invoice['seller_company_number'])->toBeNull()
        ->and($invoice['seller_address'])->toBe('5 <Main> St')
        ->and($invoice['seller_phone'])->toBe("O'Brien")
        ->and($invoice['seller_email'])->toBe('a&b@example.com');

    $plain = $pdo->query('SELECT seller_company FROM invoice WHERE id = 2')->fetchColumn();
    expect($plain)->toBe('Plain Company');

    $note = $pdo->query("SELECT meta_value FROM extension_meta WHERE meta_key = 'message' AND id = 1")->fetchColumn();
    expect($note)->toBe('Call A & B about the invoice');

    $plainNote = $pdo->query("SELECT meta_value FROM extension_meta WHERE meta_key = 'message' AND id = 2")->fetchColumn();
    expect($plainNote)->toBe('Plain note');

    // Second run must change nothing.
    $repair->invoke($repairPatch, $patcher);

    expect($pdo->query('SELECT * FROM invoice WHERE id = 1')->fetch(PDO::FETCH_ASSOC))->toBe($invoice)
        ->and($pdo->query("SELECT meta_value FROM extension_meta WHERE meta_key = 'message' AND id = 1")->fetchColumn())->toBe('Call A & B about the invoice');
});

test('legacy entity decode patch rolls back row repairs when the patch level cannot be recorded', function (): void {
    // Without atomicity, rows committed before a failed setPatchLevel() would
    // be decoded a second time on retry. Mirrors the stock backfill rollback
    // test above.
    $selectInvoices = Mockery::mock(PDOStatement::class);
    $selectInvoices->expects('execute')->with([])->andReturnTrue();
    $selectInvoices->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['id' => 1, 'seller_company' => 'A &amp; B Ltd', 'seller_company_vat' => null, 'seller_company_number' => null, 'seller_address' => null, 'seller_phone' => null, 'seller_email' => null],
    ]);

    $updateInvoice = Mockery::mock(PDOStatement::class);
    $updateInvoice->expects('execute')->with(['seller_company' => 'A & B Ltd', 'id' => 1])->andReturnTrue();

    $selectNotes = Mockery::mock(PDOStatement::class);
    $selectNotes->expects('execute')->with([])->andReturnTrue();
    $selectNotes->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([]);

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('beginTransaction')->once()->andReturnTrue();
    $pdo->expects('rollBack')->once()->andReturnTrue();
    $pdo->shouldNotReceive('commit');
    $pdo->expects('prepare')
        ->with(Mockery::on(fn (string $sql): bool => str_starts_with($sql, 'SELECT id, seller_company')))
        ->andReturn($selectInvoices);
    $pdo->expects('prepare')
        ->with(Mockery::on(fn (string $sql): bool => str_starts_with($sql, 'UPDATE invoice SET')))
        ->andReturn($updateInvoice);
    $pdo->expects('prepare')
        ->with(Mockery::on(fn (string $sql): bool => str_starts_with($sql, 'SELECT id, meta_value')))
        ->andReturn($selectNotes);
    $settingExists = Mockery::mock(PDOStatement::class);
    $settingExists->expects('execute')->with(['param' => 'last_patch'])->andReturnTrue();
    $settingExists->expects('fetchColumn')->andReturnFalse();
    $pdo->expects('prepare')
        ->with('SELECT 1 FROM setting WHERE param = :param LIMIT 1')
        ->andReturn($settingExists);
    $pdo->expects('prepare')
        ->with(Mockery::on(fn (string $sql): bool => str_starts_with($sql, 'INSERT INTO setting')))
        ->andThrow(new RuntimeException('level write failed'));

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $patcher = new Patcher();
    $patcher->setDi($di);

    expect(fn (): mixed => (new FOSSBilling\Core\Update\Patch\Patch116())->apply($patcher))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class, 'There was an error while applying database patches');
});

test('news post description patch follows the session schema patch', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 116);

    expect($patches)->toHaveKey(117)
        ->and($patches[117][0])->toBeInstanceOf(FOSSBilling\Core\Update\Patch\Patch117::class)
        ->and($patches[117][1])->toBe('apply');
});

test('news post description patch adds the column for existing installs', function (): void {
    $columns = Mockery::mock(PDOStatement::class);
    $columns->expects('execute')->with([])->andReturnTrue();
    $columns->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([]);

    $addColumn = Mockery::mock(PDOStatement::class);
    $addColumn->expects('execute')->with([])->andReturnTrue();

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')->with('SHOW COLUMNS FROM `post`')->andReturn($columns);
    $pdo->expects('prepare')
        ->with('ALTER TABLE `post` ADD COLUMN `description` TEXT DEFAULT NULL AFTER `title`')
        ->andReturn($addColumn);

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch117())->apply($patcher);
});

test('news post description patch is a no-op when the column already exists', function (): void {
    $columns = Mockery::mock(PDOStatement::class);
    $columns->expects('execute')->with([])->andReturnTrue();
    $columns->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([['Field' => 'description']]);

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')->with('SHOW COLUMNS FROM `post`')->andReturn($columns);
    $pdo->shouldNotReceive('prepare')->with('ALTER TABLE `post` ADD COLUMN `description` TEXT DEFAULT NULL AFTER `title`');

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch117())->apply($patcher);
});

test('credit and debit note patch follows the news post description patch', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 118);

    expect($patches)->toHaveKey(119)
        ->and($patches[119][0])->toBeInstanceOf(FOSSBilling\Core\Update\Patch\Patch119::class)
        ->and($patches[119][1])->toBe('apply');
});

test('credit and debit note patch adds the missing columns and indexes for existing installs', function (): void {
    // Regression test for https://github.com/FOSSBilling/FOSSBilling/issues/4392: the
    // credit/debit-note releases added entity columns with no MySQL patch, so installs that
    // never ran the ambient schema sync crash on invoice listings with "Unknown column
    // 'credit_note_for_invoice_id'".
    $invoiceColumnsA = Mockery::mock(PDOStatement::class);
    $invoiceColumnsA->expects('execute')->with([])->andReturnTrue();
    $invoiceColumnsA->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([]);

    $invoiceColumnsB = Mockery::mock(PDOStatement::class);
    $invoiceColumnsB->expects('execute')->with([])->andReturnTrue();
    $invoiceColumnsB->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([]);

    $invoiceIndexesA = Mockery::mock(PDOStatement::class);
    $invoiceIndexesA->expects('execute')->with([])->andReturnTrue();
    $invoiceIndexesA->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([]);

    $invoiceIndexesB = Mockery::mock(PDOStatement::class);
    $invoiceIndexesB->expects('execute')->with([])->andReturnTrue();
    $invoiceIndexesB->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([]);

    $itemColumns = Mockery::mock(PDOStatement::class);
    $itemColumns->expects('execute')->with([])->andReturnTrue();
    $itemColumns->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([]);

    $addCreditColumn = Mockery::mock(PDOStatement::class);
    $addCreditColumn->expects('execute')->with([])->andReturnTrue();
    $addCreditIndex = Mockery::mock(PDOStatement::class);
    $addCreditIndex->expects('execute')->with([])->andReturnTrue();
    $addDebitColumn = Mockery::mock(PDOStatement::class);
    $addDebitColumn->expects('execute')->with([])->andReturnTrue();
    $addDebitIndex = Mockery::mock(PDOStatement::class);
    $addDebitIndex->expects('execute')->with([])->andReturnTrue();
    $addRefundedItemColumn = Mockery::mock(PDOStatement::class);
    $addRefundedItemColumn->expects('execute')->with([])->andReturnTrue();

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')->with('SHOW COLUMNS FROM `invoice`')->twice()->andReturn($invoiceColumnsA, $invoiceColumnsB);
    $pdo->expects('prepare')->with('SHOW INDEX FROM `invoice`')->twice()->andReturn($invoiceIndexesA, $invoiceIndexesB);
    $pdo->expects('prepare')->with('SHOW COLUMNS FROM `invoice_item`')->once()->andReturn($itemColumns);
    $pdo->expects('prepare')
        ->with('ALTER TABLE `invoice` ADD COLUMN `credit_note_for_invoice_id` bigint(20) DEFAULT NULL AFTER `status`')
        ->andReturn($addCreditColumn);
    $pdo->expects('prepare')
        ->with('ALTER TABLE `invoice` ADD INDEX `invoice_credit_note_for_idx` (`credit_note_for_invoice_id`)')
        ->andReturn($addCreditIndex);
    $pdo->expects('prepare')
        ->with('ALTER TABLE `invoice` ADD COLUMN `debit_note_for_invoice_id` bigint(20) DEFAULT NULL AFTER `credit_note_for_invoice_id`')
        ->andReturn($addDebitColumn);
    $pdo->expects('prepare')
        ->with('ALTER TABLE `invoice` ADD INDEX `invoice_debit_note_for_idx` (`debit_note_for_invoice_id`)')
        ->andReturn($addDebitIndex);
    $pdo->expects('prepare')
        ->with('ALTER TABLE `invoice_item` ADD COLUMN `refunded_item_id` bigint(20) DEFAULT NULL AFTER `rel_id`')
        ->andReturn($addRefundedItemColumn);

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch119())->apply($patcher);
});

test('credit and debit note patch is a no-op when the columns and indexes already exist', function (): void {
    $invoiceColumnsA = Mockery::mock(PDOStatement::class);
    $invoiceColumnsA->expects('execute')->with([])->andReturnTrue();
    $invoiceColumnsA->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['Field' => 'credit_note_for_invoice_id'],
        ['Field' => 'debit_note_for_invoice_id'],
    ]);

    $invoiceColumnsB = Mockery::mock(PDOStatement::class);
    $invoiceColumnsB->expects('execute')->with([])->andReturnTrue();
    $invoiceColumnsB->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['Field' => 'credit_note_for_invoice_id'],
        ['Field' => 'debit_note_for_invoice_id'],
    ]);

    $invoiceIndexesA = Mockery::mock(PDOStatement::class);
    $invoiceIndexesA->expects('execute')->with([])->andReturnTrue();
    $invoiceIndexesA->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['Key_name' => 'invoice_credit_note_for_idx'],
        ['Key_name' => 'invoice_debit_note_for_idx'],
    ]);

    $invoiceIndexesB = Mockery::mock(PDOStatement::class);
    $invoiceIndexesB->expects('execute')->with([])->andReturnTrue();
    $invoiceIndexesB->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['Key_name' => 'invoice_credit_note_for_idx'],
        ['Key_name' => 'invoice_debit_note_for_idx'],
    ]);

    $itemColumns = Mockery::mock(PDOStatement::class);
    $itemColumns->expects('execute')->with([])->andReturnTrue();
    $itemColumns->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([['Field' => 'refunded_item_id']]);

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')->with('SHOW COLUMNS FROM `invoice`')->twice()->andReturn($invoiceColumnsA, $invoiceColumnsB);
    $pdo->expects('prepare')->with('SHOW INDEX FROM `invoice`')->twice()->andReturn($invoiceIndexesA, $invoiceIndexesB);
    $pdo->expects('prepare')->with('SHOW COLUMNS FROM `invoice_item`')->once()->andReturn($itemColumns);
    $pdo->shouldNotReceive('prepare')->with(Mockery::on(fn (string $sql): bool => str_starts_with($sql, 'ALTER TABLE')));

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch119())->apply($patcher);
});

test('invoice note settings seeding inserts missing rows without touching customized values', function (): void {
    $selectSeries = Mockery::mock(PDOStatement::class);
    $selectSeries->expects('execute')->with(['param' => 'invoice_dn_series'])->andReturnTrue();
    $selectSeries->expects('fetchColumn')->andReturn(false);

    $selectNumber = Mockery::mock(PDOStatement::class);
    $selectNumber->expects('execute')->with(['param' => 'invoice_dn_starting_number'])->andReturnTrue();
    $selectNumber->expects('fetchColumn')->andReturn('5');

    $insert = Mockery::mock(PDOStatement::class);
    $insert->expects('execute')->with(Mockery::on(function (array $params): bool {
        expect($params['param'])->toBe('invoice_dn_series')
            ->and($params['value'])->toBe('DN-');

        return true;
    }))->andReturnTrue();

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')
        ->with('SELECT value FROM setting WHERE param = :param')
        ->twice()
        ->andReturn($selectSeries, $selectNumber);
    $pdo->expects('prepare')
        ->with('INSERT INTO setting (param, value, public, created_at, updated_at) VALUES (:param, :value, FALSE, :created_at, :updated_at)')
        ->once()
        ->andReturn($insert);

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new ReflectionMethod($patcher, 'seedInvoiceNoteSettings'))->invoke($patcher);
});

test('ensureSchemaInSync does nothing without an entity manager', function (): void {
    $pdo = Mockery::mock(PDO::class);
    $pdo->shouldNotReceive('prepare');

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $patcher = new Patcher();
    $patcher->setDi($di);

    expect($patcher->ensureSchemaInSync())->toBeFalse();
});

test('ensureSchemaInSync logs, rather than throws, when the database is unreachable', function (): void {
    $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $entityManager = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection);

    $pdo = Mockery::mock(PDO::class);
    $pdo->shouldReceive('prepare')->andThrow(new RuntimeException('connection refused'));

    $logger = new Tests\Helpers\TestLogger();
    $di = new Pimple\Container();
    $di['pdo'] = $pdo;
    $di['em'] = $entityManager;
    $di['logger'] = $logger;

    $patcher = new Patcher();
    $patcher->setDi($di);

    expect($patcher->ensureSchemaInSync())->toBeFalse();

    $errorCalls = array_values(array_filter($logger->calls, static fn (array $call): bool => $call['method'] === 'error'));
    expect($errorCalls)->not->toBe([])
        ->and($errorCalls[0]['params'][0])->toContain('Ambient schema sync failed');
});

test('isSchemaOutOfSync reports no drift without an entity manager or database', function (): void {
    $pdo = Mockery::mock(PDO::class);
    $pdo->shouldNotReceive('prepare');

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $patcher = new Patcher();
    $patcher->setDi($di);

    expect($patcher->isSchemaOutOfSync())->toBeFalse();

    $unreachable = Mockery::mock(PDO::class);
    $unreachable->shouldReceive('prepare')->andThrow(new RuntimeException('connection refused'));

    $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $brokenDi = new Pimple\Container();
    $brokenDi['pdo'] = $unreachable;
    $brokenDi['em'] = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection);
    $brokenDi['logger'] = new Tests\Helpers\TestLogger();

    $brokenPatcher = new Patcher();
    $brokenPatcher->setDi($brokenDi);

    // Best-effort check: an unreadable database reports "in sync" rather than throwing, so the
    // per-request call outside the finalization lock stays cheap and silent.
    expect($brokenPatcher->isSchemaOutOfSync())->toBeFalse();
});

test('ensureSchemaInSync backs off after a failed attempt until the cooldown ends', function (): void {
    $dbFile = Path::join(sys_get_temp_dir(), 'fossbilling-schema-cooldown-' . bin2hex(random_bytes(8)) . '.sqlite');

    try {
        $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $dbFile]);
        $entityManager = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection);
        FOSSBilling\Core\Doctrine\SchemaInstaller::createSchema($entityManager);

        $connection->executeStatement('DROP INDEX invoice_credit_note_for_idx');
        $connection->executeStatement('ALTER TABLE invoice DROP COLUMN credit_note_for_invoice_id');

        $columnNames = static fn (): array => array_column(
            $connection->fetchAllAssociative('PRAGMA table_info(invoice)'),
            'name'
        );

        $pdo = new PDO('sqlite:' . $dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $di = new Pimple\Container();
        $di['pdo'] = $pdo;
        $di['em'] = $entityManager;
        $di['logger'] = new Tests\Helpers\TestLogger();

        $patcher = new Patcher();
        $patcher->setDi($di);

        expect($patcher->isSchemaOutOfSync())->toBeTrue();

        // A failed attempt for the current hash suppresses retries: no sync runs, so the column
        // stays missing instead of redoing full introspection on every request. The out-of-lock
        // check reports "in sync" too, so the finalization lock isn't taken for no work.
        $currentHash = FOSSBilling\Core\Doctrine\EntityManagerFactory::entityDefinitionsHash();
        (new ReflectionMethod($patcher, 'recordFailedSyncAttempt'))->invoke($patcher, $currentHash);

        expect($patcher->isSchemaOutOfSync())->toBeFalse();
        expect($patcher->ensureSchemaInSync())->toBeFalse()
            ->and($columnNames())->not->toContain('credit_note_for_invoice_id');

        // Status reporting ignores the cooldown so the drift stays visible
        // while retries back off.
        expect($patcher->isSchemaOutOfSyncIgnoringCooldown())->toBeTrue();

        // Once the cooldown expires the same hash retries and the sync completes.
        $pdo->exec("UPDATE setting SET updated_at = '2000-01-01 00:00:00' WHERE param = 'schema_metadata_hash_failed'");

        expect($patcher->isSchemaOutOfSync())->toBeTrue();
        expect($patcher->ensureSchemaInSync())->toBeTrue()
            ->and($columnNames())->toContain('credit_note_for_invoice_id')
            ->and($patcher->isSchemaOutOfSyncIgnoringCooldown())->toBeFalse();
    } finally {
        (new Filesystem())->remove($dbFile);
    }
});

test('lastSchemaSyncFailure reports the recorded failed attempt for diagnostics', function (): void {
    $dbFile = Path::join(sys_get_temp_dir(), 'fossbilling-schema-failure-' . bin2hex(random_bytes(8)) . '.sqlite');

    try {
        $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $dbFile]);
        $entityManager = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection);
        FOSSBilling\Core\Doctrine\SchemaInstaller::createSchema($entityManager);

        $pdo = new PDO('sqlite:' . $dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $di = new Pimple\Container();
        $di['pdo'] = $pdo;
        $di['em'] = $entityManager;
        $di['logger'] = new Tests\Helpers\TestLogger();

        $patcher = new Patcher();
        $patcher->setDi($di);

        expect($patcher->lastSchemaSyncFailure())->toBeNull();

        $currentHash = FOSSBilling\Core\Doctrine\EntityManagerFactory::entityDefinitionsHash();
        (new ReflectionMethod($patcher, 'recordFailedSyncAttempt'))->invoke($patcher, $currentHash);

        $failure = $patcher->lastSchemaSyncFailure();
        expect($failure)->toBeArray()
            ->and($failure['hash'])->toBe($currentHash)
            ->and($failure['attempted_at'])->toBeString();
    } finally {
        (new Filesystem())->remove($dbFile);
    }
});

test('ensureSchemaInSync restores note columns missing from an older schema, then goes quiet', function (): void {
    // End-to-end upgrade path for https://github.com/FOSSBilling/FOSSBilling/issues/4392:
    // current entity metadata against a live schema predating the credit/debit-note releases.
    // A file-backed SQLite database is shared between the legacy PDO service (hash + settings
    // bookkeeping) and the Doctrine connection (schema sync), like production shares MySQL.
    $dbFile = Path::join(sys_get_temp_dir(), 'fossbilling-schema-sync-' . bin2hex(random_bytes(8)) . '.sqlite');

    try {
        $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $dbFile]);
        $entityManager = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection);
        FOSSBilling\Core\Doctrine\SchemaInstaller::createSchema($entityManager);

        $connection->executeStatement('DROP INDEX invoice_credit_note_for_idx');
        $connection->executeStatement('DROP INDEX invoice_debit_note_for_idx');
        $connection->executeStatement('ALTER TABLE invoice DROP COLUMN credit_note_for_invoice_id');
        $connection->executeStatement('ALTER TABLE invoice DROP COLUMN debit_note_for_invoice_id');
        $connection->executeStatement('ALTER TABLE invoice_item DROP COLUMN refunded_item_id');

        $columnNames = static fn (string $table): array => array_column(
            $connection->fetchAllAssociative("PRAGMA table_info({$table})"),
            'name'
        );
        expect($columnNames('invoice'))->not->toContain('credit_note_for_invoice_id');

        $pdo = new PDO('sqlite:' . $dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $di = new Pimple\Container();
        $di['pdo'] = $pdo;
        $di['em'] = $entityManager;
        $di['logger'] = new Tests\Helpers\TestLogger();

        $patcher = new Patcher();
        $patcher->setDi($di);

        expect($patcher->ensureSchemaInSync())->toBeTrue()
            ->and($columnNames('invoice'))->toContain('credit_note_for_invoice_id', 'debit_note_for_invoice_id')
            ->and($columnNames('invoice_item'))->toContain('refunded_item_id');

        // Debit-note settings rows an upgrade would otherwise never receive.
        expect($pdo->query("SELECT value FROM setting WHERE param = 'invoice_dn_series'")->fetchColumn())->toBe('DN-')
            ->and($pdo->query("SELECT value FROM setting WHERE param = 'invoice_dn_starting_number'")->fetchColumn())->toBe('1');

        // The recorded hash now matches, so the next request is a single-SELECT no-op.
        expect($patcher->ensureSchemaInSync())->toBeFalse();
    } finally {
        (new Filesystem())->remove($dbFile);
    }
});

test('ensureSchemaInSync renames the issue flag on a code-only deploy instead of duplicating it', function (): void {
    // A code-only deploy (no version bump) never runs the version-gated
    // patch121, so the drift healer must rename approved to issued itself -
    // the additive sync alone would add an empty issued column next to the
    // data-bearing approved one (or leave queries crashing on it).
    withNonMysqlDbDriver(function (): void {
        $dbFile = Path::join(sys_get_temp_dir(), 'fossbilling-schema-sync-rename-' . bin2hex(random_bytes(8)) . '.sqlite');

        try {
            $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $dbFile]);
            $entityManager = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection);
            FOSSBilling\Core\Doctrine\SchemaInstaller::createSchema($entityManager);

            // Rewind the invoice table to its pre-rename shape with live data.
            $connection->executeStatement('DROP INDEX invoice_status_issued_due_at_idx');
            $connection->executeStatement('ALTER TABLE invoice RENAME COLUMN issued TO approved');
            $connection->executeStatement('CREATE INDEX invoice_status_approved_due_at_idx ON invoice (status, approved, due_at)');
            $connection->executeStatement("INSERT INTO invoice (status, approved) VALUES ('unpaid', 1)");

            $columnNames = static fn (): array => array_column(
                $connection->fetchAllAssociative('PRAGMA table_info(invoice)'),
                'name'
            );
            expect($columnNames())->toContain('approved');

            $pdo = new PDO('sqlite:' . $dbFile);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

            $di = new Pimple\Container();
            $di['pdo'] = $pdo;
            $di['em'] = $entityManager;
            $di['logger'] = new Tests\Helpers\TestLogger();

            $patcher = new Patcher();
            $patcher->setDi($di);

            expect($patcher->ensureSchemaInSync())->toBeTrue();
            expect($columnNames())->toContain('issued')
                ->and($columnNames())->not->toContain('approved')
                ->and((int) $pdo->query('SELECT issued FROM invoice')->fetchColumn())->toBe(1);

            $names = array_column($connection->fetchAllAssociative("SELECT name FROM pragma_index_list('invoice')"), 'name');
            expect($names)->toContain('invoice_status_issued_due_at_idx')
                ->and($names)->not->toContain('invoice_status_approved_due_at_idx');

            // The recorded hash now matches, so the next request is a single-SELECT no-op.
            expect($patcher->ensureSchemaInSync())->toBeFalse();
        } finally {
            (new Filesystem())->remove($dbFile);
        }
    });
});

test('ensureSchemaInSync drops the dead buyer country-code column on a code-only deploy', function (): void {
    // A code-only deploy never runs the version-gated patch122, so the drift
    // healer must drop buyer_phone_cc itself - the additive sync only ever
    // adds, so without this the unmapped column lingers forever.
    withNonMysqlDbDriver(function (): void {
        $dbFile = Path::join(sys_get_temp_dir(), 'fossbilling-schema-sync-drop-cc-' . bin2hex(random_bytes(8)) . '.sqlite');

        try {
            $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $dbFile]);
            $entityManager = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection);
            FOSSBilling\Core\Doctrine\SchemaInstaller::createSchema($entityManager);

            // Re-add the removed column as it exists on pre-cleanup installs.
            $connection->executeStatement('ALTER TABLE invoice ADD COLUMN buyer_phone_cc VARCHAR(255) DEFAULT NULL');

            $columnNames = static fn (): array => array_column(
                $connection->fetchAllAssociative('PRAGMA table_info(invoice)'),
                'name'
            );
            expect($columnNames())->toContain('buyer_phone_cc');

            $pdo = new PDO('sqlite:' . $dbFile);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

            $di = new Pimple\Container();
            $di['pdo'] = $pdo;
            $di['em'] = $entityManager;
            $di['logger'] = new Tests\Helpers\TestLogger();

            $patcher = new Patcher();
            $patcher->setDi($di);

            expect($patcher->ensureSchemaInSync())->toBeTrue();
            expect($columnNames())->not->toContain('buyer_phone_cc');

            // The recorded hash now matches, so the next request is a single-SELECT no-op.
            expect($patcher->ensureSchemaInSync())->toBeFalse();
        } finally {
            (new Filesystem())->remove($dbFile);
        }
    });
});

test('invoice reissue patch follows the credit and debit note patch', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 119);

    expect($patches)->toHaveKey(120)
        ->and($patches[120][0])->toBeInstanceOf(FOSSBilling\Core\Update\Patch\Patch120::class)
        ->and($patches[120][1])->toBe('apply');
});

test('invoice issued-rename patch follows the reissue patch', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 120);

    expect($patches)->toHaveKey(121)
        ->and($patches[121][0])->toBeInstanceOf(FOSSBilling\Core\Update\Patch\Patch121::class)
        ->and($patches[121][1])->toBe('apply');
});

test('invoice buyer-phone-cc removal patch follows the issued-rename patch', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 121);

    expect($patches)->toHaveKey(122)
        ->and($patches[122][0])->toBeInstanceOf(FOSSBilling\Core\Update\Patch\Patch122::class)
        ->and($patches[122][1])->toBe('apply');
});

test('invoice buyer-phone-cc removal patch drops the dead column', function (): void {
    $invoiceColumns = Mockery::mock(PDOStatement::class);
    $invoiceColumns->expects('execute')->with([])->andReturnTrue();
    $invoiceColumns->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([['Field' => 'buyer_phone_cc']]);

    $dropColumn = Mockery::mock(PDOStatement::class);
    $dropColumn->expects('execute')->with([])->andReturnTrue();

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')->with('SHOW COLUMNS FROM `invoice`')->andReturn($invoiceColumns);
    $pdo->expects('prepare')
        ->with('ALTER TABLE `invoice` DROP COLUMN `buyer_phone_cc`')
        ->andReturn($dropColumn);

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch122())->apply($patcher);
});

test('invoice buyer-phone-cc removal patch is a no-op once the column is gone', function (): void {
    $invoiceColumns = Mockery::mock(PDOStatement::class);
    $invoiceColumns->expects('execute')->with([])->andReturnTrue();
    $invoiceColumns->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([['Field' => 'buyer_phone']]);

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')->with('SHOW COLUMNS FROM `invoice`')->andReturn($invoiceColumns);

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch122())->apply($patcher);
});

test('invoice journal patch follows the buyer-phone-cc removal patch', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 122);

    expect($patches)->toHaveKey(123)
        ->and($patches[123][0])->toBeInstanceOf(FOSSBilling\Core\Update\Patch\Patch123::class)
        ->and($patches[123][1])->toBe('apply');
});

test('invoice journal patch creates the journal table for existing installs', function (): void {
    $tableCheck = Mockery::mock(PDOStatement::class);
    $tableCheck->expects('execute')->with(['table' => 'invoice_event'])->andReturnTrue();
    $tableCheck->expects('fetchColumn')->with()->andReturn(false);

    $createTable = Mockery::mock(PDOStatement::class);
    $createTable->expects('execute')->with([])->andReturnTrue();

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')
        ->with('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table LIMIT 1')
        ->andReturn($tableCheck);
    $pdo->expects('prepare')
        ->with("CREATE TABLE `invoice_event` (`id` bigint(20) NOT NULL AUTO_INCREMENT, `invoice_id` bigint(20) DEFAULT NULL, `type` varchar(50) NOT NULL DEFAULT 'updated', `admin_id` bigint(20) DEFAULT NULL, `client_id` bigint(20) DEFAULT NULL, `snapshot` JSON DEFAULT NULL, `created_at` datetime DEFAULT NULL, PRIMARY KEY (`id`), KEY `invoice_event_invoice_id_idx` (`invoice_id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci")
        ->andReturn($createTable);

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch123())->apply($patcher);
});

test('invoice journal patch is a no-op once the table exists', function (): void {
    $tableCheck = Mockery::mock(PDOStatement::class);
    $tableCheck->expects('execute')->with(['table' => 'invoice_event'])->andReturnTrue();
    $tableCheck->expects('fetchColumn')->with()->andReturn(1);

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')
        ->with('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table LIMIT 1')
        ->andReturn($tableCheck);

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch123())->apply($patcher);
});

test('invoice journal backfill patch follows the journal table patch', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 123);

    expect($patches)->toHaveKey(124)
        ->and($patches[124][0])->toBeInstanceOf(FOSSBilling\Core\Update\Patch\Patch124::class)
        ->and($patches[124][1])->toBe('apply');
});

test('invoice journal backfill writes one baseline entry per invoice missing from the journal', function (): void {
    withNonMysqlDbDriver(function (): void {
        $dbFile = Path::join(sys_get_temp_dir(), 'fossbilling-journal-backfill-' . bin2hex(random_bytes(8)) . '.sqlite');

        try {
            $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $dbFile]);
            $entityManager = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection);
            FOSSBilling\Core\Doctrine\SchemaInstaller::createSchema($entityManager);

            $now = date('Y-m-d H:i:s');
            $connection->executeStatement(
                "INSERT INTO invoice (status, issued, serie, nr, client_id, buyer_first_name, created_at) VALUES
                    ('unpaid', 0, 'FOSS', NULL, 5, NULL, :now),
                    ('paid', 1, 'FOSS', '7', 5, 'Ada', :now),
                    ('canceled', 1, 'FOSS', '8', NULL, NULL, :now)",
                ['now' => $now]
            );

            $pdo = new PDO('sqlite:' . $dbFile);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

            $di = new Pimple\Container();
            $di['pdo'] = $pdo;
            $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
            $em->shouldReceive('getConnection')->andReturn($connection);
            $di['em'] = $em;
            $di['logger'] = new Tests\Helpers\TestLogger();

            $patcher = new Patcher();
            $patcher->setDi($di);
            (new ReflectionMethod($patcher, 'backfillInvoiceJournal'))->invoke($patcher);

            $entries = $connection->fetchAllAssociative('SELECT invoice_id, type, client_id, snapshot FROM invoice_event ORDER BY invoice_id');
            expect($entries)->toHaveCount(3)
                ->and($entries[0]['type'])->toBe('created')
                ->and($entries[1]['type'])->toBe('paid')
                ->and($entries[2]['type'])->toBe('canceled');

            $paidSnapshot = json_decode((string) $entries[1]['snapshot'], true);
            expect($paidSnapshot['serie_nr'])->toBe('FOSS00007')
                ->and($paidSnapshot['buyer']['first_name'])->toBe('Ada')
                ->and($paidSnapshot['total'])->toBeNull();

            // Idempotent: a second run writes nothing more.
            (new ReflectionMethod($patcher, 'backfillInvoiceJournal'))->invoke($patcher);
            expect($connection->fetchOne('SELECT COUNT(*) FROM invoice_event'))->toBe(3);
        } finally {
            (new Filesystem())->remove($dbFile);
        }
    });
});

test('invoice item order_id backfill links order references and leaves other rows alone', function (): void {
    withNonMysqlDbDriver(function (): void {
        $dbFile = Path::join(sys_get_temp_dir(), 'fossbilling-orderid-backfill-' . bin2hex(random_bytes(8)) . '.sqlite');

        try {
            $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $dbFile]);
            $entityManager = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection);
            FOSSBilling\Core\Doctrine\SchemaInstaller::createSchema($entityManager);

            $connection->executeStatement("INSERT INTO invoice (id, status) VALUES (4, 'paid'), (5, 'unpaid')");
            $connection->executeStatement(
                "INSERT INTO invoice_item (invoice_id, type, task, status, unit, rel_id, order_id) VALUES
                    (1, 'order', 'renew', 'pending_payment', NULL, '10', NULL),
                    (1, 'order', 'renew', 'pending_payment', NULL, '{\"hook\":\"call\"}', NULL),
                    (1, 'custom', 'void', 'pending_payment', NULL, '19', NULL),
                    (2, 'custom', 'void', 'pending_payment', 'discount', '11', NULL),
                    (2, 'order', 'renew', 'pending_payment', NULL, '12', 99),
                    (3, 'order', 'renew', 'pending_payment', NULL, '7.5', NULL),
                    (3, 'order', 'renew', 'pending_payment', NULL, '07', NULL),
                    (4, 'order', 'renew', 'pending_setup', NULL, '007 ', NULL),
                    (5, 'order', 'renew', 'pending_payment', NULL, '007 ', NULL),
                    (4, 'order', 'renew', 'pending_setup', NULL, '7.5 ', NULL)"
            );

            $di = new Pimple\Container();
            $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
            $em->shouldReceive('getConnection')->andReturn($connection);
            $di['em'] = $em;
            $di['logger'] = new Tests\Helpers\TestLogger();

            $patcher = new Patcher();
            $patcher->setDi($di);
            $patcher->backfillInvoiceItemOrderIds();

            $rows = $connection->fetchAllAssociative('SELECT rel_id, order_id FROM invoice_item ORDER BY id');
            expect($rows)->toHaveCount(10)
                ->and($rows[0]['order_id'])->toBe(10)
                ->and($rows[1]['order_id'])->toBeNull()
                ->and($rows[2]['order_id'])->toBeNull()
                ->and($rows[3]['order_id'])->toBe(11)
                ->and($rows[4]['order_id'])->toBe(99)
                ->and($rows[5]['order_id'])->toBeNull()
                ->and($rows[6]['order_id'])->toBe(7)
                ->and($rows[7]['order_id'])->toBe(7)
                ->and($rows[8]['order_id'])->toBeNull()
                ->and($rows[9]['order_id'])->toBeNull();

            // Completion is recorded and the resume marker cleared.
            expect($connection->fetchOne("SELECT value FROM setting WHERE param = 'invoice_item_order_id_backfill_done'"))->toBe(Patcher::INVOICE_ITEM_ORDER_BACKFILL_RULE_VERSION)
                ->and($connection->fetchOne("SELECT value FROM setting WHERE param = 'invoice_item_order_backfill_last_id'"))->toBe(false);

            // Idempotent: a second run changes nothing.
            $patcher->backfillInvoiceItemOrderIds();
            expect(array_column($connection->fetchAllAssociative('SELECT order_id FROM invoice_item ORDER BY id'), 'order_id'))
                ->toEqual(array_column($rows, 'order_id'));
        } finally {
            (new Filesystem())->remove($dbFile);
        }
    });
});

test('invoice item order_id backfill pages bounded runs', function (): void {
    withNonMysqlDbDriver(function (): void {
        $dbFile = Path::join(sys_get_temp_dir(), 'fossbilling-orderid-pages-' . bin2hex(random_bytes(8)) . '.sqlite');

        try {
            $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $dbFile]);
            $entityManager = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection);
            FOSSBilling\Core\Doctrine\SchemaInstaller::createSchema($entityManager);

            for ($i = 1; $i <= 550; ++$i) {
                $connection->executeStatement(
                    "INSERT INTO invoice_item (invoice_id, type, task, status, rel_id) VALUES (1, 'order', 'renew', 'pending_payment', '{$i}')"
                );
            }

            $di = new Pimple\Container();
            $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
            $em->shouldReceive('getConnection')->andReturn($connection);
            $di['em'] = $em;
            $di['logger'] = new Tests\Helpers\TestLogger();

            $patcher = new Patcher();
            $patcher->setDi($di);
            $patcher->backfillInvoiceItemOrderIds(1);

            // First page done, resume marker stored, completion not yet recorded.
            expect((int) $connection->fetchOne('SELECT COUNT(*) FROM invoice_item WHERE order_id IS NOT NULL'))->toBe(500)
                ->and($connection->fetchOne('SELECT value FROM setting WHERE param = ?', ['invoice_item_order_backfill_last_id_v' . Patcher::INVOICE_ITEM_ORDER_BACKFILL_RULE_VERSION]))->toBe('500')
                ->and($connection->fetchOne("SELECT value FROM setting WHERE param = 'invoice_item_order_id_backfill_done'"))->toBe(false);

            $patcher->backfillInvoiceItemOrderIds();
            expect((int) $connection->fetchOne('SELECT COUNT(*) FROM invoice_item WHERE order_id IS NOT NULL'))->toBe(550)
                ->and($connection->fetchOne("SELECT value FROM setting WHERE param = 'invoice_item_order_id_backfill_done'"))->toBe(Patcher::INVOICE_ITEM_ORDER_BACKFILL_RULE_VERSION)
                ->and($connection->fetchOne('SELECT value FROM setting WHERE param = ?', ['invoice_item_order_backfill_last_id_v' . Patcher::INVOICE_ITEM_ORDER_BACKFILL_RULE_VERSION]))->toBe(false);
        } finally {
            (new Filesystem())->remove($dbFile);
        }
    });
});

test('invoice item order_id backfill converges past unresolvable rows across bounded runs', function (): void {
    withNonMysqlDbDriver(function (): void {
        $dbFile = Path::join(sys_get_temp_dir(), 'fossbilling-orderid-skips-' . bin2hex(random_bytes(8)) . '.sqlite');

        try {
            $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $dbFile]);
            $entityManager = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection);
            FOSSBilling\Core\Doctrine\SchemaInstaller::createSchema($entityManager);

            // A hook_call JSON payload ahead of the order rows: skipped, but must
            // not strand the rows behind it when only one page runs at a time.
            $connection->executeStatement(
                "INSERT INTO invoice_item (invoice_id, type, task, status, rel_id) VALUES
                    (1, 'order', 'renew', 'pending_payment', '{\"hook\":\"call\"}'),
                    (1, 'order', 'renew', 'pending_payment', '7'),
                    (1, 'order', 'renew', 'pending_payment', '8')"
            );

            $di = new Pimple\Container();
            $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
            $em->shouldReceive('getConnection')->andReturn($connection);
            $di['em'] = $em;
            $di['logger'] = new Tests\Helpers\TestLogger();

            $patcher = new Patcher();
            $patcher->setDi($di);
            $patcher->backfillInvoiceItemOrderIds(1);

            expect($connection->fetchAllAssociative('SELECT rel_id, order_id FROM invoice_item ORDER BY id'))
                ->toEqual([
                    ['rel_id' => '{"hook":"call"}', 'order_id' => null],
                    ['rel_id' => '7', 'order_id' => 7],
                    ['rel_id' => '8', 'order_id' => 8],
                ])
                ->and($connection->fetchOne("SELECT value FROM setting WHERE param = 'invoice_item_order_id_backfill_done'"))->toBe(false);

            // A second bounded run finds no more pages and records completion.
            $patcher->backfillInvoiceItemOrderIds(1);
            expect($connection->fetchOne("SELECT value FROM setting WHERE param = 'invoice_item_order_id_backfill_done'"))->toBe(Patcher::INVOICE_ITEM_ORDER_BACKFILL_RULE_VERSION);
        } finally {
            (new Filesystem())->remove($dbFile);
        }
    });
});

test('invoice item order_id backfill short-circuits bounded runs once completion is recorded', function (): void {
    withNonMysqlDbDriver(function (): void {
        $dbFile = Path::join(sys_get_temp_dir(), 'fossbilling-orderid-done-' . bin2hex(random_bytes(8)) . '.sqlite');

        try {
            $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $dbFile]);
            $entityManager = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection);
            FOSSBilling\Core\Doctrine\SchemaInstaller::createSchema($entityManager);

            $connection->executeStatement(
                "INSERT INTO invoice_item (invoice_id, type, task, status, rel_id) VALUES (1, 'order', 'renew', 'pending_payment', '10')"
            );
            $connection->executeStatement(
                "INSERT INTO setting (param, value, public, created_at, updated_at) VALUES ('invoice_item_order_id_backfill_done', :version, 0, '2026-01-01 00:00:00', '2026-01-01 00:00:00')",
                ['version' => Patcher::INVOICE_ITEM_ORDER_BACKFILL_RULE_VERSION],
            );

            $di = new Pimple\Container();
            $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
            $em->shouldReceive('getConnection')->andReturn($connection);
            $di['em'] = $em;
            $di['logger'] = new Tests\Helpers\TestLogger();

            $patcher = new Patcher();
            $patcher->setDi($di);
            $patcher->backfillInvoiceItemOrderIds(1);

            // Untouched: the flag short-circuits bounded runs before any scan or marker write.
            expect($connection->fetchOne('SELECT order_id FROM invoice_item'))->toBeNull()
                ->and($connection->fetchOne('SELECT value FROM setting WHERE param = ?', ['invoice_item_order_backfill_last_id_v' . Patcher::INVOICE_ITEM_ORDER_BACKFILL_RULE_VERSION]))->toBe(false);
        } finally {
            (new Filesystem())->remove($dbFile);
        }
    });
});

test('invoice item order_id backfill resumes under the current rule after a full skipped page', function (bool $previousRuleCompleted): void {
    withNonMysqlDbDriver(function () use ($previousRuleCompleted): void {
        $dbFile = Path::join(sys_get_temp_dir(), 'fossbilling-orderid-skipped-' . bin2hex(random_bytes(8)) . '.sqlite');

        try {
            $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $dbFile]);
            $entityManager = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection);
            FOSSBilling\Core\Doctrine\SchemaInstaller::createSchema($entityManager);

            $connection->executeStatement("INSERT INTO invoice (id, status) VALUES (1, 'paid')");
            $connection->transactional(function () use ($connection): void {
                for ($i = 0; $i < 500; ++$i) {
                    $connection->executeStatement(
                        "INSERT INTO invoice_item (invoice_id, type, task, status, rel_id) VALUES (1, 'order', 'renew', 'pending_payment', 'hook_call')"
                    );
                }
                $connection->executeStatement(
                    "INSERT INTO invoice_item (invoice_id, type, task, status, rel_id) VALUES (1, 'order', 'renew', 'pending_payment', '07 ')"
                );
            });
            $connection->executeStatement(
                "INSERT INTO setting (param, value, public, created_at, updated_at) VALUES
                    ('invoice_item_order_backfill_last_id_v2', '501', 0, '2026-01-01 00:00:00', '2026-01-01 00:00:00')"
            );
            if ($previousRuleCompleted) {
                $connection->executeStatement(
                    "INSERT INTO setting (param, value, public, created_at, updated_at) VALUES
                        ('invoice_item_order_id_backfill_done', '2', 0, '2026-01-01 00:00:00', '2026-01-01 00:00:00')"
                );
            }

            $di = new Pimple\Container();
            $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
            $em->shouldReceive('getConnection')->andReturn($connection);
            $di['em'] = $em;
            $di['logger'] = new Tests\Helpers\TestLogger();

            $patcher = new Patcher();
            $patcher->setDi($di);
            $patcher->backfillInvoiceItemOrderIds(1);

            expect($connection->fetchOne("SELECT order_id FROM invoice_item WHERE rel_id = '07 '"))->toBeNull()
                ->and($connection->fetchOne('SELECT value FROM setting WHERE param = ?', ['invoice_item_order_backfill_last_id_v' . Patcher::INVOICE_ITEM_ORDER_BACKFILL_RULE_VERSION]))->toBe('500')
                ->and($connection->fetchOne("SELECT value FROM setting WHERE param = 'invoice_item_order_id_backfill_done'"))
                ->toBe($previousRuleCompleted ? '2' : false);

            $patcher->backfillInvoiceItemOrderIds(1);
            expect((int) $connection->fetchOne("SELECT order_id FROM invoice_item WHERE rel_id = '07 '"))->toBe(7)
                ->and($connection->fetchOne('SELECT value FROM setting WHERE param = ?', ['invoice_item_order_backfill_last_id_v' . Patcher::INVOICE_ITEM_ORDER_BACKFILL_RULE_VERSION]))->toBe('501');

            $patcher->backfillInvoiceItemOrderIds(1);
            expect($connection->fetchOne("SELECT value FROM setting WHERE param = 'invoice_item_order_id_backfill_done'"))->toBe(Patcher::INVOICE_ITEM_ORDER_BACKFILL_RULE_VERSION)
                ->and($connection->fetchOne('SELECT value FROM setting WHERE param = ?', ['invoice_item_order_backfill_last_id_v' . Patcher::INVOICE_ITEM_ORDER_BACKFILL_RULE_VERSION]))->toBe(false);
        } finally {
            (new Filesystem())->remove($dbFile);
        }
    });
})->with(['previous rule unfinished' => false, 'previous rule completed' => true]);

test('invoice item order_id backfill repeats unbounded runs after completion', function (): void {
    withNonMysqlDbDriver(function (): void {
        $dbFile = Path::join(sys_get_temp_dir(), 'fossbilling-orderid-repeat-' . bin2hex(random_bytes(8)) . '.sqlite');

        try {
            $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $dbFile]);
            $entityManager = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection);
            FOSSBilling\Core\Doctrine\SchemaInstaller::createSchema($entityManager);

            // Rows written while the flag was set (e.g. by a downgraded codebase
            // that does not know order_id yet) are still picked up by the next
            // versioned update's unbounded run.
            $connection->executeStatement(
                "INSERT INTO invoice_item (invoice_id, type, task, status, rel_id) VALUES (1, 'order', 'renew', 'pending_payment', '10')"
            );
            $connection->executeStatement(
                "INSERT INTO setting (param, value, public, created_at, updated_at) VALUES ('invoice_item_order_id_backfill_done', :version, 0, '2026-01-01 00:00:00', '2026-01-01 00:00:00')",
                ['version' => Patcher::INVOICE_ITEM_ORDER_BACKFILL_RULE_VERSION],
            );

            $di = new Pimple\Container();
            $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
            $em->shouldReceive('getConnection')->andReturn($connection);
            $di['em'] = $em;
            $di['logger'] = new Tests\Helpers\TestLogger();

            $patcher = new Patcher();
            $patcher->setDi($di);
            $patcher->backfillInvoiceItemOrderIds(1);
            expect($connection->fetchOne('SELECT order_id FROM invoice_item'))->toBeNull();

            $patcher->backfillInvoiceItemOrderIds();

            expect((int) $connection->fetchOne('SELECT order_id FROM invoice_item'))->toBe(10);
        } finally {
            (new Filesystem())->remove($dbFile);
        }
    });
});

test('invoice item order_id backfill never throws without a usable database', function (): void {
    $patcher = new Patcher();
    $patcher->setDi(new Pimple\Container());
    expect(fn () => $patcher->backfillInvoiceItemOrderIds())->not->toThrow(Throwable::class);

    $di = new Pimple\Container();
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andThrow(new RuntimeException('database unreachable'));
    $di['em'] = $em;

    $patcher = new Patcher();
    $patcher->setDi($di);
    expect(fn () => $patcher->backfillInvoiceItemOrderIds())->not->toThrow(Throwable::class);
});

test('stale unpaid cleanup excludes a paid legacy item once its backfill completes', function (): void {
    withNonMysqlDbDriver(function (): void {
        $dbFile = Path::join(sys_get_temp_dir(), 'fossbilling-orderid-stale-paid-' . bin2hex(random_bytes(8)) . '.sqlite');

        try {
            $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $dbFile]);
            $entityManager = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection);
            FOSSBilling\Core\Doctrine\SchemaInstaller::createSchema($entityManager);

            // Two orphaned pending-setup orders old enough to be stale. Only 78 is
            // genuinely unpaid: 77 has a paid invoice, referenced the legacy way.
            $connection->executeStatement(
                "INSERT INTO client_order (id, status, created_at) VALUES (77, 'pending_setup', '2020-01-01 00:00:00'), (78, 'pending_setup', '2020-01-01 00:00:00')"
            );
            $connection->executeStatement("INSERT INTO invoice (id, status) VALUES (1, 'paid')");
            for ($i = 1; $i <= 500; ++$i) {
                $connection->executeStatement(
                    "INSERT INTO invoice_item (invoice_id, type, task, status, rel_id) VALUES (1, 'order', 'renew', 'pending_payment', '900')"
                );
            }
            // Paid renewal item for order 77, sitting past the first bounded page
            // with a legacy-only reference.
            $connection->executeStatement(
                "INSERT INTO invoice_item (invoice_id, type, task, status, rel_id) VALUES (1, 'order', 'renew', 'pending_payment', '77')"
            );

            $di = new Pimple\Container();
            $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
            $em->shouldReceive('getConnection')->andReturn($connection);
            $di['em'] = $em;
            $di['logger'] = new Tests\Helpers\TestLogger();

            $patcher = new Patcher();
            $patcher->setDi($di);

            // While the backfill has not reached the paid item, the stale-order
            // cleanup is deferred entirely rather than risk deleting order 77.
            $patcher->backfillInvoiceItemOrderIds(1);
            $repository = new Box\Mod\Order\Repository\OrderRepository($entityManager, new ORM\ClassMetadata(Order::class));
            expect($repository->getStaleUnpaid(30))->toBe([]);

            // Once the pass reaches the end, the paid item is linked and order 77
            // is excluded - while genuinely unpaid order 78 is still returned.
            $patcher->backfillInvoiceItemOrderIds();
            $staleIds = array_map(static fn (Order $order): ?int => $order->getId(), $repository->getStaleUnpaid(30));
            expect($staleIds)->toBe([78]);
        } finally {
            (new Filesystem())->remove($dbFile);
        }
    });
});

test('journal baseline writes are claimed per invoice', function (): void {
    // Two back-to-back writes for the same invoice - what overlapping healers
    // would attempt - must leave exactly one baseline entry behind.
    withNonMysqlDbDriver(function (): void {
        $dbFile = Path::join(sys_get_temp_dir(), 'fossbilling-journal-claim-' . bin2hex(random_bytes(8)) . '.sqlite');

        try {
            $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $dbFile]);
            $entityManager = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection);
            FOSSBilling\Core\Doctrine\SchemaInstaller::createSchema($entityManager);

            $now = date('Y-m-d H:i:s');
            $connection->executeStatement(
                "INSERT INTO invoice (status, issued, serie, nr, client_id, created_at) VALUES ('unpaid', 0, 'FOSS', NULL, 5, :now)",
                ['now' => $now]
            );

            $pdo = new PDO('sqlite:' . $dbFile);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

            $di = new Pimple\Container();
            $di['pdo'] = $pdo;
            $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
            $em->shouldReceive('getConnection')->andReturn($connection);
            $di['em'] = $em;
            $di['logger'] = new Tests\Helpers\TestLogger();

            $patcher = new Patcher();
            $patcher->setDi($di);
            $writeBaseline = (new ReflectionMethod($patcher, 'writeBackfillJournalEntry'))->getClosure($patcher);
            $row = [
                'id' => 1, 'nr' => null, 'serie' => 'FOSS', 'status' => 'unpaid', 'issued' => 0,
                'client_id' => 5, 'paid_at' => null, 'due_at' => null, 'created_at' => $now,
            ];

            $writeBaseline($connection, $row, 5);
            $writeBaseline($connection, $row, 5);

            expect($connection->fetchOne('SELECT COUNT(*) FROM invoice_event'))->toBe(1);
        } finally {
            (new Filesystem())->remove($dbFile);
        }
    });
});

test('invoice issued-rename patch copies values and drops the legacy column', function (): void {
    $invoiceColumns = Mockery::mock(PDOStatement::class);
    $invoiceColumns->expects('execute')->with([])->twice()->andReturnTrue();
    $invoiceColumns->expects('fetchAll')->with(PDO::FETCH_ASSOC)->twice()->andReturn([['Field' => 'approved']]);

    $addIssuedColumn = Mockery::mock(PDOStatement::class);
    $addIssuedColumn->expects('execute')->with([])->andReturnTrue();
    $copyValues = Mockery::mock(PDOStatement::class);
    $copyValues->expects('execute')->with([])->andReturnTrue();
    $dropApprovedColumn = Mockery::mock(PDOStatement::class);
    $dropApprovedColumn->expects('execute')->with([])->andReturnTrue();

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')->with('SHOW COLUMNS FROM `invoice`')->twice()->andReturn($invoiceColumns, $invoiceColumns);
    $pdo->expects('prepare')
        ->with('ALTER TABLE `invoice` ADD COLUMN `issued` TINYINT(1) NOT NULL DEFAULT 0 AFTER `approved`')
        ->andReturn($addIssuedColumn);
    $pdo->expects('prepare')
        ->with('UPDATE `invoice` SET `issued` = `approved`')
        ->andReturn($copyValues);
    $pdo->expects('prepare')
        ->with('ALTER TABLE `invoice` DROP COLUMN `approved`')
        ->andReturn($dropApprovedColumn);

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch121())->apply($patcher);
});

test('invoice issued-rename patch is a no-op once the renamed column exists', function (): void {
    $invoiceColumns = Mockery::mock(PDOStatement::class);
    $invoiceColumns->expects('execute')->with([])->andReturnTrue();
    $invoiceColumns->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([['Field' => 'issued']]);

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')->with('SHOW COLUMNS FROM `invoice`')->andReturn($invoiceColumns);

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch121())->apply($patcher);
});

test('invoice issued-rename patch heals a crash between column add and value copy', function (): void {
    // Both columns exist with issued still defaulted: a crash after ADD but
    // before UPDATE. The copy must still run before the legacy column drops.
    $invoiceColumns = Mockery::mock(PDOStatement::class);
    $invoiceColumns->expects('execute')->with([])->twice()->andReturnTrue();
    $invoiceColumns->expects('fetchAll')->with(PDO::FETCH_ASSOC)->twice()->andReturn([['Field' => 'approved'], ['Field' => 'issued']]);

    $copyValues = Mockery::mock(PDOStatement::class);
    $copyValues->expects('execute')->with([])->andReturnTrue();
    $dropApprovedColumn = Mockery::mock(PDOStatement::class);
    $dropApprovedColumn->expects('execute')->with([])->andReturnTrue();

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')->with('SHOW COLUMNS FROM `invoice`')->twice()->andReturn($invoiceColumns, $invoiceColumns);
    $pdo->expects('prepare')
        ->with('UPDATE `invoice` SET `issued` = `approved`')
        ->andReturn($copyValues);
    $pdo->expects('prepare')
        ->with('ALTER TABLE `invoice` DROP COLUMN `approved`')
        ->andReturn($dropApprovedColumn);

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch121())->apply($patcher);
});

test('invoice reissue patch adds the missing replacement columns and indexes for existing installs', function (): void {
    // Regression test for https://github.com/FOSSBilling/FOSSBilling/issues/4392: the
    // invoice reissue release added entity columns with no MySQL patch, so installs
    // that never ran the ambient schema sync crash on invoice listings with
    // "Unknown column 'replaces_invoice_id'".
    $invoiceColumnsA = Mockery::mock(PDOStatement::class);
    $invoiceColumnsA->expects('execute')->with([])->andReturnTrue();
    $invoiceColumnsA->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([]);

    $invoiceColumnsB = Mockery::mock(PDOStatement::class);
    $invoiceColumnsB->expects('execute')->with([])->andReturnTrue();
    $invoiceColumnsB->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([]);

    $invoiceIndexesA = Mockery::mock(PDOStatement::class);
    $invoiceIndexesA->expects('execute')->with([])->andReturnTrue();
    $invoiceIndexesA->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([]);

    $invoiceIndexesB = Mockery::mock(PDOStatement::class);
    $invoiceIndexesB->expects('execute')->with([])->andReturnTrue();
    $invoiceIndexesB->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([]);

    $addReplacesColumn = Mockery::mock(PDOStatement::class);
    $addReplacesColumn->expects('execute')->with([])->andReturnTrue();
    $addReplacesIndex = Mockery::mock(PDOStatement::class);
    $addReplacesIndex->expects('execute')->with([])->andReturnTrue();
    $addReplacedByColumn = Mockery::mock(PDOStatement::class);
    $addReplacedByColumn->expects('execute')->with([])->andReturnTrue();
    $addReplacedByIndex = Mockery::mock(PDOStatement::class);
    $addReplacedByIndex->expects('execute')->with([])->andReturnTrue();

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')->with('SHOW COLUMNS FROM `invoice`')->twice()->andReturn($invoiceColumnsA, $invoiceColumnsB);
    $pdo->expects('prepare')->with('SHOW INDEX FROM `invoice`')->twice()->andReturn($invoiceIndexesA, $invoiceIndexesB);
    $pdo->expects('prepare')
        ->with('ALTER TABLE `invoice` ADD COLUMN `replaces_invoice_id` bigint(20) DEFAULT NULL AFTER `debit_note_for_invoice_id`')
        ->andReturn($addReplacesColumn);
    $pdo->expects('prepare')
        ->with('ALTER TABLE `invoice` ADD INDEX `invoice_replaces_invoice_idx` (`replaces_invoice_id`)')
        ->andReturn($addReplacesIndex);
    $pdo->expects('prepare')
        ->with('ALTER TABLE `invoice` ADD COLUMN `replaced_by_invoice_id` bigint(20) DEFAULT NULL AFTER `replaces_invoice_id`')
        ->andReturn($addReplacedByColumn);
    $pdo->expects('prepare')
        ->with('ALTER TABLE `invoice` ADD INDEX `invoice_replaced_by_invoice_idx` (`replaced_by_invoice_id`)')
        ->andReturn($addReplacedByIndex);

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch120())->apply($patcher);
});

test('invoice reissue patch is a no-op when the replacement columns and indexes already exist', function (): void {
    $invoiceColumnsA = Mockery::mock(PDOStatement::class);
    $invoiceColumnsA->expects('execute')->with([])->andReturnTrue();
    $invoiceColumnsA->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['Field' => 'replaces_invoice_id'],
        ['Field' => 'replaced_by_invoice_id'],
    ]);

    $invoiceColumnsB = Mockery::mock(PDOStatement::class);
    $invoiceColumnsB->expects('execute')->with([])->andReturnTrue();
    $invoiceColumnsB->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['Field' => 'replaces_invoice_id'],
        ['Field' => 'replaced_by_invoice_id'],
    ]);

    $invoiceIndexesA = Mockery::mock(PDOStatement::class);
    $invoiceIndexesA->expects('execute')->with([])->andReturnTrue();
    $invoiceIndexesA->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['Key_name' => 'invoice_replaces_invoice_idx'],
        ['Key_name' => 'invoice_replaced_by_invoice_idx'],
    ]);

    $invoiceIndexesB = Mockery::mock(PDOStatement::class);
    $invoiceIndexesB->expects('execute')->with([])->andReturnTrue();
    $invoiceIndexesB->expects('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['Key_name' => 'invoice_replaces_invoice_idx'],
        ['Key_name' => 'invoice_replaced_by_invoice_idx'],
    ]);

    $pdo = Mockery::mock(PDO::class);
    $pdo->expects('prepare')->with('SHOW COLUMNS FROM `invoice`')->twice()->andReturn($invoiceColumnsA, $invoiceColumnsB);
    $pdo->expects('prepare')->with('SHOW INDEX FROM `invoice`')->twice()->andReturn($invoiceIndexesA, $invoiceIndexesB);
    $pdo->shouldNotReceive('prepare')->with(Mockery::on(fn (string $sql): bool => str_starts_with($sql, 'ALTER TABLE')));

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch120())->apply($patcher);
});

test('ensureSchemaInSync restores reissue columns missing from an older schema, then goes quiet', function (): void {
    // Same upgrade path as the note-columns test above, for the invoice reissue
    // release: https://github.com/FOSSBilling/FOSSBilling/issues/4392
    $dbFile = Path::join(sys_get_temp_dir(), 'fossbilling-schema-sync-reissue-' . bin2hex(random_bytes(8)) . '.sqlite');

    try {
        $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $dbFile]);
        $entityManager = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection);
        FOSSBilling\Core\Doctrine\SchemaInstaller::createSchema($entityManager);

        $connection->executeStatement('DROP INDEX invoice_replaces_invoice_idx');
        $connection->executeStatement('DROP INDEX invoice_replaced_by_invoice_idx');
        $connection->executeStatement('ALTER TABLE invoice DROP COLUMN replaces_invoice_id');
        $connection->executeStatement('ALTER TABLE invoice DROP COLUMN replaced_by_invoice_id');

        $columnNames = static fn (): array => array_column(
            $connection->fetchAllAssociative('PRAGMA table_info(invoice)'),
            'name'
        );
        expect($columnNames())->not->toContain('replaces_invoice_id', 'replaced_by_invoice_id');

        $pdo = new PDO('sqlite:' . $dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $di = new Pimple\Container();
        $di['pdo'] = $pdo;
        $di['em'] = $entityManager;
        $di['logger'] = new Tests\Helpers\TestLogger();

        $patcher = new Patcher();
        $patcher->setDi($di);

        expect($patcher->ensureSchemaInSync())->toBeTrue()
            ->and($columnNames())->toContain('replaces_invoice_id', 'replaced_by_invoice_id');

        // The recorded hash now matches, so the next request is a single-SELECT no-op.
        expect($patcher->ensureSchemaInSync())->toBeFalse();
    } finally {
        (new Filesystem())->remove($dbFile);
    }
});

test('promo columns patch follows the renewal merge preference patch', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 126);

    expect($patches)->toHaveKey(127)
        ->and($patches[127][0])->toBeInstanceOf(FOSSBilling\Core\Update\Patch\Patch127::class)
        ->and($patches[127][1])->toBe('apply');
});

test('promo columns patch adds the bundle and auto-apply columns for existing installs', function (): void {
    $columns = Mockery::mock(PDOStatement::class);
    $columns->shouldReceive('execute')->with([])->andReturnTrue();
    $columns->shouldReceive('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([]);

    $indexes = Mockery::mock(PDOStatement::class);
    $indexes->shouldReceive('execute')->with([])->andReturnTrue();
    $indexes->shouldReceive('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([]);

    $pdo = Mockery::mock(PDO::class);
    $pdo->shouldReceive('prepare')->with('SHOW COLUMNS FROM `promo`')->andReturn($columns);
    $pdo->shouldReceive('prepare')->with('SHOW INDEX FROM `promo`')->andReturn($indexes);

    foreach ([
        'ALTER TABLE `promo` ADD COLUMN `requires_products` LONGTEXT DEFAULT NULL',
        'ALTER TABLE `promo` ADD COLUMN `auto_apply` TINYINT DEFAULT 0',
        'ALTER TABLE `promo` ADD COLUMN `priority` INT DEFAULT 0',
        'ALTER TABLE `promo` ADD COLUMN `stackable` TINYINT DEFAULT 0',
        'ALTER TABLE `promo` ADD INDEX `auto_apply_index_idx` (`auto_apply`)',
    ] as $alter) {
        $statement = Mockery::mock(PDOStatement::class);
        $statement->expects('execute')->with([])->andReturnTrue();
        $pdo->expects('prepare')->with($alter)->andReturn($statement);
    }

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch127())->apply($patcher);
});

test('promo columns patch is a no-op when the columns and index already exist', function (): void {
    $columns = Mockery::mock(PDOStatement::class);
    $columns->shouldReceive('execute')->with([])->andReturnTrue();
    $columns->shouldReceive('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['Field' => 'requires_products'],
        ['Field' => 'auto_apply'],
        ['Field' => 'priority'],
        ['Field' => 'stackable'],
    ]);

    $indexes = Mockery::mock(PDOStatement::class);
    $indexes->shouldReceive('execute')->with([])->andReturnTrue();
    $indexes->shouldReceive('fetchAll')->with(PDO::FETCH_ASSOC)->andReturn([
        ['Key_name' => 'auto_apply_index_idx'],
    ]);

    $pdo = Mockery::mock(PDO::class);
    $pdo->shouldReceive('prepare')->with('SHOW COLUMNS FROM `promo`')->andReturn($columns);
    $pdo->shouldReceive('prepare')->with('SHOW INDEX FROM `promo`')->andReturn($indexes);
    $pdo->shouldNotReceive('prepare')->with(Mockery::pattern('/^ALTER TABLE/'));

    $di = new Pimple\Container();
    $di['pdo'] = $pdo;

    $patcher = new Patcher();
    $patcher->setDi($di);
    (new FOSSBilling\Core\Update\Patch\Patch127())->apply($patcher);
});

test('ensureSchemaInSync restores promo bundle and auto-apply columns missing from an older schema', function (): void {
    // Upgrade path for https://github.com/FOSSBilling/FOSSBilling/issues/4433:
    // #4386 and #4401 added Promo columns without a migration, so installs
    // upgrading through those releases crash loading any promo until the
    // portable schema sync heals them.
    $dbFile = Path::join(sys_get_temp_dir(), 'fossbilling-schema-sync-promo-' . bin2hex(random_bytes(8)) . '.sqlite');

    try {
        $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $dbFile]);
        $entityManager = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection);
        FOSSBilling\Core\Doctrine\SchemaInstaller::createSchema($entityManager);

        $connection->executeStatement('DROP INDEX auto_apply_index_idx');
        $connection->executeStatement('ALTER TABLE promo DROP COLUMN requires_products');
        $connection->executeStatement('ALTER TABLE promo DROP COLUMN auto_apply');
        $connection->executeStatement('ALTER TABLE promo DROP COLUMN priority');
        $connection->executeStatement('ALTER TABLE promo DROP COLUMN stackable');

        $columnNames = static fn (): array => array_column(
            $connection->fetchAllAssociative('PRAGMA table_info(promo)'),
            'name'
        );
        expect($columnNames())->not->toContain('requires_products', 'auto_apply', 'priority', 'stackable');

        // The reported crash: any full Promo hydration fails on the stale schema.
        $connection->insert('promo', ['code' => 'PROMO10', 'type' => 'percentage', 'value' => '10.00', 'active' => 1]);
        $promoId = (int) $connection->lastInsertId();

        try {
            $entityManager->find(Box\Mod\Product\Entity\Promo::class, $promoId);
            $entityManager->clear();
            expect(false)->toBeTrue('expected Promo hydration to fail on a schema missing requires_products');
        } catch (Doctrine\DBAL\Exception $e) {
            expect($e->getMessage())->toContain('requires_products');
        }

        $pdo = new PDO('sqlite:' . $dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $di = new Pimple\Container();
        $di['pdo'] = $pdo;
        $di['em'] = $entityManager;
        $di['logger'] = new Tests\Helpers\TestLogger();

        $patcher = new Patcher();
        $patcher->setDi($di);

        expect($patcher->ensureSchemaInSync())->toBeTrue()
            ->and($columnNames())->toContain('requires_products', 'auto_apply', 'priority', 'stackable');

        $promo = $entityManager->find(Box\Mod\Product\Entity\Promo::class, $promoId);
        expect($promo)->toBeInstanceOf(Box\Mod\Product\Entity\Promo::class)
            ->and($promo->getCode())->toBe('PROMO10');

        // The recorded hash now matches, so the next request is a single-SELECT no-op.
        expect($patcher->ensureSchemaInSync())->toBeFalse();
    } finally {
        (new Filesystem())->remove($dbFile);
    }
});

test('library cleanup follows the main migrations and preserves adapter directories', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 137);
    expect($patches)->toHaveKey(138)
        ->and($patches[138][1])->toBe('apply')
        ->and($patches)->toHaveKey(139);

    $patcher = new Patcher();
    $filesystem = Mockery::mock(Filesystem::class);
    foreach (['FOSSBilling', 'Box'] as $directory) {
        $path = Path::join(PATH_LIBRARY, $directory);
        $filesystem->expects('exists')->with($path)->andReturnTrue();
        $filesystem->expects('remove')->with($path);
    }
    $patcher->filesystem = $filesystem;
    (new Patch137())->apply($patcher);
});

test('custom page charset repair follows the promotion patch', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 127);
    expect($patches)->toHaveKey(128)->and($patches[128][1])->toBe('apply');
});

test('custom gateway image migration adds the column and skips already migrated gateways', function (bool $migrated): void {
    $sql = 'SHOW COLUMNS FROM `pay_gateway`';
    $alterSql = 'ALTER TABLE `pay_gateway` ADD COLUMN `custom_logo` VARCHAR(255) DEFAULT NULL';
    $patcher = Mockery::mock(Patcher::class)->makePartial();
    $patcher->shouldReceive('fetchAll')->with($sql)->atLeast()->once()->andReturn($migrated ? [['Field' => 'custom_logo'], ['Field' => 'id']] : [['Field' => 'id']]);
    if ($migrated) {
        $patcher->shouldNotReceive('executeSql')->with($alterSql);
    } else {
        $patcher->shouldReceive('executeSql')->with($alterSql)->atLeast()->once();
    }

    (new Patch129())->apply($patcher);
})->with([false, true]);

test('legacy Unicode repair is scheduled for existing installations', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 132);
    expect($patches)->toHaveKey(133)->and($patches[133][1])->toBe('apply');
});

test('Unicode migration classifies every current text and JSON field', function (): void {
    $patcher = new Patcher();
    $tables = $patcher->legacyUnicodeColumns();
    $candidates = [];
    foreach ($tables as $table => $columns) {
        foreach ($columns as $column) {
            $candidates[] = $table . '.' . $column;
        }
    }
    $groups = require PATH_TESTS . '/Fixtures/unicode-migration-exclusions.php';
    $excluded = [];
    foreach ($groups as $columns) {
        array_push($excluded, ...$columns);
    }
    expect(count(array_unique($excluded)))->toBe(count($excluded))
        ->and(array_intersect($candidates, $excluded))->toBe([]);

    $em = FOSSBilling\Core\Doctrine\EntityManagerFactory::create(Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
    $textColumns = [];
    foreach ($em->getMetadataFactory()->getAllMetadata() as $metadata) {
        foreach ($metadata->fieldMappings as $field) {
            if (in_array($field->type, ['string', 'text', 'ascii_string', 'json', 'jsonb'], true)) {
                $textColumns[] = trim($metadata->getTableName(), '`') . '.' . $field->columnName;
            }
        }
    }
    // Exact inventory forces a deliberate decision on schema additions and removals.
    $reviewed = array_merge($candidates, $excluded);
    sort($reviewed);
    sort($textColumns);
    expect($reviewed)->toBe($textColumns);
});

test('seeded module versions sync to the backfilled manifest versions', function (): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE extension (type TEXT, name TEXT, status TEXT, version TEXT)');
    $insert = $pdo->prepare('INSERT INTO extension (type, name, status, version) VALUES (?, ?, ?, ?)');
    foreach ([
        ['mod', 'news', 'installed', '1.0.0'],
        ['mod', 'branding', 'installed', '0.0.1'],
        ['mod', 'redirect', 'installed', '1.0.0'],
        ['mod', 'custompages', 'installed', '1.0.0'],
        ['mod', 'news', 'deactivated', '9.9.9'],
    ] as $row) {
        $insert->execute($row);
    }

    $patcher = new Patcher();
    $patcher->setDi(new Pimple\Container(['pdo' => $pdo]));

    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke($patcher, 137);
    expect($patches)->toHaveKey(138)->and($patches[138][1])->toBe('apply');

    for ($run = 0; $run < 2; ++$run) {
        (new Patch138())->apply($patcher);
    }

    $versions = $pdo->query('SELECT name, version FROM extension ORDER BY name, version')->fetchAll(PDO::FETCH_ASSOC);
    expect($versions)->toBe([
        ['name' => 'branding', 'version' => '0.8.9'],
        ['name' => 'custompages', 'version' => '1.0.0'],
        ['name' => 'news', 'version' => '0.8.9'],
        ['name' => 'news', 'version' => '9.9.9'],
        ['name' => 'redirect', 'version' => '0.8.9'],
    ]);
});

test('seeded module version sync skips rows whose on-disk manifest differs', function (): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE extension (type TEXT, name TEXT, status TEXT, version TEXT)');
    $pdo->exec("INSERT INTO extension (type, name, status, version) VALUES ('mod', 'news', 'installed', '1.0.0')");

    // The on-disk manifest still reports the legacy version (e.g. a
    // directory-installed module sharing the seeded name and version),
    // so the seeded row must be left untouched.
    $filesystem = Mockery::mock(Filesystem::class);
    $filesystem->shouldReceive('exists')
        ->andReturnUsing(static fn (string $path): bool => str_ends_with($path, 'manifest.json'));
    $filesystem->shouldReceive('readFile')->andReturn(json_encode(['version' => '1.0.0']));

    $patcher = new Patcher();
    $patcher->setDi(new Pimple\Container(['pdo' => $pdo]));
    $patcher->filesystem = $filesystem;

    (new Patch138())->apply($patcher);

    expect($pdo->query("SELECT version FROM extension WHERE name = 'news'")->fetchColumn())->toBe('1.0.0');
});

test('seeded module version sync targets the on-disk manifest version', function (): void {
    // The sync target is whatever the installed files declare, not a
    // hardcoded release number: a legacy row follows its manifest.
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE extension (type TEXT, name TEXT, status TEXT, version TEXT)');
    $pdo->exec("INSERT INTO extension (type, name, status, version) VALUES ('mod', 'news', 'installed', '1.0.0')");

    $filesystem = Mockery::mock(Filesystem::class);
    $filesystem->shouldReceive('exists')
        ->andReturnUsing(static fn (string $path): bool => str_ends_with($path, 'manifest.json'));
    $filesystem->shouldReceive('readFile')->andReturn(json_encode(['version' => '9.9.9']));

    $patcher = new Patcher();
    $patcher->setDi(new Pimple\Container(['pdo' => $pdo]));
    $patcher->filesystem = $filesystem;

    (new Patch138())->apply($patcher);

    expect($pdo->query("SELECT version FROM extension WHERE name = 'news'")->fetchColumn())->toBe('9.9.9');
});

test('seeded module versions sync during non-MySQL update finalization', function (): void {
    withNonMysqlDbDriver(function (): void {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE setting (param TEXT PRIMARY KEY, value TEXT, public INTEGER, created_at TEXT, updated_at TEXT)');
        $pdo->exec('CREATE TABLE extension_meta (extension TEXT, rel_type TEXT, rel_id TEXT, meta_key TEXT)');
        $pdo->exec('CREATE TABLE extension (type TEXT, name TEXT, status TEXT, version TEXT)');
        $pdo->exec("INSERT INTO extension (type, name, status, version) VALUES
            ('mod', 'news', 'installed', '1.0.0'),
            ('mod', 'branding', 'installed', '0.0.1'),
            ('mod', 'redirect', 'installed', '1.0.0'),
            ('mod', 'custompages', 'installed', '1.0.0')");
        // Only manifest paths exist; everything else (old theme dirs, etc.)
        // is reported missing so unrelated migrations stay dormant.
        $filesystem = Mockery::mock(Filesystem::class);
        $filesystem->shouldReceive('exists')
            ->andReturnUsing(static fn (string $path): bool => str_ends_with($path, 'manifest.json'));
        $filesystem->shouldReceive('readFile')->andReturn(json_encode(['version' => '0.8.9']));
        $patcher = patcherWithoutJsonMigration();
        $patcher->setDi(new Pimple\Container(['pdo' => $pdo, 'filesystem' => $filesystem]));

        $patcher->applyCorePatches(force: true);

        $versions = $pdo->query('SELECT name, version FROM extension ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR);
        expect($versions)->toBe(['branding' => '0.8.9', 'custompages' => '1.0.0', 'news' => '0.8.9', 'redirect' => '0.8.9']);
    });
});

test('activity retention migration adds each created_at index only when missing', function (bool $migrated): void {
    $tables = ['activity_admin_history', 'activity_client_email', 'activity_client_history', 'activity_system'];
    $patcher = Mockery::mock(Patcher::class)->makePartial();
    foreach ($tables as $table) {
        $index = $table . '_created_at_idx';
        $alterSql = sprintf('ALTER TABLE `%s` ADD INDEX `%s` (`created_at`)', $table, $index);
        $patcher->shouldReceive('tableHasIndex')->with($table, $index)->atLeast()->once()->andReturn($migrated);
        if ($migrated) {
            $patcher->shouldNotReceive('executeSql')->with($alterSql);
        } else {
            $patcher->shouldReceive('executeSql')->with($alterSql)->atLeast()->once();
        }
    }

    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 134);
    expect($patches)->toHaveKey(135)->and($patches[135][1])->toBe('apply');

    (new Patch135())->apply($patcher);
})->with([false, true]);

test('hosting recovery migration adds the pending step only when missing', function (bool $migrated): void {
    $sql = 'SHOW COLUMNS FROM `service_hosting`';
    $alterSql = 'ALTER TABLE `service_hosting` ADD COLUMN `provisioning_step` VARCHAR(32) DEFAULT NULL';
    $patcher = Mockery::mock(Patcher::class)->makePartial();
    $patcher->shouldReceive('fetchAll')->with($sql)->atLeast()->once()->andReturn($migrated ? [['Field' => 'provisioning_step'], ['Field' => 'id']] : [['Field' => 'id']]);
    if ($migrated) {
        $patcher->shouldNotReceive('executeSql')->with($alterSql);
    } else {
        $patcher->shouldReceive('executeSql')->with($alterSql)->atLeast()->once();
    }

    (new Patch134())->apply($patcher);
})->with([false, true]);

test('category priority heal patch follows the seeded module version sync', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 138);

    expect($patches)->toHaveKey(139)
        ->and($patches[139][0])->toBeInstanceOf(FOSSBilling\Core\Update\Patch\Patch139::class);
});

test('category priority heal patch delegates to the portable heal', function (): void {
    $patcher = Mockery::mock(Patcher::class)->makePartial();
    $patcher->shouldReceive('ensureProductCategoryPriorityColumn')->once()->withNoArgs();
    // No dbal service: the backfill has nothing to run against.
    $patcher->setDi(new Pimple\Container());

    (new FOSSBilling\Core\Update\Patch\Patch139())->apply($patcher);
});

test('category priority heal is a no-op when the table is absent', function (): void {
    withNonMysqlDbDriver(function (): void {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE setting (param TEXT PRIMARY KEY, value TEXT)');

        $patcher = new Patcher();
        $patcher->setDi(new Pimple\Container(['pdo' => $pdo]));

        $patcher->ensureProductCategoryPriorityColumn();

        expect((int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'product_category'")->fetchColumn())->toBe(0);
    });
});

test('category priority heal adds the column on a DBAL connection', function (bool $explicitConnection): void {
    $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $connection->executeStatement('CREATE TABLE product_category (id INTEGER PRIMARY KEY, title TEXT)');
    expect($connection->createSchemaManager()->introspectTableByUnquotedName('product_category')->hasColumn('priority'))->toBeFalse();

    $patcher = new Patcher();
    if ($explicitConnection) {
        $patcher->ensureProductCategoryPriorityColumn($connection);
    } else {
        $patcher->setDi(new Pimple\Container(['em' => FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection)]));
        $patcher->ensureProductCategoryPriorityColumn();
    }

    expect($connection->createSchemaManager()->introspectTableByUnquotedName('product_category')->hasColumn('priority'))->toBeTrue();
})->with(['explicit connection' => true, 'shared connection' => false]);

test('category priority heal patch adds the column and backfills NULLs', function (): void {
    withNonMysqlDbDriver(function (): void {
        $path = Path::join(sys_get_temp_dir(), 'fossbilling-priority-heal-' . bin2hex(random_bytes(8)) . '.sqlite');

        try {
            $pdo = new PDO('sqlite:' . $path);
            $pdo->exec('CREATE TABLE product_category (id INTEGER PRIMARY KEY, title TEXT)');
            $pdo->exec("INSERT INTO product_category (id, title) VALUES (1, 'First'), (2, 'Second')");

            $di = new Pimple\Container();
            $di['pdo'] = $pdo;
            $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
            $em->shouldReceive('getConnection')->andReturn(Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]));
            $di['em'] = $em;

            $patcher = new Patcher();
            $patcher->setDi($di);
            (new FOSSBilling\Core\Update\Patch\Patch139())->apply($patcher);

            expect($di['em']->getConnection()->createSchemaManager()->introspectTableByUnquotedName('product_category')->hasColumn('priority'))->toBeTrue()
                ->and($di['em']->getConnection()->fetchAllAssociative('SELECT id, priority FROM product_category ORDER BY id'))->toBe([
                    ['id' => 1, 'priority' => 10],
                    ['id' => 2, 'priority' => 20],
                ]);

            // Idempotent rerun preserves administrator-set values.
            $pdo->exec('UPDATE product_category SET priority = 99 WHERE id = 2');
            (new FOSSBilling\Core\Update\Patch\Patch139())->apply($patcher);
            expect($di['em']->getConnection()->fetchAllAssociative('SELECT id, priority FROM product_category ORDER BY id'))->toBe([
                ['id' => 1, 'priority' => 10],
                ['id' => 2, 'priority' => 99],
            ]);
        } finally {
            (new Filesystem())->remove($path);
        }
    });
});

test('applyCorePatches heals a product_category table missing priority', function (): void {
    withNonMysqlDbDriver(function (): void {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE setting (param TEXT PRIMARY KEY, value TEXT, public INTEGER, created_at TEXT, updated_at TEXT)');
        $pdo->exec('CREATE TABLE extension_meta (id INTEGER PRIMARY KEY, extension TEXT, rel_type TEXT, rel_id TEXT, meta_key TEXT, meta_value TEXT)');
        $pdo->exec('CREATE TABLE extension (id INTEGER PRIMARY KEY, type TEXT, name TEXT, status TEXT, version TEXT)');
        $pdo->exec('CREATE TABLE product_category (id INTEGER PRIMARY KEY, title TEXT)');
        $pdo->exec("INSERT INTO product_category (id, title) VALUES (1, 'First')");
        expect((int) $pdo->query("SELECT COUNT(*) FROM pragma_table_info('product_category') WHERE name = 'priority'")->fetchColumn())->toBe(0);

        $di = new Pimple\Container();
        $di['pdo'] = $pdo;
        $di['logger'] = new Tests\Helpers\TestLogger();

        $patcher = patcherWithoutJsonMigration();
        $patcher->setDi($di);
        $patcher->applyCorePatches(force: true);

        expect((int) $pdo->query("SELECT COUNT(*) FROM pragma_table_info('product_category') WHERE name = 'priority'")->fetchColumn())->toBe(1);
    });
});

test('syncPortableSchema still backfills priorities when the membership migration fails', function (): void {
    withNonMysqlDbDriver(function (): void {
        $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $entityManager = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection);
        FOSSBilling\Core\Doctrine\SchemaInstaller::createSchema($entityManager);
        $connection->executeStatement("INSERT INTO product_category (id, title, priority) VALUES (1, 'First', NULL), (2, 'Second', NULL)");
        // Start with the column missing so the test also proves the heal runs
        // on the failure path, not just the backfill.
        $connection->executeStatement('ALTER TABLE product_category DROP COLUMN priority');
        $connection->executeStatement('ALTER TABLE client ADD COLUMN client_group_id BIGINT DEFAULT NULL');
        $connection->executeStatement("CREATE TRIGGER fail_migrate BEFORE INSERT ON setting WHEN NEW.param = 'client_group_memberships_migrated' BEGIN SELECT RAISE(ABORT, 'marker failure'); END");

        $logger = new Tests\Helpers\TestLogger();
        $di = new Pimple\Container();
        $di['em'] = $entityManager;
        $di['logger'] = $logger;

        $patcher = new Patcher();
        $patcher->setDi($di);

        // The membership copy fails, so the sync still reports the error and
        // stores no hash - but the priority heal and backfill must have run
        // first, even with the column initially missing.
        expect($patcher->syncPortableSchema())->toBeNull()
            ->and($connection->createSchemaManager()->introspectTableByUnquotedName('product_category')->hasColumn('priority'))->toBeTrue()
            ->and($connection->fetchAllAssociative('SELECT id, priority FROM product_category ORDER BY id'))->toBe([
                ['id' => 1, 'priority' => 10],
                ['id' => 2, 'priority' => 20],
            ])
            ->and($connection->fetchOne("SELECT value FROM setting WHERE param = 'schema_metadata_hash'"))->toBeFalse();

        $errorCalls = array_values(array_filter($logger->calls, static fn (array $call): bool => $call['method'] === 'error'));
        expect($errorCalls)->not->toBe([])
            ->and($errorCalls[0]['params'][0])->toContain('Schema sync against the configured database failed');
    });
});

test('syncPortableSchema logs the saved sync error when the heal also fails', function (): void {
    withNonMysqlDbDriver(function (): void {
        $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $entityManager = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection);
        FOSSBilling\Core\Doctrine\SchemaInstaller::createSchema($entityManager);
        $connection->executeStatement("INSERT INTO product_category (id, title, priority) VALUES (1, 'First', NULL)");
        $connection->executeStatement('ALTER TABLE client ADD COLUMN client_group_id BIGINT DEFAULT NULL');
        $connection->executeStatement("CREATE TRIGGER fail_migrate BEFORE INSERT ON setting WHEN NEW.param = 'client_group_memberships_migrated' BEGIN SELECT RAISE(ABORT, 'marker failure'); END");
        $connection->executeStatement('CREATE TRIGGER fail_heal BEFORE UPDATE ON product_category BEGIN SELECT RAISE(ABORT, \'heal failure\'); END');

        $logger = new Tests\Helpers\TestLogger();
        $di = new Pimple\Container();
        $di['em'] = $entityManager;
        $di['logger'] = $logger;

        $patcher = new Patcher();
        $patcher->setDi($di);

        // Both failures are reported: the saved sync error first, then the
        // repair error that replaced it - and no hash is stored.
        expect($patcher->syncPortableSchema())->toBeNull()
            ->and($connection->fetchOne("SELECT value FROM setting WHERE param = 'schema_metadata_hash'"))->toBeFalse();

        $errorCalls = array_values(array_filter($logger->calls, static fn (array $call): bool => $call['method'] === 'error'));
        expect($errorCalls)->toHaveCount(2)
            ->and($errorCalls[0]['params'][0])->toContain('marker failure')
            ->and($errorCalls[1]['params'][0])->toContain('heal failure');
    });
});

test('syncPortableSchema heals and backfills a product_category table missing priority', function (): void {
    withNonMysqlDbDriver(function (): void {
        $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $entityManager = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection);
        $connection->executeStatement('CREATE TABLE setting (param TEXT PRIMARY KEY, value TEXT, public INTEGER, created_at TEXT, updated_at TEXT)');
        $connection->executeStatement('CREATE TABLE product_category (id INTEGER PRIMARY KEY, title TEXT)');
        $connection->executeStatement("INSERT INTO product_category (id, title) VALUES (1, 'First'), (2, 'Second')");

        $di = new Pimple\Container();
        $di['em'] = $entityManager;
        $di['logger'] = new Tests\Helpers\TestLogger();

        $patcher = new Patcher();
        $patcher->setDi($di);
        $patcher->syncPortableSchema();

        expect($connection->createSchemaManager()->introspectTableByUnquotedName('product_category')->hasColumn('priority'))->toBeTrue()
            ->and($connection->fetchAllAssociative('SELECT id, priority FROM product_category ORDER BY id'))->toBe([
                ['id' => 1, 'priority' => 10],
                ['id' => 2, 'priority' => 20],
            ]);
    });
});

test('portable schema sync initializes expiry for legacy pending invoice notifications once', function (): void {
    withNonMysqlDbDriver(function (): void {
        $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $entityManager = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection);
        FOSSBilling\Core\Doctrine\SchemaInstaller::createSchema($entityManager);
        $now = date('Y-m-d H:i:s');
        $extendingExpiry = (new DateTimeImmutable('+1 day'))->format('Y-m-d H:i:s');
        $connection->insert('setting', ['param' => 'invoice_hash_lifetime_days', 'value' => '30', 'public' => 0, 'created_at' => $now, 'updated_at' => $now]);
        foreach ([
            1 => [1, null, str_repeat('a', 39) . '1'],
            2 => [2, $extendingExpiry, str_repeat('b', 40)],
            3 => [0, '2020-01-01 00:00:00', str_repeat('a', 39) . '3'],
            4 => [5, '2020-01-01 00:00:00', str_repeat('a', 39) . '4'],
            5 => [6, '2020-01-01 00:00:00', str_repeat('a', 39) . '5'],
            6 => [9, '2020-01-01 00:00:00', str_repeat('a', 39) . '6'],
            7 => [1, '2020-01-01 00:00:00', str_repeat('a', 39) . '7'],
            8 => [2, '2099-01-01 00:00:00', str_repeat('c', 40)],
        ] as $id => [$state, $hashExpiresAt, $hash]) {
            $connection->insert('invoice', [
                'id' => $id,
                'status' => 'unpaid',
                'issued' => 1,
                'issue_notification_state' => $state,
                'hash' => $hash,
                'hash_expires_at' => $hashExpiresAt,
            ]);
        }

        $patcher = new Patcher();
        $patcher->setDi(new Pimple\Container(['em' => $entityManager, 'logger' => new Tests\Helpers\TestLogger()]));
        $before = time();
        $patcher->syncPortableSchema();

        $expiries = $connection->fetchAllKeyValue('SELECT id, hash_expires_at FROM invoice ORDER BY id');
        $hashes = $connection->fetchAllKeyValue('SELECT id, hash FROM invoice ORDER BY id');
        $earliest = strtotime('+30 days', $before - 1);
        $latest = strtotime('+30 days', time() + 1);
        foreach ([1, 2, 8] as $id) {
            $expiry = strtotime((string) $expiries[$id]);
            expect($expiry)->toBeGreaterThanOrEqual($earliest)->toBeLessThanOrEqual($latest);
        }
        expect($hashes[1])->toBe(str_repeat('a', 39) . '1')
            // Extending a live legacy credential rotates its hash instead.
            ->and($hashes[2])->not->toBe(str_repeat('b', 40))
            ->and($hashes[8])->toBe(str_repeat('c', 40))
            ->and($expiries[3])->toBe('2020-01-01 00:00:00')
            ->and($expiries[4])->toBe('2020-01-01 00:00:00')
            ->and($expiries[5])->toBe('2020-01-01 00:00:00')
            ->and($expiries[6])->toBe('2020-01-01 00:00:00')
            // Expired legacy links stay expired until their notice is queued.
            ->and($expiries[7])->toBe('2020-01-01 00:00:00')
            ->and($connection->fetchOne("SELECT value FROM setting WHERE param = 'invoice_pending_notification_expiry_initialized'"))->toBe('1');

        // The marker keeps later syncs from extending the compatibility expiry again.
        $connection->executeStatement('UPDATE invoice SET hash_expires_at = ? WHERE id = 2', ['2099-06-01 00:00:00']);
        $patcher->syncPortableSchema();
        expect($connection->fetchOne('SELECT hash_expires_at FROM invoice WHERE id = 2'))->toBe('2099-06-01 00:00:00');
    });
});

test('pending notification expiry migration preserves NULL hashes while setting or shortening expiry', function (): void {
    withNonMysqlDbDriver(function (): void {
        $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $entityManager = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection);
        FOSSBilling\Core\Doctrine\SchemaInstaller::createSchema($entityManager);
        $now = date('Y-m-d H:i:s');
        $connection->insert('setting', ['param' => 'invoice_hash_lifetime_days', 'value' => '30', 'public' => 0, 'created_at' => $now, 'updated_at' => $now]);
        foreach ([
            1 => [2, null],
            2 => [1, (new DateTimeImmutable('+90 days'))->format('Y-m-d H:i:s')],
        ] as $id => [$state, $hashExpiresAt]) {
            $connection->insert('invoice', [
                'id' => $id,
                'status' => 'unpaid',
                'issued' => 1,
                'issue_notification_state' => $state,
                'hash' => null,
                'hash_expires_at' => $hashExpiresAt,
            ]);
        }

        $patcher = new Patcher();
        $patcher->setDi(new Pimple\Container(['em' => $entityManager, 'logger' => new Tests\Helpers\TestLogger()]));
        $before = time();
        $patcher->syncPortableSchema();

        $rows = $connection->fetchAllAssociative('SELECT id, hash, hash_expires_at FROM invoice ORDER BY id');
        $earliest = strtotime('+30 days', $before - 1);
        $latest = strtotime('+30 days', time() + 1);
        expect($rows)->toHaveCount(2);
        foreach ($rows as $row) {
            expect($row['hash'])->toBeNull();
            $expiry = strtotime((string) $row['hash_expires_at']);
            expect($expiry)->toBeGreaterThanOrEqual($earliest)->toBeLessThanOrEqual($latest);
        }
    });
});

test('pending notification expiry initialization matches runtime hash lifetime semantics', function (mixed $stored): void {
    withNonMysqlDbDriver(function () use ($stored): void {
        $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $entityManager = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection);
        FOSSBilling\Core\Doctrine\SchemaInstaller::createSchema($entityManager);
        if ($stored !== 'missing') {
            $now = date('Y-m-d H:i:s');
            $connection->insert('setting', ['param' => 'invoice_hash_lifetime_days', 'value' => $stored, 'public' => 0, 'created_at' => $now, 'updated_at' => $now]);
        }
        $connection->insert('invoice', [
            'id' => 1,
            'status' => 'unpaid',
            'issued' => 1,
            'issue_notification_state' => 2,
            'hash' => str_repeat('b', 40),
            'hash_expires_at' => '2099-01-01 00:00:00',
        ]);

        $patcher = new Patcher();
        $patcher->setDi(new Pimple\Container(['em' => $entityManager, 'logger' => new Tests\Helpers\TestLogger()]));
        $before = time();
        $patcher->syncPortableSchema();

        $expiry = $connection->fetchOne('SELECT hash_expires_at FROM invoice WHERE id = 1');
        if ($stored === 'missing') {
            $timestamp = strtotime((string) $expiry);
            expect($timestamp)->toBeGreaterThanOrEqual(strtotime('+90 days', $before - 1))
                ->toBeLessThanOrEqual(strtotime('+90 days', time() + 1));
        } else {
            expect($expiry)->toBeNull();
        }
    });
})->with([
    'zero' => ['0'],
    'empty' => [''],
    'null' => [null],
    'missing' => ['missing'],
]);

test('patch 165 initializes legacy pending notification expiry after adding its column', function (): void {
    withNonMysqlDbDriver(function (): void {
        $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE setting (param TEXT, value TEXT, public INTEGER, created_at TEXT, updated_at TEXT)');
        $connection->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, issue_notification_state INTEGER DEFAULT 0, hash TEXT, hash_expires_at TEXT)');
        $now = date('Y-m-d H:i:s');
        $connection->insert('setting', ['param' => 'invoice_hash_lifetime_days', 'value' => '30', 'public' => 0, 'created_at' => $now, 'updated_at' => $now]);
        $connection->insert('invoice', ['id' => 1, 'issue_notification_state' => 2, 'hash_expires_at' => '2099-01-01 00:00:00']);
        $connection->insert('invoice', ['id' => 2, 'issue_notification_state' => 2, 'hash_expires_at' => '2020-01-01 00:00:00']);

        $entityManager = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection);
        $patcher = new Patcher();
        $patcher->setDi(new Pimple\Container([
            'em' => $entityManager,
            'pdo' => $connection->getNativeConnection(),
            'logger' => new Tests\Helpers\TestLogger(),
        ]));

        (new FOSSBilling\Core\Update\Patch\Patch165())->apply($patcher);

        expect($connection->createSchemaManager()->introspectTableByUnquotedName('invoice')->hasColumn('issue_notification_not_before'))->toBeTrue()
            ->and((string) $connection->fetchOne('SELECT hash_expires_at FROM invoice WHERE id = 1'))->not->toBe('2099-01-01 00:00:00')
            ->and($connection->fetchOne('SELECT hash_expires_at FROM invoice WHERE id = 2'))->toBe('2020-01-01 00:00:00')
            ->and($connection->fetchOne("SELECT value FROM setting WHERE param = 'invoice_pending_notification_expiry_initialized'"))->toBe('1');
    });
});

test('patch 165 rolls back the PDO expiry stamp when the one-time marker fails', function (): void {
    withNonMysqlDbDriver(function (): void {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE setting (param TEXT, value TEXT, public INTEGER, created_at TEXT, updated_at TEXT)');
        $pdo->exec('CREATE TABLE invoice (id INTEGER PRIMARY KEY, issue_notification_state INTEGER DEFAULT 0, hash TEXT, hash_expires_at TEXT)');
        $pdo->exec("INSERT INTO setting (param, value, public) VALUES ('invoice_hash_lifetime_days', '30', 0)");
        $pdo->exec("INSERT INTO invoice (id, issue_notification_state, hash_expires_at) VALUES (1, 2, '2099-01-01 00:00:00')");
        $pdo->exec("CREATE TRIGGER fail_marker BEFORE INSERT ON setting WHEN NEW.param = 'invoice_pending_notification_expiry_initialized' BEGIN SELECT RAISE(ABORT, 'marker failure'); END");

        $patcher = new Patcher();
        $patcher->setDi(new Pimple\Container(['pdo' => $pdo, 'logger' => new Tests\Helpers\TestLogger()]));
        expect(fn () => (new FOSSBilling\Core\Update\Patch\Patch165())->apply($patcher))->toThrow(FOSSBilling\Core\Exception\BaseException::class);
        expect($pdo->query('SELECT hash_expires_at FROM invoice WHERE id = 1')->fetchColumn())->toBe('2099-01-01 00:00:00')
            ->and((int) $pdo->query("SELECT COUNT(*) FROM setting WHERE param = 'invoice_pending_notification_expiry_initialized'")->fetchColumn())->toBe(0);

        $pdo->exec('DROP TRIGGER fail_marker');
        (new FOSSBilling\Core\Update\Patch\Patch165())->apply($patcher);
        expect($pdo->query('SELECT hash_expires_at FROM invoice WHERE id = 1')->fetchColumn())->not->toBe('2099-01-01 00:00:00')
            ->and($pdo->query("SELECT COUNT(*) FROM setting WHERE param = 'invoice_pending_notification_expiry_initialized'")->fetchColumn())->toBe(1);
    });
});

test('JSON migration bootstrap probe retries after database errors', function (string $stage): void {
    $failure = new class('Database unavailable') extends RuntimeException implements Doctrine\DBAL\Exception {};
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $schema = Mockery::mock(Doctrine\DBAL\Schema\AbstractSchemaManager::class);
    if ($stage === 'connection') {
        $em->shouldReceive('getConnection')->once()->andThrow($failure);
    } else {
        $em->shouldReceive('getConnection')->once()->andReturn($connection);
        $connection->shouldReceive('createSchemaManager')->once()->andReturn($schema);
        if ($stage === 'schema') {
            $schema->shouldReceive('tablesExist')->once()->andThrow($failure);
        } else {
            $schema->shouldReceive('tablesExist')->once()->andReturnTrue();
            $connection->shouldReceive('fetchOne')->once()->andThrow($failure);
        }
    }
    $em->shouldReceive('getConnection')->once()->andReturn($connection);
    $connection->shouldReceive('createSchemaManager')->once()->andReturn($schema);
    $schema->shouldReceive('tablesExist')->once()->andReturnFalse();
    $patcher = new Patcher();
    $patcher->setDi(new Pimple\Container(['em' => $em]));

    expect($patcher->isJsonMigrationPending())->toBeFalse()
        ->and($patcher->isJsonMigrationPending())->toBeTrue();
})->with(['connection', 'schema', 'journal']);

test('JSON migration bootstrap probe does not suppress programming errors', function (): void {
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andThrow(new LogicException('Broken connection factory'));
    $patcher = new Patcher();
    $patcher->setDi(new Pimple\Container(['em' => $em]));

    expect(fn () => $patcher->isJsonMigrationPending())->toThrow(LogicException::class, 'Broken connection factory');
});

test('upstream refund tax migration remains patch 140', function (bool $exists): void {
    $patcher = Mockery::mock(Patcher::class);
    $patcher->shouldReceive('tableHasColumn')->once()->with('invoice', 'base_refund_tax')->andReturn($exists);
    if ($exists) {
        $patcher->shouldNotReceive('executeSql');
    } else {
        $patcher->shouldReceive('executeSql')->once()->with('ALTER TABLE `invoice` ADD COLUMN `base_refund_tax` decimal(18,2) DEFAULT NULL AFTER `base_refund`');
    }
    (new FOSSBilling\Core\Update\Patch\Patch140())->apply($patcher);
})->with([true, false]);

test('portable update sync creates cancellation request history and preserves it on retry', function (): void {
    $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $em = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection);
    $patcher = new Patcher();
    $patcher->setDi(new Pimple\Container(['em' => $em, 'pdo' => $connection->getNativeConnection(), 'logger' => new Tests\Helpers\TestLogger()]));

    expect($connection->createSchemaManager()->tablesExist(['client_order_cancel_request']))->toBeFalse();
    expect($patcher->syncPortableSchema())->not->toBeNull();
    $table = $connection->createSchemaManager()->introspectTableByUnquotedName('client_order_cancel_request');
    expect(array_map(static fn (Doctrine\DBAL\Schema\Column $column): string => $column->getName(), $table->getColumns()))->toContain('id', 'client_order_id', 'client_id', 'type', 'reason', 'status', 'created_at', 'updated_at')
        ->and($table->hasIndex('client_order_cancel_request_order_id_idx'))->toBeTrue()
        ->and($table->hasIndex('client_order_cancel_request_status_idx'))->toBeTrue()
        ->and($table->getForeignKeys())->toHaveCount(2);
    $connection->insert('client_order_cancel_request', ['type' => 'immediate', 'reason' => 'Retain history', 'status' => 'withdrawn']);
    expect($patcher->syncPortableSchema())->not->toBeNull();
    expect($connection->fetchAllAssociative('SELECT type, reason, status FROM client_order_cancel_request'))->toBe([
        ['type' => 'immediate', 'reason' => 'Retain history', 'status' => 'withdrawn'],
    ]);
});

test('gateway receipt migration adds both columns and the unique index', function (): void {
    $patcher = Mockery::mock(Patcher::class)->makePartial();
    $patcher->shouldReceive('tableHasColumn')->once()->with('client_balance', 'gateway_receipt_key')->andReturn(false);
    $patcher->shouldReceive('tableHasIndex')->once()->with('client_balance', 'uniq_gateway_receipt_key')->andReturn(false);
    $patcher->shouldReceive('tableHasColumn')->once()->with('transaction', 'original_invoice_id')->andReturn(false);
    $patcher->shouldReceive('executeSql')->once()->with('ALTER TABLE `client_balance` ADD COLUMN `gateway_receipt_key` VARCHAR(64) DEFAULT NULL');
    $patcher->shouldReceive('executeSql')->once()->with('ALTER TABLE `client_balance` ADD UNIQUE INDEX `uniq_gateway_receipt_key` (`gateway_receipt_key`)');
    $patcher->shouldReceive('executeSql')->once()->with('ALTER TABLE `transaction` ADD COLUMN `original_invoice_id` BIGINT DEFAULT NULL');
    (new FOSSBilling\Core\Update\Patch\Patch142())->apply($patcher);
});

test('gateway receipt migration is a no-op after it has been applied', function (): void {
    $patcher = Mockery::mock(Patcher::class)->makePartial();
    $patcher->shouldReceive('tableHasColumn')->twice()->andReturn(true);
    $patcher->shouldReceive('tableHasIndex')->once()->andReturn(true);
    $patcher->shouldNotReceive('executeSql');
    (new FOSSBilling\Core\Update\Patch\Patch142())->apply($patcher);
});

test('patch 143 adds the gateway receipt transaction link once', function (): void {
    $patcher = Mockery::mock(Patcher::class);
    $patcher->shouldReceive('tableHasColumn')->once()->with('client_balance', 'gateway_transaction_id')->andReturn(false);
    $patcher->shouldReceive('executeSql')->once()->with('ALTER TABLE `client_balance` ADD COLUMN `gateway_transaction_id` BIGINT DEFAULT NULL');
    (new FOSSBilling\Core\Update\Patch\Patch143())->apply($patcher);
});

test('patch 143 tolerates an existing gateway receipt transaction link', function (): void {
    $patcher = Mockery::mock(Patcher::class);
    $patcher->shouldReceive('tableHasColumn')->once()->with('client_balance', 'gateway_transaction_id')->andReturn(true);
    $patcher->shouldNotReceive('executeSql');
    (new FOSSBilling\Core\Update\Patch\Patch143())->apply($patcher);
});

test('patch 144 installs the deferred issuance notification state', function (): void {
    $patcher = Mockery::mock(Patcher::class);
    $patcher->shouldReceive('tableHasColumn')->once()->with('invoice', 'issue_notification_state')->andReturn(false);
    $patcher->shouldReceive('executeSql')->once()->with('ALTER TABLE `invoice` ADD COLUMN `issue_notification_state` SMALLINT NOT NULL DEFAULT 0');
    (new FOSSBilling\Core\Update\Patch\Patch144())->apply($patcher);
});

test('refund income backfill nets out tax and preserves gross cash', function (): void {
    $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $connection->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, refund NUMERIC, base_refund NUMERIC, base_refund_tax NUMERIC, taxrate TEXT, currency TEXT, currency_rate TEXT, credit_note_for_invoice_id INTEGER)');
    $connection->executeStatement('CREATE TABLE invoice_item (id INTEGER PRIMARY KEY, invoice_id INTEGER, price NUMERIC, quantity NUMERIC, taxed INTEGER)');
    // Gross basis (pre-#4661): base_refund holds the tax-inclusive 120.
    $connection->executeStatement("INSERT INTO invoice (id, refund, base_refund, base_refund_tax, taxrate, currency, currency_rate) VALUES (30, '120.00', '120.00', NULL, '20', 'USD', '1.000000')");
    $connection->executeStatement("INSERT INTO invoice (id, refund, base_refund, base_refund_tax, taxrate, currency, currency_rate, credit_note_for_invoice_id) VALUES (31, NULL, NULL, NULL, '20', 'USD', '1.000000', 30)");
    $connection->executeStatement("INSERT INTO invoice_item (invoice_id, price, quantity, taxed) VALUES (31, '-100.00', 1, 1)");
    // No linked note: the tax is unknown, so it stays NULL rather than recording zero.
    $connection->executeStatement("INSERT INTO invoice (id, refund, base_refund, base_refund_tax, taxrate, currency, currency_rate) VALUES (40, '60.00', '60.00', NULL, '20', 'USD', '1.000000')");
    // Linked notes with zero tax: known zero.
    $connection->executeStatement("INSERT INTO invoice (id, refund, base_refund, base_refund_tax, taxrate, currency, currency_rate) VALUES (90, '50.00', '50.00', NULL, '20', 'USD', '1.000000')");
    $connection->executeStatement("INSERT INTO invoice (id, refund, base_refund, base_refund_tax, taxrate, currency, currency_rate, credit_note_for_invoice_id) VALUES (91, NULL, NULL, NULL, '20', 'USD', '1.000000', 90)");
    $connection->executeStatement("INSERT INTO invoice_item (invoice_id, price, quantity, taxed) VALUES (91, '-50.00', 1, 0)");
    // Net basis (refunded after #4661, before this migration): base_refund is
    // already net, so only the tax leg may be recorded - never rescaled.
    $connection->executeStatement("INSERT INTO invoice (id, refund, base_refund, base_refund_tax, taxrate, currency, currency_rate) VALUES (50, '120.00', '100.00', NULL, '20', 'USD', '1.000000')");
    $connection->executeStatement("INSERT INTO invoice (id, refund, base_refund, base_refund_tax, taxrate, currency, currency_rate, credit_note_for_invoice_id) VALUES (51, NULL, NULL, NULL, '20', 'USD', '1.000000', 50)");
    $connection->executeStatement("INSERT INTO invoice_item (invoice_id, price, quantity, taxed) VALUES (51, '-100.00', 1, 1)");
    // Ambiguous basis: stored base matches neither hypothesis, so it is left for later.
    $connection->executeStatement("INSERT INTO invoice (id, refund, base_refund, base_refund_tax, taxrate, currency, currency_rate) VALUES (60, '120.00', '999.00', NULL, '20', 'USD', '1.000000')");
    $connection->executeStatement("INSERT INTO invoice (id, refund, base_refund, base_refund_tax, taxrate, currency, currency_rate, credit_note_for_invoice_id) VALUES (61, NULL, NULL, NULL, '20', 'USD', '1.000000', 60)");
    $connection->executeStatement("INSERT INTO invoice_item (invoice_id, price, quantity, taxed) VALUES (61, '-100.00', 1, 1)");
    // Foreign currency at a changed rate: 100 EUR net recorded at 1.2 stores
    // base_refund = 120, numerically matching the invoice-currency gross refund.
    // Classification would need the refund-time rate, which is not stored, so the
    // row must stay untouched.
    $connection->executeStatement("INSERT INTO invoice (id, refund, base_refund, base_refund_tax, taxrate, currency, currency_rate) VALUES (70, '120.00', '120.00', NULL, '20', 'EUR', '1.000000')");
    $connection->executeStatement("INSERT INTO invoice (id, refund, base_refund, base_refund_tax, taxrate, currency, currency_rate, credit_note_for_invoice_id) VALUES (71, NULL, NULL, NULL, '20', 'EUR', '1.000000', 70)");
    $connection->executeStatement("INSERT INTO invoice_item (invoice_id, price, quantity, taxed) VALUES (71, '-100.00', 1, 1)");
    // Current default but a payment-time rate proving the base moved since: the
    // numbers look gross-basis, yet the refund was not recorded in this base.
    $connection->executeStatement("INSERT INTO invoice (id, refund, base_refund, base_refund_tax, taxrate, currency, currency_rate) VALUES (80, '120.00', '120.00', NULL, '20', 'USD', '0.850000')");
    $connection->executeStatement("INSERT INTO invoice (id, refund, base_refund, base_refund_tax, taxrate, currency, currency_rate, credit_note_for_invoice_id) VALUES (81, NULL, NULL, NULL, '20', 'USD', '0.850000', 80)");
    $connection->executeStatement("INSERT INTO invoice_item (invoice_id, price, quantity, taxed) VALUES (81, '-100.00', 1, 1)");
    // Partially covered refund: the linked note accounts for 120 of the 180 refund,
    // so the cumulative tax basis cannot be established - leave it unresolved even
    // though a basis match alone would rewrite it.
    $connection->executeStatement("INSERT INTO invoice (id, refund, base_refund, base_refund_tax, taxrate, currency, currency_rate) VALUES (100, '180.00', '180.00', NULL, '20', 'USD', '1.000000')");
    $connection->executeStatement("INSERT INTO invoice (id, refund, base_refund, base_refund_tax, taxrate, currency, currency_rate, credit_note_for_invoice_id) VALUES (101, NULL, NULL, NULL, '20', 'USD', '1.000000', 100)");
    $connection->executeStatement("INSERT INTO invoice_item (invoice_id, price, quantity, taxed) VALUES (101, '-100.00', 1, 1)");

    // USD is the default currency; its conversions are the 1:1 identity.
    $defaultCurrency = Mockery::mock(Box\Mod\Currency\Entity\Currency::class);
    $defaultCurrency->shouldReceive('getCode')->andReturn('USD');
    $currencyRepository = Mockery::mock(Box\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepository->shouldReceive('findDefault')->andReturn($defaultCurrency);
    $currencyService = Mockery::mock(Box\Mod\Currency\Service::class);
    $currencyService->shouldReceive('getCurrencyRepository')->andReturn($currencyRepository);

    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($connection);
    $di = new Pimple\Container(['em' => $em, 'logger' => new Tests\Helpers\TestLogger()]);
    $di['mod_service'] = $di->protect(fn (): Box\Mod\Currency\Service => $currencyService);
    $patcher = new Patcher();
    $patcher->setDi($di);

    $patcher->backfillRefundIncomeBasis();

    $row30 = $connection->fetchAssociative('SELECT base_refund, base_refund_tax FROM invoice WHERE id = 30');
    $row40 = $connection->fetchAssociative('SELECT base_refund, base_refund_tax FROM invoice WHERE id = 40');
    $row50 = $connection->fetchAssociative('SELECT base_refund, base_refund_tax FROM invoice WHERE id = 50');
    $row60 = $connection->fetchAssociative('SELECT base_refund, base_refund_tax FROM invoice WHERE id = 60');
    $row70 = $connection->fetchAssociative('SELECT base_refund, base_refund_tax FROM invoice WHERE id = 70');
    $row80 = $connection->fetchAssociative('SELECT base_refund, base_refund_tax FROM invoice WHERE id = 80');
    $row90 = $connection->fetchAssociative('SELECT base_refund, base_refund_tax FROM invoice WHERE id = 90');
    $row100 = $connection->fetchAssociative('SELECT base_refund, base_refund_tax FROM invoice WHERE id = 100');
    expect((float) $row30['base_refund'])->toBe(100.0)
        ->and((float) $row30['base_refund_tax'])->toBe(20.0)
        ->and((float) $row40['base_refund'])->toBe(60.0)
        ->and($row40['base_refund_tax'])->toBeNull()
        ->and((float) $row50['base_refund'])->toBe(100.0)
        ->and((float) $row50['base_refund_tax'])->toBe(20.0)
        ->and((float) $row60['base_refund'])->toBe(999.0)
        ->and($row60['base_refund_tax'])->toBeNull()
        ->and((float) $row70['base_refund'])->toBe(120.0)
        ->and($row70['base_refund_tax'])->toBeNull()
        ->and((float) $row80['base_refund'])->toBe(120.0)
        ->and($row80['base_refund_tax'])->toBeNull()
        ->and((float) $row90['base_refund'])->toBe(50.0)
        ->and((float) $row90['base_refund_tax'])->toBe(0.0)
        ->and((float) $row100['base_refund'])->toBe(180.0)
        ->and($row100['base_refund_tax'])->toBeNull();

    $patcher->backfillRefundIncomeBasis();

    $row30Again = $connection->fetchAssociative('SELECT base_refund, base_refund_tax FROM invoice WHERE id = 30');
    $row50Again = $connection->fetchAssociative('SELECT base_refund, base_refund_tax FROM invoice WHERE id = 50');
    expect((float) $row30Again['base_refund'])->toBe(100.0)
        ->and((float) $row30Again['base_refund_tax'])->toBe(20.0)
        ->and((float) $row50Again['base_refund'])->toBe(100.0)
        ->and((float) $row50Again['base_refund_tax'])->toBe(20.0);
});

test('refund backfill bounded runs resume from the stored scan position', function (): void {
    $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $connection->executeStatement('CREATE TABLE setting (param TEXT PRIMARY KEY, value TEXT, public INTEGER, created_at TEXT, updated_at TEXT)');
    $connection->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, refund NUMERIC, base_refund NUMERIC, base_refund_tax NUMERIC, taxrate TEXT, currency TEXT, currency_rate TEXT, credit_note_for_invoice_id INTEGER)');
    $connection->executeStatement('CREATE TABLE invoice_item (id INTEGER PRIMARY KEY, invoice_id INTEGER, price NUMERIC, quantity NUMERIC, taxed INTEGER)');
    $connection->executeStatement("INSERT INTO invoice (id, refund, base_refund, base_refund_tax, taxrate, currency, currency_rate) VALUES (30, '120.00', '120.00', NULL, '20', 'USD', '1.000000')");
    $connection->executeStatement("INSERT INTO invoice (id, refund, base_refund, base_refund_tax, taxrate, currency, currency_rate, credit_note_for_invoice_id) VALUES (31, NULL, NULL, NULL, '20', 'USD', '1.000000', 30)");
    $connection->executeStatement("INSERT INTO invoice_item (invoice_id, price, quantity, taxed) VALUES (31, '-100.00', 1, 1)");
    $connection->executeStatement("INSERT INTO invoice (id, refund, base_refund, base_refund_tax, taxrate, currency, currency_rate) VALUES (40, '120.00', '120.00', NULL, '20', 'USD', '1.000000')");
    $connection->executeStatement("INSERT INTO invoice (id, refund, base_refund, base_refund_tax, taxrate, currency, currency_rate, credit_note_for_invoice_id) VALUES (41, NULL, NULL, NULL, '20', 'USD', '1.000000', 40)");
    $connection->executeStatement("INSERT INTO invoice_item (invoice_id, price, quantity, taxed) VALUES (41, '-100.00', 1, 1)");

    $defaultCurrency = Mockery::mock(Box\Mod\Currency\Entity\Currency::class);
    $defaultCurrency->shouldReceive('getCode')->andReturn('USD');
    $currencyRepository = Mockery::mock(Box\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepository->shouldReceive('findDefault')->andReturn($defaultCurrency);
    $currencyService = Mockery::mock(Box\Mod\Currency\Service::class);
    $currencyService->shouldReceive('getCurrencyRepository')->andReturn($currencyRepository);

    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($connection);
    $di = new Pimple\Container(['em' => $em, 'logger' => new Tests\Helpers\TestLogger()]);
    $di['mod_service'] = $di->protect(fn (): Box\Mod\Currency\Service => $currencyService);
    $patcher = new Patcher();
    $patcher->setDi($di);

    // A previous bounded run stopped after id 30: the next one resumes after it.
    $connection->insert('setting', ['param' => 'refund_basis_backfill_last_id', 'value' => '30', 'public' => 0, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
    $patcher->backfillRefundIncomeBasis(1);

    expect($connection->fetchOne('SELECT base_refund_tax FROM invoice WHERE id = 30'))->toBeNull()
        ->and((float) $connection->fetchOne('SELECT base_refund FROM invoice WHERE id = 40'))->toBe(100.0)
        ->and((float) $connection->fetchOne('SELECT base_refund_tax FROM invoice WHERE id = 40'))->toBe(20.0)
        ->and($connection->fetchOne("SELECT value FROM setting WHERE param = 'refund_basis_backfill_last_id'"))->toBe('40');

    // The unbounded finalization run scans again from zero, converts the skipped row,
    // and clears the marker.
    $patcher->backfillRefundIncomeBasis();

    expect((float) $connection->fetchOne('SELECT base_refund FROM invoice WHERE id = 30'))->toBe(100.0)
        ->and((float) $connection->fetchOne('SELECT base_refund_tax FROM invoice WHERE id = 30'))->toBe(20.0)
        ->and($connection->fetchOne("SELECT value FROM setting WHERE param = 'refund_basis_backfill_last_id'"))->toBeFalse();
});

test('refund backfill writes guard the update with the values read', function (): void {
    $row = ['id' => 30, 'refund' => '120.00', 'base_refund' => '120.00', 'currency' => 'USD', 'currency_rate' => '1.000000'];
    $note = ['id' => 31, 'credit_note_for_invoice_id' => 30, 'taxrate' => '20'];
    $item = ['invoice_id' => 31, 'price' => '-100.00', 'quantity' => 1, 'taxed' => 1];

    $table = Mockery::mock(Doctrine\DBAL\Schema\Table::class);
    $table->shouldReceive('hasColumn')->with('base_refund_tax')->andReturnTrue();
    $schemaManager = Mockery::mock(Doctrine\DBAL\Schema\AbstractSchemaManager::class);
    $schemaManager->shouldReceive('tablesExist')->with(['invoice', 'invoice_item'])->andReturnTrue();
    $schemaManager->shouldReceive('introspectTableByUnquotedName')->with('invoice')->andReturn($table);

    $statements = [];
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('createSchemaManager')->andReturn($schemaManager);
    $connection->shouldReceive('fetchAllAssociative')->andReturn([$row], [$note], [$item], []);
    $connection->shouldReceive('fetchOne')->andReturnFalse();
    $connection->shouldReceive('insert')->andReturn(1);
    $connection->shouldReceive('executeStatement')->andReturnUsing(function (string $sql, array $params = []) use (&$statements): int {
        $statements[] = [$sql, $params];

        return 1;
    });

    $defaultCurrency = Mockery::mock(Box\Mod\Currency\Entity\Currency::class);
    $defaultCurrency->shouldReceive('getCode')->andReturn('USD');
    $currencyRepository = Mockery::mock(Box\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepository->shouldReceive('findDefault')->andReturn($defaultCurrency);
    $currencyService = Mockery::mock(Box\Mod\Currency\Service::class);
    $currencyService->shouldReceive('getCurrencyRepository')->andReturn($currencyRepository);

    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($connection);
    $di = new Pimple\Container(['em' => $em, 'logger' => new Tests\Helpers\TestLogger()]);
    $di['mod_service'] = $di->protect(fn (): Box\Mod\Currency\Service => $currencyService);
    $patcher = new Patcher();
    $patcher->setDi($di);

    $patcher->backfillRefundIncomeBasis(1);

    $update = null;
    foreach ($statements as [$sql, $params]) {
        if (str_contains($sql, 'SET base_refund = :net')) {
            $update = [$sql, $params];
        }
    }
    expect($update)->not->toBeNull();
    [$sql, $params] = $update;
    // A refund posted concurrently rewrites refund/base_refund: the guard binds the
    // read snapshots so that write is left for a later scan instead of applying
    // stale math.
    expect($sql)->toContain('AND refund = :refund_snapshot AND base_refund = :base_snapshot')
        ->and($params['refund_snapshot'])->toBe('120.00')
        ->and($params['base_snapshot'])->toBe('120.00')
        ->and((float) $params['net'])->toBe(100.0)
        ->and((float) $params['tax'])->toBe(20.0)
        ->and((int) $params['id'])->toBe(30);
});

test('patch 145 installs the durable gateway completion checkpoint once', function (bool $exists): void {
    $patcher = Mockery::mock(Patcher::class);
    $patcher->shouldReceive('tableHasColumn')->once()->with('transaction', 'gateway_completion_state')->andReturn($exists);
    $patcher->shouldReceive('tableHasIndex')->once()->with('client_balance', 'client_balance_gateway_transaction_id_idx')->andReturn($exists);
    if ($exists) {
        $patcher->shouldNotReceive('executeSql');
    } else {
        $patcher->shouldReceive('executeSql')->once()->with('CREATE INDEX `client_balance_gateway_transaction_id_idx` ON `client_balance` (`gateway_transaction_id`)');
        $patcher->shouldReceive('executeSql')->once()->with('ALTER TABLE `transaction` ADD COLUMN `gateway_completion_state` SMALLINT NOT NULL DEFAULT 0');
    }
    (new FOSSBilling\Core\Update\Patch\Patch145())->apply($patcher);
})->with([false, true]);

test('a connection lost after schema sync cannot complete core patches', function (string $stage): void {
    withNonMysqlDbDriver(function () use ($stage): void {
        $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $em = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection);
        FOSSBilling\Core\Doctrine\SchemaInstaller::createSchema($em);
        $patcher = new class extends Patcher {
            public string $failAt;

            public function applyJsonMigrations(): void
            {
            }

            public function backfillInvoiceJournal(int $maxPages = 0): void
            {
                if ($this->failAt === 'journal') {
                    $this->disconnect();
                }
            }

            public function checkInvoiceNumberCounter(): void
            {
                if ($this->failAt === 'counter') {
                    $this->disconnect();
                }
            }

            private function disconnect(): never
            {
                $driverError = new class('connection lost after schema sync') extends RuntimeException implements Doctrine\DBAL\Driver\Exception {
                    public function getSQLState(): ?string
                    {
                        return '08006';
                    }
                };

                throw new Doctrine\DBAL\Exception\ConnectionException($driverError, null);
            }
        };
        $patcher->failAt = $stage;
        $patcher->setDi(new Pimple\Container([
            'em' => $em,
            'pdo' => mockPdoAllowingThemeMigrationCalls(),
            'logger' => new Tests\Helpers\TestLogger(),
        ]));

        expect(fn () => $patcher->applyCorePatches(force: true))->toThrow(Doctrine\DBAL\Exception\ConnectionException::class, 'connection lost after schema sync')
            ->and($patcher->schemaSyncFailed())->toBeFalse();
    });
})->with(['journal', 'counter']);

test('portable migration inspection failures cannot be skipped before schema sync', function (string $method, string $table): void {
    $driverError = new class('portable migration connection lost') extends RuntimeException implements Doctrine\DBAL\Driver\Exception {
        public function getSQLState(): ?string
        {
            return '08006';
        }
    };
    $error = new Doctrine\DBAL\Exception\ConnectionException($driverError, null);
    $schema = Mockery::mock(Doctrine\DBAL\Schema\AbstractSchemaManager::class);
    $schema->expects('introspectTableByUnquotedName')->with($table)->andThrow($error);
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->expects('createSchemaManager')->andReturn($schema);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->expects('getConnection')->andReturn($connection);
    $patcher = new Patcher();
    $patcher->setDi(new Pimple\Container(['em' => $em]));

    expect(fn () => (new ReflectionMethod($patcher, $method))->invoke($patcher))
        ->toThrow(Doctrine\DBAL\Exception\ConnectionException::class, 'portable migration connection lost');
})->with([
    ['renameInvoiceApprovedColumn', 'invoice'],
    ['renameInvoiceStatusIndex', 'invoice'],
    ['dropInvoiceBuyerPhoneCcColumn', 'invoice'],
    ['dropTransactionValidateIpnColumn', 'transaction'],
]);

test('a transient approval inspection failure stops additive sync and preserves invoice values on retry', function (): void {
    withNonMysqlDbDriver(function (): void {
        $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $em = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($connection);
        FOSSBilling\Core\Doctrine\SchemaInstaller::createSchema($em);
        $connection->executeStatement('ALTER TABLE invoice RENAME COLUMN issued TO approved');
        $connection->insert('invoice', ['id' => 1, 'status' => 'paid', 'approved' => 1, 'nr' => 42]);
        $realSchema = $connection->createSchemaManager();
        $schema = Mockery::mock($realSchema);
        $fail = true;
        $schema->shouldReceive('introspectTableByUnquotedName')->andReturnUsing(function (string $table, ?string $schemaName = null) use (&$fail, $realSchema) {
            if ($table === 'invoice' && $fail) {
                $fail = false;
                $driverError = new class('temporary inspection outage') extends RuntimeException implements Doctrine\DBAL\Driver\Exception {
                    public function getSQLState(): ?string
                    {
                        return '08006';
                    }
                };

                throw new Doctrine\DBAL\Exception\ConnectionException($driverError, null);
            }

            return $realSchema->introspectTableByUnquotedName($table, $schemaName);
        });
        $proxy = Mockery::mock($connection);
        $proxy->shouldReceive('createSchemaManager')->andReturn($schema);
        $em = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($proxy);
        $patcher = patcherWithoutJsonMigration();
        $logger = new Tests\Helpers\TestLogger();
        $patcher->setDi(new Pimple\Container([
            'em' => $em,
            'pdo' => $connection->getNativeConnection(),
            'logger' => $logger,
        ]));

        expect(fn () => $patcher->applyCorePatches(force: true))->toThrow(Doctrine\DBAL\Exception\ConnectionException::class, 'temporary inspection outage')
            ->and($realSchema->introspectTableByUnquotedName('invoice')->hasColumn('issued'))->toBeFalse()
            ->and((int) $connection->fetchOne('SELECT approved FROM invoice WHERE id = 1'))->toBe(1);
        $errorCalls = array_values(array_filter($logger->calls, static fn (array $call): bool => $call['method'] === 'error'));
        expect($errorCalls)->not->toBe([])
            ->and($errorCalls[0]['params'][0])->toContain('Portable invoice migration failed');

        $patcher->applyCorePatches(force: true);
        expect($realSchema->introspectTableByUnquotedName('invoice')->hasColumn('approved'))->toBeFalse()
            ->and((int) $connection->fetchOne('SELECT issued FROM invoice WHERE id = 1'))->toBe(1)
            ->and((int) $connection->fetchOne('SELECT nr FROM invoice WHERE id = 1'))->toBe(42)
            ->and((int) $connection->fetchOne('SELECT COUNT(*) FROM invoice_event WHERE invoice_id = 1'))->toBe(1);
    });
});

test('installations at the latest main migration still receive every Phase B and C migration', function (): void {
    $patches = (new ReflectionMethod(Patcher::class, 'getPatches'))->invoke(new Patcher(), 149);
    expect(array_keys($patches))->toBe(range(150, 167))
        ->and($patches[150][0])->toBeInstanceOf(FOSSBilling\Core\Update\Patch\Patch150::class)
        ->and($patches[164][0])->toBeInstanceOf(FOSSBilling\Core\Update\Patch\Patch164::class)
        ->and($patches[165][0])->toBeInstanceOf(FOSSBilling\Core\Update\Patch\Patch165::class)
        ->and($patches[166][0])->toBeInstanceOf(Patch166::class)
        ->and($patches[167][0])->toBeInstanceOf(Patch167::class);
    $patcher = Mockery::mock(Patcher::class);
    $patcher->shouldReceive('tableExists')->once()->with('client_order_cancel_request')->andReturnFalse();
    $patcher->shouldReceive('executeSql')->once()->withArgs(fn (string $sql): bool => str_contains($sql, 'CREATE TABLE `client_order_cancel_request`') && str_contains($sql, 'CHARSET=utf8mb4'));
    $patches[150][0]->apply($patcher);
});

test('Unicode repair covers table defaults even when all columns are identifiers', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $em = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($db);
    $tables = array_map(fn ($metadata): string => trim($metadata->getTableName(), '`'), $em->getMetadataFactory()->getAllMetadata());
    expect(array_values(array_diff($tables, array_keys((new Patcher())->legacyUnicodeColumns()))))->toBe([]);
});
