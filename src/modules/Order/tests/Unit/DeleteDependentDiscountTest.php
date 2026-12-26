<?php

declare(strict_types=1);

use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Invoice\Entity\InvoiceItem;
use Box\Mod\Order\Entity\Order;
use Box\Mod\Order\Service;
use Box\Mod\Product\Entity\Product;
use Box\Mod\Product\Entity\Promo;
use Box\Mod\Product\Entity\PromoRedemption;
use Box\Mod\Servicelicense\Entity\ServiceLicense;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;

use function Tests\Helpers\container;

function dependentDiscountContext(): array
{
    $config = ORMSetup::createAttributeMetadataConfig([PATH_MODS], true);
    $config->setUseSchemaEditorApi(true);
    $config->setProxyDir(sys_get_temp_dir());
    $config->setProxyNamespace('DeleteDependentDiscountTestProxies');
    $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $em = new EntityManager($connection, $config);
    (new SchemaTool($em))->createSchema(array_map($em->getClassMetadata(...), [
        Box\Mod\Order\Entity\ClientOrderCancelRequest::class,
        Order::class,
        Box\Mod\Order\Entity\OrderMeta::class,
        Box\Mod\Order\Entity\OrderStatus::class,
        ServiceLicense::class,
        Invoice::class,
        InvoiceItem::class,
        Box\Mod\Invoice\Entity\GatewayChargeAttempt::class,
        Box\Mod\Client\Entity\Client::class,
        Box\Mod\Client\Entity\ClientBalance::class,
        Product::class,
        Promo::class,
        PromoRedemption::class,
    ]));

    $backend = new Box\Mod\Servicelicense\Service();

    $subscription = new class {
        public function cancelForOrder(Order $order, bool $force = false): int
        {
            return 0;
        }
    };

    $system = new class {
        public function getParamValue(...$args): int
        {
            return 14;
        }
    };

    $di = container();
    $di['em'] = $em;

    $service = new Service();
    $service->setDi($di);
    $backend->setDi($di);

    $productService = new Box\Mod\Product\Service();
    $productService->setDi($di);

    $di['mod_service'] = $di->protect(fn (string $name): object => match (strtolower($name)) {
        'order' => $service, 'servicelicense' => $backend, 'invoice' => $subscription, 'product' => $productService, 'system' => $system,
    });

    return compact('connection', 'em', 'service');
}

function dependentDiscountOrder(EntityManager $em, array $attributes): Order
{
    $license = new ServiceLicense();
    $em->persist($license);
    $em->flush();

    $order = (new Order())->setServiceType('license')->setServiceId($license->getId())
        ->setClientId(7)->setCurrency('USD')->setStatus(Order::STATUS_PENDING_SETUP)
        ->setGroupMaster(true)->setInvoiceOption('issue-invoice')->setQuantity(1)
        ->setPrice(10)->setPeriod('1M')->setTitle('Order');
    foreach ($attributes as $setter => $value) {
        $order->{'set' . $setter}($value);
    }
    $em->persist($order);
    $em->flush();

    return $order;
}

/**
 * @param list<array{order: Order, price: float}> $lines
 */
function dependentDiscountInvoice(EntityManager $em, array $lines, ?Order $discountOrder = null, float $discount = 0.0): Invoice
{
    $invoice = (new Invoice())->setClientId(7)->setCurrency('USD')
        ->setStatus(Invoice::STATUS_UNPAID)->setIssued(true);
    $em->persist($invoice);
    $em->flush();

    foreach ($lines as $line) {
        $item = (new InvoiceItem())->setInvoice($invoice)->setType(InvoiceItem::TYPE_ORDER)
            ->setTask(InvoiceItem::TASK_ACTIVATE)->setRelId((string) $line['order']->getId())
            ->setOrderId($line['order']->getId())->setTitle($line['order']->getTitle() ?? 'Order')
            ->setPrice($line['price'])->setQuantity(1)->setTaxed(false)
            ->setStatus(InvoiceItem::STATUS_PENDING_PAYMENT);
        $em->persist($item);
        $line['order']->setUnpaidInvoiceId((int) $invoice->getId());
        $em->persist($line['order']);
    }

    if ($discountOrder !== null && $discount > 0) {
        $em->persist((new InvoiceItem())->setInvoice($invoice)->setType(InvoiceItem::TYPE_CUSTOM)
            ->setUnit('discount')->setRelId((string) $discountOrder->getId())
            ->setOrderId($discountOrder->getId())->setTitle('Discount')
            ->setPrice($discount * -1)->setQuantity(1)->setTaxed(false)
            ->setStatus(InvoiceItem::STATUS_PENDING_PAYMENT));
    }

    $em->flush();

    return $invoice;
}

