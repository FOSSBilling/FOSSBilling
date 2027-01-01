<?php

declare(strict_types=1);

use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Invoice\Entity\InvoiceItem;
use Box\Mod\Invoice\Entity\PayGateway;
use Box\Mod\Invoice\Entity\Transaction;
use Box\Mod\Order\Entity\Order;
use Box\Mod\Order\Service;
use Box\Mod\Product\Entity\Product;
use Box\Mod\Product\Entity\Promo;
use Box\Mod\Product\Entity\PromoRedemption;
use Box\Mod\Servicelicense\Entity\ServiceLicense;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;

use function Tests\Helpers\container;

function dependentDiscountContext(?Connection $connection = null): array
{
    $config = ORMSetup::createAttributeMetadataConfig([PATH_MODS], true);
    $config->setUseSchemaEditorApi(true);
    $config->setProxyDir(sys_get_temp_dir());
    $config->setProxyNamespace('DeleteDependentDiscountTestProxies');
    $connection ??= DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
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
        PayGateway::class,
        Transaction::class,
        Box\Mod\Client\Entity\Client::class,
        Box\Mod\Client\Entity\ClientBalance::class,
        Product::class,
        Promo::class,
        PromoRedemption::class,
    ]));

    $backend = new Box\Mod\Servicelicense\Service();

    $subscription = new class {
        public ?Closure $onCancel = null;

        public function cancelForOrder(Order $order, bool $force = false): int
        {
            if ($this->onCancel !== null) {
                ($this->onCancel)($order);
            }

            return 0;
        }
    };

    $system = new class {
        public function getParamValue(...$args): int
        {
            return 14;
        }

        public function reserveNextNumericParamValue(...$args): int
        {
            return 99;
        }
    };

    $di = container();
    $di['em'] = $em;

    $service = new Service();
    $service->setDi($di);
    $backend->setDi($di);

    $productService = new Box\Mod\Product\Service();
    $productService->setDi($di);

    $invoiceService = new Box\Mod\Invoice\Service();
    $invoiceService->setDi($di);

    $authService = new class {
        public bool $adminLoggedIn = false;

        public function isAdminLoggedIn(): bool
        {
            return $this->adminLoggedIn;
        }
    };

    $staffService = new class {
        public bool $allowInvoice = true;
        public bool $allowPromos = true;

        public function checkPermissionsAndThrowException(string $module, ?string $key = null, mixed $constraint = null, mixed $member = null): void
        {
            $allowed = match ([$module, $key]) {
                ['invoice', 'manage_invoices'] => $this->allowInvoice,
                ['product', 'manage_promos'] => $this->allowPromos,
                default => true,
            };
            if (!$allowed) {
                throw new FOSSBilling\Core\Exception\InformationException('You need the "' . $module . '.' . $key . '" permission to perform this action', [], 403);
            }
        }
    };

    $di['auth'] = $authService;

    $currencyService = new class {
        public function getCurrencyRepository(): object
        {
            return new class {
                public function findOneByCode(string $code): ?Box\Mod\Currency\Entity\Currency
                {
                    return (new Box\Mod\Currency\Entity\Currency($code))->setConversionRate(3);
                }
            };
        }
    };

    $di['mod_service'] = $di->protect(fn (string $name, string $sub = ''): object => match (strtolower($name . '/' . $sub)) {
        'order/' => $service,
        'servicelicense/' => $backend,
        'invoice/subscription' => $subscription,
        'invoice/' => $invoiceService,
        'product/' => $productService,
        'currency/' => $currencyService,
        'staff/' => $staffService,
        'system/' => $system,
        default => throw new RuntimeException('Unexpected module service ' . $name . '/' . $sub),
    });

    return ['connection' => $connection, 'em' => $em, 'service' => $service, 'subscription' => $subscription, 'auth' => $authService, 'staff' => $staffService, 'invoice' => $invoiceService];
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
        ->setRequiredProductIds($promo->getRequiresProducts())
        ->setFreeSetup($promo->isFreeSetup());
    $em->persist($redemption);
    $em->flush();

    return $redemption;
}

/**
 * An add-on and a parent on separate unpaid invoices, the fixture shape
 * shared by the combined-deletion tests.
 *
 * @return array{addon: Order, parent: Order, addonInvoice: Invoice, parentInvoice: ?Invoice}
 */
