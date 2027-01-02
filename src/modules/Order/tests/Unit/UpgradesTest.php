<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use Box\Mod\Client\Entity\Client;
use Box\Mod\Client\Entity\ClientBalance;
use Box\Mod\Client\Entity\ClientGroup;
use Box\Mod\Client\Entity\ClientGroupMembership;
use Box\Mod\Client\Entity\ClientPasswordReset;
use Box\Mod\Client\Service as ClientService;
use Box\Mod\Currency\Entity\Currency;
use Box\Mod\Currency\Service as CurrencyService;
use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Invoice\Entity\InvoiceItem;
use Box\Mod\Invoice\Entity\PayGateway;
use Box\Mod\Invoice\ServiceInvoiceItem;
use Box\Mod\Order\Entity\ClientOrderCancelRequest;
use Box\Mod\Order\Entity\Order;
use Box\Mod\Order\Entity\OrderMeta;
use Box\Mod\Order\Entity\OrderStatus;
use Box\Mod\Order\Service as OrderService;
use Box\Mod\Order\ServiceCancelRequest;
use Box\Mod\Order\Upgrades;
use Box\Mod\Product\Entity\Product;
use Box\Mod\Product\Entity\ProductCategory;
use Box\Mod\Product\Entity\ProductPayment;
use Box\Mod\Product\Entity\ProductPaymentPeriod;
use Box\Mod\Product\Service as ProductService;
use Box\Mod\Servicehosting\Entity\ServiceHosting;
use Box\Mod\Servicehosting\Entity\ServiceHostingHp;
use Box\Mod\Servicehosting\Entity\ServiceHostingServer;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use FOSSBilling\Core\Exception\InformationException;
use FOSSBilling\Core\Period;
use Pimple\Container;

use function Tests\Helpers\container;

/**
 * @return array<string, mixed>
 */