function dependentDiscountProduct(EntityManager $em, string $title, string $type, array $config = []): Product
{
    $product = (new Product())->setTitle($title)->setType($type)->setConfig($config);
    $em->persist($product);
    $em->flush();

    return $product;
}

function dependentDiscountPromo(EntityManager $em, string $code, array $requiresProducts): Promo
{
    $promo = (new Promo())->setCode($code)->setType(Promo::PERCENTAGE)->setValue(100)
        ->setActive(true)->setRequiresProducts($requiresProducts);
    $em->persist($promo);
    $em->flush();

    return $promo;
}

function dependentDiscountRedemption(EntityManager $em, Promo $promo, int $orderId, int $invoiceId, float $amount): PromoRedemption
{
    $redemption = (new PromoRedemption())->setPromo($promo)->setClientId(7)
        ->setClientOrderId($orderId)->setInvoiceId($invoiceId)
        ->setPhase(PromoRedemption::PHASE_CHECKOUT)->setStatus(PromoRedemption::STATUS_RESERVED)
        ->setDiscountAmount($amount)->setCurrency('USD')
        ->setRequiredProductIds($promo->getRequiresProducts());
    $em->persist($redemption);
    $em->flush();

    return $redemption;
}

test('deleting the required product order removes the dependent promo discount', function (): void {
    $context = dependentDiscountContext();
    $em = $context['em'];

    $gateProduct = dependentDiscountProduct($em, 'GATE', 'product');
    $prizeProduct = dependentDiscountProduct($em, 'PRIZE', 'product');
    $promo = dependentDiscountPromo($em, 'PRIZE100', [(int) $gateProduct->getId()]);

    $gate = dependentDiscountOrder($em, ['ProductId' => $gateProduct->getId(), 'Price' => 200, 'Title' => 'GATE']);
    $prize = dependentDiscountOrder($em, [
        'ProductId' => $prizeProduct->getId(), 'Price' => 80, 'Title' => 'PRIZE',
        'Discount' => 80, 'PromoId' => $promo->getId(), 'PromoUsed' => 1,
    ]);
    $invoice = dependentDiscountInvoice($em, [
        ['order' => $gate, 'price' => 200],
        ['order' => $prize, 'price' => 80],
    ], $prize, 80);
    $redemption = dependentDiscountRedemption($em, $promo, (int) $prize->getId(), (int) $invoice->getId(), 80);
    $gateId = $gate->getId();
    $prizeId = $prize->getId();
    $invoiceId = $invoice->getId();
    $redemptionId = $redemption->getId();

    expect($context['service']->deleteFromOrder($gate))->toBeTrue();

    $em->clear();
    expect($em->find(Order::class, $gateId))->toBeNull();

    $remainingPrize = $em->find(Order::class, $prizeId);
    expect($remainingPrize)->not->toBeNull()
        ->and((float) $remainingPrize->getDiscount())->toBe(0.0)
        ->and($remainingPrize->getPromoId())->toBeNull()
        ->and($remainingPrize->getStatus())->toBe(Order::STATUS_PENDING_SETUP);

    $connection = $context['connection'];
    expect((int) $connection->fetchOne("SELECT COUNT(*) FROM invoice_item WHERE invoice_id = ? AND unit = 'discount'", [$invoiceId]))->toBe(0)
        ->and((float) $connection->fetchOne('SELECT COALESCE(SUM(price * quantity), 0) FROM invoice_item WHERE invoice_id = ?', [$invoiceId]))->toBe(80.0)
        ->and($em->find(PromoRedemption::class, $redemptionId)->getStatus())->toBe(PromoRedemption::STATUS_RELEASED);
});