function dependentDiscountAddonParent(EntityManager $em, bool $linkParent = true): array
{
    $addonProduct = dependentDiscountProduct($em, 'Addon', 'product');
    $parentProduct = dependentDiscountProduct($em, 'Parent', 'product');

    $addon = dependentDiscountOrder($em, ['ProductId' => $addonProduct->getId(), 'Price' => 50, 'Title' => 'Addon']);
    $addonInvoice = dependentDiscountInvoice($em, [['order' => $addon, 'price' => 50]]);

    $parent = dependentDiscountOrder($em, ['ProductId' => $parentProduct->getId(), 'Price' => 100, 'Title' => 'Parent']);
    $parentInvoice = $linkParent ? dependentDiscountInvoice($em, [['order' => $parent, 'price' => 100]]) : null;

    return ['addon' => $addon, 'parent' => $parent, 'addonInvoice' => $addonInvoice, 'parentInvoice' => $parentInvoice];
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

test('deleting hosting removes its domain offer and preserves promo rounding', function (bool $promoRounding): void {
    $context = dependentDiscountContext();
    $em = $context['em'];

    $hostingProduct = dependentDiscountProduct($em, 'Hosting', 'hosting');
    $domainProduct = dependentDiscountProduct($em, 'Domain', 'domain');

    $discount = $promoRounding ? 28.03 : 11.99;
    $hosting = dependentDiscountOrder($em, [
        'ProductId' => $hostingProduct->getId(), 'Price' => 100, 'Title' => 'Hosting',
        'Period' => '1Y', 'GroupId' => 'family-1',
        'Config' => ['domain' => ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com']],
    ]);
    $domain = dependentDiscountOrder($em, [
        'ProductId' => $domainProduct->getId(), 'Price' => 40, 'Title' => 'example.com',
        'Period' => '1Y', 'GroupId' => 'family-1', 'Discount' => $discount,
        'Config' => ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com'],
    ]);
    $invoice = dependentDiscountInvoice($em, [
        ['order' => $hosting, 'price' => 100],
        ['order' => $domain, 'price' => 40],
    ], $domain, $discount);
    if ($promoRounding) {
        foreach (['FIRST20', 'SECOND20'] as $code) {
            $promo = dependentDiscountPromo($em, $code, []);
            dependentDiscountRedemption($em, $promo, $domain->getId(), $invoice->getId(), 14.01);
        }
    }

    expect($context['service']->deleteFromOrder($hosting))->toBeTrue();

    $em->clear();
    $remainingDomain = $em->find(Order::class, $domain->getId());
    expect($remainingDomain)->not->toBeNull()
        ->and((float) $remainingDomain->getDiscount())->toBe($promoRounding ? $discount : 0.0)
        ->and($remainingDomain->getStatus())->toBe(Order::STATUS_PENDING_SETUP);

    $connection = $context['connection'];
    expect((int) $connection->fetchOne("SELECT COUNT(*) FROM invoice_item WHERE invoice_id = ? AND unit = 'discount'", [$invoice->getId()]))->toBe($promoRounding ? 1 : 0)
        ->and(round((float) $connection->fetchOne('SELECT COALESCE(SUM(price * quantity), 0) FROM invoice_item WHERE invoice_id = ?', [$invoice->getId()]), 2))->toBe($promoRounding ? 11.97 : 40.0);
})->with(['free domain' => false, 'converted promo shares' => true]);

test('staff without billing grants may delete an unrelated order beside an unconditional promo', function (): void {
    $context = dependentDiscountContext();
    $em = $context['em'];
    $connection = $context['connection'];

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

    // The unconditional promotion needs no reconciliation, so the invoice
    // and promotion grants must not gate this deletion.
    $context['auth']->adminLoggedIn = true;
    $context['staff']->allowInvoice = false;
    $context['staff']->allowPromos = false;

    expect($context['service']->deleteFromOrder($gate, false, true))->toBeTrue();

    $em->clear();
    expect((float) $em->find(Order::class, $prize->getId())->getDiscount())->toBe(80.0)
        ->and($em->find(PromoRedemption::class, $redemption->getId())->getStatus())->toBe(PromoRedemption::STATUS_RESERVED)
        ->and((float) $connection->fetchOne("SELECT price FROM invoice_item WHERE invoice_id = ? AND unit = 'discount'", [$invoice->getId()]))->toBe(-80.0);
});

test('staff without billing grants cannot delete hosting behind a free domain discount', function (): void {
    $context = dependentDiscountContext();
    $em = $context['em'];
    $connection = $context['connection'];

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
    $hostingId = $hosting->getId();

    $context['auth']->adminLoggedIn = true;
    $context['staff']->allowInvoice = false;

    expect(fn () => $context['service']->deleteFromOrder($hosting, false, true))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'manage_invoices');

    $em = new EntityManager($connection, $em->getConfiguration());
    $em->clear();
    expect($em->find(Order::class, $hostingId))->not->toBeNull()
        ->and((float) $em->find(Order::class, $domain->getId())->getDiscount())->toBe(11.99);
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

    $gateTwoId = $gateTwo->getId();
    $prizeId = $prize->getId();
    $em->clear();
    expect($context['service']->deleteFromOrder($em->find(Order::class, $gateTwoId)))->toBeTrue();

    $em->clear();
    expect((float) $em->find(Order::class, $prizeId)->getDiscount())->toBe(0.0)
        ->and($em->find(PromoRedemption::class, $redemption->getId())->getStatus())->toBe(PromoRedemption::STATUS_RELEASED)
        ->and((int) $connection->fetchOne("SELECT COUNT(*) FROM invoice_item WHERE invoice_id = ? AND unit = 'discount'", [$invoice->getId()]))->toBe(0);
});

test('deleting the required product order removes only the dependent stacked promo share', function (int $quantity, float $retained): void {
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
    $discountLine = $em->getRepository(InvoiceItem::class)->findOneBy(['invoice' => $invoice, 'unit' => 'discount']);
    $discountLine->setPrice(-80 / $quantity)->setQuantity($quantity);
    $gatedRedemption = dependentDiscountRedemption($em, $gatedPromo, (int) $prize->getId(), (int) $invoice->getId(), 80 - $retained);
    $plainRedemption = dependentDiscountRedemption($em, $plainPromo, (int) $prize->getId(), (int) $invoice->getId(), $retained);

    expect($context['service']->deleteFromOrder($gate))->toBeTrue();

    $em->clear();
    $remainingPrize = $em->find(Order::class, $prize->getId());
    expect((float) $remainingPrize->getDiscount())->toBe($retained)
        ->and($remainingPrize->getPromoId())->toBe($plainPromo->getId())
        ->and($em->find(PromoRedemption::class, $gatedRedemption->getId())->getStatus())->toBe(PromoRedemption::STATUS_RELEASED)
        ->and($em->find(PromoRedemption::class, $plainRedemption->getId())->getStatus())->toBe(PromoRedemption::STATUS_RESERVED);

    $connection = $context['connection'];
    expect((float) $connection->fetchOne("SELECT price * quantity FROM invoice_item WHERE invoice_id = ? AND unit = 'discount'", [$invoice->getId()]))->toBe(-$retained)
        ->and(round((float) $connection->fetchOne('SELECT SUM(price * quantity) FROM invoice_item WHERE invoice_id = ?', [$invoice->getId()]), 2))->toBe(round(80 - $retained, 2));
})->with([
    'quantity one' => [1, 30.0],
    'quantity two with an odd-cent remainder' => [2, 29.99],
]);

test('separate deletions remove the rounding remainder with the final promo share', function (int $reissues): void {
    $context = dependentDiscountContext();
    $em = $context['em'];
    $firstProduct = dependentDiscountProduct($em, 'First requirement', 'product');
    $secondProduct = dependentDiscountProduct($em, 'Second requirement', 'product');
    $firstPromo = dependentDiscountPromo($em, 'FIRST', [$firstProduct->getId()]);
    $secondPromo = dependentDiscountPromo($em, 'SECOND', [$secondProduct->getId()]);
    $first = dependentDiscountOrder($em, ['ProductId' => $firstProduct->getId()]);
    $second = dependentDiscountOrder($em, ['ProductId' => $secondProduct->getId()]);
    $prize = dependentDiscountOrder($em, ['Price' => 40, 'Discount' => 28.03, 'PromoId' => $firstPromo->getId(), 'PromoUsed' => 1]);
    $invoice = dependentDiscountInvoice($em, [
        ['order' => $first, 'price' => 10],
        ['order' => $second, 'price' => 10],
        ['order' => $prize, 'price' => 40],
    ], $prize, 28.03);
    $firstRedemption = dependentDiscountRedemption($em, $firstPromo, $prize->getId(), $invoice->getId(), 14.01);
    $secondRedemption = dependentDiscountRedemption($em, $secondPromo, $prize->getId(), $invoice->getId(), 14.01);

    expect($context['service']->deleteFromOrder($first))->toBeTrue();
    $em->clear();
    expect((float) $em->find(Order::class, $prize->getId())->getDiscount())->toBe(14.02)
        ->and($em->find(PromoRedemption::class, $firstRedemption->getId())->getStatus())->toBe(PromoRedemption::STATUS_RELEASED)
        ->and($em->find(PromoRedemption::class, $secondRedemption->getId())->getStatus())->toBe(PromoRedemption::STATUS_RESERVED);

    $invoiceId = $invoice->getId();
    for ($i = 0; $i < $reissues; ++$i) {
        $invoiceId = $context['invoice']->reissueInvoice($em->find(Invoice::class, $invoiceId));
    }
    $em->clear();
    expect($em->find(PromoRedemption::class, $firstRedemption->getId())->getInvoiceId())->toBe($invoice->getId())
        ->and($em->find(PromoRedemption::class, $secondRedemption->getId())->getInvoiceId())->toBe($invoiceId);

    expect($context['service']->deleteFromOrder($em->find(Order::class, $second->getId())))->toBeTrue();
    $em->clear();
    expect((float) $em->find(Order::class, $prize->getId())->getDiscount())->toBe(0.0)
        ->and($em->find(PromoRedemption::class, $secondRedemption->getId())->getStatus())->toBe(PromoRedemption::STATUS_RELEASED)
        ->and((int) $context['connection']->fetchOne("SELECT COUNT(*) FROM invoice_item WHERE invoice_id = ? AND unit = 'discount'", [$invoiceId]))->toBe(0);
})->with(['same invoice' => 0, 'reissued twice' => 2]);

test('deletion releases only the dependent application of a repeated promotion', function (bool $dependentFirst): void {
    $context = dependentDiscountContext();
    $em = $context['em'];
    $connection = $context['connection'];

    $gateProduct = dependentDiscountProduct($em, 'Gate', 'product');
    $promo = dependentDiscountPromo($em, 'REPEATED20', []);
    $promo->setValue(20)->setUsed(2);
    $gate = dependentDiscountOrder($em, ['ProductId' => $gateProduct->getId()]);
    $prize = dependentDiscountOrder($em, ['Price' => 100, 'Discount' => 40, 'PromoId' => $promo->getId(), 'PromoUsed' => 1]);
    $invoice = dependentDiscountInvoice($em, [
        ['order' => $gate, 'price' => 10],
        ['order' => $prize, 'price' => 100],
    ], $prize, 40);
    $first = dependentDiscountRedemption($em, $promo, $prize->getId(), $invoice->getId(), 20);
    $second = dependentDiscountRedemption($em, $promo, $prize->getId(), $invoice->getId(), 20);
    [$dependent, $unconditional] = $dependentFirst ? [$first, $second] : [$second, $first];
    $dependent->setRequiredProductIds([$gateProduct->getId()]);
    $em->flush();

    expect($context['service']->deleteFromOrder($gate))->toBeTrue();

    $em->clear();
    $savedPrize = $em->find(Order::class, $prize->getId());
    expect((float) $savedPrize->getDiscount())->toBe(20.0)
        ->and($savedPrize->getPromoId())->toBe($promo->getId())
        ->and($em->find(PromoRedemption::class, $dependent->getId())->getStatus())->toBe(PromoRedemption::STATUS_RELEASED)
        ->and($em->find(PromoRedemption::class, $unconditional->getId())->getStatus())->toBe(PromoRedemption::STATUS_RESERVED)
        ->and($em->find(Promo::class, $promo->getId())->getUsed())->toBe(1)
        ->and((float) $connection->fetchOne("SELECT price FROM invoice_item WHERE invoice_id = ? AND unit = 'discount'", [$invoice->getId()]))->toBe(-20.0);
})->with(['dependent first' => true, 'unconditional first' => false]);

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

test('deleting an order is rejected while its invoice has a processing payment', function (): void {
    $context = dependentDiscountContext();
    $em = $context['em'];
    $connection = $context['connection'];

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
    dependentDiscountRedemption($em, $promo, (int) $prize->getId(), (int) $invoice->getId(), 80);

    $gateway = (new PayGateway())->setGateway('Stripe');
    $em->persist($gateway);
    $em->flush();
    $em->persist((new Transaction())->setInvoice($invoice)->setGateway($gateway)
        ->setAmount('200.00')->setCurrency('USD')
        ->setStatus(Transaction::STATUS_PROCESSING)->setTxnStatus('processing'));
    $em->flush();

    $gateId = $gate->getId();
    $licenseId = $gate->getServiceId();

    expect(fn () => $context['service']->deleteFromOrder($gate))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'being processed');

    $em->clear();
    expect($em->find(Order::class, $gateId))->not->toBeNull()
        ->and($em->find(ServiceLicense::class, $licenseId))->not->toBeNull()
        ->and(Box\Mod\Order\DeletionRecovery::isHeld($connection, (int) $gateId))->toBeFalse()
        ->and((float) $em->find(Order::class, $prize->getId())->getDiscount())->toBe(80.0)
        ->and((int) $connection->fetchOne('SELECT COUNT(*) FROM invoice_item WHERE invoice_id = ?', [$invoice->getId()]))->toBe(3);
});