function createUpgradesTestEnv(string $clientCurrency = 'USD', float $currencyRate = 1.0): array
{
    $config = ORMSetup::createAttributeMetadataConfig([PATH_MODS], true);
    $config->setUseSchemaEditorApi(true);
    $config->setProxyDir(sys_get_temp_dir());
    $config->setProxyNamespace('UpgradesTestProxies');

    $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $em = new EntityManager($connection, $config);

    $entityClasses = [
        Client::class,
        ClientGroup::class,
        ClientGroupMembership::class,
        ClientPasswordReset::class,
        ClientBalance::class,
        Currency::class,
        Order::class,
        OrderMeta::class,
        OrderStatus::class,
        ClientOrderCancelRequest::class,
        ProductCategory::class,
        ProductPayment::class,
        ProductPaymentPeriod::class,
        Product::class,
        PayGateway::class,
        Invoice::class,
        InvoiceItem::class,
        ServiceHostingServer::class,
        ServiceHostingHp::class,
        ServiceHosting::class,
    ];
    (new SchemaTool($em))->createSchema(array_map($em->getClassMetadata(...), $entityClasses));

    $usd = (new Currency('USD'))->setIsDefault(true)->setConversionRate(1.0);
    $em->persist($usd);
    if ($clientCurrency !== 'USD') {
        $foreign = (new Currency($clientCurrency))->setIsDefault(false)->setConversionRate($currencyRate);
        $em->persist($foreign);
    }

    $client = (new Client())
        ->setEmail('upgrade-test@example.com')
        ->setFirstName('Test')
        ->setLastName('Client')
        ->setCurrency($clientCurrency);
    $em->persist($client);

    $starterHp = (new ServiceHostingHp())->setName('Starter Plan');
    $proHp = (new ServiceHostingHp())->setName('Pro Plan');
    $em->persist($starterHp);
    $em->persist($proHp);
    $em->flush();

    $starterPayment = (new ProductPayment())->setType(ProductPayment::RECURRENT);
    $starterPayment->addPeriod((new ProductPaymentPeriod())->setCode('1M')->setPrice(10.00)->setEnabled(true));
    $starterPayment->addPeriod((new ProductPaymentPeriod())->setCode('1Y')->setPrice(100.00)->setEnabled(true));
    $em->persist($starterPayment);

    $proPayment = (new ProductPayment())->setType(ProductPayment::RECURRENT);
    $proPayment->addPeriod((new ProductPaymentPeriod())->setCode('1M')->setPrice(20.00)->setEnabled(true));
    $proPayment->addPeriod((new ProductPaymentPeriod())->setCode('1Y')->setPrice(200.00)->setEnabled(true));
    $em->persist($proPayment);
    $em->flush();

    $pro = (new Product())
        ->setTitle('Pro Hosting')
        ->setSlug('pro-hosting')
        ->setType('hosting')
        ->setStatus('enabled')
        ->setProductPayment($proPayment)
        ->setConfig(['server_id' => 1, 'hosting_plan_id' => $proHp->getId()]);
    $em->persist($pro);
    $em->flush();

    $starter = (new Product())
        ->setTitle('Starter Hosting')
        ->setSlug('starter-hosting')
        ->setType('hosting')
        ->setStatus('enabled')
        ->setProductPayment($starterPayment)
        ->setUpgrades([(int) $pro->getId()])
        ->setConfig(['server_id' => 1, 'hosting_plan_id' => $starterHp->getId()]);
    $em->persist($starter);
    $em->flush();

    $pro->setUpgrades([(int) $starter->getId()]);
    $em->flush();

    $di = container();
    $di['em'] = $em;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['period'] = $di->protect(static fn (string $code): Period => new Period($code));

    $currencyService = new CurrencyService();
    $currencyService->setDi($di);

    $productService = new ProductService();
    $productService->setDi($di);

    $clientService = new ClientService();
    $clientService->setDi($di);

    $orderService = new OrderService();
    $orderService->setDi($di);

    $cancelRequestService = new ServiceCancelRequest();
    $cancelRequestService->setDi($di);

    $invoiceItemService = new ServiceInvoiceItem();
    $invoiceItemService->setDi($di);

    $hostingControls = new class {
        public bool $shouldFail = false;
        public string $failureMessage = 'Disk usage exceeds target plan quota';
        public int $planChanges = 0;
        public ?int $lastHpId = null;

        public function changeAccountPlan(Order $order, ServiceHosting $service, ServiceHostingHp $hp): bool
        {
            if ($this->shouldFail) {
                throw new InformationException($this->failureMessage);
            }
            ++$this->planChanges;
            $this->lastHpId = $hp->getId();
            $service->setServiceHostingHp($hp);

            return true;
        }

        /**
         * @param array<string, mixed> $data
         */
        public function getCartProductTitle(Product $product, array $data): string
        {
            $sld = (string) ($data['domain']['owndomain_sld'] ?? $data['sld'] ?? '');
            $tld = (string) ($data['domain']['owndomain_tld'] ?? $data['tld'] ?? '');
            if ($sld !== '' && $tld !== '') {
                return sprintf('HOSTING %s (%s%s)', (string) ($product->getTitle() ?? ''), $sld, $tld);
            }

            return (string) ($product->getTitle() ?? '');
        }
    };

    $invoiceControls = new class($em, $invoiceItemService) {
        /** @var list<int> */
        public array $canceledInvoiceIds = [];
        /** @var list<int> */
        public array $removedInvoiceIds = [];

        public function __construct(
            private readonly EntityManager $em,
            private readonly ServiceInvoiceItem $invoiceItemService,
        ) {
        }

        public function lockInvoiceState(Invoice $invoice): array
        {
            return [
                'status' => (string) $invoice->getStatus(),
                'issued' => $invoice->isIssued(),
            ];
        }

        public function isInvoiceEditable(Invoice $invoice): bool
        {
            return !$invoice->isIssued() && $invoice->getStatus() === Invoice::STATUS_UNPAID;
        }

        public function isInvoiceStateEditable(string $status, bool $issued): bool
        {
            return !$issued && $status === Invoice::STATUS_UNPAID;
        }

        /**
         * @param array<string, mixed> $data
         */
        public function prepareInvoice(Client $client, array $data): Invoice
        {
            $invoice = (new Invoice())
                ->setClientId($client->getId())
                ->setStatus(Invoice::STATUS_UNPAID)
                ->setCurrency($client->getCurrency() ?? 'USD')
                ->setHash('hash-' . bin2hex(random_bytes(6)))
                ->setIssued(false);
            $this->em->persist($invoice);
            $this->em->flush();

            foreach ($data['items'] ?? [] as $itemData) {
                $this->invoiceItemService->addNew($invoice, $itemData, true);
            }

            if (!empty($data['issue'])) {
                $this->issueInvoice($invoice, ['id' => $invoice->getId()]);
            }

            return $invoice;
        }

        /**
         * @param array<string, mixed> $data
         */
        public function issueInvoice(Invoice $invoice, array $data): bool
        {
            $invoice->setIssued(true);
            $this->em->persist($invoice);
            $this->em->flush();

            return true;
        }

        public function isInvoiceCancellable(Invoice $invoice): bool
        {
            return $invoice->isIssued() && $invoice->getStatus() === Invoice::STATUS_UNPAID;
        }

        /**
         * @param array<string, mixed> $data
         */
        public function cancelInvoice(Invoice $invoice, array $data = []): bool
        {
            $invoice->setStatus(Invoice::STATUS_CANCELED);
            $this->em->persist($invoice);
            $this->em->flush();
            $this->canceledInvoiceIds[] = (int) $invoice->getId();

            return true;
        }

        public function rmInvoice(Invoice $invoice, bool $allowUnissuedDraft = false): bool
        {
            $this->removedInvoiceIds[] = (int) $invoice->getId();
            $this->em->remove($invoice);
            $this->em->flush();

            return true;
        }

        public function addNote(Invoice $invoice, string $note): void
        {
        }
    };

    $systemStub = new class {
        public function getParamValue(string $param, mixed $default = null): mixed
        {
            return $default;
        }
    };

    $di['mod_service'] = $di->protect(static function (string $mod, ?string $sub = null) use (
        $currencyService,
        $productService,
        $clientService,
        $orderService,
        $cancelRequestService,
        $invoiceItemService,
        $hostingControls,
        $invoiceControls,
        $systemStub
    ): object {
        $normalizedMod = strtolower($mod);
        if ($normalizedMod === 'order' && $sub === 'CancelRequest') {
            return $cancelRequestService;
        }
        if ($normalizedMod === 'invoice' && $sub === 'InvoiceItem') {
            return $invoiceItemService;
        }

        return match ($normalizedMod) {
            'currency' => $currencyService,
            'product' => $productService,
            'client' => $clientService,
            'order' => $orderService,
            'servicehosting' => $hostingControls,
            'invoice' => $invoiceControls,
            'system' => $systemStub,
            default => throw new InvalidArgumentException('Unexpected service requested: ' . $mod),
        };
    });

    return [
        'di' => $di,
        'em' => $em,
        'client' => $client,
        'starter' => $starter,
        'pro' => $pro,
        'starterHp' => $starterHp,
        'proHp' => $proHp,
        'hostingControls' => $hostingControls,
        'invoiceControls' => $invoiceControls,
    ];
}

