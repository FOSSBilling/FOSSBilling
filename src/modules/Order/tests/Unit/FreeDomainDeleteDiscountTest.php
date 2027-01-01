<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 */

use Box\Mod\Order\Entity\Order;
use Box\Mod\Order\Service;
use Box\Mod\Product\Entity\Product;
use Box\Mod\Product\Entity\PromoRedemption;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

use function Tests\Helpers\container;

function freeDomainBackportContext(): array
{
    $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $config = ORMSetup::createAttributeMetadataConfig(
        paths: [PATH_MODS . '/Order/Entity', PATH_MODS . '/Product/Entity'],
        isDevMode: true,
        cache: new ArrayAdapter(),
    );
    $config->setProxyDir(sys_get_temp_dir());
    $config->setProxyNamespace('Tests\\FreeDomainBackport\\Proxies');
    $em = new EntityManager($connection, $config);
    (new SchemaTool($em))->createSchema(array_map($em->getClassMetadata(...), [
        Order::class,
        Product::class,
        PromoRedemption::class,
    ]));
    $connection->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY AUTOINCREMENT, status TEXT)');
    $connection->executeStatement('CREATE TABLE invoice_item (id INTEGER PRIMARY KEY AUTOINCREMENT, invoice_id INTEGER, type TEXT, rel_id TEXT, task TEXT, unit TEXT, status TEXT, price FLOAT)');
    $connection->executeStatement('CREATE TABLE client_order_status (id INTEGER PRIMARY KEY AUTOINCREMENT, client_order_id INTEGER, status TEXT)');

    $di = container();
    $di['em'] = $em;
    $di['dbal'] = $connection;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $productService = new Box\Mod\Product\Service();
    $productService->setDi($di);
    $di['mod_service'] = $di->protect(fn (string $name = ''): object => strtolower($name) === 'product' ? $productService : Mockery::mock()->shouldIgnoreMissing());

    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('_callOnService')->andReturnNull();
    $service->setDi($di);

    return ['connection' => $connection, 'em' => $em, 'service' => $service];
}

function freeDomainBackportProduct(EntityManager $em, string $title, string $type, array $config = []): Product
{
    $product = (new Product())->setTitle($title)->setType($type)->setConfig(json_encode($config));
    $em->persist($product);
    $em->flush();

    return $product;
}

function freeDomainBackportOrder(EntityManager $em, array $attributes): Order
{
    $order = new Order();
    $attributes += [
        'setClientId' => 7,
        'setCurrency' => 'USD',
        'setStatus' => Order::STATUS_PENDING_SETUP,
        'setGroupMaster' => false,
        'setInvoiceOption' => 'issue-invoice',
        'setQuantity' => 1,
        'setPeriod' => '1Y',
        'setServiceType' => 'custom',
        'setTitle' => 'Order',
        'setPrice' => 10.0,
    ];
    foreach ($attributes as $setter => $value) {
        $order->{$setter}($value);
    }
    $em->persist($order);
    $em->flush();

    return $order;
}

function freeDomainBackportInvoice($connection, array $items): int
{
    $connection->insert('invoice', ['status' => 'unpaid']);
    $invoiceId = (int) $connection->lastInsertId();
    foreach ($items as $item) {
        $connection->insert('invoice_item', $item + ['invoice_id' => $invoiceId]);
    }

    return $invoiceId;
}

/**
 * Hosting order plus its discounted domain sibling on one unpaid invoice.
 *
 * @return array{context: array, hosting: Order, domain: Order, invoice_id: int}
 */