test('deleting hosting from a merged renewal invoice leaves the renewal promo intact', function (): void {
    $context = dependentDiscountContext();
    $em = $context['em'];
    $connection = $context['connection'];

    $hostingProduct = dependentDiscountProduct($em, 'Hosting', 'hosting', [
        'free_domain' => true, 'free_tlds' => ['.com'], 'free_domain_periods' => ['1Y'],
    ]);
    $domainProduct = dependentDiscountProduct($em, 'Domain', 'domain');
    $promo = dependentDiscountPromo($em, 'RENEW5', []);
    $promo->setRecurring(true);
    $em->flush();

    $hosting = dependentDiscountOrder($em, [
        'ProductId' => $hostingProduct->getId(), 'Price' => 100, 'Title' => 'Hosting',
        'Status' => Order::STATUS_ACTIVE, 'Period' => '1Y', 'GroupId' => 'family-1',
        'Config' => ['domain' => ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com']],
    ]);
    $domain = dependentDiscountOrder($em, [
        'ProductId' => $domainProduct->getId(), 'Price' => 11.99, 'Title' => 'example.com',
        'Status' => Order::STATUS_ACTIVE, 'Period' => '1Y', 'GroupId' => 'family-1', 'Discount' => 11.99,
        'Config' => ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com'],
    ]);

    $invoice = (new Invoice())->setClientId(7)->setCurrency('USD')
        ->setStatus(Invoice::STATUS_UNPAID)->setIssued(true);
    $em->persist($invoice);
    $em->flush();
    foreach ([[$hosting, 100], [$domain, 11.99]] as [$lineOrder, $price]) {
        $em->persist((new InvoiceItem())->setInvoice($invoice)->setType(InvoiceItem::TYPE_ORDER)
            ->setTask(InvoiceItem::TASK_RENEW)->setRelId((string) $lineOrder->getId())
            ->setOrderId($lineOrder->getId())->setTitle($lineOrder->getTitle() ?? 'Order')
            ->setPrice($price)->setQuantity(1)->setTaxed(false)
            ->setStatus(InvoiceItem::STATUS_PENDING_PAYMENT));
        $lineOrder->setUnpaidInvoiceId((int) $invoice->getId());
        $em->persist($lineOrder);
    }
    $em->persist((new InvoiceItem())->setInvoice($invoice)->setType(InvoiceItem::TYPE_CUSTOM)
        ->setUnit('discount')->setRelId((string) $domain->getId())->setOrderId($domain->getId())
        ->setTitle('Discount')->setPrice(-5)->setQuantity(1)->setTaxed(false)
        ->setStatus(InvoiceItem::STATUS_PENDING_PAYMENT));
    $em->flush();

    $redemption = dependentDiscountRedemption($em, $promo, (int) $domain->getId(), (int) $invoice->getId(), 5);
    $redemption->setPhase(PromoRedemption::PHASE_RENEWAL);
    $em->flush();

    expect($context['service']->deleteFromOrder($hosting))->toBeTrue();

    $em->clear();
    $remainingDomain = $em->find(Order::class, $domain->getId());
    expect((float) $remainingDomain->getDiscount())->toBe(11.99)
        ->and($em->find(PromoRedemption::class, $redemption->getId())->getStatus())->toBe(PromoRedemption::STATUS_RESERVED)
        ->and((float) $connection->fetchOne("SELECT price FROM invoice_item WHERE invoice_id = ? AND unit = 'discount'", [$invoice->getId()]))->toBe(-5.0);
});

test('discount cleanup follows the invoice that owns the lines after a reissue during deletion', function (): void {
    $context = dependentDiscountContext();
    $em = $context['em'];
    $connection = $context['connection'];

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
    dependentDiscountRedemption($em, $promo, (int) $prize->getId(), (int) $invoice->getId(), 80);

    $replacement = (new Invoice())->setClientId(7)->setCurrency('USD')
        ->setStatus(Invoice::STATUS_UNPAID)->setIssued(true);
    $em->persist($replacement);
    $em->flush();
    foreach ([[$gate, 200], [$prize, 80]] as [$lineOrder, $price]) {
        $em->persist((new InvoiceItem())->setInvoice($replacement)->setType(InvoiceItem::TYPE_ORDER)
            ->setTask(InvoiceItem::TASK_ACTIVATE)->setRelId((string) $lineOrder->getId())
            ->setOrderId($lineOrder->getId())->setTitle($lineOrder->getTitle() ?? 'Order')
            ->setPrice($price)->setQuantity(1)->setTaxed(false)
            ->setStatus(InvoiceItem::STATUS_PENDING_PAYMENT));
    }
    $em->persist((new InvoiceItem())->setInvoice($replacement)->setType(InvoiceItem::TYPE_CUSTOM)
        ->setUnit('discount')->setRelId((string) $prize->getId())->setOrderId($prize->getId())
        ->setTitle('Discount')->setPrice(-80)->setQuantity(1)->setTaxed(false)
        ->setStatus(InvoiceItem::STATUS_PENDING_PAYMENT));
    $em->flush();

    $gateId = $gate->getId();
    $prizeId = $prize->getId();
    $replacementId = $replacement->getId();
    $context['subscription']->onCancel = function () use ($connection, $invoice, $gateId, $prizeId, $replacementId): void {
        $connection->executeStatement('UPDATE invoice SET status = ? WHERE id = ?', [Invoice::STATUS_CANCELED, $invoice->getId()]);
        $connection->executeStatement('UPDATE client_order SET unpaid_invoice_id = ? WHERE id IN (?, ?)', [$replacementId, $gateId, $prizeId]);
        $connection->executeStatement('UPDATE promo_redemption SET invoice_id = ? WHERE invoice_id = ?', [$replacementId, $invoice->getId()]);
    };

    expect($context['service']->deleteFromOrder($gate))->toBeTrue();

    $em->clear();
    expect((float) $em->find(Order::class, $prizeId)->getDiscount())->toBe(0.0)
        ->and((int) $connection->fetchOne("SELECT COUNT(*) FROM invoice_item WHERE invoice_id = ? AND unit = 'discount'", [$replacementId]))->toBe(0)
        ->and((float) $connection->fetchOne('SELECT COALESCE(SUM(price * quantity), 0) FROM invoice_item WHERE invoice_id = ?', [$replacementId]))->toBe(80.0);
});

test('a combined deletion reloads later targets after a reissue resets the manager', function (): void {
    $context = dependentDiscountContext();
    $em = $context['em'];
    $connection = $context['connection'];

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
    dependentDiscountRedemption($em, $promo, (int) $prize->getId(), (int) $invoice->getId(), 80);

    $replacement = (new Invoice())->setClientId(7)->setCurrency('USD')
        ->setStatus(Invoice::STATUS_UNPAID)->setIssued(true);
    $em->persist($replacement);
    $em->flush();
    foreach ([[$gate, 200], [$prize, 80]] as [$lineOrder, $price]) {
        $em->persist((new InvoiceItem())->setInvoice($replacement)->setType(InvoiceItem::TYPE_ORDER)
            ->setTask(InvoiceItem::TASK_ACTIVATE)->setRelId((string) $lineOrder->getId())
            ->setOrderId($lineOrder->getId())->setTitle($lineOrder->getTitle() ?? 'Order')
            ->setPrice($price)->setQuantity(1)->setTaxed(false)
            ->setStatus(InvoiceItem::STATUS_PENDING_PAYMENT));
    }
    $em->persist((new InvoiceItem())->setInvoice($replacement)->setType(InvoiceItem::TYPE_CUSTOM)
        ->setUnit('discount')->setRelId((string) $prize->getId())->setOrderId($prize->getId())
        ->setTitle('Discount')->setPrice(-80)->setQuantity(1)->setTaxed(false)
        ->setStatus(InvoiceItem::STATUS_PENDING_PAYMENT));
    $em->flush();

    $gateId = $gate->getId();
    $prizeId = $prize->getId();
    $replacementId = $replacement->getId();
    $context['subscription']->onCancel = function () use ($connection, $invoice, $gateId, $prizeId, $replacementId): void {
        $connection->executeStatement('UPDATE invoice SET status = ? WHERE id = ?', [Invoice::STATUS_CANCELED, $invoice->getId()]);
        $connection->executeStatement('UPDATE client_order SET unpaid_invoice_id = ? WHERE id IN (?, ?)', [$replacementId, $gateId, $prizeId]);
        $connection->executeStatement('UPDATE promo_redemption SET invoice_id = ? WHERE invoice_id = ?', [$replacementId, $invoice->getId()]);
    };

    expect($context['service']->deleteFromOrderSet([$gate, $prize]))->toBeTrue();

    $em->clear();
    expect($em->find(Order::class, $gateId))->toBeNull()
        ->and($em->find(Order::class, $prizeId))->toBeNull()
        ->and((int) $connection->fetchOne('SELECT COUNT(*) FROM invoice_item WHERE invoice_id = ?', [$replacementId]))->toBe(0);
});

test('deleting the required order also restores a waived setup fee granted by the released promo', function (): void {
    $context = dependentDiscountContext();
    $em = $context['em'];
    $connection = $context['connection'];

    $gateProduct = dependentDiscountProduct($em, 'GATE', 'product');
    $prizeProduct = dependentDiscountProduct($em, 'PRIZE', 'product');
    $promo = dependentDiscountPromo($em, 'PRIZE100', [(int) $gateProduct->getId()]);
    $promo->setFreeSetup(true);
    $em->flush();

    $gate = dependentDiscountOrder($em, ['ProductId' => $gateProduct->getId(), 'Price' => 200, 'Title' => 'GATE']);
    $prize = dependentDiscountOrder($em, [
        'ProductId' => $prizeProduct->getId(), 'Price' => 80, 'Title' => 'PRIZE',
        'Discount' => 80, 'PromoId' => $promo->getId(), 'PromoUsed' => 1,
        'Config' => ['setup_price' => 20, 'discount_setup' => 20, 'discount_setup_invoice' => 20, 'setup_price_invoice' => 20],
    ]);
    $invoice = dependentDiscountInvoice($em, [
        ['order' => $gate, 'price' => 200],
        ['order' => $prize, 'price' => 80],
    ], $prize, 80);
    $setupItem = (new InvoiceItem())->setInvoice($invoice)->setType(InvoiceItem::TYPE_CUSTOM)
        ->setUnit('service')->setTitle('PRIZE setup')->setPrice(0)->setQuantity(1)->setTaxed(false)
        ->setStatus(InvoiceItem::STATUS_PENDING_PAYMENT);
    $em->persist($setupItem);
    $em->flush();
    $prize->setConfig(array_merge($prize->getConfig() ?? [], ['setup_invoice_item_id' => $setupItem->getId()]));
    $em->persist($prize);
    $em->flush();
    $redemption = dependentDiscountRedemption($em, $promo, (int) $prize->getId(), (int) $invoice->getId(), 80);

    // Restored from the checkout snapshot even though free setup is
    // later disabled on the promotion itself.
    $promo->setFreeSetup(false);
    $em->flush();

    expect($context['service']->deleteFromOrder($gate))->toBeTrue();

    $em->clear();
    expect((float) $em->find(Order::class, $prize->getId())->getDiscount())->toBe(0.0)
        ->and($em->find(PromoRedemption::class, $redemption->getId())->getStatus())->toBe(PromoRedemption::STATUS_RELEASED)
        ->and((float) $connection->fetchOne("SELECT price FROM invoice_item WHERE invoice_id = ? AND unit = 'service'", [$invoice->getId()]))->toBe(20.0)
        ->and((float) $connection->fetchOne('SELECT COALESCE(SUM(price * quantity), 0) FROM invoice_item WHERE invoice_id = ?', [$invoice->getId()]))->toBe(100.0);

    $prizeId = $prize->getId();
    $em->clear();
    expect($context['service']->deleteFromOrder($em->find(Order::class, $prizeId)))->toBeTrue()
        ->and((int) $connection->fetchOne("SELECT COUNT(*) FROM invoice_item WHERE invoice_id = ? AND unit = 'service'", [$invoice->getId()]))->toBe(0);
});

test('a setup-only gated promotion is released and its waiver restored', function (): void {
    $context = dependentDiscountContext();
    $em = $context['em'];
    $connection = $context['connection'];

    $gateProduct = dependentDiscountProduct($em, 'GATE', 'product');
    $prizeProduct = dependentDiscountProduct($em, 'PRIZE', 'product');
    $promo = dependentDiscountPromo($em, 'FREESETUP', [(int) $gateProduct->getId()]);
    $promo->setFreeSetup(true);
    $em->flush();

    $gate = dependentDiscountOrder($em, ['ProductId' => $gateProduct->getId(), 'Price' => 200, 'Title' => 'GATE']);
    $prize = dependentDiscountOrder($em, [
        'ProductId' => $prizeProduct->getId(), 'Price' => 80, 'Title' => 'PRIZE',
        'PromoId' => $promo->getId(), 'PromoUsed' => 1,
        'Config' => ['setup_price' => 20, 'discount_setup' => 20, 'discount_setup_invoice' => 20, 'setup_price_invoice' => 20],
    ]);
    $invoice = dependentDiscountInvoice($em, [
        ['order' => $gate, 'price' => 200],
        ['order' => $prize, 'price' => 80],
    ]);
    $setupItem = (new InvoiceItem())->setInvoice($invoice)->setType(InvoiceItem::TYPE_CUSTOM)
        ->setUnit('service')->setTitle('PRIZE setup')->setPrice(0)->setQuantity(1)->setTaxed(false)
        ->setStatus(InvoiceItem::STATUS_PENDING_PAYMENT);
    $em->persist($setupItem);
    $em->flush();
    $prize->setConfig(array_merge($prize->getConfig() ?? [], ['setup_invoice_item_id' => $setupItem->getId()]));
    $em->persist($prize);
    $em->flush();
    $redemption = dependentDiscountRedemption($em, $promo, (int) $prize->getId(), (int) $invoice->getId(), 0);

    $context['auth']->adminLoggedIn = true;
    $context['staff']->allowInvoice = false;
    expect(fn () => $context['service']->deleteFromOrder($gate, false, true))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'manage_invoices');
    $context['staff']->allowInvoice = true;
    $em = new EntityManager($connection, $em->getConfiguration());
    $context['service']->getDi()['em'] = $em;
    $gate = $em->find(Order::class, $gate->getId());

    expect($context['service']->deleteFromOrder($gate))->toBeTrue();

    $em->clear();
    $remainingPrize = $em->find(Order::class, $prize->getId());
    expect($remainingPrize->getPromoId())->toBeNull()
        ->and($em->find(PromoRedemption::class, $redemption->getId())->getStatus())->toBe(PromoRedemption::STATUS_RELEASED)
        ->and((float) $connection->fetchOne("SELECT price FROM invoice_item WHERE invoice_id = ? AND unit = 'service'", [$invoice->getId()]))->toBe(20.0)
        ->and((float) $connection->fetchOne('SELECT COALESCE(SUM(price * quantity), 0) FROM invoice_item WHERE invoice_id = ?', [$invoice->getId()]))->toBe(100.0);
});