test('options handles Doctrine entities, converts foreign currencies, excludes disabled targets, and classifies same-plan annual switch as upgrade', function (): void {
    $env = createUpgradesTestEnv('THB', 35.0);
    $em = $env['em'];

    $disabledPayment = (new ProductPayment())->setType(ProductPayment::RECURRENT);
    $disabledPayment->addPeriod((new ProductPaymentPeriod())->setCode('1M')->setPrice(30.00)->setEnabled(true));
    $em->persist($disabledPayment);
    $disabledProduct = (new Product())
        ->setTitle('Retired Hosting')
        ->setSlug('retired-hosting')
        ->setType('hosting')
        ->setStatus('disabled')
        ->setProductPayment($disabledPayment)
        ->setConfig(['server_id' => 1, 'hosting_plan_id' => $env['proHp']->getId()]);
    $em->persist($disabledProduct);
    $em->flush();

    $env['starter']->setUpgrades([(int) $env['pro']->getId(), (int) $disabledProduct->getId()]);
    $em->flush();

    // Starter $10 * 35 THB = 350.00 THB/month
    $order = (new Order())
        ->setClientId($env['client']->getId())
        ->setProductId($env['starter']->getId())
        ->setTitle('Starter Hosting')
        ->setServiceType('hosting')
        ->setCurrency('THB')
        ->setPeriod('1M')
        ->setPrice(350.00)
        ->setQuantity(1)
        ->setStatus(Order::STATUS_ACTIVE)
        ->setGroupMaster(true)
        ->setExpiresAt(new DateTimeImmutable('2026-11-16 00:00:00'))
        ->setConfig(['server_id' => 1, 'hosting_plan_id' => $env['starterHp']->getId()]);
    $em->persist($order);
    $em->flush();

    $result = Upgrades::options($env['di'], $order, '2026-11-01 10:00:00');

    expect($result['available'])->toBeTrue();
    $productIds = array_column($result['options'], 'product_id');
    expect($productIds)->not->toContain($disabledProduct->getId());

    $byKey = [];
    foreach ($result['options'] as $opt) {
        $byKey[$opt['product_id'] . ':' . $opt['period']] = $opt;
    }

    // Pro 1M: $20 * 35 = 700.00 THB (must be upgrade, NOT downgrade)
    $proMonthly = $byKey[$env['pro']->getId() . ':1M'];
    expect($proMonthly['price'])->toBe(700.0)
        ->and($proMonthly['kind'])->toBe('upgrade')
        ->and($proMonthly['amount'])->toBeGreaterThan(0.0);

    // Starter 1Y: $100 * 35 = 3500.00 THB (same product annual switch must be upgrade despite lower daily rate)
    $starterYearly = $byKey[$env['starter']->getId() . ':1Y'];
    expect($starterYearly['price'])->toBe(3500.0)
        ->and($starterYearly['kind'])->toBe('upgrade')
        ->and($starterYearly['amount'])->toBeGreaterThan(0.0);
});