function freeDomainBackportPair(array $options = []): array
{
    $context = freeDomainBackportContext();
    $em = $context['em'];
    $connection = $context['connection'];
    $hostingProduct = freeDomainBackportProduct($em, 'Hosting', 'hosting');
    $domainProduct = freeDomainBackportProduct($em, 'Domain', 'domain');
    $status = $options['status'] ?? Order::STATUS_PENDING_SETUP;
    $task = $options['task'] ?? 'activate';

    $hostingAttributes = [
        'setProductId' => $hostingProduct->getId(),
        'setPrice' => 100.0,
        'setTitle' => 'Hosting',
        'setStatus' => $status,
        'setGroupId' => $options['hosting_group'] ?? 'family-1',
        'setConfig' => json_encode(['domain' => ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com']]),
    ];
    $domainAttributes = [
        'setProductId' => $domainProduct->getId(),
        'setPrice' => 11.99,
        'setDiscount' => 11.99,
        'setTitle' => 'example.com',
        'setStatus' => $status,
        'setGroupId' => $options['domain_group'] ?? 'family-1',
        'setConfig' => json_encode(['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com']),
    ];
    if (isset($options['created_at'])) {
        $hostingAttributes['setCreatedAt'] = new DateTime($options['created_at']);
        $domainAttributes['setCreatedAt'] = new DateTime($options['domain_created_at'] ?? $options['created_at']);
    }
    $hosting = freeDomainBackportOrder($em, $hostingAttributes);
    $domain = freeDomainBackportOrder($em, $domainAttributes);

    $invoiceId = freeDomainBackportInvoice($connection, [
        ['type' => 'order', 'task' => $task, 'rel_id' => (string) $hosting->getId(), 'unit' => 'service', 'status' => 'pending_payment', 'price' => 100.0],
        ['type' => 'order', 'task' => $task, 'rel_id' => (string) $domain->getId(), 'unit' => 'service', 'status' => 'pending_payment', 'price' => 11.99],
        ['type' => 'custom', 'task' => null, 'rel_id' => (string) $domain->getId(), 'unit' => 'discount', 'status' => 'pending_payment', 'price' => -11.99],
    ]);
    $hosting->setUnpaidInvoiceId($invoiceId);
    $domain->setUnpaidInvoiceId($invoiceId);
    if (!empty($options['promo_redemption'])) {
        $em->persist((new PromoRedemption())->setPromoId(1)->setClientId(7)
            ->setClientOrderId($domain->getId())->setInvoiceId($invoiceId)
            ->setPhase(PromoRedemption::PHASE_CHECKOUT)->setStatus(PromoRedemption::STATUS_RESERVED)
            ->setDiscountAmount(11.99)->setCurrency('USD'));
    }
    $em->flush();

    return ['context' => $context, 'hosting' => $hosting, 'domain' => $domain, 'invoice_id' => $invoiceId];
}

test('deleting the hosting order removes the free domain discount from its sibling', function (): void {
    ['context' => $context, 'hosting' => $hosting, 'domain' => $domain, 'invoice_id' => $invoiceId] = freeDomainBackportPair();
    $domainId = $domain->getId();

    expect($context['service']->deletionRepricesSiblingDiscount($hosting))->toBeTrue()
        ->and($context['service']->deleteFromOrder($hosting))->toBeTrue();

    $context['em']->clear();
    $connection = $context['connection'];
    expect((float) $context['em']->find(Order::class, $domainId)->getDiscount())->toBe(0.0)
        ->and((int) $connection->fetchOne('SELECT COUNT(*) FROM invoice_item WHERE invoice_id = ? AND unit = ?', [$invoiceId, 'discount']))->toBe(0)
        ->and((float) $connection->fetchOne('SELECT COALESCE(SUM(price), 0) FROM invoice_item WHERE invoice_id = ?', [$invoiceId]))->toBe(11.99);
});

test('a discount fully backed by a reserved checkout promo is left intact', function (): void {
    ['context' => $context, 'hosting' => $hosting, 'domain' => $domain, 'invoice_id' => $invoiceId] = freeDomainBackportPair(['promo_redemption' => true]);
    $domainId = $domain->getId();

    expect($context['service']->deletionRepricesSiblingDiscount($hosting))->toBeFalse()
        ->and($context['service']->deleteFromOrder($hosting))->toBeTrue();

    $context['em']->clear();
    expect((float) $context['em']->find(Order::class, $domainId)->getDiscount())->toBe(11.99)
        ->and((float) $context['connection']->fetchOne('SELECT price FROM invoice_item WHERE invoice_id = ? AND unit = ?', [$invoiceId, 'discount']))->toBe(-11.99);
});

test('legacy bundled orders created a second apart keep their free domain linkage', function (): void {
    ['context' => $context, 'hosting' => $hosting, 'domain' => $domain, 'invoice_id' => $invoiceId] = freeDomainBackportPair([
        'hosting_group' => '3_1', 'domain_group' => '3_2',
        'created_at' => '2026-01-01 10:00:00', 'domain_created_at' => '2026-01-01 10:00:01',
    ]);
    $domainId = $domain->getId();

    expect($context['service']->deletionRepricesSiblingDiscount($hosting))->toBeTrue()
        ->and($context['service']->deleteFromOrder($hosting))->toBeTrue();

    $context['em']->clear();
    expect((float) $context['em']->find(Order::class, $domainId)->getDiscount())->toBe(0.0)
        ->and((int) $context['connection']->fetchOne('SELECT COUNT(*) FROM invoice_item WHERE invoice_id = ? AND unit = ?', [$invoiceId, 'discount']))->toBe(0);
});

test('unrelated families from different carts do not link a free domain discount', function (): void {
    ['context' => $context, 'hosting' => $hosting, 'domain' => $domain, 'invoice_id' => $invoiceId] = freeDomainBackportPair([
        'hosting_group' => '3_1', 'domain_group' => '4_2',
        'created_at' => '2026-01-01 10:00:00',
    ]);
    $domainId = $domain->getId();

    expect($context['service']->deletionRepricesSiblingDiscount($hosting))->toBeFalse()
        ->and($context['service']->deleteFromOrder($hosting))->toBeTrue();

    $context['em']->clear();
    expect((float) $context['em']->find(Order::class, $domainId)->getDiscount())->toBe(11.99)
        ->and((float) $context['connection']->fetchOne('SELECT price FROM invoice_item WHERE invoice_id = ? AND unit = ?', [$invoiceId, 'discount']))->toBe(-11.99);
});

test('deleting hosting from a merged renewal invoice leaves the renewal discount intact', function (): void {
    ['context' => $context, 'hosting' => $hosting, 'domain' => $domain, 'invoice_id' => $invoiceId] = freeDomainBackportPair([
        'status' => Order::STATUS_ACTIVE, 'task' => 'renew',
    ]);
    $domainId = $domain->getId();

    expect($context['service']->deletionRepricesSiblingDiscount($hosting))->toBeFalse()
        ->and($context['service']->deleteFromOrder($hosting))->toBeTrue();

    $context['em']->clear();
    expect((float) $context['em']->find(Order::class, $domainId)->getDiscount())->toBe(11.99)
        ->and((float) $context['connection']->fetchOne('SELECT price FROM invoice_item WHERE invoice_id = ? AND unit = ?', [$invoiceId, 'discount']))->toBe(-11.99);
});