test('a staff-repriced setup line is left alone when the waiver is restored', function (): void {
    $context = dependentDiscountContext();
    $em = $context['em'];
    $connection = $context['connection'];

    $gateProduct = dependentDiscountProduct($em, 'GATE', 'product');
    $prizeProduct = dependentDiscountProduct($em, 'PRIZE', 'product');
    $promo = dependentDiscountPromo($em, 'PRIZE100', [(int) $gateProduct->getId()]);
    $promo->setFreeSetup(true);
    $em->flush();

    $gate = dependentDiscountOrder($em, ['ProductId' => $gateProduct->getId(), 'Price' => 200, 'Title' => 'GATE']);
    $prize = dependentDiscountOrder($em, [
        'ProductId' => $prizeProduct->getId(), 'Price' => 80, 'Title' => 'PRIZE',
        'Discount' => 80, 'PromoId' => $promo->getId(), 'PromoUsed' => 1,
        'Config' => ['setup_price' => 20, 'discount_setup' => 20, 'discount_setup_invoice' => 20, 'setup_price_invoice' => 20],
    ]);
    $invoice = dependentDiscountInvoice($em, [
        ['order' => $gate, 'price' => 200],
        ['order' => $prize, 'price' => 80],
    ], $prize, 80);
    $setupItem = (new InvoiceItem())->setInvoice($invoice)->setType(InvoiceItem::TYPE_CUSTOM)
        ->setUnit('service')->setTitle('PRIZE setup')->setPrice(5)->setQuantity(1)->setTaxed(false)
        ->setStatus(InvoiceItem::STATUS_PENDING_PAYMENT);
    $em->persist($setupItem);
    $em->flush();
    $prize->setConfig(array_merge($prize->getConfig() ?? [], ['setup_invoice_item_id' => $setupItem->getId()]));
    $em->persist($prize);
    $em->flush();
    $redemption = dependentDiscountRedemption($em, $promo, (int) $prize->getId(), (int) $invoice->getId(), 80);

    expect($context['service']->deleteFromOrder($gate))->toBeTrue();

    $em->clear();
    expect($em->find(PromoRedemption::class, $redemption->getId())->getStatus())->toBe(PromoRedemption::STATUS_RELEASED)
        ->and((float) $connection->fetchOne("SELECT price FROM invoice_item WHERE invoice_id = ? AND unit = 'service'", [$invoice->getId()]))->toBe(5.0);
});