test('options blocks upgrades when cancellation is pending or product was deleted', function (): void {
    $env = createUpgradesTestEnv();
    $em = $env['em'];

    $order = (new Order())
        ->setClientId($env['client']->getId())
        ->setProductId($env['starter']->getId())
        ->setTitle('Starter Hosting')
        ->setServiceType('hosting')
        ->setCurrency('USD')
        ->setPeriod('1M')
        ->setPrice(10.00)
        ->setStatus(Order::STATUS_ACTIVE)
        ->setExpiresAt(new DateTimeImmutable('2026-11-16 00:00:00'));
    $em->persist($order);

    $cancelReq = (new ClientOrderCancelRequest())
        ->setOrder($order)
        ->setClient($env['client'])
        ->setType(ClientOrderCancelRequest::TYPE_END_OF_PERIOD)
        ->setReason('Moving elsewhere')
        ->setStatus(ClientOrderCancelRequest::STATUS_PENDING);
    $em->persist($cancelReq);
    $em->flush();

    $blocked = Upgrades::options($env['di'], $order, '2026-11-01 10:00:00');
    expect($blocked['available'])->toBeFalse()
        ->and($blocked['reason'])->toContain('pending cancellation');

    $em->remove($cancelReq);
    $order->setProductId(999999);
    $em->flush();

    $missingProduct = Upgrades::options($env['di'], $order, '2026-11-01 10:00:00');
    expect($missingProduct['available'])->toBeFalse()
        ->and($missingProduct['reason'])->toContain('Current product not found');
});