test('deleting the hosting order removes the free domain discount', function (): void {
    $context = dependentDiscountContext();
    $em = $context['em'];

    $hostingProduct = dependentDiscountProduct($em, 'Hosting', 'hosting', [
        'free_domain' => true, 'free_tlds' => ['.com'], 'free_domain_periods' => ['1Y'],
    ]);
    $domainProduct = dependentDiscountProduct($em, 'Domain', 'domain');

    $hosting = dependentDiscountOrder($em, [
        'ProductId' => $hostingProduct->getId(), 'Price' => 100, 'Title' => 'Hosting',
        'Period' => '1Y', 'GroupId' => 'family-1',
        'Config' => ['domain' => ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com']],
    ]);
    $domain = dependentDiscountOrder($em, [
        'ProductId' => $domainProduct->getId(), 'Price' => 11.99, 'Title' => 'example.com',
        'Period' => '1Y', 'GroupId' => 'family-1', 'Discount' => 11.99,
        'Config' => ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com'],
    ]);
    $invoice = dependentDiscountInvoice($em, [
        ['order' => $hosting, 'price' => 100],
        ['order' => $domain, 'price' => 11.99],
    ], $domain, 11.99);

    expect($context['service']->deleteFromOrder($hosting))->toBeTrue();

    $em->clear();
    $remainingDomain = $em->find(Order::class, $domain->getId());
    expect($remainingDomain)->not->toBeNull()
        ->and((float) $remainingDomain->getDiscount())->toBe(0.0)
        ->and($remainingDomain->getStatus())->toBe(Order::STATUS_PENDING_SETUP);

    $connection = $context['connection'];
    expect((int) $connection->fetchOne("SELECT COUNT(*) FROM invoice_item WHERE invoice_id = ? AND unit = 'discount'", [$invoice->getId()]))->toBe(0)
        ->and((float) $connection->fetchOne('SELECT COALESCE(SUM(price * quantity), 0) FROM invoice_item WHERE invoice_id = ?', [$invoice->getId()]))->toBe(11.99);
});

test('deleting an unrelated order leaves an unconditional promo discount intact', function (): void {
    $context = dependentDiscountContext();
    $em = $context['em'];

    $gateProduct = dependentDiscountProduct($em, 'GATE', 'product');
    $prizeProduct = dependentDiscountProduct($em, 'PRIZE', 'product');
    $promo = dependentDiscountPromo($em, 'PRIZE100', []);

    $gate = dependentDiscountOrder($em, ['ProductId' => $gateProduct->getId(), 'Price' => 50, 'Title' => 'GATE']);
    $prize = dependentDiscountOrder($em, [
        'ProductId' => $prizeProduct->getId(), 'Price' => 80, 'Title' => 'PRIZE',
        'Discount' => 80, 'PromoId' => $promo->getId(), 'PromoUsed' => 1,
    ]);
    $invoice = dependentDiscountInvoice($em, [
        ['order' => $gate, 'price' => 50],
        ['order' => $prize, 'price' => 80],
    ], $prize, 80);
    $redemption = dependentDiscountRedemption($em, $promo, (int) $prize->getId(), (int) $invoice->getId(), 80);

    expect($context['service']->deleteFromOrder($gate))->toBeTrue();

    $em->clear();
    $remainingPrize = $em->find(Order::class, $prize->getId());
    expect((float) $remainingPrize->getDiscount())->toBe(80.0)
        ->and($remainingPrize->getPromoId())->toBe($promo->getId())
        ->and($em->find(PromoRedemption::class, $redemption->getId())->getStatus())->toBe(PromoRedemption::STATUS_RESERVED);

    $connection = $context['connection'];
    expect((float) $connection->fetchOne("SELECT price FROM invoice_item WHERE invoice_id = ? AND unit = 'discount'", [$invoice->getId()]))->toBe(-80.0);
});

test('deleting one of two required product orders keeps the promo discount', function (): void {
    $context = dependentDiscountContext();
    $em = $context['em'];

    $gateProduct = dependentDiscountProduct($em, 'GATE', 'product');
    $prizeProduct = dependentDiscountProduct($em, 'PRIZE', 'product');
    $promo = dependentDiscountPromo($em, 'PRIZE100', [(int) $gateProduct->getId()]);

    $gateOne = dependentDiscountOrder($em, ['ProductId' => $gateProduct->getId(), 'Price' => 200, 'Title' => 'GATE']);
    $gateTwo = dependentDiscountOrder($em, ['ProductId' => $gateProduct->getId(), 'Price' => 200, 'Title' => 'GATE']);
    $prize = dependentDiscountOrder($em, [
        'ProductId' => $prizeProduct->getId(), 'Price' => 80, 'Title' => 'PRIZE',
        'Discount' => 80, 'PromoId' => $promo->getId(), 'PromoUsed' => 1,
    ]);
    $invoice = dependentDiscountInvoice($em, [
        ['order' => $gateOne, 'price' => 200],
        ['order' => $gateTwo, 'price' => 200],
        ['order' => $prize, 'price' => 80],
    ], $prize, 80);
    $redemption = dependentDiscountRedemption($em, $promo, (int) $prize->getId(), (int) $invoice->getId(), 80);

    expect($context['service']->deleteFromOrder($gateOne))->toBeTrue();

    $em->clear();
    $remainingPrize = $em->find(Order::class, $prize->getId());
    expect((float) $remainingPrize->getDiscount())->toBe(80.0)
        ->and($em->find(PromoRedemption::class, $redemption->getId())->getStatus())->toBe(PromoRedemption::STATUS_RESERVED);

    $connection = $context['connection'];
    expect((float) $connection->fetchOne('SELECT COALESCE(SUM(price * quantity), 0) FROM invoice_item WHERE invoice_id = ?', [$invoice->getId()]))->toBe(200.0);
});

test('deleting the required product order removes only the dependent stacked promo share', function (): void {
    $context = dependentDiscountContext();
    $em = $context['em'];

    $gateProduct = dependentDiscountProduct($em, 'GATE', 'product');
    $prizeProduct = dependentDiscountProduct($em, 'PRIZE', 'product');
    $gatedPromo = dependentDiscountPromo($em, 'GATED50', [(int) $gateProduct->getId()]);
    $plainPromo = dependentDiscountPromo($em, 'PLAIN30', []);

    $gate = dependentDiscountOrder($em, ['ProductId' => $gateProduct->getId(), 'Price' => 200, 'Title' => 'GATE']);
    $prize = dependentDiscountOrder($em, [
        'ProductId' => $prizeProduct->getId(), 'Price' => 80, 'Title' => 'PRIZE',
        'Discount' => 80, 'PromoId' => $gatedPromo->getId(), 'PromoUsed' => 1,
    ]);
    $invoice = dependentDiscountInvoice($em, [
        ['order' => $gate, 'price' => 200],
        ['order' => $prize, 'price' => 80],
    ], $prize, 80);
    $gatedRedemption = dependentDiscountRedemption($em, $gatedPromo, (int) $prize->getId(), (int) $invoice->getId(), 50);
    $plainRedemption = dependentDiscountRedemption($em, $plainPromo, (int) $prize->getId(), (int) $invoice->getId(), 30);

    expect($context['service']->deleteFromOrder($gate))->toBeTrue();

    $em->clear();
    $remainingPrize = $em->find(Order::class, $prize->getId());
    expect((float) $remainingPrize->getDiscount())->toBe(30.0)
        ->and($remainingPrize->getPromoId())->toBe($plainPromo->getId())
        ->and($em->find(PromoRedemption::class, $gatedRedemption->getId())->getStatus())->toBe(PromoRedemption::STATUS_RELEASED)
        ->and($em->find(PromoRedemption::class, $plainRedemption->getId())->getStatus())->toBe(PromoRedemption::STATUS_RESERVED);

    $connection = $context['connection'];
    expect((float) $connection->fetchOne("SELECT price FROM invoice_item WHERE invoice_id = ? AND unit = 'discount'", [$invoice->getId()]))->toBe(-30.0)
        ->and((float) $connection->fetchOne('SELECT COALESCE(SUM(price * quantity), 0) FROM invoice_item WHERE invoice_id = ?', [$invoice->getId()]))->toBe(50.0);
});

test('requirements added to a promotion after checkout do not revoke its discount', function (): void {
    $context = dependentDiscountContext();
    $em = $context['em'];

    $gateProduct = dependentDiscountProduct($em, 'GATE', 'product');
    $prizeProduct = dependentDiscountProduct($em, 'PRIZE', 'product');
    // The promotion is unconditional at checkout and gains its requirement
    // only afterwards, so the redemption snapshot is empty.
    $promo = dependentDiscountPromo($em, 'PLAIN100', [(int) $gateProduct->getId()]);

    $gate = dependentDiscountOrder($em, ['ProductId' => $gateProduct->getId(), 'Price' => 50, 'Title' => 'GATE']);
    $prize = dependentDiscountOrder($em, [
        'ProductId' => $prizeProduct->getId(), 'Price' => 80, 'Title' => 'PRIZE',
        'Discount' => 80, 'PromoId' => $promo->getId(), 'PromoUsed' => 1,
    ]);
    $invoice = dependentDiscountInvoice($em, [
        ['order' => $gate, 'price' => 50],
        ['order' => $prize, 'price' => 80],
    ], $prize, 80);
    $redemption = dependentDiscountRedemption($em, $promo, (int) $prize->getId(), (int) $invoice->getId(), 80);
    $redemption->setRequiredProductIds([]);
    $em->flush();

    expect($context['service']->deleteFromOrder($gate))->toBeTrue();

    $em->clear();
    $remainingPrize = $em->find(Order::class, $prize->getId());
    expect((float) $remainingPrize->getDiscount())->toBe(80.0)
        ->and($remainingPrize->getPromoId())->toBe($promo->getId())
        ->and($em->find(PromoRedemption::class, $redemption->getId())->getStatus())->toBe(PromoRedemption::STATUS_RESERVED);

    $connection = $context['connection'];
    expect((float) $connection->fetchOne("SELECT price FROM invoice_item WHERE invoice_id = ? AND unit = 'discount'", [$invoice->getId()]))->toBe(-80.0);
});

test('free domain discount is removed even when the offer is disabled after checkout', function (): void {
    $context = dependentDiscountContext();
    $em = $context['em'];

    $hostingProduct = dependentDiscountProduct($em, 'Hosting', 'hosting', []);
    $domainProduct = dependentDiscountProduct($em, 'Domain', 'domain');

    $hosting = dependentDiscountOrder($em, [
        'ProductId' => $hostingProduct->getId(), 'Price' => 100, 'Title' => 'Hosting',
        'Period' => '1Y', 'GroupId' => 'family-1',
        'Config' => ['domain' => ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com']],
    ]);
    $domain = dependentDiscountOrder($em, [
        'ProductId' => $domainProduct->getId(), 'Price' => 11.99, 'Title' => 'example.com',
        'Period' => '1Y', 'GroupId' => 'family-1', 'Discount' => 11.99,
        'Config' => ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com'],
    ]);
    $invoice = dependentDiscountInvoice($em, [
        ['order' => $hosting, 'price' => 100],
        ['order' => $domain, 'price' => 11.99],
    ], $domain, 11.99);

    expect($context['service']->deleteFromOrder($hosting))->toBeTrue();

    $em->clear();
    $remainingDomain = $em->find(Order::class, $domain->getId());
    expect((float) $remainingDomain->getDiscount())->toBe(0.0);

    $connection = $context['connection'];
    expect((int) $connection->fetchOne("SELECT COUNT(*) FROM invoice_item WHERE invoice_id = ? AND unit = 'discount'", [$invoice->getId()]))->toBe(0)
        ->and((float) $connection->fetchOne('SELECT COALESCE(SUM(price * quantity), 0) FROM invoice_item WHERE invoice_id = ?', [$invoice->getId()]))->toBe(11.99);
});

test('releasing a zero-value gated promo share still repairs the primary promo fields', function (): void {
    $context = dependentDiscountContext();
    $em = $context['em'];

    $gateProduct = dependentDiscountProduct($em, 'GATE', 'product');
    $prizeProduct = dependentDiscountProduct($em, 'PRIZE', 'product');
    $gatedPromo = dependentDiscountPromo($em, 'GATED0', [(int) $gateProduct->getId()]);
    $gatedPromo->setRecurring(true);
    $em->flush();
    $plainPromo = dependentDiscountPromo($em, 'PLAIN30', []);

    $gate = dependentDiscountOrder($em, ['ProductId' => $gateProduct->getId(), 'Price' => 200, 'Title' => 'GATE']);
    $prize = dependentDiscountOrder($em, [
        'ProductId' => $prizeProduct->getId(), 'Price' => 80, 'Title' => 'PRIZE',
        'Discount' => 30, 'PromoId' => $gatedPromo->getId(), 'PromoRecurring' => true, 'PromoUsed' => 1,
    ]);
    $invoice = dependentDiscountInvoice($em, [
        ['order' => $gate, 'price' => 200],
        ['order' => $prize, 'price' => 80],
    ], $prize, 30);
    $gatedRedemption = dependentDiscountRedemption($em, $gatedPromo, (int) $prize->getId(), (int) $invoice->getId(), 0);
    $plainRedemption = dependentDiscountRedemption($em, $plainPromo, (int) $prize->getId(), (int) $invoice->getId(), 30);

    expect($context['service']->deleteFromOrder($gate))->toBeTrue();

    $em->clear();
    $remainingPrize = $em->find(Order::class, $prize->getId());
    expect((float) $remainingPrize->getDiscount())->toBe(30.0)
        ->and($remainingPrize->getPromoId())->toBe($plainPromo->getId())
        ->and($remainingPrize->isPromoRecurring())->toBeFalse()
        ->and($em->find(PromoRedemption::class, $gatedRedemption->getId())->getStatus())->toBe(PromoRedemption::STATUS_RELEASED)
        ->and($em->find(PromoRedemption::class, $plainRedemption->getId())->getStatus())->toBe(PromoRedemption::STATUS_RESERVED);

    $connection = $context['connection'];
    expect((float) $connection->fetchOne("SELECT price FROM invoice_item WHERE invoice_id = ? AND unit = 'discount'", [$invoice->getId()]))->toBe(-30.0);
});