test('legacy bundled orders created a second apart keep their free domain linkage', function (): void {
    $context = dependentDiscountContext();
    $em = $context['em'];
    $connection = $context['connection'];

    $hostingProduct = dependentDiscountProduct($em, 'Hosting', 'hosting', [
        'free_domain' => true, 'free_tlds' => ['.com'], 'free_domain_periods' => ['1Y'],
    ]);
    $domainProduct = dependentDiscountProduct($em, 'Domain', 'domain');
    $createdAt = new DateTimeImmutable('2026-01-01 10:00:00');

    $hosting = dependentDiscountOrder($em, [
        'ProductId' => $hostingProduct->getId(), 'Price' => 100, 'Title' => 'Hosting',
        'Period' => '1Y', 'GroupId' => '3_1', 'CreatedAt' => $createdAt,
        'Config' => ['domain' => ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com']],
    ]);
    $domain = dependentDiscountOrder($em, [
        'ProductId' => $domainProduct->getId(), 'Price' => 11.99, 'Title' => 'example.com',
        'Period' => '1Y', 'GroupId' => '3_2', 'CreatedAt' => $createdAt->modify('+1 second'), 'Discount' => 11.99,
        'Config' => ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com'],
    ]);
    $invoice = dependentDiscountInvoice($em, [
        ['order' => $hosting, 'price' => 100],
        ['order' => $domain, 'price' => 11.99],
    ], $domain, 11.99);
    // Checkout persists each order separately, so a valid pre-stamping
    // pair can cross a second boundary.
    $connection->executeStatement("UPDATE client_order SET created_at = '2026-01-01 10:00:00' WHERE id = ?", [$hosting->getId()]);
    $connection->executeStatement("UPDATE client_order SET created_at = '2026-01-01 10:00:01' WHERE id = ?", [$domain->getId()]);

    expect($context['service']->deleteFromOrder($hosting))->toBeTrue();

    $em->clear();
    expect((float) $em->find(Order::class, $domain->getId())->getDiscount())->toBe(0.0)
        ->and((int) $connection->fetchOne("SELECT COUNT(*) FROM invoice_item WHERE invoice_id = ? AND unit = 'discount'", [$invoice->getId()]))->toBe(0);
});

test('unrelated families from different carts do not link a free domain discount', function (): void {
    $context = dependentDiscountContext();
    $em = $context['em'];
    $connection = $context['connection'];

    $hostingProduct = dependentDiscountProduct($em, 'Hosting', 'hosting', [
        'free_domain' => true, 'free_tlds' => ['.com'], 'free_domain_periods' => ['1Y'],
    ]);
    $domainProduct = dependentDiscountProduct($em, 'Domain', 'domain');
    $createdAt = new DateTimeImmutable('2026-01-01 10:00:00');

    $hosting = dependentDiscountOrder($em, [
        'ProductId' => $hostingProduct->getId(), 'Price' => 100, 'Title' => 'Hosting',
        'Period' => '1Y', 'GroupId' => '3_1', 'CreatedAt' => $createdAt,
        'Config' => ['domain' => ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com']],
    ]);
    $domain = dependentDiscountOrder($em, [
        'ProductId' => $domainProduct->getId(), 'Price' => 11.99, 'Title' => 'example.com',
        'Period' => '1Y', 'GroupId' => '4_2', 'CreatedAt' => $createdAt, 'Discount' => 11.99,
        'Config' => ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com'],
    ]);
    $invoice = dependentDiscountInvoice($em, [
        ['order' => $hosting, 'price' => 100],
        ['order' => $domain, 'price' => 11.99],
    ], $domain, 11.99);
    $connection->executeStatement("UPDATE client_order SET created_at = '2026-01-01 10:00:00' WHERE id IN (?, ?)", [$hosting->getId(), $domain->getId()]);

    expect($context['service']->deleteFromOrder($hosting))->toBeTrue();

    $em->clear();
    expect((float) $em->find(Order::class, $domain->getId())->getDiscount())->toBe(11.99)
        ->and((float) $connection->fetchOne("SELECT price FROM invoice_item WHERE invoice_id = ? AND unit = 'discount'", [$invoice->getId()]))->toBe(-11.99);
});

test('staff without invoice and promo grants cannot trigger sibling discount cleanup', function (bool $duringDeletion): void {
    $context = dependentDiscountContext();
    $em = $context['em'];
    $connection = $context['connection'];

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
    $reservePromo = fn (): PromoRedemption => dependentDiscountRedemption($em, $promo, (int) $prize->getId(), (int) $invoice->getId(), 80);
    if ($duringDeletion) {
        $context['subscription']->onCancel = $reservePromo;
    } else {
        $reservePromo();
    }
    $gateId = $gate->getId();
    $licenseId = $gate->getServiceId();

    $context['auth']->adminLoggedIn = true;
    $context['staff']->allowInvoice = false;

    expect(fn () => $context['service']->deleteFromOrder($gate, false, true))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'manage_invoices');

    $em = new EntityManager($connection, $em->getConfiguration());
    $em->clear();
    expect($em->find(Order::class, $gateId))->not->toBeNull()
        ->and($em->find(ServiceLicense::class, $licenseId) === null)->toBe($duringDeletion)
        ->and(Box\Mod\Order\DeletionRecovery::isHeld($connection, $gateId))->toBe($duringDeletion)
        ->and((float) $em->find(Order::class, $prize->getId())->getDiscount())->toBe(80.0);
})->with(['before deletion' => false, 'during deletion' => true]);

test('reissuing an invoice remaps the recorded setup line for later waiver restoration', function (): void {
    $context = dependentDiscountContext();
    $em = $context['em'];
    $connection = $context['connection'];

    $gateProduct = dependentDiscountProduct($em, 'GATE', 'product');
    $prizeProduct = dependentDiscountProduct($em, 'PRIZE', 'product');
    $promo = dependentDiscountPromo($em, 'PRIZE100', [(int) $gateProduct->getId()]);
    $promo->setFreeSetup(true);
    $em->flush();

    $gate = dependentDiscountOrder($em, ['ProductId' => $gateProduct->getId(), 'Price' => 200, 'Title' => 'GATE']);
    $prize = dependentDiscountOrder($em, [
        'ProductId' => $prizeProduct->getId(), 'Price' => 80, 'Title' => 'PRIZE',
        'Discount' => 80, 'PromoId' => $promo->getId(), 'PromoUsed' => 1,
        'Config' => ['setup_price' => 20, 'discount_setup' => 20, 'discount_setup_invoice' => 20, 'setup_price_invoice' => 20],
    ]);
    $invoice = dependentDiscountInvoice($em, [
        ['order' => $gate, 'price' => 200],
        ['order' => $prize, 'price' => 80],
    ], $prize, 80);
    $setupItem = (new InvoiceItem())->setInvoice($invoice)->setType(InvoiceItem::TYPE_CUSTOM)
        ->setUnit('service')->setTitle('PRIZE setup')->setPrice(0)->setQuantity(1)->setTaxed(false)
        ->setStatus(InvoiceItem::STATUS_PENDING_PAYMENT);
    $em->persist($setupItem);
    $em->flush();
    $prize->setConfig(array_merge($prize->getConfig() ?? [], ['setup_invoice_item_id' => $setupItem->getId()]));
    $em->persist($prize);
    $em->flush();
    dependentDiscountRedemption($em, $promo, (int) $prize->getId(), (int) $invoice->getId(), 80);

    $replacementId = $context['invoice']->reissueInvoice($invoice);

    $em->clear();
    $replacementSetupId = (int) $connection->fetchOne("SELECT id FROM invoice_item WHERE invoice_id = ? AND unit = 'service'", [$replacementId]);
    $reissuedPrize = $em->find(Order::class, $prize->getId());
    expect((int) ($reissuedPrize->getConfig()['setup_invoice_item_id'] ?? 0))->toBe($replacementSetupId);

    $gateId = $gate->getId();
    expect($context['service']->deleteFromOrder($em->find(Order::class, $gateId)))->toBeTrue();

    $em->clear();
    expect((float) $em->find(Order::class, $prize->getId())->getDiscount())->toBe(0.0)
        ->and((float) $connection->fetchOne("SELECT price FROM invoice_item WHERE invoice_id = ? AND unit = 'service'", [$replacementId]))->toBe(20.0);
});

test('setup line remapping preserves config saved concurrently through another manager', function (): void {
    $context = dependentDiscountContext();
    $em = $context['em'];
    $connection = $context['connection'];

    $invoice = dependentDiscountInvoice($em, []);
    $originalItem = (new InvoiceItem())->setInvoice($invoice)->setType(InvoiceItem::TYPE_CUSTOM)->setUnit('service')->setTitle('PRIZE setup')->setPrice(0)->setQuantity(1)->setTaxed(false)->setStatus(InvoiceItem::STATUS_PENDING_PAYMENT);
    $copiedItem = (new InvoiceItem())->setInvoice($invoice)->setType(InvoiceItem::TYPE_CUSTOM)->setUnit('service')->setTitle('PRIZE setup')->setPrice(0)->setQuantity(1)->setTaxed(false)->setStatus(InvoiceItem::STATUS_PENDING_PAYMENT);
    $em->persist($originalItem);
    $em->persist($copiedItem);
    $em->flush();

    $order = dependentDiscountOrder($em, ['Config' => ['setup_invoice_item_id' => $originalItem->getId(), 'discount_setup' => 20]]);
    $orderId = $order->getId();

    // A second manager saves another config field after this manager
    // loaded the order, leaving this manager's entity holding the older
    // config array.
    $otherEm = new EntityManager($connection, $em->getConfiguration());
    $otherOrder = $otherEm->find(Order::class, $orderId);
    $otherConfig = $otherOrder->getConfig() ?? [];
    $otherConfig['concurrent_field'] = 'saved-by-other-request';
    $otherOrder->setConfig($otherConfig);
    $otherEm->flush();

    $method = new ReflectionMethod($context['invoice'], 'remapMovedSetupLine');
    $em->wrapInTransaction(function () use ($context, $em, $method, $order, $originalItem, $copiedItem): void {
        $method->invoke($context['invoice'], $order, [$originalItem->getId() => $copiedItem]);
        $em->flush();
    });

    $em->clear();
    $reloaded = $em->find(Order::class, $orderId);
    expect($reloaded->getConfig()['concurrent_field'] ?? null)->toBe('saved-by-other-request')
        ->and($reloaded->getConfig()['setup_invoice_item_id'])->toBe($copiedItem->getId());
});

test('deleting an unrelated order leaves a promotion whose requirement was never met intact', function (): void {
    $context = dependentDiscountContext();
    $em = $context['em'];
    $connection = $context['connection'];

    $missingProduct = dependentDiscountProduct($em, 'X', 'product');
    $gateProduct = dependentDiscountProduct($em, 'GATE', 'product');
    $prizeProduct = dependentDiscountProduct($em, 'PRIZE', 'product');
    // The promotion requires product X, but neither order on the invoice
    // is for X (e.g. staff applied it to an unpaid invoice): deleting the
    // unrelated gate order must not release it.
    $promo = dependentDiscountPromo($em, 'PRIZE100', [(int) $missingProduct->getId()]);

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
    expect((float) $em->find(Order::class, $prize->getId())->getDiscount())->toBe(80.0)
        ->and($em->find(PromoRedemption::class, $redemption->getId())->getStatus())->toBe(PromoRedemption::STATUS_RESERVED)
        ->and((float) $connection->fetchOne("SELECT price FROM invoice_item WHERE invoice_id = ? AND unit = 'discount'", [$invoice->getId()]))->toBe(-80.0);
});

test('staff draft cleanup checks grants before releasing any reserved promotion', function (): void {
    $context = dependentDiscountContext();
    $em = $context['em'];
    $connection = $context['connection'];
    $stale = dependentDiscountOrder($em, []);
    $sibling = dependentDiscountOrder($em, ['Discount' => 15]);
    $invoice = dependentDiscountInvoice($em, [
        ['order' => $stale, 'price' => 10],
        ['order' => $sibling, 'price' => 30],
    ], $sibling, 15);
    $invoice->setIssued(false);
    $promo = dependentDiscountPromo($em, 'PLAIN', []);
    $redemption = dependentDiscountRedemption($em, $promo, $sibling->getId(), $invoice->getId(), 15);
    $context['staff']->allowPromos = false;

    $detached = null;
    expect($context['invoice']->deleteInvoiceByAdmin($invoice, true, $detached, [
        'id' => $stale->getId(),
        'cutoff' => new DateTimeImmutable('+1 day'),
        'staffActor' => true,
    ]))->toBeFalse()
        ->and($detached)->toBeNull()
        ->and($connection->fetchOne('SELECT status FROM promo_redemption WHERE id = ?', [$redemption->getId()]))->toBe(PromoRedemption::STATUS_RESERVED)
        ->and($connection->fetchOne('SELECT unpaid_invoice_id FROM client_order WHERE id = ?', [$sibling->getId()]))->toBe($invoice->getId());
});

test('a combined deletion is refused as a whole when a target deletion was interrupted', function (): void {
    $context = dependentDiscountContext();
    $em = $context['em'];
    $connection = $context['connection'];

    ['addon' => $addon, 'parent' => $parent] = dependentDiscountAddonParent($em);

    $addonId = $addon->getId();
    $parentId = $parent->getId();
    Box\Mod\Order\DeletionRecovery::setState($connection, (int) $parentId, Box\Mod\Order\DeletionRecovery::STARTED);

    expect(fn () => $context['service']->deleteFromOrderSet([$addon, $parent]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'interrupted');

    $em = new EntityManager($connection, $em->getConfiguration());
    $em->clear();
    expect($em->find(Order::class, $addonId))->not->toBeNull()
        ->and($em->find(Order::class, $parentId))->not->toBeNull();
});

test('a combined deletion locks invoices in ID order and claims every target before deletion', function (): void {
    $logger = new Tests\Helpers\TestLogger();
    $config = new Doctrine\DBAL\Configuration();
    $config->setMiddlewares([new Doctrine\DBAL\Logging\Middleware($logger)]);
    $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
    $context = dependentDiscountContext($connection);
    $em = $context['em'];

    $addon = dependentDiscountOrder($em, []);
    $parent = dependentDiscountOrder($em, []);
    $parentInvoice = dependentDiscountInvoice($em, [['order' => $parent, 'price' => 100]]);
    $addonInvoice = dependentDiscountInvoice($em, [['order' => $addon, 'price' => 50]]);

    $addonId = $addon->getId();
    $parentId = $parent->getId();
    $heldDuringFirstDeletion = null;
    $context['subscription']->onCancel = function () use ($connection, $parentId, &$heldDuringFirstDeletion): void {
        $heldDuringFirstDeletion ??= Box\Mod\Order\DeletionRecovery::isHeld($connection, (int) $parentId);
    };

    $logger->calls = [];
    expect($context['service']->deleteFromOrderSet([$addon, $parent]))->toBeTrue()
        ->and($heldDuringFirstDeletion)->toBeTrue();

    $begin = array_search('Beginning transaction', array_column(array_column($logger->calls, 'params'), 0), true);
    $queries = array_column(array_column(array_slice($logger->calls, $begin + 1), 'params'), 1);
    $reads = array_values(array_filter($queries, static fn (array $query): bool => preg_match('/^SELECT\b/i', $query['sql']) === 1));
    $firstReads = array_slice($reads, 0, 2);
    foreach ($firstReads as $query) {
        expect($query['sql'])->toMatch('/\bFROM\s+invoice\b/i');
    }
    expect(array_column(array_column($firstReads, 'params'), 1))->toBe([$parentInvoice->getId(), $addonInvoice->getId()]);

    $em->clear();
    expect($em->find(Order::class, $addonId))->toBeNull()
        ->and($em->find(Order::class, $parentId))->toBeNull();
});

test('a combined deletion evaluates promotion dependencies against the whole target set', function (): void {
    $context = dependentDiscountContext();
    $em = $context['em'];
    $connection = $context['connection'];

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
    dependentDiscountRedemption($em, $promo, (int) $prize->getId(), (int) $invoice->getId(), 80);
    $gateOneId = $gateOne->getId();
    $gateTwoId = $gateTwo->getId();
    $prizeId = $prize->getId();

    // Each gate alone still leaves the other supplying the required
    // product, but together they are the dependency: staff without the
    // billing grants must be refused before either is deleted.
    $context['auth']->adminLoggedIn = true;
    $context['staff']->allowInvoice = false;

    expect(fn () => $context['service']->deleteFromOrderSet([$gateOne, $gateTwo], false, true))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'manage_invoices');

    $em = new EntityManager($connection, $em->getConfiguration());
    $em->clear();
    expect($em->find(Order::class, $gateOneId))->not->toBeNull()
        ->and($em->find(Order::class, $gateTwoId))->not->toBeNull()
        ->and((float) $em->find(Order::class, $prizeId)->getDiscount())->toBe(80.0);
});

test('a combined deletion checks billing grants for any co-target still present at each step', function (bool $addonFirst): void {
    $context = dependentDiscountContext();
    $em = $context['em'];
    $connection = $context['connection'];

    $parentProduct = dependentDiscountProduct($em, 'Parent', 'product');
    $addonProduct = dependentDiscountProduct($em, 'Addon', 'product');
    $promo = dependentDiscountPromo($em, 'ADDON100', [(int) $parentProduct->getId()]);

    $parent = dependentDiscountOrder($em, ['ProductId' => $parentProduct->getId(), 'Price' => 100, 'Title' => 'Parent']);
    $addon = dependentDiscountOrder($em, [
        'ProductId' => $addonProduct->getId(), 'Price' => 80, 'Title' => 'Addon',
        'Discount' => 80, 'PromoId' => $promo->getId(), 'PromoUsed' => 1,
    ]);
    $invoice = dependentDiscountInvoice($em, [
        ['order' => $parent, 'price' => 100],
        ['order' => $addon, 'price' => 80],
    ], $addon, 80);
    dependentDiscountRedemption($em, $promo, (int) $addon->getId(), (int) $invoice->getId(), 80);
    $parentId = $parent->getId();
    $addonId = $addon->getId();

    $context['staff']->allowInvoice = false;
    if ($addonFirst) {
        expect($context['service']->deleteFromOrderSet([$addon, $parent], false, true))->toBeTrue();
    } else {
        expect(fn () => $context['service']->deleteFromOrderSet([$parent, $addon], false, true))
            ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'manage_invoices');
        expect((float) $connection->fetchOne('SELECT discount FROM client_order WHERE id = ?', [$addonId]))->toBe(80.0);
    }

    $em = new EntityManager($connection, $em->getConfiguration());
    expect($em->find(Order::class, $parentId) === null)->toBe($addonFirst)
        ->and($em->find(Order::class, $addonId) === null)->toBe($addonFirst)
        ->and(Box\Mod\Order\DeletionRecovery::isHeld($connection, $parentId))->toBeFalse()
        ->and(Box\Mod\Order\DeletionRecovery::isHeld($connection, $addonId))->toBeFalse();
})->with(['add-on first' => true, 'parent first' => false]);