test('paid upgrade issues invoice linked to real order id, voids superseded renewal invoice, and applies hosting plan on payment', function (): void {
    $env = createUpgradesTestEnv();
    $em = $env['em'];

    // Pad client_order IDs so order.id (3) differs from upgrade.id (1)
    for ($i = 0; $i < 2; ++$i) {
        $em->persist((new Order())->setClientId($env['client']->getId())->setStatus(Order::STATUS_CANCELED));
    }
    $service = (new ServiceHosting())->setServiceHostingHp($env['starterHp']);
    $em->persist($service);
    $em->flush();

    $renewalInvoice = (new Invoice())
        ->setClientId($env['client']->getId())
        ->setStatus(Invoice::STATUS_UNPAID)
        ->setCurrency('USD')
        ->setHash('old-renewal-hash')
        ->setIssued(true);
    $em->persist($renewalInvoice);
    $em->flush();

    $order = (new Order())
        ->setClientId($env['client']->getId())
        ->setProductId($env['starter']->getId())
        ->setServiceId($service->getId())
        ->setTitle('Starter Hosting')
        ->setServiceType('hosting')
        ->setCurrency('USD')
        ->setPeriod('1M')
        ->setPrice(10.00)
        ->setQuantity(1)
        ->setStatus(Order::STATUS_ACTIVE)
        ->setGroupMaster(true)
        ->setUnpaidInvoiceId($renewalInvoice->getId())
        ->setExpiresAt(new DateTimeImmutable('2026-11-16 00:00:00'))
        ->setConfig(['server_id' => 1, 'hosting_plan_id' => $env['starterHp']->getId()]);
    $em->persist($order);
    $em->flush();

    $renewalItem = (new InvoiceItem())
        ->setInvoice($renewalInvoice)
        ->setType(InvoiceItem::TYPE_ORDER)
        ->setTask(InvoiceItem::TASK_RENEW)
        ->setRelId((string) $order->getId())
        ->setOrderId($order->getId())
        ->setTitle('Renewal')
        ->setQuantity(1)
        ->setPrice(10.00);
    $em->persist($renewalItem);
    $em->flush();

    expect($order->getId())->toBeGreaterThan(1);

    $requested = Upgrades::request($env['di'], $order, (int) $env['pro']->getId(), '1M', '2026-11-01 10:00:00');
    expect($requested['id'])->toBe(1)
        ->and($requested['status'])->toBe(Upgrades::STATUS_PENDING)
        ->and($requested['amount'])->toBe(4.84)
        ->and($requested['invoice_hash'])->toBeString()->not->toBeEmpty();

    /** @var Invoice $upgradeInvoice */
    $upgradeInvoice = $em->getRepository(Invoice::class)->findOneBy(['hash' => $requested['invoice_hash']]);
    expect($upgradeInvoice)->toBeInstanceOf(Invoice::class)
        ->and($upgradeInvoice->isIssued())->toBeTrue();

    /** @var InvoiceItem $upgradeItem */
    $upgradeItem = $em->getRepository(InvoiceItem::class)->findOneBy(['invoice' => $upgradeInvoice]);
    expect($upgradeItem->getOrderId())->toBe($order->getId())
        ->and($upgradeItem->getRelId())->toBe((string) $order->getId())
        ->and($upgradeItem->getTask())->toBe(InvoiceItem::TASK_UPGRADE);

    // Unpaid upgrade cannot be applied via admin retry or apply
    expect(Upgrades::apply($env['di'], $requested['id']))->toBeFalse();
    expect(fn (): bool => Upgrades::retry($env['di'], $requested['id']))
        ->toThrow(InformationException::class, 'Only failed upgrades can be retried');

    // Simulate invoice settlement
    $upgradeInvoice->setStatus(Invoice::STATUS_PAID);
    $em->persist($upgradeInvoice);
    $em->flush();

    /** @var ServiceInvoiceItem $invoiceItemService */
    $invoiceItemService = $env['di']['mod_service']('Invoice', 'InvoiceItem');
    $invoiceItemService->markAsPaid($upgradeItem, false);

    // Renewal invoice pointer must still be intact until task execution voids it
    $em->refresh($order);
    expect($order->getUnpaidInvoiceId())->toBe($renewalInvoice->getId());

    $invoiceItemService->executeTask($upgradeItem);

    $em->refresh($order);
    $em->refresh($upgradeItem);
    $em->refresh($renewalInvoice);

    expect($upgradeItem->getStatus())->toBe(InvoiceItem::STATUS_EXECUTED)
        ->and($env['hostingControls']->planChanges)->toBe(1)
        ->and($env['hostingControls']->lastHpId)->toBe($env['proHp']->getId())
        ->and($renewalInvoice->getStatus())->toBe(Invoice::STATUS_CANCELED)
        ->and($order->getUnpaidInvoiceId())->toBeNull()
        ->and($order->getProductId())->toBe($env['pro']->getId())
        ->and($order->getTitle())->toBe('Pro Hosting')
        ->and((float) $order->getPrice())->toBe(20.0)
        ->and($order->getConfig()['hosting_plan_id'] ?? null)->toBe($env['proHp']->getId());

    $history = Upgrades::history($env['di'], (int) $order->getId());
    expect($history)->toHaveCount(1)
        ->and($history[0]['status'])->toBe(Upgrades::STATUS_APPLIED);
});