test('a failed add-on backend deletion leaves the older parent and its add-on in the group', function (): void {
    $context = dependentDiscountContext();
    $em = $context['em'];
    $connection = $context['connection'];

    $parent = dependentDiscountOrder($em, ['GroupId' => 'parent-group']);
    $addon = dependentDiscountOrder($em, ['GroupId' => 'parent-group', 'GroupMaster' => false]);
    $addonId = $addon->getId();
    $parentId = $parent->getId();
    $di = $context['service']->getDi();
    $services = $di['mod_service'];
    unset($di['mod_service']);
    $backend = Mockery::mock(Box\Mod\Servicelicense\Service::class);
    $backend->shouldReceive('action_delete')->once()->with($addon, false)->andThrow(new RuntimeException('Backend unavailable'));
    $di['mod_service'] = $di->protect(fn (string $module, string $sub = ''): object => strtolower($module) === 'servicelicense' ? $backend : $services($module, $sub));

    expect(fn () => $context['service']->deleteFromOrderSet([$addon, $parent]))
        ->toThrow(RuntimeException::class, 'Backend unavailable');

    $em->clear();
    $savedParent = $em->find(Order::class, $parentId);
    expect($savedParent)->not->toBeNull()
        ->and(array_map(static fn (Order $order): ?int => $order->getId(), $context['service']->getOrderAddonsList($savedParent)))->toBe([$addonId])
        ->and(Box\Mod\Order\DeletionRecovery::isHeld($connection, $addonId))->toBeTrue()
        ->and(Box\Mod\Order\DeletionRecovery::isHeld($connection, $parentId))->toBeFalse();
});

test('a combined deletion releases the current target claim when failure precedes the backend call', function (): void {
    $context = dependentDiscountContext();
    $em = $context['em'];
    $connection = $context['connection'];

    ['addon' => $addon, 'parent' => $parent] = dependentDiscountAddonParent($em);
    $addonId = $addon->getId();
    $parentId = $parent->getId();
    $context['service']->getDi()['event_dispatcher'] = new class {
        public function dispatch(object $event): object
        {
            if ($event instanceof Box\Mod\Order\Event\BeforeAdminOrderDeleteEvent) {
                throw new RuntimeException('listener refused');
            }

            return $event;
        }
    };

    expect(fn () => $context['service']->deleteFromOrderSet([$addon, $parent]))
        ->toThrow(RuntimeException::class, 'listener refused');

    $em = new EntityManager($connection, $em->getConfiguration());
    $em->clear();
    expect($em->find(Order::class, $addonId))->not->toBeNull()
        ->and($em->find(Order::class, $parentId))->not->toBeNull()
        ->and(Box\Mod\Order\DeletionRecovery::isHeld($connection, (int) $addonId))->toBeFalse()
        ->and(Box\Mod\Order\DeletionRecovery::isHeld($connection, (int) $parentId))->toBeFalse();
});

test('a deletion claim revalidates an initially unlinked order under the order lock', function (): void {
    $context = dependentDiscountContext();
    $em = $context['em'];
    $connection = $context['connection'];

    $orderProduct = dependentDiscountProduct($em, 'GATE', 'product');
    $dummyProduct = dependentDiscountProduct($em, 'Dummy', 'product');
    $order = dependentDiscountOrder($em, ['ProductId' => $orderProduct->getId(), 'Price' => 50, 'Title' => 'GATE']);
    $dummy = dependentDiscountOrder($em, ['ProductId' => $dummyProduct->getId(), 'Price' => 50, 'Title' => 'Dummy']);
    $invoice = dependentDiscountInvoice($em, [['order' => $dummy, 'price' => 50]]);
    // Link commits behind the loaded order entity.
    $connection->executeStatement('UPDATE client_order SET unpaid_invoice_id = ? WHERE id = ?', [$invoice->getId(), $order->getId()]);

    $method = new ReflectionMethod($context['service'], 'claimDeletionHold');
    expect(fn () => $em->wrapInTransaction(fn () => $method->invoke($context['service'], $order, false, false)))
        ->toThrow(Box\Mod\Order\DeletionLinkageChangedException::class);
});