test('failed downgrade grants zero credit until retry succeeds and never duplicates credit', function (): void {
    $env = createUpgradesTestEnv();
    $em = $env['em'];

    $service = (new ServiceHosting())->setServiceHostingHp($env['proHp']);
    $em->persist($service);
    $em->flush();

    $order = (new Order())
        ->setClientId($env['client']->getId())
        ->setProductId($env['pro']->getId())
        ->setServiceId($service->getId())
        ->setTitle('Pro Hosting')
        ->setServiceType('hosting')
        ->setCurrency('USD')
        ->setPeriod('1M')
        ->setPrice(20.00)
        ->setQuantity(1)
        ->setStatus(Order::STATUS_ACTIVE)
        ->setGroupMaster(true)
        ->setExpiresAt(new DateTimeImmutable('2026-11-16 00:00:00'))
        ->setConfig(['server_id' => 1, 'hosting_plan_id' => $env['proHp']->getId()]);
    $em->persist($order);
    $em->flush();

    // Simulate remote server rejecting downgrade due to disk quota
    $env['hostingControls']->shouldFail = true;

    expect(fn (): array => Upgrades::request($env['di'], $order, (int) $env['starter']->getId(), '1M', '2026-11-01 10:00:00'))
        ->toThrow(InformationException::class, 'Disk usage exceeds target plan quota');

    // Zero credit must be minted when downgrade fails!
    $balancesAfterFailure = $em->getRepository(ClientBalance::class)->findAll();
    expect($balancesAfterFailure)->toBeEmpty();

    $em->refresh($order);
    expect($order->getProductId())->toBe($env['pro']->getId())
        ->and((float) $order->getPrice())->toBe(20.0);

    $history = Upgrades::history($env['di'], (int) $order->getId());
    expect($history)->toHaveCount(1)
        ->and($history[0]['status'])->toBe(Upgrades::STATUS_FAILED);
    $failedUpgradeId = (int) $history[0]['id'];

    // Resolve server failure and retry from admin
    $env['hostingControls']->shouldFail = false;
    expect(Upgrades::retry($env['di'], $failedUpgradeId, '2026-11-01 10:05:00'))->toBeTrue();

    $em->refresh($order);
    expect($order->getProductId())->toBe($env['starter']->getId())
        ->and((float) $order->getPrice())->toBe(10.0);

    $balancesAfterRetry = $em->getRepository(ClientBalance::class)->findAll();
    expect($balancesAfterRetry)->toHaveCount(1)
        ->and((float) $balancesAfterRetry[0]->getAmount())->toBe(4.84)
        ->and($balancesAfterRetry[0]->getType())->toBe('upgrade_credit');

    // Re-running apply on an already-applied upgrade is idempotent and does not mint a second credit
    expect(Upgrades::apply($env['di'], $failedUpgradeId, '2026-11-01 10:10:00'))->toBeTrue();
    expect($em->getRepository(ClientBalance::class)->findAll())->toHaveCount(1);
});