test('a combined deletion is refused as a whole when the parent has a processing payment', function (bool $lateLink): void {
    $context = dependentDiscountContext();
    $em = $context['em'];

    ['addon' => $addon, 'parent' => $parent, 'parentInvoice' => $parentInvoice] = dependentDiscountAddonParent($em, !$lateLink);
    $connection = $em->getConnection();
    if ($lateLink) {
        $parentInvoice = dependentDiscountInvoice($em, []);
        $connection->update('client_order', ['unpaid_invoice_id' => $parentInvoice->getId()], ['id' => $parent->getId()]);
    }

    $gateway = (new PayGateway())->setGateway('Stripe');
    $em->persist($gateway);
    $em->flush();
    $em->persist((new Transaction())->setInvoice($parentInvoice)->setGateway($gateway)
        ->setAmount('100.00')->setCurrency('USD')
        ->setStatus(Transaction::STATUS_RECEIVED)->setTxnStatus('processing'));
    $em->flush();

    $addonId = $addon->getId();
    $addonLicenseId = $addon->getServiceId();
    $parentId = $parent->getId();
    $parentLicenseId = $parent->getServiceId();

    expect(fn () => $context['service']->deleteFromOrderSet([$addon, $parent], false, true))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'being processed');

    $em = new EntityManager($context['connection'], $em->getConfiguration());
    $em->clear();
    expect($em->find(Order::class, $addonId))->not->toBeNull()
        ->and($em->find(ServiceLicense::class, $addonLicenseId))->not->toBeNull()
        ->and($em->find(Order::class, $parentId))->not->toBeNull()
        ->and($em->find(ServiceLicense::class, $parentLicenseId))->not->toBeNull()
        ->and(Box\Mod\Order\DeletionRecovery::isHeld($connection, $addonId))->toBeFalse()
        ->and(Box\Mod\Order\DeletionRecovery::isHeld($connection, $parentId))->toBeFalse();
})->with(['already linked' => false, 'link committed after loading' => true]);