test('upgrade preserves service title format with domain name like initial signup', function (): void {
    $env = createUpgradesTestEnv();
    $em = $env['em'];

    $service = (new ServiceHosting())
        ->setServiceHostingHp($env['starterHp'])
        ->setSld('example')
        ->setTld('.com');
    $em->persist($service);
    $em->flush();

    $order = (new Order())
        ->setClientId($env['client']->getId())
        ->setProductId($env['starter']->getId())
        ->setServiceId($service->getId())
        ->setTitle('HOSTING Starter Hosting (example.com)')
        ->setServiceType('hosting')
        ->setCurrency('USD')
        ->setPeriod('1M')
        ->setPrice(10.00)
        ->setQuantity(1)
        ->setStatus(Order::STATUS_ACTIVE)
        ->setGroupMaster(true)
        ->setExpiresAt(new DateTimeImmutable('2026-11-16 00:00:00'))
        ->setConfig(['server_id' => 1, 'hosting_plan_id' => $env['starterHp']->getId()]);
    $em->persist($order);
    $em->flush();

    $options = Upgrades::options($env['di'], $order);
    expect($options['available'])->toBeTrue()
        ->and($options['current']['title'])->toBe('Starter Hosting')
        ->and($options['current']['product_title'])->toBe('Starter Hosting')
        ->and($options['current']['order_title'])->toBe('HOSTING Starter Hosting (example.com)');

    $requested = Upgrades::request($env['di'], $order, (int) $env['pro']->getId(), '1M', '2026-11-01 10:00:00');
    /** @var Invoice $upgradeInvoice */
    $upgradeInvoice = $em->getRepository(Invoice::class)->findOneBy(['hash' => $requested['invoice_hash']]);
    /** @var InvoiceItem $upgradeItem */
    $upgradeItem = $em->getRepository(InvoiceItem::class)->findOneBy(['invoice' => $upgradeInvoice]);

    $upgradeInvoice->setStatus(Invoice::STATUS_PAID);
    $em->persist($upgradeInvoice);
    $em->flush();

    /** @var ServiceInvoiceItem $invoiceItemService */
    $invoiceItemService = $env['di']['mod_service']('Invoice', 'InvoiceItem');
    $invoiceItemService->markAsPaid($upgradeItem, false);
    $invoiceItemService->executeTask($upgradeItem);

    $em->refresh($order);
    expect($order->getTitle())->toBe('HOSTING Pro Hosting (example.com)');
});

test('upgrade restores standard service title format when order previously held bare product name', function (): void {
    $env = createUpgradesTestEnv();
    $em = $env['em'];

    $service = (new ServiceHosting())
        ->setServiceHostingHp($env['starterHp'])
        ->setSld('example')
        ->setTld('.com');
    $em->persist($service);
    $em->flush();

    $order = (new Order())
        ->setClientId($env['client']->getId())
        ->setProductId($env['starter']->getId())
        ->setServiceId($service->getId())
        ->setTitle('Starter Hosting')
        ->setServiceType('hosting')
        ->setCurrency('USD')
        ->setPeriod('1M')
        ->setPrice(10.00)
        ->setQuantity(1)
        ->setStatus(Order::STATUS_ACTIVE)
        ->setGroupMaster(true)
        ->setExpiresAt(new DateTimeImmutable('2026-11-16 00:00:00'))
        ->setConfig(['server_id' => 1, 'hosting_plan_id' => $env['starterHp']->getId()]);
    $em->persist($order);
    $em->flush();

    $requested = Upgrades::request($env['di'], $order, (int) $env['pro']->getId(), '1M', '2026-11-01 10:00:00');
    /** @var Invoice $upgradeInvoice */
    $upgradeInvoice = $em->getRepository(Invoice::class)->findOneBy(['hash' => $requested['invoice_hash']]);
    /** @var InvoiceItem $upgradeItem */
    $upgradeItem = $em->getRepository(InvoiceItem::class)->findOneBy(['invoice' => $upgradeInvoice]);

    $upgradeInvoice->setStatus(Invoice::STATUS_PAID);
    $em->persist($upgradeInvoice);
    $em->flush();

    /** @var ServiceInvoiceItem $invoiceItemService */
    $invoiceItemService = $env['di']['mod_service']('Invoice', 'InvoiceItem');
    $invoiceItemService->markAsPaid($upgradeItem, false);
    $invoiceItemService->executeTask($upgradeItem);

    $em->refresh($order);
    expect($order->getTitle())->toBe('HOSTING Pro Hosting (example.com)');
});
