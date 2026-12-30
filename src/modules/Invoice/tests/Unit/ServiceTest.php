<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

// cspell:ignore gatewayfees

use Box\Mod\Client\Entity\Client;
use Box\Mod\Client\Entity\ClientBalance;
use Box\Mod\Client\Repository\ClientRepository;
use Box\Mod\Client\Service as ClientService;
use Box\Mod\Cron\Event\AfterAdminCronRunEvent;
use Box\Mod\Currency\Entity\Currency as CurrencyEntity;
use Box\Mod\Currency\Repository\CurrencyRepository;
use Box\Mod\Currency\Service as CurrencyService;
use Box\Mod\Email\Service as EmailService;
use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Invoice\Entity\InvoiceCredit;
use Box\Mod\Invoice\Entity\InvoiceEvent;
use Box\Mod\Invoice\Entity\InvoiceItem;
use Box\Mod\Invoice\Entity\PayGateway;
use Box\Mod\Invoice\Entity\Subscription;
use Box\Mod\Invoice\Entity\Transaction;
use Box\Mod\Invoice\Event\AfterAdminGenerateRenewalInvoiceEvent;
use Box\Mod\Invoice\Event\AfterAdminInvoiceAttachOrderEvent;
use Box\Mod\Invoice\Event\AfterAdminInvoiceCancelEvent;
use Box\Mod\Invoice\Event\AfterAdminInvoiceDebitEvent;
use Box\Mod\Invoice\Event\AfterAdminInvoiceDeleteEvent;
use Box\Mod\Invoice\Event\AfterAdminInvoiceIssueEvent;
use Box\Mod\Invoice\Event\AfterAdminInvoicePaymentReceivedEvent;
use Box\Mod\Invoice\Event\AfterAdminInvoiceRefundEvent;
use Box\Mod\Invoice\Event\AfterAdminInvoiceReissueEvent;
use Box\Mod\Invoice\Event\AfterAdminInvoiceReminderRecordedEvent;
use Box\Mod\Invoice\Event\AfterAdminInvoiceUpdateEvent;
use Box\Mod\Invoice\Event\AfterInvoiceIsDueEvent;
use Box\Mod\Invoice\Event\BeforeAdminGenerateRenewalInvoiceEvent;
use Box\Mod\Invoice\Event\BeforeAdminInvoiceAttachOrderEvent;
use Box\Mod\Invoice\Event\BeforeAdminInvoiceCancelEvent;
use Box\Mod\Invoice\Event\BeforeAdminInvoiceDebitEvent;
use Box\Mod\Invoice\Event\BeforeAdminInvoiceDeleteEvent;
use Box\Mod\Invoice\Event\BeforeAdminInvoiceIssueEvent;
use Box\Mod\Invoice\Event\BeforeAdminInvoiceRefundEvent;
use Box\Mod\Invoice\Event\BeforeAdminInvoiceReissueEvent;
use Box\Mod\Invoice\Event\BeforeAdminInvoiceSendReminderEvent;
use Box\Mod\Invoice\Event\BeforeAdminInvoiceSendRemindersEvent;
use Box\Mod\Invoice\Event\BeforeAdminInvoiceUpdateEvent;
use Box\Mod\Invoice\Event\BeforeInvoiceIsDueEvent;
use Box\Mod\Invoice\Event\BeforeInvoicePdfRenderEvent;
use Box\Mod\Invoice\InvoiceOperation;
use Box\Mod\Invoice\Repository\InvoiceCreditRepository;
use Box\Mod\Invoice\Repository\InvoiceEventRepository;
use Box\Mod\Invoice\Repository\InvoiceItemRepository;
use Box\Mod\Invoice\Repository\InvoiceRepository;
use Box\Mod\Invoice\Repository\PayGatewayRepository;
use Box\Mod\Invoice\Repository\SubscriptionRepository;
use Box\Mod\Invoice\Repository\TransactionRepository;
use Box\Mod\Invoice\Service;
use Box\Mod\Invoice\ServiceInvoiceItem;
use Box\Mod\Invoice\ServicePayGateway;
use Box\Mod\Invoice\ServiceSubscription;
use Box\Mod\Invoice\ServiceTax;
use Box\Mod\Order\Entity\Order;
use Box\Mod\Order\Repository\OrderMetaRepository;
use Box\Mod\Order\Repository\OrderRepository;
use Box\Mod\Order\Service as OrderService;
use Box\Mod\Product\Entity\Product;
use Box\Mod\Product\Service as ProductService;
use Box\Mod\System\Service as SystemService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;

use function Tests\Helpers\container;
use function Tests\Helpers\createEntity;
use function Tests\Helpers\moduleService;
use function Tests\Helpers\setEntityId;

/**
 * @return array{0: EntityManagerInterface, 1: InvoiceItemRepository}
 */
function invoiceItemEmAndRepo(): array
{
    $repo = Mockery::mock(InvoiceItemRepository::class);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class)->shouldIgnoreMissing();
    $invoiceRepo->shouldReceive('lockAndGetState')
        ->byDefault()
        ->andReturn(['status' => Invoice::STATUS_UNPAID, 'issued' => false]);
    $txRepo = Mockery::mock(TransactionRepository::class)->shouldIgnoreMissing();
    $txRepo->shouldReceive('getProcessedSumsByInvoiceIds')
        ->byDefault()
        ->andReturn([]);
    $creditRepo = Mockery::mock(InvoiceCreditRepository::class)->shouldIgnoreMissing();
    $creditRepo->shouldReceive('getSumsByInvoiceIds')
        ->byDefault()
        ->andReturn([]);
    $creditRepo->shouldReceive('getSumByInvoiceId')
        ->byDefault()
        ->andReturn(0.0);
    $em = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($repo);
    $em->shouldReceive('getRepository')->with(Invoice::class)->byDefault()->andReturn($invoiceRepo);
    $em->shouldReceive('getRepository')->with(Transaction::class)->byDefault()->andReturn($txRepo);
    $em->shouldReceive('getRepository')->with(InvoiceCredit::class)->byDefault()->andReturn($creditRepo);
    $gatewayBalanceRepo = Mockery::mock(Box\Mod\Client\Repository\ClientBalanceRepository::class)->shouldIgnoreMissing();
    $em->shouldReceive('getRepository')->with(ClientBalance::class)->byDefault()->andReturn($gatewayBalanceRepo);
    $em->shouldReceive('refresh')->byDefault();
    $conn = Mockery::mock(Connection::class)->shouldIgnoreMissing();
    $conn->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT amount, currency, created_at/'), Mockery::any())->byDefault()->andReturn(false);
    $conn->shouldReceive('transactional')->byDefault()->andReturnUsing(fn (callable $callback): mixed => $callback($conn));
    $em->shouldReceive('getConnection')->byDefault()->andReturn($conn);

    return [$em, $repo];
}

/**
 * @param array{status?: string, issued?: bool} $state
 */
function invoiceLockingRepository(array $state = []): InvoiceRepository
{
    $repository = Mockery::mock(InvoiceRepository::class)->shouldIgnoreMissing();
    $repository->shouldReceive('lockAndGetState')
        ->byDefault()
        ->andReturn([
            'status' => $state['status'] ?? Invoice::STATUS_UNPAID,
            'issued' => $state['issued'] ?? true,
        ]);

    return $repository;
}

function noPendingPaymentConnection(): Mockery\MockInterface
{
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('quoteSingleIdentifier')->with('transaction')->andReturn('"transaction"');
    $connection->shouldReceive('fetchAssociative')->andReturn(false);

    return $connection;
}

test('gets dependency injection container', function (): void {
    $service = new Service();
    $di = container();
    $service->setDi($di);
    $getDi = $service->getDi();
    expect($getDi)->toBe($di);
});

test('converts to api array', function (): void {
    $service = new Service();
    $invoiceModel = createEntity(Invoice::class);

    $invoiceModel->hash = 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4';

    $invoiceItemModel = createEntity(InvoiceItem::class, []);

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getCompany')
        ->atLeast()->once();
    $systemService->shouldReceive('getParamValue')
        ->atLeast()->once()
        ->andReturn(5);

    $subscriptionServiceMock = Mockery::mock(ServiceSubscription::class);
    $subscriptionServiceMock->shouldReceive('getSubscriptionPeriod')
        ->byDefault()
        ->andReturn('1W');
    $invoiceItemServiceMock = Mockery::mock(ServiceInvoiceItem::class);

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')
        ->atLeast()->once()
        ->andReturn([$invoiceItemModel]);

    $periodMock = Mockery::mock(FOSSBilling\Core\Period::class);
    $periodMock->shouldReceive('getUnit');
    $periodMock->shouldReceive('getQty');

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(function ($serviceName, $sub = '') use ($systemService, $subscriptionServiceMock, $invoiceItemServiceMock) {
        $service = null;
        if ($sub == 'InvoiceItem') {
            $service = $invoiceItemServiceMock;
        }
        if (is_string($serviceName) && strtolower($serviceName) === 'system') {
            $service = $systemService;
        }
        if ($sub === 'Subscription') {
            $service = $subscriptionServiceMock;
        }

        return $service;
    });
    $di['period'] = $di->protect(fn (): Mockery\MockInterface => $periodMock);

    $service->setDi($di);

    $result = $service->toApiArray($invoiceModel);
    expect($result)->toBeArray();
    expect($result['currency_rate'])->toBe(1);
    expect($result['paid_at'])->toBeNull();
    expect($result['amount_paid'])->toBe(0.0);
    expect($result['balance_due'])->toBe(0.0);
    expect($result['credit_applied'])->toBe(0.0);
});

test('reports unknown income for refunds with unknown tax', function (?string $refund, ?string $baseRefundTax, ?string $baseRefund, mixed $expectedIncome): void {
    $service = new Service();
    $invoiceModel = createEntity(Invoice::class);

    $invoiceModel->hash = 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4';
    $invoiceModel->base_income = '100.00';
    $invoiceModel->base_refund = $baseRefund;
    $invoiceModel->base_refund_tax = $baseRefundTax;
    $invoiceModel->refund = $refund;

    $invoiceItemModel = createEntity(InvoiceItem::class, []);

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getCompany')
        ->atLeast()->once();
    $systemService->shouldReceive('getParamValue')
        ->atLeast()->once()
        ->andReturn(5);

    $subscriptionServiceMock = Mockery::mock(ServiceSubscription::class);
    $subscriptionServiceMock->shouldReceive('getSubscriptionPeriod')
        ->byDefault()
        ->andReturn('1W');
    $invoiceItemServiceMock = Mockery::mock(ServiceInvoiceItem::class);

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')
        ->atLeast()->once()
        ->andReturn([$invoiceItemModel]);

    $periodMock = Mockery::mock(FOSSBilling\Core\Period::class);
    $periodMock->shouldReceive('getUnit');
    $periodMock->shouldReceive('getQty');

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(function ($serviceName, $sub = '') use ($systemService, $subscriptionServiceMock, $invoiceItemServiceMock) {
        $service = null;
        if ($sub == 'InvoiceItem') {
            $service = $invoiceItemServiceMock;
        }
        if (is_string($serviceName) && strtolower($serviceName) === 'system') {
            $service = $systemService;
        }
        if ($sub === 'Subscription') {
            $service = $subscriptionServiceMock;
        }

        return $service;
    });
    $di['period'] = $di->protect(fn (): Mockery\MockInterface => $periodMock);

    $service->setDi($di);

    $result = $service->toApiArray($invoiceModel);
    expect($result['income'])->toBe($expectedIncome);
    expect($result['refund_tax'])->toBe($baseRefundTax);
})->with([
    'unknown tax leaves income unknown' => ['120.00', null, '120.00', null],
    'known tax nets out of income' => ['120.00', '20.00', '100.00', 0.0],
    'no refund keeps income whole' => [null, null, null, 100.0],
]);

test('issued invoices show the frozen seller snapshot, drafts show live settings', function (): void {
    $service = new Service();
    $invoiceModel = createEntity(Invoice::class, [
        'seller_company' => 'Snapshot Co',
        'seller_company_vat' => 'SNAP_VAT',
        'seller_company_number' => 'SNAP_NUM',
        'seller_address' => 'Stale snapshot address',
        'seller_phone' => 'Stale snapshot phone',
        'seller_email' => 'stale@example.com',
    ]);
    $invoiceModel->setIssued(true);
    $invoiceModel->hash = 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4';

    $invoiceItemModel = createEntity(InvoiceItem::class, []);

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getCompany')
        ->atLeast()->once()
        ->andReturn([
            'name' => 'Live Co',
            'address_1' => 'Live Street 1',
            'address_2' => '',
            'address_3' => '',
            'tel' => 'Live phone',
            'email' => 'live@example.com',
        ]);
    $systemService->shouldReceive('getParamValue')
        ->atLeast()->once()
        ->andReturn(5);

    $invoiceItemServiceMock = Mockery::mock(ServiceInvoiceItem::class);

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')
        ->atLeast()->once()
        ->andReturn([$invoiceItemModel]);

    $subscriptionServiceMock = Mockery::mock(ServiceSubscription::class);
    $subscriptionServiceMock->shouldReceive('getSubscriptionPeriod')
        ->byDefault()
        ->andReturn('1W');

    $periodMock = Mockery::mock(FOSSBilling\Core\Period::class);
    $periodMock->shouldReceive('getUnit');
    $periodMock->shouldReceive('getQty');

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(function ($serviceName, $sub = '') use ($systemService, $subscriptionServiceMock, $invoiceItemServiceMock) {
        if ($sub == 'InvoiceItem') {
            return $invoiceItemServiceMock;
        }
        if (is_string($serviceName) && strtolower($serviceName) === 'system') {
            return $systemService;
        }
        if ($sub === 'Subscription') {
            return $subscriptionServiceMock;
        }

        return null;
    });
    $di['period'] = $di->protect(fn (): Mockery\MockInterface => $periodMock);

    $service->setDi($di);

    $result = $service->toApiArray($invoiceModel);

    // Issued invoices are legal documents: every seller particular comes
    // from the frozen snapshot, even after the company details change.
    // The combined snapshot address fills address_1; there is no per-line split.
    expect($result['seller']['company'])->toBe('Snapshot Co')
        ->and($result['seller']['company_vat'])->toBe('SNAP_VAT')
        ->and($result['seller']['company_number'])->toBe('SNAP_NUM')
        ->and($result['seller']['address'])->toBe('Stale snapshot address')
        ->and($result['seller']['address_1'])->toBe('Stale snapshot address')
        ->and($result['seller']['address_2'])->toBe('')
        ->and($result['seller']['address_3'])->toBe('')
        ->and($result['seller']['phone'])->toBe('Stale snapshot phone')
        ->and($result['seller']['email'])->toBe('stale@example.com');

    $draft = createEntity(Invoice::class);
    $draft->setIssued(false);
    $draft->hash = 'b1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5';

    $draftResult = $service->toApiArray($draft);

    // Drafts carry no snapshot yet, so they follow live company settings.
    expect($draftResult['seller']['address'])->toBe('Live Street 1')
        ->and($draftResult['seller']['address_1'])->toBe('Live Street 1')
        ->and($draftResult['seller']['phone'])->toBe('Live phone')
        ->and($draftResult['seller']['email'])->toBe('live@example.com');
});

test('converts an invoice entity to an api summary', function (): void {
    $service = new Service();

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->once()
        ->with('invoice_number_padding')
        ->andReturn('5');

    $di = container();
    $di['em']->shouldReceive('getConnection')->never();
    $di['mod_service'] = $di->protect(moduleService(['system' => $systemService]));
    $service->setDi($di);

    $invoice = createEntity(Invoice::class, [
        'id' => 42,
        'serie' => 'INV-',
        'nr' => '42',
        'client_id' => 7,
        'currency' => 'USD',
        'taxrate' => '20',
        'status' => 'unpaid',
        'due_at' => '2026-08-01 00:00:00',
        'created_at' => '2026-07-19 00:00:00',
        'updated_at' => '2026-07-19 00:00:00',
        'buyer_first_name' => 'Ada',
        'buyer_last_name' => 'Lovelace',
        'buyer_email' => 'ada@example.com',
        'issued' => 1,
    ]);

    $result = $service->toApiSummaryFromEntity($invoice, [
        'subtotal' => 25.0,
        'taxable_subtotal' => 10.0,
    ]);

    expect($result)
        ->toMatchArray([
            'id' => 42,
            'serie_nr' => 'INV-00042',
            'client' => ['id' => 7],
            'subtotal' => 25.0,
            'tax' => 2.0,
            'total' => 27.0,
            'issued' => true,
            'paid_at' => null,
            'buyer' => [
                'first_name' => 'Ada',
                'last_name' => 'Lovelace',
                'email' => 'ada@example.com',
            ],
        ]);
});

test('defaults missing totals to zero in the api summary', function (): void {
    $service = new Service();

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->once()
        ->with('invoice_number_padding')
        ->andReturn('5');

    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['system' => $systemService]));
    $service->setDi($di);

    $invoice = createEntity(Invoice::class, [
        'id' => 43,
        'serie' => 'INV-',
        'nr' => null,
        'taxrate' => '20',
        'status' => 'unpaid',
    ]);

    $result = $service->toApiSummaryFromEntity($invoice, []);

    expect($result['subtotal'])->toBe(0.0)
        ->and($result['tax'])->toBe(0)
        ->and($result['total'])->toBe(0.0)
        ->and($result['serie_nr'])->toBe('INV-00043');
});

test('ensure valid hash is a no-op for modern hashes', function (): void {
    $service = new Service();
    $invoiceModel = createEntity(Invoice::class);

    $invoiceModel->hash = 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4';

    $di = container();
    $di['em']->shouldNotReceive('flush');

    $service->setDi($di);
    $service->ensureValidHash($invoiceModel);

    expect($invoiceModel->hash)->toBe('a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4');
});

test('ensure valid hash regenerates a missing hash', function (): void {
    $service = new Service();
    $invoiceModel = createEntity(Invoice::class);

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_hash_lifetime_days', '90')
        ->andReturn('90');

    $di = container();
    $di['em']->shouldReceive('persist')->once()->with($invoiceModel);
    $di['em']->shouldReceive('flush')->once()->with($invoiceModel);
    $di['mod_service'] = $di->protect(function ($serviceName) use ($systemService) {
        if ($serviceName === 'system') {
            return $systemService;
        }

        return null;
    });

    $service->setDi($di);
    $service->ensureValidHash($invoiceModel);

    expect($invoiceModel->hash)->toBeString();
    expect(strlen($invoiceModel->hash))->toBeGreaterThanOrEqual(30);
    expect(strlen($invoiceModel->hash))->toBeLessThanOrEqual(60);
    expect($invoiceModel->hash)->toMatch('/^[a-f0-9]+$/');
    expect($invoiceModel->hash_expires_at)->toBeInstanceOf(DateTimeImmutable::class);
});

test('ensure valid hash regenerates a legacy format hash', function (): void {
    $service = new Service();
    $invoiceModel = createEntity(Invoice::class);

    $invoiceModel->hash = 'AAAAAAAAC4C8C8C8C8C8C8C8C8C8C8C8C8C8C8C8C8C8C8C8C8C8C8C8C8C8C8C8C8';

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_hash_lifetime_days', '90')
        ->andReturn('90');

    $di = container();
    $di['em']->shouldReceive('persist')->once()->with($invoiceModel);
    $di['em']->shouldReceive('flush')->once()->with($invoiceModel);
    $di['mod_service'] = $di->protect(function ($serviceName) use ($systemService) {
        if ($serviceName === 'system') {
            return $systemService;
        }

        return null;
    });

    $service->setDi($di);
    $service->ensureValidHash($invoiceModel);

    expect(strlen($invoiceModel->hash))->toBeGreaterThanOrEqual(30);
    expect(strlen($invoiceModel->hash))->toBeLessThanOrEqual(60);
    expect($invoiceModel->hash)->toMatch('/^[a-f0-9]+$/');
});

test('to api array self-heals invoice with missing hash', function (): void {
    $service = new Service();
    $invoiceModel = createEntity(Invoice::class);

    $invoiceItemModel = createEntity(InvoiceItem::class, []);

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getCompany')->atLeast()->once();
    $systemService->shouldReceive('getParamValue')
        ->atLeast()->once()
        ->andReturnUsing(function (string $param, string $default = '') {
            if ($param === 'invoice_hash_lifetime_days') {
                return '90';
            }

            return $default;
        });

    $subscriptionServiceMock = Mockery::mock(ServiceSubscription::class);
    $subscriptionServiceMock->shouldReceive('getSubscriptionPeriod')
        ->byDefault()
        ->andReturn('1W');
    $invoiceItemServiceMock = Mockery::mock(ServiceInvoiceItem::class);

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')
        ->atLeast()->once()
        ->andReturn([$invoiceItemModel]);
    $em->shouldReceive('persist')
        ->atLeast()->once();
    $em->shouldReceive('flush')
        ->atLeast()->once();

    $periodMock = Mockery::mock(FOSSBilling\Core\Period::class);
    $periodMock->shouldReceive('getUnit');
    $periodMock->shouldReceive('getQty');

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(function ($serviceName, $sub = '') use ($systemService, $subscriptionServiceMock, $invoiceItemServiceMock) {
        $service = null;
        if ($sub === 'InvoiceItem') {
            $service = $invoiceItemServiceMock;
        }
        if ($serviceName === 'system' || $serviceName === 'System') {
            $service = $systemService;
        }
        if ($sub === 'Subscription') {
            $service = $subscriptionServiceMock;
        }

        return $service;
    });
    $di['period'] = $di->protect(fn (): Mockery\MockInterface => $periodMock);

    $service->setDi($di);

    $result = $service->toApiArray($invoiceModel);

    expect($result)->toBeArray();
    expect($result['hash'])->toBeString();
    expect(strlen((string) $result['hash']))->toBeGreaterThanOrEqual(30);
    expect(strlen((string) $result['hash']))->toBeLessThanOrEqual(60);
});

test('handles after admin invoice payment received event', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $arr = [
        'total' => 1,
        'client' => [
            'id' => 0,
        ],
    ];
    $service->shouldReceive('toApiArray')->once()->andReturn($arr);
    $service->shouldReceive('withBillingRecipient')->once()->andReturnUsing(static fn (array $email): array => $email);
    $service->shouldReceive('getInvoicePdfAttachment')->once()->andReturnNull();

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')
        ->once()
        ->with(Mockery::on(static fn (array $email): bool => $email['code'] === 'mod_invoice_paid' && $email['invoice'] === $arr));

    $invoiceModel = createEntity(Invoice::class, ['id' => 18]);

    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('find')
        ->once()->with(18)
        ->andReturn($invoiceModel);
    $di['mod_service'] = $di->protect(moduleService(['email' => $emailService]));

    $service->setDi($di);
    $service->sendPaidInvoiceEmail(new AfterAdminInvoicePaymentReceivedEvent(18));
});

test('handles after admin invoice reminder recorded event', function (): void {
    $service = new Service();
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $arr = [
        'total' => 1,
        'client' => [
            'id' => 1,
        ],
    ];
    $serviceMock->shouldReceive('toApiArray')
        ->atLeast()->once()
        ->andReturn($arr);
    $serviceMock->shouldReceive('getInvoicePdfAttachment')
        ->atLeast()->once()
        ->andReturn(null);

    $eventMock = new AfterAdminInvoiceReminderRecordedEvent(1);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')
        ->atLeast()->once();

    $invoiceModel = createEntity(Invoice::class);

    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn($invoiceModel);
    $di['mod_service'] = $di->protect(function ($serviceName, $sub = '') use ($emailService, $serviceMock) {
        if ($serviceName == 'invoice') {
            return $serviceMock;
        }
        if ($serviceName == 'system' || $serviceName == 'System') {
            $systemService = Mockery::mock(SystemService::class);
            $systemService->shouldReceive('getParamValue')
                ->with('invoice_hash_lifetime_days', '90')
                ->andReturn('90');

            return $systemService;
        }
        if ($serviceName == 'email' || $serviceName == 'Email') {
            return $emailService;
        }
    });

    $service->setDi($di);
    $serviceMock->setDi($di);

    $serviceMock->sendInvoiceReminderEmail($eventMock);
});

test('removes expired unpaid invoices on typed after cron event', function (): void {
    $remove_after_days = 64;
    $systemServiceMock = Mockery::mock(SystemService::class);
    $systemServiceMock->shouldReceive('getParamValue')
        ->with('remove_after_days')
        ->atLeast()->once()
        ->andReturn($remove_after_days);

    $invoiceModel = createEntity(Invoice::class, ['id' => 1]);

    $invoiceServiceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $invoiceServiceMock->shouldReceive('rmInvoice')
        ->once()
        ->with($invoiceModel, true)
        ->andReturn(true);

    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('findUnpaidOlderThan')
        ->with(64)
        ->once()
        ->andReturn([$invoiceModel]);
    $di['mod_service'] = $di->protect(fn (string $name = ''): object => match (strtolower($name)) {
        'system' => $systemServiceMock,
        'invoice' => $invoiceServiceMock,
        default => Mockery::mock()->shouldIgnoreMissing(),
    });

    $invoiceServiceMock->setDi($di);
    $invoiceServiceMock->removeExpiredUnpaidInvoices(new AfterAdminCronRunEvent());
});

test('uses the client billing email for invoice notifications', function (): void {
    $service = new Service();
    $email = ['to_client' => 42, 'code' => 'mod_invoice_created'];
    $invoice = ['client' => ['billing_email' => ' billing@example.com ']];

    expect($service->withBillingRecipient($email, $invoice))->toBe([
        'to_client' => 42,
        'code' => 'mod_invoice_created',
        'client_billing_email' => 'billing@example.com',
    ]);
    expect($service->withBillingRecipient($email, ['client' => ['billing_email' => null]]))->toBe($email);
    expect($service->withBillingRecipient($email, ['client' => ['billing_email' => 'not-an-email']]))->toBe($email);
    expect($service->withBillingRecipient($email, ['client' => []]))->toBe($email);
});

test('handles event after invoice is due', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $arr = [
        'total' => 1,
        'client' => [
            'id' => 1,
        ],
    ];
    $serviceMock->shouldReceive('toApiArray')
        ->atLeast()->once()
        ->andReturn($arr);
    $serviceMock->shouldReceive('getInvoicePdfAttachment')
        ->atLeast()->once()
        ->andReturn(null);

    $eventMock = new AfterInvoiceIsDueEvent(1, 5, [5]);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')
        ->atLeast()->once();

    $invoiceModel = createEntity(Invoice::class);

    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('quoteSingleIdentifier')->with('transaction')->andReturn('"transaction"');
    $connection->shouldReceive('fetchAssociative')->andReturn(false);
    $connection->shouldReceive('executeStatement')
        ->once()
        ->with(Mockery::type('string'), Mockery::on(fn (array $params): bool => $params['id'] === 1 && isset($params['now'])))
        ->andReturn(1);

    $di = container();
    $di['em']->shouldReceive('getConnection')->andReturn($connection);
    $di['em']->getRepository(Invoice::class)->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn($invoiceModel);
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailService, $serviceMock) {
        if ($serviceName == 'invoice') {
            return $serviceMock;
        }
        if ($serviceName == 'email') {
            return $emailService;
        }
    });

    $serviceMock->setDi($di);
    $serviceMock->onEventAfterInvoiceIsDue($eventMock);
});

test('skips overdue invoice reminder when the invoice was already claimed', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('toApiArray')
        ->never();
    $serviceMock->shouldReceive('getInvoicePdfAttachment')
        ->never();

    $eventMock = new AfterInvoiceIsDueEvent(1, 5, [5]);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')
        ->never();

    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('quoteSingleIdentifier')->with('transaction')->andReturn('"transaction"');
    $connection->shouldReceive('fetchAssociative')->andReturn(false);
    $connection->shouldReceive('executeStatement')
        ->once()
        ->with(Mockery::type('string'), Mockery::on(fn (array $params): bool => $params['id'] === 1 && isset($params['now'])))
        ->andReturn(0);

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailService, $serviceMock) {
        if ($serviceName == 'invoice') {
            return $serviceMock;
        }
        if ($serviceName == 'email') {
            return $emailService;
        }
    });
    $di['em']->shouldReceive('getConnection')->andReturn($connection);
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);

    $serviceMock->onEventAfterInvoiceIsDue($eventMock);
});

test('releases the claim when sending the overdue invoice email fails', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $arr = [
        'total' => 1,
        'client' => [
            'id' => 1,
        ],
    ];
    $serviceMock->shouldReceive('toApiArray')
        ->atLeast()->once()
        ->andReturn($arr);
    $serviceMock->shouldReceive('getInvoicePdfAttachment')
        ->atLeast()->once()
        ->andReturn(null);

    $eventMock = new AfterInvoiceIsDueEvent(1, 5, [5]);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')
        ->atLeast()->once()
        ->andThrow(new Exception('SMTP timeout'));

    $invoiceModel = createEntity(Invoice::class);

    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('quoteSingleIdentifier')->with('transaction')->andReturn('"transaction"');
    $connection->shouldReceive('fetchAssociative')->andReturn(false);
    $connection->shouldReceive('executeStatement')
        ->once()
        ->with(Mockery::type('string'), Mockery::on(fn (array $params): bool => $params['id'] === 1 && isset($params['now'])))
        ->andReturn(1);
    $connection->shouldReceive('executeStatement')
        ->once()
        ->with('UPDATE invoice SET reminded_at = NULL WHERE id = :id', ['id' => 1]);

    $logger = new Tests\Helpers\TestLogger();

    $di = container();
    $di['em']->shouldReceive('getConnection')->andReturn($connection);
    $di['em']->getRepository(Invoice::class)->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn($invoiceModel);
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailService, $serviceMock) {
        if ($serviceName == 'invoice') {
            return $serviceMock;
        }
        if ($serviceName == 'email') {
            return $emailService;
        }
    });
    $di['logger'] = $logger;

    $serviceMock->setDi($di);
    $serviceMock->onEventAfterInvoiceIsDue($eventMock);

    expect($logger->calls)->not->toBeEmpty();
});

test('releases the overdue reminder claim when invoice client data is unavailable', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('toApiArray')
        ->once()
        ->andReturn(['total' => 1, 'client' => null]);
    $serviceMock->shouldReceive('getInvoicePdfAttachment')
        ->never();

    $eventMock = new AfterInvoiceIsDueEvent(1, 5, [5]);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')
        ->never();

    $invoiceModel = createEntity(Invoice::class);

    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('quoteSingleIdentifier')->with('transaction')->andReturn('"transaction"');
    $connection->shouldReceive('fetchAssociative')->andReturn(false);
    $connection->shouldReceive('executeStatement')
        ->once()
        ->with(Mockery::type('string'), Mockery::on(fn (array $params): bool => $params['id'] === 1 && isset($params['now'])))
        ->andReturn(1);
    $connection->shouldReceive('executeStatement')
        ->once()
        ->with('UPDATE invoice SET reminded_at = NULL WHERE id = :id', ['id' => 1]);

    $logger = new Tests\Helpers\TestLogger();

    $di = container();
    $di['em']->shouldReceive('getConnection')->andReturn($connection);
    $di['em']->getRepository(Invoice::class)->shouldReceive('find')
        ->once()
        ->andReturn($invoiceModel);
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailService, $serviceMock) {
        if ($serviceName == 'invoice') {
            return $serviceMock;
        }
        if ($serviceName == 'email') {
            return $emailService;
        }
    });
    $di['logger'] = $logger;

    $serviceMock->setDi($di);
    $serviceMock->onEventAfterInvoiceIsDue($eventMock);

    expect($logger->calls)->not->toBeEmpty();
});

test('handles event before invoice is due', function (): void {
    $service = new Service();
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('sendInvoiceReminder')
        ->once()
        ->andReturnTrue();

    $eventMock = new BeforeInvoiceIsDueEvent(1, 7, [7]);

    $invoiceModel = createEntity(Invoice::class);

    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('quoteSingleIdentifier')->with('transaction')->andReturn('"transaction"');
    $connection->shouldReceive('fetchAssociative')->andReturn(false);
    $connection->shouldReceive('executeStatement')
        ->once()
        ->with(Mockery::type('string'), Mockery::on(fn (array $params): bool => $params['id'] === 1 && isset($params['now'])))
        ->andReturn(1);

    $di = container();
    $di['em']->shouldReceive('getConnection')->andReturn($connection);
    $di['em']->getRepository(Invoice::class)->shouldReceive('find')
        ->once()
        ->andReturn($invoiceModel);
    $di['mod_service'] = $di->protect(function ($serviceName) use ($serviceMock) {
        if ($serviceName == 'invoice') {
            return $serviceMock;
        }
    });
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);

    $serviceMock->onEventBeforeInvoiceIsDue($eventMock);
});

test('releases the claim when sending the before-due invoice reminder fails', function (): void {
    $service = new Service();
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('sendInvoiceReminder')
        ->once()
        ->andThrow(new Exception('DB write failed'));

    $eventMock = new BeforeInvoiceIsDueEvent(1, 7, [7]);

    $invoiceModel = createEntity(Invoice::class);

    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('quoteSingleIdentifier')->with('transaction')->andReturn('"transaction"');
    $connection->shouldReceive('fetchAssociative')->andReturn(false);
    $connection->shouldReceive('executeStatement')
        ->once()
        ->with(Mockery::type('string'), Mockery::on(fn (array $params): bool => $params['id'] === 1 && isset($params['now'])))
        ->andReturn(1);
    $connection->shouldReceive('executeStatement')
        ->once()
        ->with('UPDATE invoice SET reminded_at = NULL WHERE id = :id', ['id' => 1]);

    $logger = new Tests\Helpers\TestLogger();

    $di = container();
    $di['em']->shouldReceive('getConnection')->andReturn($connection);
    $di['em']->getRepository(Invoice::class)->shouldReceive('find')
        ->once()
        ->andReturn($invoiceModel);
    $di['mod_service'] = $di->protect(function ($serviceName) use ($serviceMock) {
        if ($serviceName == 'invoice') {
            return $serviceMock;
        }
    });
    $di['logger'] = $logger;

    $serviceMock->setDi($di);

    $serviceMock->onEventBeforeInvoiceIsDue($eventMock);

    expect($logger->calls)->not->toBeEmpty();
});

test('skips before due invoice reminder when the invoice was already claimed', function (): void {
    $service = new Service();
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('sendInvoiceReminder')
        ->never();

    $eventMock = new BeforeInvoiceIsDueEvent(1, 7, [7]);

    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('quoteSingleIdentifier')->with('transaction')->andReturn('"transaction"');
    $connection->shouldReceive('fetchAssociative')->andReturn(false);
    $connection->shouldReceive('executeStatement')
        ->once()
        ->with(Mockery::type('string'), Mockery::on(fn (array $params): bool => $params['id'] === 1 && isset($params['now'])))
        ->andReturn(0);

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($serviceMock) {
        if ($serviceName == 'invoice') {
            return $serviceMock;
        }
    });
    $di['em']->shouldReceive('getConnection')->andReturn($connection);
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);

    $serviceMock->onEventBeforeInvoiceIsDue($eventMock);
});

test('skips before due invoice reminder when interval does not match', function (): void {
    $service = new Service();
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('sendInvoiceReminder')
        ->never();

    $eventMock = new BeforeInvoiceIsDueEvent(1, 3, [1, 7, 14]);

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($serviceMock) {
        if ($serviceName == 'invoice') {
            return $serviceMock;
        }
    });
    $di['em']->shouldReceive('getConnection')->never();
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);

    $serviceMock->onEventBeforeInvoiceIsDue($eventMock);
});

test('skips before due invoice reminder when intervals are blank', function (): void {
    $service = new Service();
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('sendInvoiceReminder')
        ->never();

    $eventMock = new BeforeInvoiceIsDueEvent(1, 7, []);

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($serviceMock) {
        if ($serviceName == 'invoice') {
            return $serviceMock;
        }
    });
    $di['em']->shouldReceive('getConnection')->never();
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);

    $serviceMock->onEventBeforeInvoiceIsDue($eventMock);
});

test('marks invoice as paid', function (): void {
    $service = new Service();
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('countIncome')
        ->atLeast()->once();

    $invoiceModel = createEntity(Invoice::class);

    $invoiceModel->status = Invoice::STATUS_UNPAID;
    $invoiceModel->serie = 'FOSS';

    $invoiceItemModel = createEntity(InvoiceItem::class, []);

    $itemInvoiceServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $itemInvoiceServiceMock->shouldReceive('markAsPaid')
        ->atLeast()->once();
    $itemInvoiceServiceMock->shouldReceive('queuePaidHostingActivation')->once()->with($invoiceItemModel)->andReturnFalse();
    $itemInvoiceServiceMock->shouldReceive('executeTask')
        ->atLeast()->once();

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldNotReceive('getParamValue');

    $currencyRepositoryMock = Mockery::mock(CurrencyRepository::class)->shouldIgnoreMissing();
    $currencyRepositoryMock->shouldReceive('getRateByCode')
        ->atLeast()->once()
        ->andReturn(1.0);

    $currencyServiceMock = Mockery::mock(CurrencyService::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $currencyServiceMock->shouldReceive('getCurrencyRepository')
        ->atLeast()->once()
        ->andReturn($currencyRepositoryMock);

    $events = [];
    $eventDispatcher = new class($events) {
        public function __construct(private array &$events)
        {
        }

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')
        ->atLeast()->once()
        ->andReturn([$invoiceItemModel]);
    $em->shouldReceive('persist')
        ->atLeast()->once();
    $em->shouldReceive('flush')
        ->atLeast()->once();

    $di = container();
    $productServiceMock = Mockery::mock(ProductService::class)->shouldIgnoreMissing();
    $di['mod_service'] = $di->protect(function ($serviceName, $sub = '') use ($systemService, $itemInvoiceServiceMock, $currencyServiceMock, $productServiceMock) {
        if ($serviceName == 'system') {
            return $systemService;
        }
        if ($sub == 'InvoiceItem') {
            return $itemInvoiceServiceMock;
        }
        if ($serviceName == 'currency') {
            return $currencyServiceMock;
        }
        if (strtolower($serviceName) == 'product') {
            return $productServiceMock;
        }
    });
    $di['em'] = $em;
    $di['event_dispatcher'] = $eventDispatcher;
    $logger = new Tests\Helpers\TestLogger();
    $di['logger'] = $logger;

    $serviceMock->setDi($di);
    // The journal write itself is covered by the recorder tests; here only
    // the hook firing matters.
    $serviceMock->shouldReceive('recordJournalEvent')
        ->once()
        ->with($invoiceModel, InvoiceEvent::TYPE_PAID);
    $result = $serviceMock->markAsPaid($invoiceModel, true, true);
    expect($result)->toBeBool()->toBeTrue()
        ->and($invoiceModel->serie)->toBe('FOSS')
        ->and($events)->toHaveCount(1)
        ->and($events[0])->toBeInstanceOf(AfterAdminInvoicePaymentReceivedEvent::class)
        ->and($events[0]->invoiceId)->toBe((int) $invoiceModel->getId())
        // Staff activity feed entry (via the logger bridge).
        ->and($logger->calls)->toContain([
            'method' => 'info',
            'params' => ['Marked invoice #{invoice_id} as paid', ['invoice_id' => $invoiceModel->getId()]],
        ]);
});

test('marks invoice with a non-default currency as paid using its rate', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('countIncome')->atLeast()->once();

    $invoiceModel = createEntity(Invoice::class);
    $invoiceModel->status = Invoice::STATUS_UNPAID;
    $invoiceModel->currency = 'EUR';

    $invoiceItemModel = createEntity(InvoiceItem::class, []);

    $itemInvoiceServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $itemInvoiceServiceMock->shouldReceive('markAsPaid')->atLeast()->once();

    $currencyRepositoryMock = Mockery::mock(CurrencyRepository::class)->shouldIgnoreMissing();
    $currencyRepositoryMock->shouldReceive('getRateByCode')->once()->with('EUR')->andReturn(0.85);

    $currencyServiceMock = Mockery::mock(CurrencyService::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->atLeast()->once()->andReturn($currencyRepositoryMock);

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->atLeast()->once()->andReturn([$invoiceItemModel]);
    $em->shouldReceive('persist')->atLeast()->once();
    $em->shouldReceive('flush')->atLeast()->once();

    $productServiceMock = Mockery::mock(ProductService::class)->shouldIgnoreMissing();

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName, $sub = '') use ($itemInvoiceServiceMock, $currencyServiceMock, $productServiceMock) {
        if ($sub == 'InvoiceItem') {
            return $itemInvoiceServiceMock;
        }
        if ($serviceName == 'currency') {
            return $currencyServiceMock;
        }
        if (strtolower($serviceName) == 'product') {
            return $productServiceMock;
        }
    });
    $di['em'] = $em;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    $serviceMock->shouldReceive('recordJournalEvent')->once()->with($invoiceModel, InvoiceEvent::TYPE_PAID);

    expect($serviceMock->markAsPaid($invoiceModel))->toBeTrue()
        ->and((float) $invoiceModel->getCurrencyRate())->toBe(0.85)
        ->and($invoiceModel->getStatus())->toBe(Invoice::STATUS_PAID);
});

test('markAsPaid throws when the invoice currency rate is not configured', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldNotReceive('countIncome');

    $invoiceModel = createEntity(Invoice::class);
    $invoiceModel->status = Invoice::STATUS_UNPAID;
    $invoiceModel->currency = 'CHF';

    $invoiceItemModel = createEntity(InvoiceItem::class, []);

    $itemInvoiceServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $itemInvoiceServiceMock->shouldReceive('markAsPaid')->atLeast()->once();

    $currencyRepositoryMock = Mockery::mock(CurrencyRepository::class)->shouldIgnoreMissing();
    $currencyRepositoryMock->shouldReceive('getRateByCode')->once()->with('CHF')->andReturn(null);

    $currencyServiceMock = Mockery::mock(CurrencyService::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->atLeast()->once()->andReturn($currencyRepositoryMock);

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->atLeast()->once()->andReturn([$invoiceItemModel]);

    $productServiceMock = Mockery::mock(ProductService::class)->shouldIgnoreMissing();

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName, $sub = '') use ($itemInvoiceServiceMock, $currencyServiceMock, $productServiceMock) {
        if ($sub == 'InvoiceItem') {
            return $itemInvoiceServiceMock;
        }
        if ($serviceName == 'currency') {
            return $currencyServiceMock;
        }
        if (strtolower($serviceName) == 'product') {
            return $productServiceMock;
        }
    });
    $di['em'] = $em;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->markAsPaid($invoiceModel))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class, "Currency rate for code 'CHF' is not configured");
});

test('markAsPaidByAdmin refuses canceled and replaced invoices before any write', function (): void {
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldNotReceive('wrapInTransaction', 'persist', 'flush');

    $di = container();
    $di['em'] = $em;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $canceled = createEntity(Invoice::class, ['clientId' => 5]);
    $canceled->setStatus(Invoice::STATUS_CANCELED);
    setEntityId($canceled, 10);

    $replaced = createEntity(Invoice::class, ['clientId' => 5]);
    $replaced->setStatus(Invoice::STATUS_UNPAID);
    $replaced->setReplacedByInvoiceId(11);
    setEntityId($replaced, 10);

    foreach ([$canceled, $replaced] as $invoice) {
        $service = new Service();
        $service->setDi($di);

        expect(fn () => $service->markAsPaidByAdmin($invoice, []))
            ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'canceled and cannot be marked as paid');
    }
});

test('markAsPaid refuses invoices canceled while waiting on the lock', function (): void {
    $invoice = createEntity(Invoice::class, ['clientId' => 5]);
    $invoice->setStatus(Invoice::STATUS_UNPAID);
    setEntityId($invoice, 10);

    $em = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository(['status' => Invoice::STATUS_CANCELED, 'issued' => true]));
    $em->shouldReceive('refresh')->byDefault();

    $di = container();
    $di['em'] = $em;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $service = new Service();
    $service->setDi($di);

    expect(fn () => $service->markAsPaid($invoice))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'canceled and cannot be marked as paid');
});

test('admin mark as paid with custom gateway records transaction and marks invoice paid', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('markAsPaid')
        ->once()
        ->with(Mockery::type(Invoice::class), false, false, true, null, Mockery::any())
        ->andReturn(true);
    $serviceMock->shouldReceive('getTotalWithTax')
        ->once()
        ->with(Mockery::type(Invoice::class))
        ->andReturn(42.50);
    $serviceMock->shouldReceive('isInvoiceTypeDeposit')
        ->atLeast()->once()
        ->with(Mockery::type(Invoice::class))
        ->andReturn(false);
    $serviceMock->shouldReceive('getAmountPaid')
        ->once()
        ->with(Mockery::type(Invoice::class))
        ->andReturn(0.0);

    $gatewayModel = createEntity(PayGateway::class, [
        'id' => 5,
        'gateway' => 'Custom',
        'enabled' => true,
        'name' => 'Manual payment',
    ]);

    $invoiceModel = createEntity(Invoice::class);
    $invoiceModel->id = 10;
    $invoiceModel->gateway = $gatewayModel;
    $invoiceModel->currency = 'USD';
    $invoiceModel->status = Invoice::STATUS_UNPAID;

    $transactionModel = createEntity(Transaction::class, ['id' => 20, 'invoice' => $invoiceModel]);

    $transactionServiceMock = Mockery::mock(Box\Mod\Invoice\ServiceTransaction::class);
    $transactionServiceMock->shouldReceive('create')
        ->once()
        ->with(Mockery::on(fn (array $data): bool => $data['invoice_id'] === 10
            && $data['gateway_id'] === 5
            && $data['currency'] === 'USD'
            && $data['source'] === 'admin'
            && $data['post'] === ['invoice_id' => 10, 'txn_id' => 'manual-reference-1']
            && $data['txn_id'] === 'manual-reference-1'))
        ->andReturn(20);
    $transactionServiceMock->shouldNotReceive('processTransaction');

    $em = Mockery::mock(EntityManagerInterface::class);
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('isTransactionActive')->byDefault()->andReturn(false);
    $connection->shouldReceive('getDatabasePlatform')->byDefault()->andReturn(new Doctrine\DBAL\Platforms\SQLitePlatform());
    $connection->shouldReceive('fetchAllAssociative')->byDefault()->andReturn([]);
    $em->shouldReceive('getConnection')->byDefault()->andReturn($connection);
    $em->shouldReceive('getRepository')->with(Invoice::class)->byDefault()->andReturn(invoiceLockingRepository());
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository(['status' => Invoice::STATUS_UNPAID, 'issued' => true]));
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('getRepository')->with(PayGateway::class)->andReturn($gatewayRepo = Mockery::mock(PayGatewayRepository::class));
    $gatewayRepo->shouldReceive('find')->once()->with(5)->andReturn($gatewayModel);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($transactionRepo = Mockery::mock(TransactionRepository::class));

    $em->shouldReceive('getRepository')->with(InvoiceCredit::class)->andReturn($creditRepo = Mockery::mock(InvoiceCreditRepository::class));
    $gatewayBalanceRepo = Mockery::mock(Box\Mod\Client\Repository\ClientBalanceRepository::class)->shouldIgnoreMissing();
    $em->shouldReceive('getRepository')->with(ClientBalance::class)->byDefault()->andReturn($gatewayBalanceRepo);
    $creditRepo->shouldReceive('getSumByInvoiceId')->byDefault()->andReturn(0.0);
    $transactionRepo->shouldReceive('find')->once()->with(20)->andReturn($transactionModel);
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($invoiceItemRepo = Mockery::mock(InvoiceItemRepository::class));
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->once()->with(10)->andReturn([$invoiceItemModel = createEntity(InvoiceItem::class)]);
    $em->shouldReceive('flush')->once();

    $eventDispatcher = new class {
        public array $events = [];

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $invoiceItemServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $invoiceItemServiceMock->shouldReceive('executeTask')->once()->with($invoiceItemModel);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService([
        'invoice:transaction' => $transactionServiceMock,
        'invoice:invoiceitem' => $invoiceItemServiceMock,
    ]));
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);

    $result = $serviceMock->markAsPaidByAdmin($invoiceModel, [
        'execute' => true,
        'transactionId' => 'manual-reference-1',
    ]);

    expect($result)->toBeTrue()
        ->and($transactionModel->getAmount())->toBe('42.5')
        ->and($transactionModel->getCurrency())->toBe('USD')
        ->and($transactionModel->getStatus())->toBe(Transaction::STATUS_PROCESSED)
        ->and($transactionModel->getNote())->toBe('Manual payment transaction No: manual-reference-1')
        ->and($eventDispatcher->events)->toHaveCount(1)
        ->and($eventDispatcher->events[0])->toBeInstanceOf(AfterAdminInvoicePaymentReceivedEvent::class)
        ->and($eventDispatcher->events[0]->invoiceId)->toBe(10);
});

test('admin mark as paid credits client balance for a deposit invoice with custom gateway', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('markAsPaid')
        ->once()
        ->with(Mockery::type(Invoice::class), false, false, true, null, Mockery::any())
        ->andReturn(true);
    $serviceMock->shouldReceive('getTotalWithTax')
        ->twice()
        ->with(Mockery::type(Invoice::class))
        ->andReturn(10.00);
    $serviceMock->shouldReceive('isInvoiceTypeDeposit')
        ->atLeast()->once()
        ->with(Mockery::type(Invoice::class))
        ->andReturn(true);

    $gatewayModel = createEntity(PayGateway::class, [
        'id' => 5,
        'gateway' => 'Custom',
        'enabled' => true,
        'name' => 'Manual payment',
    ]);

    $invoiceModel = createEntity(Invoice::class);
    $invoiceModel->id = 11;
    $invoiceModel->client_id = 20;
    $invoiceModel->gateway = $gatewayModel;
    $invoiceModel->currency = 'USD';
    $invoiceModel->status = Invoice::STATUS_UNPAID;

    $clientModel = createEntity(Client::class, ['id' => 20]);

    $transactionModel = createEntity(Transaction::class, ['id' => 21, 'invoice' => $invoiceModel]);

    $transactionServiceMock = Mockery::mock(Box\Mod\Invoice\ServiceTransaction::class);
    $transactionServiceMock->shouldReceive('create')->once()->andReturn(21);

    $clientServiceMock = Mockery::mock(ClientService::class);
    $clientServiceMock->shouldReceive('addFunds')
        ->once()
        ->with(Mockery::type(Client::class), 10.00, 'Manual payment transaction No: manual-reference-2', ['type' => 'invoice', 'rel_id' => '11'])
        ->andReturn(true);

    $em = Mockery::mock(EntityManagerInterface::class);
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('isTransactionActive')->byDefault()->andReturn(false);
    $connection->shouldReceive('getDatabasePlatform')->byDefault()->andReturn(new Doctrine\DBAL\Platforms\SQLitePlatform());
    $connection->shouldReceive('fetchAllAssociative')->byDefault()->andReturn([]);
    $em->shouldReceive('getConnection')->byDefault()->andReturn($connection);
    $em->shouldReceive('getRepository')->with(Invoice::class)->byDefault()->andReturn(invoiceLockingRepository());
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository(['status' => Invoice::STATUS_UNPAID, 'issued' => true]));
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('getRepository')->with(PayGateway::class)->andReturn($gatewayRepo = Mockery::mock(PayGatewayRepository::class));
    $gatewayRepo->shouldReceive('find')->once()->with(5)->andReturn($gatewayModel);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($transactionRepo = Mockery::mock(TransactionRepository::class));

    $em->shouldReceive('getRepository')->with(InvoiceCredit::class)->andReturn($creditRepo = Mockery::mock(InvoiceCreditRepository::class));
    $gatewayBalanceRepo = Mockery::mock(Box\Mod\Client\Repository\ClientBalanceRepository::class)->shouldIgnoreMissing();
    $em->shouldReceive('getRepository')->with(ClientBalance::class)->byDefault()->andReturn($gatewayBalanceRepo);
    $creditRepo->shouldReceive('getSumByInvoiceId')->byDefault()->andReturn(0.0);
    $transactionRepo->shouldReceive('getPaymentSumForInvoice')->andReturn(0.0);
    $creditRepo->shouldReceive('getSumsByInvoiceIds')->andReturn([]);
    $transactionRepo->shouldReceive('find')->once()->with(21)->andReturn($transactionModel);
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($invoiceItemRepo = Mockery::mock(InvoiceItemRepository::class));
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->once()->with(11)->andReturn([createEntity(InvoiceItem::class, ['type' => InvoiceItem::TYPE_DEPOSIT])]);
    $em->shouldReceive('getRepository')->with(Client::class)->andReturn($clientRepo = Mockery::mock(ClientRepository::class));
    $clientRepo->shouldReceive('find')->once()->with(20)->andReturn($clientModel);
    $em->shouldReceive('flush')->once();

    $eventDispatcher = new class {
        public array $events = [];

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService([
        'invoice:transaction' => $transactionServiceMock,
        'client' => $clientServiceMock,
    ]));
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);

    $result = $serviceMock->markAsPaidByAdmin($invoiceModel, [
        'transactionId' => 'manual-reference-2',
    ]);

    expect($result)->toBeTrue()
        ->and($transactionModel->getStatus())->toBe(Transaction::STATUS_PROCESSED)
        ->and($eventDispatcher->events)->toHaveCount(1);
});

test('admin mark as paid credits client balance for a deposit invoice with a non-custom gateway', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('markAsPaid')
        ->once()
        ->with(Mockery::type(Invoice::class), false, false, true, null, Mockery::any())
        ->andReturn(true);
    $serviceMock->shouldReceive('isInvoiceTypeDeposit')
        ->atLeast()->once()
        ->with(Mockery::type(Invoice::class))
        ->andReturn(true);
    $serviceMock->shouldReceive('getTotalWithTax')
        ->once()
        ->with(Mockery::type(Invoice::class))
        ->andReturn(15.00);

    $gatewayModel = createEntity(PayGateway::class, [
        'id' => 6,
        'gateway' => 'Stripe',
        'enabled' => true,
        'name' => 'Stripe',
    ]);

    $invoiceModel = createEntity(Invoice::class);
    $invoiceModel->id = 12;
    $invoiceModel->client_id = 20;
    $invoiceModel->gateway = $gatewayModel;
    $invoiceModel->currency = 'USD';
    $invoiceModel->status = Invoice::STATUS_UNPAID;

    $clientModel = createEntity(Client::class, ['id' => 20]);

    $clientServiceMock = Mockery::mock(ClientService::class);
    $clientServiceMock->shouldReceive('addFunds')
        ->once()
        ->with(Mockery::type(Client::class), 15.00, 'Stripe manual payment', ['type' => 'invoice', 'rel_id' => '12'])
        ->andReturn(true);

    $em = Mockery::mock(EntityManagerInterface::class);
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('isTransactionActive')->byDefault()->andReturn(false);
    $connection->shouldReceive('getDatabasePlatform')->byDefault()->andReturn(new Doctrine\DBAL\Platforms\SQLitePlatform());
    $connection->shouldReceive('fetchAllAssociative')->byDefault()->andReturn([]);
    $em->shouldReceive('getConnection')->byDefault()->andReturn($connection);
    $em->shouldReceive('getRepository')->with(Invoice::class)->byDefault()->andReturn(invoiceLockingRepository());
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('wrapInTransaction')->once()->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(PayGateway::class)->andReturn($gatewayRepo = Mockery::mock(PayGatewayRepository::class));
    $gatewayRepo->shouldReceive('find')->once()->with(6)->andReturn($gatewayModel);
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($invoiceItemRepo = Mockery::mock(InvoiceItemRepository::class));
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->once()->with(12)->andReturn([createEntity(InvoiceItem::class, ['type' => InvoiceItem::TYPE_DEPOSIT])]);
    $em->shouldReceive('getRepository')->with(Client::class)->andReturn($clientRepo = Mockery::mock(ClientRepository::class));
    $clientRepo->shouldReceive('find')->once()->with(20)->andReturn($clientModel);
    $em->shouldNotReceive('persist');
    $em->shouldNotReceive('flush');

    $eventDispatcher = new class {
        public array $events = [];

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $em->shouldReceive('getRepository')->with(InvoiceCredit::class)->andReturn($creditRepo = Mockery::mock(InvoiceCreditRepository::class));
    $gatewayBalanceRepo = Mockery::mock(Box\Mod\Client\Repository\ClientBalanceRepository::class)->shouldIgnoreMissing();
    $em->shouldReceive('getRepository')->with(ClientBalance::class)->byDefault()->andReturn($gatewayBalanceRepo);
    $creditRepo->shouldReceive('getSumByInvoiceId')->byDefault()->andReturn(0.0);
    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService([
        'client' => $clientServiceMock,
    ]));
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);

    $result = $serviceMock->markAsPaidByAdmin($invoiceModel, ['gateway_id' => 6]);

    expect($result)->toBeTrue()
        ->and($eventDispatcher->events)->toHaveCount(1);
});

test('admin mark as paid credits only deposit lines on a mixed invoice', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('markAsPaid')
        ->once()
        ->with(Mockery::type(Invoice::class), false, false, true, null, Mockery::any())
        ->andReturn(true);
    $serviceMock->shouldReceive('isInvoiceTypeDeposit')
        ->atLeast()->once()
        ->with(Mockery::type(Invoice::class))
        ->andReturn(true);
    // Deposit portion derived as invoice total minus non-deposit lines so
    // per-item rounding cannot drift it from what the client was shown.
    $serviceMock->shouldReceive('getTotalWithTax')
        ->once()
        ->with(Mockery::type(Invoice::class))
        ->andReturn(25.00);

    $gatewayModel = createEntity(PayGateway::class, [
        'id' => 6,
        'gateway' => 'Stripe',
        'enabled' => true,
        'name' => 'Stripe',
    ]);

    $invoiceModel = createEntity(Invoice::class);
    $invoiceModel->id = 13;
    $invoiceModel->client_id = 20;
    $invoiceModel->gateway = $gatewayModel;
    $invoiceModel->currency = 'USD';
    $invoiceModel->status = Invoice::STATUS_UNPAID;

    $depositItem = createEntity(InvoiceItem::class, ['type' => InvoiceItem::TYPE_DEPOSIT]);
    $otherItem = createEntity(InvoiceItem::class, ['type' => InvoiceItem::TYPE_CUSTOM, 'price' => 15.00, 'quantity' => 1]);

    $clientModel = createEntity(Client::class, ['id' => 20]);

    $invoiceItemServiceMock = Mockery::mock(ServiceInvoiceItem::class);

    $clientServiceMock = Mockery::mock(ClientService::class);
    $clientServiceMock->shouldReceive('addFunds')
        ->once()
        ->with(Mockery::type(Client::class), 10.00, 'Stripe manual payment', ['type' => 'invoice', 'rel_id' => '13'])
        ->andReturn(true);

    $em = Mockery::mock(EntityManagerInterface::class);
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('isTransactionActive')->byDefault()->andReturn(false);
    $connection->shouldReceive('getDatabasePlatform')->byDefault()->andReturn(new Doctrine\DBAL\Platforms\SQLitePlatform());
    $connection->shouldReceive('fetchAllAssociative')->byDefault()->andReturn([]);
    $em->shouldReceive('getConnection')->byDefault()->andReturn($connection);
    $em->shouldReceive('getRepository')->with(Invoice::class)->byDefault()->andReturn(invoiceLockingRepository());
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('wrapInTransaction')->once()->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(PayGateway::class)->andReturn($gatewayRepo = Mockery::mock(PayGatewayRepository::class));
    $gatewayRepo->shouldReceive('find')->once()->with(6)->andReturn($gatewayModel);
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($invoiceItemRepo = Mockery::mock(InvoiceItemRepository::class));
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->once()->with(13)->andReturn([$depositItem, $otherItem]);
    $em->shouldReceive('getRepository')->with(Client::class)->andReturn($clientRepo = Mockery::mock(ClientRepository::class));
    $clientRepo->shouldReceive('find')->once()->with(20)->andReturn($clientModel);
    $em->shouldNotReceive('persist');
    $em->shouldNotReceive('flush');

    $eventDispatcher = new class {
        public array $events = [];

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $em->shouldReceive('getRepository')->with(InvoiceCredit::class)->andReturn($creditRepo = Mockery::mock(InvoiceCreditRepository::class));
    $gatewayBalanceRepo = Mockery::mock(Box\Mod\Client\Repository\ClientBalanceRepository::class)->shouldIgnoreMissing();
    $em->shouldReceive('getRepository')->with(ClientBalance::class)->byDefault()->andReturn($gatewayBalanceRepo);
    $creditRepo->shouldReceive('getSumByInvoiceId')->byDefault()->andReturn(0.0);
    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService([
        'invoice:invoiceitem' => $invoiceItemServiceMock,
        'client' => $clientServiceMock,
    ]));
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);

    $result = $serviceMock->markAsPaidByAdmin($invoiceModel, ['gateway_id' => 6]);

    expect($result)->toBeTrue()
        ->and($eventDispatcher->events)->toHaveCount(1);
});

test('admin mark as paid threads the paid_at override into the payment transaction', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('markAsPaid')
        ->once()
        ->with(
            Mockery::type(Invoice::class),
            false,
            false,
            true,
            Mockery::on(fn ($value): bool => $value instanceof DateTimeInterface && $value->format('Y-m-d') === '2024-05-06'),
            Mockery::any()
        )
        ->andReturn(true);
    // Non-deposit invoice: no balance credit, no total lookup.
    $serviceMock->shouldReceive('isInvoiceTypeDeposit')
        ->once()
        ->with(Mockery::type(Invoice::class))
        ->andReturn(false);
    $serviceMock->shouldNotReceive('getTotalWithTax');
    // The paid journal row (and its paid_at snapshot) is written inside
    // markAsPaid's transaction, which receives the override above — nothing
    // is recorded here anymore.
    $serviceMock->shouldNotReceive('recordJournalEvent');

    $gatewayModel = createEntity(PayGateway::class, [
        'id' => 5,
        'gateway' => 'Stripe',
        'enabled' => true,
    ]);

    $invoiceModel = createEntity(Invoice::class);
    $invoiceModel->id = 10;
    $invoiceModel->gateway = $gatewayModel;
    $invoiceModel->currency = 'USD';
    $invoiceModel->status = Invoice::STATUS_UNPAID;

    $em = Mockery::mock(EntityManagerInterface::class);
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('isTransactionActive')->byDefault()->andReturn(false);
    $connection->shouldReceive('getDatabasePlatform')->byDefault()->andReturn(new Doctrine\DBAL\Platforms\SQLitePlatform());
    $connection->shouldReceive('fetchAllAssociative')->byDefault()->andReturn([]);
    $em->shouldReceive('getConnection')->byDefault()->andReturn($connection);
    $em->shouldReceive('getRepository')->with(Invoice::class)->byDefault()->andReturn(invoiceLockingRepository());
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('wrapInTransaction')->once()->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(PayGateway::class)->andReturn($gatewayRepo = Mockery::mock(PayGatewayRepository::class));
    $gatewayRepo->shouldReceive('find')->once()->with(5)->andReturn($gatewayModel);
    // The gateway is unchanged and the payment itself is mocked: nothing is written here.
    $em->shouldNotReceive('persist');
    $em->shouldNotReceive('flush');

    $em->shouldReceive('getRepository')->with(InvoiceCredit::class)->andReturn($creditRepo = Mockery::mock(InvoiceCreditRepository::class));
    $gatewayBalanceRepo = Mockery::mock(Box\Mod\Client\Repository\ClientBalanceRepository::class)->shouldIgnoreMissing();
    $em->shouldReceive('getRepository')->with(ClientBalance::class)->byDefault()->andReturn($gatewayBalanceRepo);
    $creditRepo->shouldReceive('getSumByInvoiceId')->byDefault()->andReturn(0.0);
    $di = container();
    $di['em'] = $em;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    $result = $serviceMock->markAsPaidByAdmin($invoiceModel, [
        'gateway_id' => 5,
        'paid_at' => '2024-05-06',
    ]);

    expect($result)->toBeTrue();
});

test('admin mark as paid with custom gateway rejects transaction linked to another invoice', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldNotReceive('markAsPaid');
    $serviceMock->shouldReceive('getTotalWithTax')
        ->once()
        ->with(Mockery::type(Invoice::class))
        ->andReturn(42.50);
    $serviceMock->shouldReceive('isInvoiceTypeDeposit')
        ->atLeast()->once()
        ->with(Mockery::type(Invoice::class))
        ->andReturn(false);
    $serviceMock->shouldReceive('getAmountPaid')
        ->once()
        ->with(Mockery::type(Invoice::class))
        ->andReturn(0.0);

    $gatewayModel = createEntity(PayGateway::class, [
        'id' => 5,
        'gateway' => 'Custom',
        'enabled' => true,
    ]);

    $invoiceModel = createEntity(Invoice::class);
    $invoiceModel->id = 10;
    $invoiceModel->gateway = $gatewayModel;
    $invoiceModel->currency = 'USD';
    $invoiceModel->status = Invoice::STATUS_UNPAID;

    $otherInvoice = createEntity(Invoice::class);
    $otherInvoice->id = 99;

    $transactionModel = createEntity(Transaction::class, ['id' => 20, 'invoice' => $otherInvoice]);

    $transactionServiceMock = Mockery::mock(Box\Mod\Invoice\ServiceTransaction::class);
    $transactionServiceMock->shouldReceive('create')
        ->once()
        ->andReturn(20);

    $em = Mockery::mock(EntityManagerInterface::class);
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('isTransactionActive')->byDefault()->andReturn(false);
    $connection->shouldReceive('getDatabasePlatform')->byDefault()->andReturn(new Doctrine\DBAL\Platforms\SQLitePlatform());
    $connection->shouldReceive('fetchAllAssociative')->byDefault()->andReturn([]);
    $em->shouldReceive('getConnection')->byDefault()->andReturn($connection);
    $em->shouldReceive('getRepository')->with(Invoice::class)->byDefault()->andReturn(invoiceLockingRepository());
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository(['status' => Invoice::STATUS_UNPAID, 'issued' => true]));
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('getRepository')->with(PayGateway::class)->andReturn($gatewayRepo = Mockery::mock(PayGatewayRepository::class));
    $gatewayRepo->shouldReceive('find')->once()->with(5)->andReturn($gatewayModel);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($transactionRepo = Mockery::mock(TransactionRepository::class));

    $em->shouldReceive('getRepository')->with(InvoiceCredit::class)->andReturn($creditRepo = Mockery::mock(InvoiceCreditRepository::class));
    $gatewayBalanceRepo = Mockery::mock(Box\Mod\Client\Repository\ClientBalanceRepository::class)->shouldIgnoreMissing();
    $em->shouldReceive('getRepository')->with(ClientBalance::class)->byDefault()->andReturn($gatewayBalanceRepo);
    $creditRepo->shouldReceive('getSumByInvoiceId')->byDefault()->andReturn(0.0);
    $transactionRepo->shouldReceive('find')->once()->with(20)->andReturn($transactionModel);
    $em->shouldNotReceive('flush');

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService([
        'invoice:transaction' => $transactionServiceMock,
    ]));

    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->markAsPaidByAdmin($invoiceModel, [
        'transactionId' => 'manual-reference-1',
    ]))->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Transaction ID is already associated with another invoice.');
});

test('markAsPaidByAdmin applies a payment date override', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('markAsPaid')
        ->once()
        ->with(
            Mockery::type(Invoice::class),
            false,
            false,
            true,
            Mockery::on(fn ($value): bool => $value instanceof DateTimeInterface && $value->format('Y-m-d H:i:s') === '2026-08-01 10:30:00'),
            Mockery::any()
        )
        ->andReturn(true);
    $serviceMock->shouldReceive('isInvoiceTypeDeposit')
        ->once()
        ->with(Mockery::type(Invoice::class))
        ->andReturn(false);
    $serviceMock->shouldNotReceive('getTotalWithTax');

    $gatewayModel = createEntity(PayGateway::class, [
        'id' => 5,
        'gateway' => 'Stripe',
        'enabled' => true,
    ]);

    $invoiceModel = createEntity(Invoice::class);
    $invoiceModel->id = 10;
    $invoiceModel->gateway = $gatewayModel;
    $invoiceModel->currency = 'USD';
    $invoiceModel->status = Invoice::STATUS_UNPAID;

    $em = Mockery::mock(EntityManagerInterface::class);
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('isTransactionActive')->byDefault()->andReturn(false);
    $connection->shouldReceive('getDatabasePlatform')->byDefault()->andReturn(new Doctrine\DBAL\Platforms\SQLitePlatform());
    $connection->shouldReceive('fetchAllAssociative')->byDefault()->andReturn([]);
    $em->shouldReceive('getConnection')->byDefault()->andReturn($connection);
    $em->shouldReceive('getRepository')->with(Invoice::class)->byDefault()->andReturn(invoiceLockingRepository());
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('wrapInTransaction')->once()->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(PayGateway::class)->andReturn($gatewayRepo = Mockery::mock(PayGatewayRepository::class));
    $gatewayRepo->shouldReceive('find')->once()->with(5)->andReturn($gatewayModel);
    // The override is threaded into markAsPaid (mocked): nothing is written here.
    $em->shouldNotReceive('persist');
    $em->shouldNotReceive('flush');

    $em->shouldReceive('getRepository')->with(InvoiceCredit::class)->andReturn($creditRepo = Mockery::mock(InvoiceCreditRepository::class));
    $gatewayBalanceRepo = Mockery::mock(Box\Mod\Client\Repository\ClientBalanceRepository::class)->shouldIgnoreMissing();
    $em->shouldReceive('getRepository')->with(ClientBalance::class)->byDefault()->andReturn($gatewayBalanceRepo);
    $creditRepo->shouldReceive('getSumByInvoiceId')->byDefault()->andReturn(0.0);
    $di = container();
    $di['em'] = $em;

    $serviceMock->setDi($di);

    $result = $serviceMock->markAsPaidByAdmin($invoiceModel, ['paid_at' => '2026-08-01 10:30:00']);

    expect($result)->toBeTrue();
});

test('markAsPaid records the paid journal inside the payment transaction', function (): void {
    $invoice = createEntity(Invoice::class);
    $invoice->id = 10;
    $invoice->client_id = 20;
    $invoice->currency = 'USD';
    $invoice->issued = 1;
    $invoice->status = Invoice::STATUS_UNPAID;

    // Tracks whether the journal write happens while the payment
    // transaction closure is still executing: it must, so the row commits
    // atomically with the payment instead of in a later transaction.
    $inTransaction = false;
    $journalPaidAt = null;

    $invoiceItemRepo = Mockery::mock(InvoiceItemRepository::class);
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->with(10)->andReturn([]);

    $currencyRepo = Mockery::mock(CurrencyRepository::class);
    $currencyRepo->shouldReceive('getRateByCode')->with('USD')->andReturn(1.0);
    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->shouldReceive('getCurrencyRepository')->andReturn($currencyRepo);
    $currencyService->shouldReceive('toBaseCurrency')->andReturn(0.0);

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('commitReservedPromoRedemptionsForInvoice')->once()->with($invoice);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(function (callable $callback) use (&$inTransaction): mixed {
        $inTransaction = true;

        try {
            return $callback();
        } finally {
            $inTransaction = false;
        }
    });
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository(['status' => Invoice::STATUS_UNPAID, 'issued' => true]));
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($invoiceItemRepo);
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('persist')->atLeast()->once();
    $em->shouldReceive('flush')->atLeast()->once();

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('recordJournalEvent')
        ->once()
        ->with($invoice, InvoiceEvent::TYPE_PAID)
        ->andReturnUsing(function () use (&$inTransaction, &$journalPaidAt, $invoice): void {
            $journalPaidAt = [$inTransaction, $invoice->getPaidAt()?->format('Y-m-d')];
        });

    $em->shouldReceive('getConnection')->andReturn(container()['em']->getConnection());
    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService([
        'currency' => $currencyService,
        'product' => $productService,
    ]));
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    expect($service->markAsPaid($invoice, true, false, true, new DateTimeImmutable('2026-08-01 10:30:00')))->toBeTrue()
        // Recorded while the payment transaction was still open, carrying
        // the admin-supplied paid_at date rather than the payment time.
        ->and($journalPaidAt)->toBe([true, '2026-08-01']);
});

test('issueInvoice still issues when the journal snapshot fails', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('extendInvoiceHashLifetime')->once();
    $serviceMock->shouldReceive('getNextInvoiceNumber')->once()->andReturn(42);
    // The snapshot build blows up; the swallowed journal must not fail the issuance.
    $serviceMock->shouldReceive('toApiArray')->andThrow(new RuntimeException('snapshot boom'));

    $invoiceModel = createEntity(Invoice::class);
    $invoiceModel->id = 10;
    $invoiceModel->client_id = null;
    $invoiceModel->issued = 0;
    $invoiceModel->status = Invoice::STATUS_UNPAID;

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository(['status' => Invoice::STATUS_UNPAID, 'issued' => false]));
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('persist')->atLeast()->once();
    $em->shouldReceive('flush')->atLeast()->once();

    $eventDispatcher = new class {
        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            return $event;
        }
    };

    $logger = new Tests\Helpers\TestLogger();

    $systemServiceMock = Mockery::mock(SystemService::class);
    $systemServiceMock->shouldReceive('getParamValue')->with('invoice_series')->andReturn('TEST-');
    $systemServiceMock->shouldReceive('getCompany')->andReturn([
        'name' => 'Test Co',
        'vat_number' => '',
        'number' => '',
        'address_1' => '',
        'address_2' => '',
        'address_3' => '',
        'tel' => '',
        'email' => '',
    ]);

    $em->shouldReceive('getConnection')->andReturn(container()['em']->getConnection());
    $di = container();
    $di['em'] = $em;
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = $logger;
    $di['mod_service'] = $di->protect(moduleService([
        'system' => $systemServiceMock,
    ]));
    $serviceMock->setDi($di);

    expect($serviceMock->issueInvoice($invoiceModel, []))->toBeTrue()
        ->and($invoiceModel->isIssued())->toBeTrue()
        ->and($invoiceModel->getNr())->toBe('42')
        ->and(array_filter($logger->calls, fn (array $call): bool => $call['method'] === 'error'))->not->toBeEmpty();
});

test('markAsPaidByAdmin rejects an invalid payment date before any write', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldNotReceive('markAsPaid');

    $gatewayModel = createEntity(PayGateway::class, [
        'id' => 5,
        'gateway' => 'Stripe',
        'enabled' => true,
    ]);

    $invoiceModel = createEntity(Invoice::class);
    $invoiceModel->id = 10;
    $invoiceModel->gateway = $gatewayModel;
    $invoiceModel->currency = 'USD';
    $invoiceModel->status = Invoice::STATUS_UNPAID;

    $em = Mockery::mock(EntityManagerInterface::class);
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('isTransactionActive')->byDefault()->andReturn(false);
    $connection->shouldReceive('getDatabasePlatform')->byDefault()->andReturn(new Doctrine\DBAL\Platforms\SQLitePlatform());
    $connection->shouldReceive('fetchAllAssociative')->byDefault()->andReturn([]);
    $em->shouldReceive('getConnection')->byDefault()->andReturn($connection);
    $em->shouldReceive('getRepository')->with(Invoice::class)->byDefault()->andReturn(invoiceLockingRepository());
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('getRepository')->with(PayGateway::class)->andReturn($gatewayRepo = Mockery::mock(PayGatewayRepository::class));
    $gatewayRepo->shouldReceive('find')->once()->with(5)->andReturn($gatewayModel);
    $em->shouldNotReceive('persist');
    $em->shouldNotReceive('flush');

    $di = container();
    $di['em'] = $em;

    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->markAsPaidByAdmin($invoiceModel, ['paid_at' => 'not-a-date']))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Invalid date format for paid_at');
});

test('validateAdminMarkAsPaidRequest requires a gateway when neither request nor invoice has one', function (): void {
    $invoiceModel = createEntity(Invoice::class);
    $invoiceModel->status = Invoice::STATUS_UNPAID;

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(PayGateway::class)->andReturn($gatewayRepo = Mockery::mock(PayGatewayRepository::class));
    $gatewayRepo->shouldReceive('findEnabledOrderedByIdDesc')->once()->andReturn([
        createEntity(PayGateway::class, ['id' => 5, 'gateway' => 'Stripe', 'enabled' => true]),
        createEntity(PayGateway::class, ['id' => 7, 'gateway' => 'PayPal', 'enabled' => true]),
    ]);

    $di = container();
    $di['em'] = $em;

    $service = new Service();
    $service->setDi($di);

    expect(fn () => $service->validateAdminMarkAsPaidRequest([], $invoiceModel))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Payment gateway is required when marking an invoice as paid.');
});

test('validateAdminMarkAsPaidRequest falls back to the only enabled gateway', function (): void {
    $gatewayModel = createEntity(PayGateway::class, [
        'id' => 5,
        'gateway' => 'PayPal',
        'enabled' => true,
    ]);

    $invoiceModel = createEntity(Invoice::class);
    $invoiceModel->status = Invoice::STATUS_UNPAID;

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(PayGateway::class)->andReturn($gatewayRepo = Mockery::mock(PayGatewayRepository::class));
    $gatewayRepo->shouldReceive('findEnabledOrderedByIdDesc')->once()->andReturn([$gatewayModel]);
    $gatewayRepo->shouldReceive('find')->once()->with(5)->andReturn($gatewayModel);

    $di = container();
    $di['em'] = $em;

    $service = new Service();
    $service->setDi($di);

    expect($service->validateAdminMarkAsPaidRequest([], $invoiceModel))->toBe($gatewayModel);
});

test('validateAdminMarkAsPaidRequest requires a gateway when none is enabled', function (): void {
    $invoiceModel = createEntity(Invoice::class);
    $invoiceModel->status = Invoice::STATUS_UNPAID;

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(PayGateway::class)->andReturn($gatewayRepo = Mockery::mock(PayGatewayRepository::class));
    $gatewayRepo->shouldReceive('findEnabledOrderedByIdDesc')->once()->andReturn([]);

    $di = container();
    $di['em'] = $em;

    $service = new Service();
    $service->setDi($di);

    expect(fn () => $service->validateAdminMarkAsPaidRequest([], $invoiceModel))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Payment gateway is required when marking an invoice as paid.');
});

test('validateAdminMarkAsPaidRequest rejects a disabled gateway', function (): void {
    $gatewayModel = createEntity(PayGateway::class, [
        'id' => 5,
        'gateway' => 'Stripe',
        'enabled' => false,
    ]);

    $invoiceModel = createEntity(Invoice::class);
    $invoiceModel->status = Invoice::STATUS_UNPAID;

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(PayGateway::class)->andReturn($gatewayRepo = Mockery::mock(PayGatewayRepository::class));
    $gatewayRepo->shouldReceive('find')->once()->with(5)->andReturn($gatewayModel);

    $di = container();
    $di['em'] = $em;

    $service = new Service();
    $service->setDi($di);

    expect(fn () => $service->validateAdminMarkAsPaidRequest(['gateway_id' => 5], $invoiceModel))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Payment gateway is not enabled');
});

test('validateAdminMarkAsPaidRequest accepts an explicit gateway for a gateway-less issued invoice', function (): void {
    $gatewayModel = createEntity(PayGateway::class, [
        'id' => 7,
        'gateway' => 'Stripe',
        'enabled' => true,
    ]);

    $invoiceModel = createEntity(Invoice::class);
    $invoiceModel->status = Invoice::STATUS_UNPAID;
    $invoiceModel->issued = true;

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(PayGateway::class)->andReturn($gatewayRepo = Mockery::mock(PayGatewayRepository::class));
    $gatewayRepo->shouldReceive('find')->once()->with(7)->andReturn($gatewayModel);

    $di = container();
    $di['em'] = $em;

    $service = new Service();
    $service->setDi($di);

    expect($service->validateAdminMarkAsPaidRequest(['gateway_id' => 7], $invoiceModel))->toBe($gatewayModel);
});

test('admin mark as paid creates no transaction when the invoice is canceled under lock', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldNotReceive('markAsPaid', 'getTotalWithTax');

    $gatewayModel = createEntity(PayGateway::class, [
        'id' => 5,
        'gateway' => 'Custom',
        'enabled' => true,
    ]);

    $invoiceModel = createEntity(Invoice::class);
    $invoiceModel->id = 10;
    $invoiceModel->gateway = $gatewayModel;
    $invoiceModel->currency = 'USD';
    $invoiceModel->status = Invoice::STATUS_UNPAID;

    $transactionServiceMock = Mockery::mock(Box\Mod\Invoice\ServiceTransaction::class);
    $transactionServiceMock->shouldNotReceive('create');

    $em = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('isTransactionActive')->byDefault()->andReturn(false);
    $connection->shouldReceive('getDatabasePlatform')->byDefault()->andReturn(new Doctrine\DBAL\Platforms\SQLitePlatform());
    $connection->shouldReceive('fetchAllAssociative')->byDefault()->andReturn([]);
    $em->shouldReceive('getConnection')->byDefault()->andReturn($connection);
    $em->shouldReceive('getRepository')->with(Invoice::class)->byDefault()->andReturn(invoiceLockingRepository());
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository(['status' => Invoice::STATUS_CANCELED, 'issued' => true]));
    $em->shouldReceive('getRepository')->with(PayGateway::class)->andReturn($gatewayRepo = Mockery::mock(PayGatewayRepository::class));
    $gatewayRepo->shouldReceive('find')->with(5)->andReturn($gatewayModel);
    $em->shouldReceive('refresh')->byDefault();

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService([
        'invoice:transaction' => $transactionServiceMock,
    ]));
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->markAsPaidByAdmin($invoiceModel, [
        'gateway_id' => 5,
        'transactionId' => 'manual-reference-1',
    ]))->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'canceled and cannot be marked as paid');
});

test('counts income', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    $invoiceModel = createEntity(Invoice::class);

    $invoiceModel->currency = 'USD';
    $invoiceModel->refund = 0;

    $currencyService = Mockery::mock(CurrencyService::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $currencyService->shouldReceive('toBaseCurrency')
        ->atLeast()->once()
        ->andReturn(0.0);

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')
        ->atLeast()->once()
        ->andReturn([]);
    $em->shouldReceive('persist')
        ->atLeast()->once();
    $em->shouldReceive('flush')
        ->atLeast()->once();

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $currencyService);

    $serviceMock->setDi($di);
    $serviceMock->countIncome($invoiceModel);
});

test('logs base-currency recalculation on issued invoices', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    $invoiceModel = createEntity(Invoice::class);
    $invoiceModel->currency = 'EUR';
    $invoiceModel->refund = null;
    $invoiceModel->setIssued(true);
    $invoiceModel->setBaseIncome('100.00');

    $currencyService = Mockery::mock(CurrencyService::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $currencyService->shouldReceive('toBaseCurrency')
        ->atLeast()->once()
        ->andReturn(110.0);

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')
        ->atLeast()->once()
        ->andReturn([]);
    $em->shouldReceive('persist')->atLeast()->once();
    $em->shouldReceive('flush')->atLeast()->once();

    $logger = new Tests\Helpers\TestLogger();

    $di = container();
    $di['em'] = $em;
    $di['logger'] = $logger;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $currencyService);

    $serviceMock->setDi($di);
    $serviceMock->countIncome($invoiceModel);

    $infoCalls = array_values(array_filter($logger->calls, fn (array $call): bool => $call['method'] === 'info'));
    expect($infoCalls)->toHaveCount(1)
        ->and($infoCalls[0]['params'][0])->toContain('Recalculated base-currency income');
});

test('stays silent when base-currency values are unchanged', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    $invoiceModel = createEntity(Invoice::class);
    $invoiceModel->currency = 'EUR';
    $invoiceModel->refund = null;
    $invoiceModel->setIssued(true);
    $invoiceModel->setBaseIncome('100.00');

    $currencyService = Mockery::mock(CurrencyService::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $currencyService->shouldReceive('toBaseCurrency')
        ->atLeast()->once()
        ->andReturn(100.0);

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')
        ->atLeast()->once()
        ->andReturn([]);
    $em->shouldReceive('persist')->atLeast()->once();
    $em->shouldReceive('flush')->atLeast()->once();

    $logger = new Tests\Helpers\TestLogger();

    $di = container();
    $di['em'] = $em;
    $di['logger'] = $logger;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $currencyService);

    $serviceMock->setDi($di);
    $serviceMock->countIncome($invoiceModel);

    $infoCalls = array_values(array_filter($logger->calls, fn (array $call): bool => $call['method'] === 'info'));
    expect($infoCalls)->toBe([]);
});

test('counts the refund without tax so income nets out on a refunded invoice', function (string $refund, array $lines, array $creditNotes, float $expectedIncome, float $expectedRefund, float $expectedRefundTax): void {
    $service = new Service();

    $makeLines = function (array $rows): array {
        $items = [];
        foreach ($rows as [$price, $taxed]) {
            $item = new InvoiceItem();
            $item->setPrice($price);
            $item->setQuantity(1);
            $item->setTaxed($taxed);
            $items[] = $item;
        }

        return $items;
    };

    $invoice = setEntityId(new Invoice(), 30);
    $invoice->setCurrency('USD');
    $invoice->setTaxrate('20');
    $invoice->setRefund($refund);

    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->shouldReceive('toBaseCurrency')->andReturnUsing(fn (string $code, float|int $amount): float => (float) $amount);

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->with(30)->andReturn($makeLines($lines));

    $creditNoteEntities = [];
    foreach ($creditNotes as $index => $creditLines) {
        $creditNote = setEntityId(new Invoice(), 31 + $index);
        $creditNote->setCurrency('USD');
        $creditNote->setTaxrate('20');
        $creditNote->setCreditNoteForInvoiceId(30);
        $creditNoteEntities[] = $creditNote;
        $invoiceItemRepo->shouldReceive('findByInvoiceId')->with(31 + $index)->andReturn($makeLines($creditLines));
    }

    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('findBy')->with(['creditNoteForInvoiceId' => 30])->andReturn($creditNoteEntities);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService([
        'currency' => $currencyService,
        'invoice:invoiceitem' => new ServiceInvoiceItem(),
    ]));

    $service->setDi($di);
    $service->countIncome($invoice);

    expect((float) $invoice->getBaseIncome())->toBe($expectedIncome)
        ->and((float) $invoice->getBaseRefund())->toBe($expectedRefund)
        ->and((float) $invoice->getBaseRefundTax())->toBe($expectedRefundTax);
})->with([
    'full refund of a taxed line' => ['120.00', [['100.00', true]], [[['-100.00', true]]], 100.0, 100.0, 20.0],
    'partial refund over two credit notes, taxed and untaxed lines' => ['110.00', [['100.00', true], ['50.00', false]], [[['-50.00', true]], [['-50.00', false]]], 150.0, 100.0, 10.0],
    'full refund with a taxed discount' => ['78.00', [['90.00', false], ['-10.00', true]], [[['-90.00', false], ['10.00', true]]], 80.0, 80.0, -2.0],
    'full refund of untaxed lines' => ['50.00', [['50.00', false]], [[['-50.00', false]]], 50.0, 50.0, 0.0],
]);

test('leaves refund tax unknown when prior refunds predate linked notes', function (string $refund, array $lines, array $creditNotes, float $expectedIncome, float $expectedRefund): void {
    $service = new Service();

    $makeLines = function (array $rows): array {
        $items = [];
        foreach ($rows as [$price, $taxed]) {
            $item = new InvoiceItem();
            $item->setPrice($price);
            $item->setQuantity(1);
            $item->setTaxed($taxed);
            $items[] = $item;
        }

        return $items;
    };

    $invoice = setEntityId(new Invoice(), 30);
    $invoice->setCurrency('USD');
    $invoice->setTaxrate('20');
    $invoice->setRefund($refund);
    // A legacy row already carrying an unknown tax stays unknown on recount.
    $invoice->setBaseRefund('60.00');
    $invoice->setBaseRefundTax(null);

    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->shouldReceive('toBaseCurrency')->andReturnUsing(fn (string $code, float|int $amount): float => (float) $amount);

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->with(30)->andReturn($makeLines($lines));

    $creditNoteEntities = [];
    foreach ($creditNotes as $index => $creditLines) {
        $creditNote = setEntityId(new Invoice(), 31 + $index);
        $creditNote->setCurrency('USD');
        $creditNote->setTaxrate('20');
        $creditNote->setCreditNoteForInvoiceId(30);
        $creditNoteEntities[] = $creditNote;
        $invoiceItemRepo->shouldReceive('findByInvoiceId')->with(31 + $index)->andReturn($makeLines($creditLines));
    }

    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('findBy')->with(['creditNoteForInvoiceId' => 30])->andReturn($creditNoteEntities);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService([
        'currency' => $currencyService,
        'invoice:invoiceitem' => new ServiceInvoiceItem(),
    ]));

    $service->setDi($di);
    $service->countIncome($invoice);

    expect((float) $invoice->getBaseIncome())->toBe($expectedIncome)
        ->and((float) $invoice->getBaseRefund())->toBe($expectedRefund)
        ->and($invoice->getBaseRefundTax())->toBeNull();
})->with([
    // No linked note establishes the tax: the gross base is kept, tax stays unknown.
    'older refund with no linked credit note' => ['60.00', [['100.00', true]], [], 100.0, 60.0],
    // A new linked refund on top of an unlinked legacy one: only the new note is
    // covered, so the cumulative tax basis stays unresolved.
    'new refund on top of an unlinked legacy refund' => ['180.00', [['150.00', true]], [[['-100.00', true]]], 150.0, 180.0],
]);

test('prepares invoice with undefined currency', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('setInvoiceDefaults')
        ->atLeast()->once();

    $data = [
        'gateway_id' => null,
        'text_1' => '',
        'text_2' => '',
        'items' => [
            [
                'id' => 1,
            ],
        ],
        'issue',
    ];

    $clientModel = createEntity(Client::class);

    $invoiceModel = createEntity(Invoice::class);

    $currencyModel = Mockery::mock(CurrencyEntity::class);
    $defaultCurrencyCode = 'USD';
    $currencyModel->shouldReceive('getCode')
        ->andReturn($defaultCurrencyCode);

    $currencyRepositoryMock = Mockery::mock(CurrencyRepository::class)->shouldIgnoreMissing();
    $currencyRepositoryMock->shouldReceive('findDefault')
        ->atLeast()->once()
        ->andReturn($currencyModel);

    $currencyServiceMock = Mockery::mock(CurrencyService::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $currencyServiceMock->shouldReceive('getCurrencyRepository')
        ->atLeast()->once()
        ->andReturn($currencyRepositoryMock);

    $itemInvoiceServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $itemInvoiceServiceMock->shouldReceive('addNew')
        ->atLeast()->once();

    $newRecordId = 1;

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName, $sub = '') use ($currencyServiceMock, $itemInvoiceServiceMock) {
        if ($serviceName == 'currency' || $serviceName == 'Currency') {
            return $currencyServiceMock;
        }
        if ($sub == 'InvoiceItem') {
            return $itemInvoiceServiceMock;
        }
    });
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    $result = $serviceMock->prepareInvoice($clientModel, $data);
    expect($result)->toBeInstanceOf(Invoice::class);
    expect($result->getCurrency())->toBe($defaultCurrencyCode);
});

test('prepareInvoice with instant issue reports issuance failures instead of returning a draft', function (bool $throws): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('setInvoiceDefaults')->once();
    $serviceMock->shouldReceive('recordJournalEvent')->once();
    $message = $throws ? 'Only unpaid draft invoices can be issued.' : 'Invoice issuance was deferred because an order is awaiting recovery.';
    $issue = $serviceMock->shouldReceive('issueInvoice')->once();
    if ($throws) {
        $issue->andThrow(new FOSSBilling\Core\Exception\InformationException($message));
    } else {
        $issue->andReturn(false);
    }

    $clientModel = createEntity(Client::class, ['currency' => 'EUR']);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('persist')->atLeast()->once();
    $em->shouldReceive('flush')->atLeast()->once();

    $logger = new Tests\Helpers\TestLogger();

    $di = container();
    $di['em'] = $em;
    $di['logger'] = $logger;
    $serviceMock->setDi($di);

    // The prepared draft persists, but the caller asked for an issued invoice:
    // the failure surfaces instead of a silent draft.
    expect(fn () => $serviceMock->prepareInvoice($clientModel, ['issue' => true]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'could not be issued');
    expect($logger->calls)->toContain([
        'method' => 'warning',
        'params' => ['Instant issue of prepared invoice #{invoice_id} failed: {message}', ['invoice_id' => null, 'message' => $message]],
    ]);
})->with([false, true]);

test('sets invoice defaults', function (): void {
    $service = new Service();
    $invoiceModel = createEntity(Invoice::class, ['client_id' => 1]);

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->atLeast()->once()
        ->andReturn(1);

    $serviceTaxMock = Mockery::mock(ServiceTax::class);
    $serviceTaxMock->shouldReceive('getTaxRateForClient');

    $di = container();
    $di['em']->shouldReceive('persist')->atLeast()->once();
    $di['em']->shouldReceive('flush')->atLeast()->once();
    $di['mod_service'] = $di->protect(function ($serviceName, $sub = '') use ($systemService, $serviceTaxMock) {
        if ($serviceName == 'system') {
            return $systemService;
        }
        if ($sub == 'Tax') {
            return $serviceTaxMock;
        }
    });

    $service->setDi($di);

    $service->setInvoiceDefaults($invoiceModel);

    // Drafts stay numberless and snapshot-less until issueInvoice().
    expect($invoiceModel->getNr())->toBeNull()
        ->and($invoiceModel->getSerie())->toBe('1')
        ->and($invoiceModel->getBuyerFirstName())->toBeNull()
        ->and($invoiceModel->getSellerCompany())->toBeNull();
});

test('getNextInvoiceNumber returns the reserved counter value', function (): void {
    $systemMock = Mockery::mock(SystemService::class);
    $systemMock->shouldReceive('reserveNextNumericParamValue')
        ->once()
        ->with('invoice_starting_number')
        ->andReturn(42);

    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldNotReceive('findLatestWithNr');

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['system' => $systemMock]));

    $service = new Service();
    $service->setDi($di);

    expect($service->getNextInvoiceNumber())->toBe(42);
});

test('getNextInvoiceNumber seeds the counter from the latest invoice when uninitialized', function (): void {
    $latest = createEntity(Invoice::class);
    $latest->setNr('100');

    $systemMock = Mockery::mock(SystemService::class);
    $systemMock->shouldReceive('reserveNextNumericParamValue')
        ->once()
        ->with('invoice_starting_number')
        ->andReturn(null);
    $systemMock->shouldReceive('reserveNextNumericParamValue')
        ->once()
        ->with('invoice_starting_number', 101)
        ->andReturn(101);

    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('findLatestWithNr')->once()->andReturn($latest);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['system' => $systemMock]));

    $service = new Service();
    $service->setDi($di);

    expect($service->getNextInvoiceNumber())->toBe(101);
});

test('getNextInvoiceNumber throws when no number can be determined', function (): void {
    $systemMock = Mockery::mock(SystemService::class);
    $systemMock->shouldReceive('reserveNextNumericParamValue')
        ->once()
        ->with('invoice_starting_number')
        ->andReturn(null);

    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('findLatestWithNr')->once()->andReturn(null);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['system' => $systemMock]));

    $service = new Service();
    $service->setDi($di);

    expect(fn (): int => $service->getNextInvoiceNumber())
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class, 'Unable to determine the next invoice number');
});

test('issues an invoice', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('extendInvoiceHashLifetime')->once();
    $steps = [];
    $serviceMock->shouldReceive('tryPayWithCredits')
        ->once()
        ->andReturnUsing(function () use (&$steps): bool {
            $steps[] = 'credits';

            return true;
        });
    // Issuing a numberless draft claims the next number from the counter.
    $serviceMock->shouldReceive('getNextInvoiceNumber')
        ->once()
        ->andReturn(7);

    $data['use_credits'] = true;

    $invoiceModel = createEntity(Invoice::class);

    $eventDispatcher = new class($steps) {
        public function __construct(private array &$steps)
        {
        }

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->steps[] = $event;

            return $event;
        }
    };

    $di = container();
    $di['em']->shouldReceive('persist')->atLeast()->once();
    $di['em']->shouldReceive('flush')->atLeast()->once();
    $di['event_dispatcher'] = $eventDispatcher;
    $logger = new Tests\Helpers\TestLogger();
    $di['logger'] = $logger;

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->once()
        ->with('invoice_series')
        ->andReturn('FOSS');
    $systemService->shouldReceive('getCompany')
        ->once()
        ->andReturn([
            'name' => 'Acme',
            'vat_number' => 'VAT1',
            'number' => 'NUM1',
            'address_1' => 'Street',
            'address_2' => '',
            'address_3' => '',
            'tel' => '123',
            'email' => 'acme@example.com',
        ]);
    $di['mod_service'] = $di->protect(fn (): object => $systemService);

    $serviceMock->setDi($di);

    $serviceMock->shouldReceive('recordJournalEvent')
        ->once()
        ->with($invoiceModel, InvoiceEvent::TYPE_ISSUED);

    $result = $serviceMock->issueInvoice($invoiceModel, $data);
    expect($result)->toBeTrue()
        ->and($invoiceModel->isIssued())->toBeTrue()
        ->and($invoiceModel->getNr())->toBe('7')
        ->and($invoiceModel->getSerie())->toBe('FOSS')
        ->and($invoiceModel->getSellerCompany())->toBe('Acme')
        ->and($steps)->toHaveCount(3)
        ->and($steps[0])->toBeInstanceOf(BeforeAdminInvoiceIssueEvent::class)
        ->and($steps[0]->invoiceId)->toBe((int) $invoiceModel->getId())
        ->and($steps[1])->toBe('credits')
        ->and($steps[2])->toBeInstanceOf(AfterAdminInvoiceIssueEvent::class)
        ->and($steps[2]->invoiceId)->toBe((int) $invoiceModel->getId())
        // Staff activity feed entry (via the logger bridge).
        ->and($logger->calls)->toContain([
            'method' => 'info',
            'params' => ['Issued invoice #{invoice_id}', ['invoice_id' => $invoiceModel->getId()]],
        ]);
});

test('zero-total invoices skip payment and issue emails', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 20]);
    $invoice->setStatus(Invoice::STATUS_UNPAID);

    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('find')->with(20)->andReturn($invoice);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldNotReceive('sendTemplate');

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['email' => $emailService]));
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('toApiArray')
        ->andReturn(['id' => 20, 'total' => 0, 'status' => Invoice::STATUS_UNPAID]);
    $serviceMock->shouldNotReceive('extendInvoiceHashLifetime');
    $serviceMock->setDi($di);

    // Zero-total invoices have nothing to pay and nothing to announce.
    $serviceMock->sendPaidInvoiceEmail(new AfterAdminInvoicePaymentReceivedEvent(20));
    $serviceMock->sendIssuedInvoiceEmail(new AfterAdminInvoiceIssueEvent(20));
});

test('issued invoices that are already paid skip the created email', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 21]);
    $invoice->setStatus(Invoice::STATUS_PAID);

    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('find')->with(21)->andReturn($invoice);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldNotReceive('sendTemplate');

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['email' => $emailService]));
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('toApiArray')
        ->andReturn(['id' => 21, 'total' => 50.0, 'status' => Invoice::STATUS_PAID, 'client' => ['id' => 3]]);
    $serviceMock->shouldNotReceive('extendInvoiceHashLifetime');
    $serviceMock->setDi($di);

    // The client already paid (e.g. instant credit cover during issuance);
    // re-announcing the invoice would be a duplicate.
    $serviceMock->sendIssuedInvoiceEmail(new AfterAdminInvoiceIssueEvent(21));
});

test('typed invoice issue listener emails an unpaid invoice', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 14]);
    $invoiceData = ['id' => 14, 'total' => 25.0, 'status' => Invoice::STATUS_UNPAID, 'client' => ['id' => 8]];

    $invoiceRepository = Mockery::mock(InvoiceRepository::class);
    $invoiceRepository->shouldReceive('find')->once()->with(14)->andReturn($invoice);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->once()->with(Invoice::class)->andReturn($invoiceRepository);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')->once()->with(Mockery::on(static fn (array $email): bool => $email['to_client'] === 8
        && $email['code'] === 'mod_invoice_created'
        && $email['invoice'] === $invoiceData))->andReturn(true);

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('toApiArray')->once()->with($invoice, true, null, true)->andReturn($invoiceData);
    $service->shouldReceive('withBillingRecipient')->once()->andReturnUsing(static fn (array $email): array => $email);
    $service->shouldReceive('getInvoicePdfAttachment')->once()->with($invoice)->andReturnNull();
    $service->shouldNotReceive('extendInvoiceHashLifetime');

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['email' => $emailService]));
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $service->sendIssuedInvoiceEmail(new AfterAdminInvoiceIssueEvent(14));
});

test('created invoice email includes guest and authenticated routes', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 17]);
    $invoice->setHashExpiresAt(new DateTimeImmutable('+1 hour'));
    $invoiceData = ['id' => 17, 'total' => 25.0, 'status' => Invoice::STATUS_UNPAID, 'client' => ['id' => 8]];

    $invoiceRepository = Mockery::mock(InvoiceRepository::class);
    $invoiceRepository->shouldReceive('find')->once()->with(17)->andReturn($invoice);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->once()->with(Invoice::class)->andReturn($invoiceRepository);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')->once()->with(Mockery::on(static fn (array $email): bool => $email['to_client'] === 8
        && $email['code'] === 'mod_invoice_created'
        && $email['invoice'] === $invoiceData
        && $email['invoice_url'] === 'https://billing.example/invoice'))->andReturn(true);

    $url = Mockery::mock(FOSSBilling\Core\Url::class);
    $url->shouldReceive('link')->once()->with('invoice')->andReturn('https://billing.example/invoice');

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('toApiArray')->once()->with($invoice, true, null, true)->andReturn($invoiceData);
    $service->shouldReceive('withBillingRecipient')->once()->andReturnUsing(static fn (array $email): array => $email);
    $service->shouldReceive('getInvoicePdfAttachment')->once()->with($invoice)->andReturnNull();
    $service->shouldNotReceive('extendInvoiceHashLifetime');

    $di = container();
    $di['em'] = $em;
    $di['url'] = $url;
    $di['mod_service'] = $di->protect(moduleService(['email' => $emailService]));
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $service->sendIssuedInvoiceEmail(new AfterAdminInvoiceIssueEvent(17));
});

test('editing an issued invoice does not bypass a held first notification', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 18, 'clientId' => 8]);
    $invoice->setIssued(true)->setStatus(Invoice::STATUS_UNPAID)->setIssueNotificationState(2 | 8);
    $invoice->setIssueNotificationNotBefore(new DateTimeImmutable('+1 hour'));
    $invoiceData = ['id' => 18, 'total' => 25.0, 'status' => Invoice::STATUS_UNPAID, 'client' => ['id' => 8]];

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldNotReceive('sendTemplate');
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('toApiArray')->once()->with($invoice)->andReturn($invoiceData);
    $service->shouldReceive('extendInvoiceHashLifetime')->once()->with($invoice);

    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['email' => $emailService]));
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    (new ReflectionMethod($service, 'resendUpdatedInvoice'))->invoke($service, $invoice);

    expect($invoice->getIssueNotificationState())->toBe(2 | 8);
});

test('expired invoice link is rotated for the created email', function (): void {
    $oldHash = str_repeat('c', 40);
    $invoice = createEntity(Invoice::class, ['id' => 15]);
    $invoice->setHash($oldHash)->setHashExpiresAt(new DateTimeImmutable('-1 day'));
    $invoiceData = ['id' => 15, 'total' => 25.0, 'status' => Invoice::STATUS_UNPAID, 'client' => ['id' => 8]];

    $invoiceRepository = Mockery::mock(InvoiceRepository::class);
    $invoiceRepository->shouldReceive('find')->once()->with(15)->andReturn($invoice);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->once()->with(Invoice::class)->andReturn($invoiceRepository);
    $em->shouldReceive('persist')->once()->with($invoice);
    $em->shouldReceive('flush')->once();

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')->once()->with(Mockery::on(static fn (array $email): bool => $email['to_client'] === 8
        && $email['code'] === 'mod_invoice_created'
        && $email['invoice']['hash'] !== $oldHash
        && $email['invoice_url'] === 'https://billing.example/invoice'))->andReturn(true);
    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_hash_lifetime_days', '90')->andReturn('30');

    $url = Mockery::mock(FOSSBilling\Core\Url::class);
    $url->shouldReceive('link')->once()->with('invoice')->andReturn('https://billing.example/invoice');

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('toApiArray')->once()->with($invoice, true, null, true)->andReturnUsing(function () use ($invoice, $invoiceData): array {
        $invoiceData['hash'] = $invoice->getHash();

        return $invoiceData;
    });
    $service->shouldReceive('withBillingRecipient')->once()->andReturnUsing(static fn (array $email): array => $email);
    $service->shouldReceive('getInvoicePdfAttachment')->once()->with($invoice)->andReturnNull();
    $service->shouldNotReceive('extendInvoiceHashLifetime');

    $di = container();
    $di['em'] = $em;
    $di['url'] = $url;
    $di['mod_service'] = $di->protect(moduleService(['email' => $emailService, 'system' => $systemService]));
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $service->sendIssuedInvoiceEmail(new AfterAdminInvoiceIssueEvent(15));

    expect($invoice->getHash())->not->toBe($oldHash);
});

test('expired invoice notice stays unqueued when the link policy cannot be read', function (): void {
    $oldHash = str_repeat('d', 40);
    $oldExpiry = new DateTimeImmutable('-1 day');
    $invoice = createEntity(Invoice::class, ['id' => 19]);
    $invoice->setHash($oldHash)->setHashExpiresAt($oldExpiry);
    $invoiceData = ['id' => 19, 'total' => 25.0, 'status' => Invoice::STATUS_UNPAID, 'client' => ['id' => 8]];

    $invoiceRepository = Mockery::mock(InvoiceRepository::class);
    $invoiceRepository->shouldReceive('find')->once()->with(19)->andReturn($invoice);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->once()->with(Invoice::class)->andReturn($invoiceRepository);
    $em->shouldNotReceive('persist');
    $em->shouldNotReceive('flush');

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldNotReceive('sendTemplate');
    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_hash_lifetime_days', '90')->andThrow(new RuntimeException('settings unavailable'));

    $url = Mockery::mock(FOSSBilling\Core\Url::class);
    $url->shouldNotReceive('link');

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('toApiArray')->once()->with($invoice, true, null, true)->andReturn($invoiceData);
    $service->shouldNotReceive('withBillingRecipient');
    $service->shouldNotReceive('getInvoicePdfAttachment');
    $service->shouldNotReceive('extendInvoiceHashLifetime');

    $di = container();
    $di['em'] = $em;
    $di['url'] = $url;
    $di['mod_service'] = $di->protect(moduleService(['email' => $emailService, 'system' => $systemService]));
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $service->sendIssuedInvoiceEmail(new AfterAdminInvoiceIssueEvent(19));

    expect($invoice->getHash())->toBe($oldHash)
        ->and($invoice->getHashExpiresAt()?->format('Y-m-d H:i:s'))->toBe($oldExpiry->format('Y-m-d H:i:s'));
});

test('expired invoice link rotation is rolled back when no message is queued', function (): void {
    $oldHash = str_repeat('e', 40);
    $oldExpiry = new DateTimeImmutable('-1 day');
    $invoice = createEntity(Invoice::class, ['id' => 20]);
    $invoice->setHash($oldHash)->setHashExpiresAt($oldExpiry);
    $invoiceData = ['id' => 20, 'total' => 25.0, 'status' => Invoice::STATUS_UNPAID, 'client' => ['id' => 8]];

    $invoiceRepository = Mockery::mock(InvoiceRepository::class);
    $invoiceRepository->shouldReceive('find')->once()->with(20)->andReturn($invoice);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->once()->with(Invoice::class)->andReturn($invoiceRepository);
    $em->shouldReceive('isOpen')->once()->andReturnTrue();
    $em->shouldReceive('flush')->once();

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')->once()->andReturn(false);
    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_hash_lifetime_days', '90')->andReturn('30');

    $url = Mockery::mock(FOSSBilling\Core\Url::class);
    $url->shouldReceive('link')->once()->with('invoice')->andReturn('https://billing.example/invoice');

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('toApiArray')->once()->with($invoice, true, null, true)->andReturn($invoiceData);
    $service->shouldReceive('withBillingRecipient')->once()->andReturnUsing(static fn (array $email): array => $email);
    $service->shouldReceive('getInvoicePdfAttachment')->once()->with($invoice)->andReturnNull();
    $service->shouldNotReceive('extendInvoiceHashLifetime');

    $di = container();
    $di['em'] = $em;
    $di['url'] = $url;
    $di['mod_service'] = $di->protect(moduleService(['email' => $emailService, 'system' => $systemService]));
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $service->sendIssuedInvoiceEmail(new AfterAdminInvoiceIssueEvent(20));

    expect($invoice->getHash())->toBe($oldHash)
        ->and($invoice->getHashExpiresAt()?->format('Y-m-d H:i:s'))->toBe($oldExpiry->format('Y-m-d H:i:s'));
});

test('created invoice email respects or bypasses the held deadline by event flag', function (bool $ignoreNotBefore): void {
    $invoice = createEntity(Invoice::class, ['id' => 16]);
    $invoice->setIssueNotificationNotBefore((new DateTimeImmutable())->modify('+1 hour'));
    $invoiceData = ['id' => 16, 'total' => 25.0, 'status' => Invoice::STATUS_UNPAID, 'client' => ['id' => 8]];

    $invoiceRepository = Mockery::mock(InvoiceRepository::class);
    $invoiceRepository->shouldReceive('find')->once()->with(16)->andReturn($invoice);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->once()->with(Invoice::class)->andReturn($invoiceRepository);

    $emailService = Mockery::mock(EmailService::class);
    $service = Mockery::mock(Service::class)->makePartial();
    if ($ignoreNotBefore) {
        $emailService->shouldReceive('sendTemplate')->once()->andReturn(true);
        $service->shouldReceive('toApiArray')->once()->with($invoice, true, null, true)->andReturn($invoiceData);
        $service->shouldReceive('withBillingRecipient')->once()->andReturnUsing(static fn (array $email): array => $email);
        $service->shouldReceive('getInvoicePdfAttachment')->once()->with($invoice)->andReturnNull();
    } else {
        $emailService->shouldNotReceive('sendTemplate');
        $service->shouldNotReceive('toApiArray');
    }
    $service->shouldNotReceive('extendInvoiceHashLifetime');

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['email' => $emailService]));
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $service->sendIssuedInvoiceEmail(new AfterAdminInvoiceIssueEvent(16, false, false, false, $ignoreNotBefore));
})->with([
    'held' => [false],
    'released' => [true],
]);

test('gets total with tax', function (): void {
    $service = new Service();
    $total = 10.0;
    $tax = 2.2;
    $expected = $total + $tax;
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotal')
        ->once()
        ->andReturn($total);
    $serviceMock->shouldReceive('getTax')
        ->once()
        ->andReturn($tax);

    $invoiceModel = createEntity(Invoice::class);

    $result = $serviceMock->getTotalWithTax($invoiceModel);
    expect($result)->toBeFloat();
    expect($result)->toBe($expected);
});

test('pays a zero-total invoice without recording a balance transaction', function (): void {
    $invoice = createEntity(Invoice::class);

    $invoice->id = 10;
    $invoice->client_id = 20;
    $invoice->issued = 1;
    $invoice->status = Invoice::STATUS_UNPAID;

    $balanceService = Mockery::mock(Box\Mod\Client\ServiceBalance::class);
    $balanceService->shouldReceive('getClientBalanceForUpdate')->once()->with(20)->andReturn(0.0);

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getTotalWithTax')->once()->with($invoice)->andReturn(0.0);
    $service->shouldReceive('markAsPaid')->once()->with($invoice, false, false, true)->andReturn(true);
    // The paid journal row is written by markAsPaid() inside the credit transaction, not here.
    $service->shouldNotReceive('recordJournalEvent');

    $di = container();
    $di['em']->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository());
    $di['em']->shouldNotReceive('flush');
    $di['mod_service'] = $di->protect(fn (string $name = '', string $sub = ''): object => strtolower($name) === 'invoice' && strtolower($sub) === 'gatewayfees' ? Mockery::mock(ServiceGatewayFees::class)->shouldIgnoreMissing() : $balanceService);
    $service->setDi($di);

    expect($service->tryPayWithCredits($invoice))->toBeTrue();
});

test('records a balance transaction for a one-cent invoice', function (): void {
    $invoice = createEntity(Invoice::class);

    $invoice->id = 10;
    $invoice->nr = '2024-001';
    $invoice->client_id = 20;
    $invoice->issued = 1;
    $invoice->status = Invoice::STATUS_UNPAID;

    $balanceService = Mockery::mock(Box\Mod\Client\ServiceBalance::class);
    $balanceService->shouldReceive('getClientBalanceForUpdate')->once()->with(20)->andReturn(0.01);

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getTotalWithTax')->once()->with($invoice)->andReturn(0.01);
    $service->shouldReceive('markAsPaid')->once()->with($invoice, false, false, true)->andReturn(true);
    // The paid journal row is written by markAsPaid() inside the credit transaction, not here.
    $service->shouldNotReceive('recordJournalEvent');

    $client = createEntity(Client::class, ['id' => 20]);

    $di = container();
    $di['em']->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository());
    $di['em']->shouldReceive('getReference')->with(Client::class, 20)->andReturn($client);
    $di['em']->shouldReceive('persist')->once()->with(
        Mockery::on(fn (ClientBalance $balance): bool => $balance->getClient()?->getId() === 20
            && $balance->getType() === 'invoice'
            && $balance->getRelId() === '10'
            && $balance->getAmount() === '-0.01')
    );
    $di['em']->shouldReceive('flush')->once();
    $di['mod_service'] = $di->protect(fn (string $name = '', string $sub = ''): object => strtolower($name) === 'invoice' && strtolower($sub) === 'gatewayfees' ? Mockery::mock(ServiceGatewayFees::class)->shouldIgnoreMissing() : $balanceService);
    $service->setDi($di);

    expect($service->tryPayWithCredits($invoice))->toBeTrue();
});

test('pays an invoice with credits and records a balance transaction', function (): void {
    $invoice = createEntity(Invoice::class);

    $invoice->id = 10;
    $invoice->nr = '2024-001';
    $invoice->client_id = 20;
    $invoice->issued = 1;
    $invoice->status = Invoice::STATUS_UNPAID;

    $balanceService = Mockery::mock(Box\Mod\Client\ServiceBalance::class);
    $balanceService->shouldReceive('getClientBalanceForUpdate')->once()->with(20)->andReturn(100.0);

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getTotalWithTax')->once()->with($invoice)->andReturn(50.0);
    $service->shouldReceive('markAsPaid')->once()->with($invoice, false, false, true)->andReturn(true);
    // The paid journal row is written by markAsPaid() inside the credit transaction, not here.
    $service->shouldNotReceive('recordJournalEvent');

    $client = createEntity(Client::class, ['id' => 20]);

    $di = container();
    $di['em']->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository());
    $di['em']->shouldReceive('getReference')->with(Client::class, 20)->andReturn($client);
    $di['em']->shouldReceive('persist')->once()->with(
        Mockery::on(fn (ClientBalance $balance): bool => $balance->getClient()?->getId() === 20
            && $balance->getType() === 'invoice'
            && $balance->getRelId() === '10'
            && $balance->getDescription() === 'Payment for invoice #2024-001 using account credit.'
            && $balance->getAmount() === '-50')
    );
    $di['em']->shouldReceive('flush')->once();
    $di['mod_service'] = $di->protect(fn (string $name = '', string $sub = ''): object => strtolower($name) === 'invoice' && strtolower($sub) === 'gatewayfees' ? Mockery::mock(ServiceGatewayFees::class)->shouldIgnoreMissing() : $balanceService);
    $service->setDi($di);

    expect($service->tryPayWithCredits($invoice))->toBeTrue();
});

test('locks the invoice before checking the client balance', function (): void {
    $invoice = createEntity(Invoice::class);
    $invoice->id = 10;
    $invoice->client_id = 20;
    $invoice->issued = 1;
    $invoice->status = Invoice::STATUS_UNPAID;

    $di = container();
    // The invoice row is the first serialization point; only then is the client balance locked.
    $di['em']->getRepository(Invoice::class)->shouldReceive('lockAndGetState')->with(10)
        ->globally()->ordered()->andReturn(['status' => Invoice::STATUS_UNPAID, 'issued' => true]);

    $balanceService = Mockery::mock(Box\Mod\Client\ServiceBalance::class);
    // The unlocked read must not be used on a path that deducts from the balance.
    $balanceService->shouldNotReceive('getClientBalance');
    $balanceService->shouldReceive('getClientBalanceForUpdate')->once()->with(20)->globally()->ordered()->andReturn(100.0);

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getTotalWithTax')->once()->with($invoice)->andReturn(50.0);
    $service->shouldReceive('markAsPaid')->once()->with($invoice, false, false, true)->andReturn(true);
    // The paid journal row is written by markAsPaid() inside the credit transaction, not here.
    $service->shouldNotReceive('recordJournalEvent');

    $di['mod_service'] = $di->protect(fn (string $name = '', string $sub = ''): object => strtolower($name) === 'invoice' && strtolower($sub) === 'gatewayfees' ? Mockery::mock(ServiceGatewayFees::class)->shouldIgnoreMissing() : $balanceService);
    $service->setDi($di);

    expect($service->tryPayWithCredits($invoice))->toBeTrue();
});

test('does not deduct credits when the invoice was paid concurrently before the lock was acquired', function (): void {
    $invoice = createEntity(Invoice::class);
    $invoice->id = 10;
    $invoice->client_id = 20;
    $invoice->issued = 1;
    $invoice->status = Invoice::STATUS_UNPAID;

    $balanceService = Mockery::mock(Box\Mod\Client\ServiceBalance::class);
    $balanceService->shouldNotReceive('getClientBalanceForUpdate');

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldNotReceive('markAsPaid');

    $di = container();
    // Stand in for another request having paid this invoice while we waited on the lock.
    $di['em']->getRepository(Invoice::class)->shouldReceive('lockAndGetState')->with(10)
        ->andReturn(['status' => Invoice::STATUS_PAID, 'issued' => true]);
    $di['em']->shouldNotReceive('persist');
    $di['mod_service'] = $di->protect(fn (string $name = '', string $sub = ''): object => strtolower($name) === 'invoice' && strtolower($sub) === 'gatewayfees' ? Mockery::mock(ServiceGatewayFees::class)->shouldIgnoreMissing() : $balanceService);
    $service->setDi($di);

    expect($service->tryPayWithCredits($invoice))->toBeFalse();
});

test('does not deduct credits when the locked balance is insufficient', function (): void {
    $invoice = createEntity(Invoice::class);
    $invoice->id = 10;
    $invoice->client_id = 20;
    $invoice->issued = 1;
    $invoice->status = Invoice::STATUS_UNPAID;

    $balanceService = Mockery::mock(Box\Mod\Client\ServiceBalance::class);
    // Another request spent the credit first, so the locked read sees the reduced balance.
    $balanceService->shouldReceive('getClientBalanceForUpdate')->once()->with(20)->andReturn(10.0);

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getTotalWithTax')->once()->with($invoice)->andReturn(50.0);
    $service->shouldNotReceive('markAsPaid');

    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('lockAndGetState')->with(10)
        ->andReturn(['status' => Invoice::STATUS_UNPAID, 'issued' => true]);
    $di['em']->shouldNotReceive('persist');
    $di['mod_service'] = $di->protect(fn (string $name = '', string $sub = ''): object => strtolower($name) === 'invoice' && strtolower($sub) === 'gatewayfees' ? Mockery::mock(ServiceGatewayFees::class)->shouldIgnoreMissing() : $balanceService);
    $service->setDi($di);

    expect($service->tryPayWithCredits($invoice))->toBeFalse();
});

test('pays a fully funded invoice despite floating-point rounding dust', function (): void {
    $invoice = createEntity(Invoice::class);
    $invoice->id = 10;
    $invoice->nr = '2024-001';
    $invoice->client_id = 20;
    $invoice->issued = 1;
    $invoice->status = Invoice::STATUS_UNPAID;

    $balanceService = Mockery::mock(Box\Mod\Client\ServiceBalance::class);
    // 0.30 and 0.1 * 3 are equal at two-decimal scale but not as raw floats.
    $balanceService->shouldReceive('getClientBalanceForUpdate')->once()->with(20)->andReturn(0.30);

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getTotalWithTax')->once()->with($invoice)->andReturn(0.1 * 3);
    $service->shouldReceive('markAsPaid')->once()->with($invoice, false, false, true)->andReturn(true);
    // The paid journal row is written by markAsPaid() inside the credit transaction, not here.
    $service->shouldNotReceive('recordJournalEvent');

    $client = createEntity(Client::class, ['id' => 20]);

    $di = container();
    $di['em']->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository());
    $di['em']->shouldReceive('getReference')->with(Client::class, 20)->andReturn($client);
    $di['em']->shouldReceive('persist')->once()->with(
        Mockery::on(fn (ClientBalance $balance): bool => $balance->getClient()?->getId() === 20
            && $balance->getType() === 'invoice'
            && $balance->getRelId() === '10'
            && round((float) $balance->getAmount(), 2) === -0.30)
    );
    $di['em']->shouldReceive('flush')->once();
    $di['mod_service'] = $di->protect(fn (string $name = '', string $sub = ''): object => strtolower($name) === 'invoice' && strtolower($sub) === 'gatewayfees' ? Mockery::mock(ServiceGatewayFees::class)->shouldIgnoreMissing() : $balanceService);
    $service->setDi($di);

    expect($service->tryPayWithCredits($invoice))->toBeTrue();
});

test('does not pay a one-cent invoice with a zero credit balance', function (): void {
    $invoice = createEntity(Invoice::class);
    $invoice->id = 10;
    $invoice->client_id = 20;
    $invoice->issued = 1;
    $invoice->status = Invoice::STATUS_UNPAID;

    $balanceService = Mockery::mock(Box\Mod\Client\ServiceBalance::class);
    $balanceService->shouldReceive('getClientBalanceForUpdate')->once()->with(20)->andReturn(0.0);

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getTotalWithTax')->once()->with($invoice)->andReturn(0.01);
    $service->shouldNotReceive('markAsPaid');

    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('lockAndGetState')->with(10)
        ->andReturn(['status' => Invoice::STATUS_UNPAID, 'issued' => true]);
    $di['em']->shouldNotReceive('persist');
    $di['mod_service'] = $di->protect(fn (string $name = '', string $sub = ''): object => strtolower($name) === 'invoice' && strtolower($sub) === 'gatewayfees' ? Mockery::mock(ServiceGatewayFees::class)->shouldIgnoreMissing() : $balanceService);
    $service->setDi($di);

    expect($service->tryPayWithCredits($invoice))->toBeFalse();
});

test('gets total', function (): void {
    $service = new Service();
    $invoiceModel = createEntity(Invoice::class);

    $invoiceItemModel = createEntity(InvoiceItem::class, []);

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')
        ->atLeast()->once()
        ->andReturn([$invoiceItemModel]);

    $itemInvoiceServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $itemTotal = 10.0;
    $itemInvoiceServiceMock->shouldReceive('getTotal')
        ->atLeast()->once()
        ->andReturn($itemTotal);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $itemInvoiceServiceMock);

    $service->setDi($di);
    $result = $service->getTotal($invoiceModel);
    expect($result)->toBeFloat();
    expect($result)->toBe($itemTotal);
});

test('refunds invoice with negative invoice logic', function (): void {
    $service = new Service();
    $newId = 1;
    $total = 10.0;
    $tax = 2.2;
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotal')
        ->atLeast()->once()
        ->andReturn($total);
    $serviceMock->shouldReceive('getTax')
        ->atLeast()->once()
        ->andReturn($tax);
    $serviceMock->shouldReceive('countIncome')
        ->once();
    $serviceMock->shouldReceive('addNote')
        ->times(3);
    $serviceMock->shouldReceive('toApiArray')
        ->atLeast()->once()
        ->andReturn(['id' => $newId, 'total' => -12.2]);
    $serviceMock->shouldReceive('getNextInvoiceNumber')
        ->once()
        ->andReturn(42);
    $serviceMock->shouldReceive('extendInvoiceHashLifetime')
        ->once();

    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5]);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);

    $invoiceModel->id = $newId;

    $invoiceItemModel = createEntity(InvoiceItem::class, []);

    $events = [];
    $eventDispatcher = new class($events) {
        public function __construct(private array &$events)
        {
        }

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_refund_logic', 'manual')
        ->andReturn('negative_invoice');
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_number_padding')
        ->andReturn(5);
    $systemService->shouldReceive('getCompany')
        ->andReturn([]);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_cn_series', 'CN-')
        ->andReturn('CN-');
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_series')
        ->andReturn('FOSS');
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_hash_lifetime_days', '90')
        ->andReturn(90);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_email_attach_pdf')
        ->andReturn(false);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')
        ->once()
        ->withArgs(fn (array $email): bool => $email['code'] === 'mod_invoice_refunded'
            && isset($email['invoice'], $email['original_invoice']));

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')
        ->atLeast()->once()
        ->andReturn([$invoiceItemModel]);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('lockAndGetStatus')
        ->once()
        ->with($newId)
        ->andReturn(Invoice::STATUS_PAID);
    $invoiceRepo->shouldReceive('findBy')->andReturn([]);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $persisted = [];
    $em->shouldReceive('persist')
        ->atLeast()->once()
        ->andReturnUsing(function (object $entity) use ($newId, &$persisted): void {
            if ($entity instanceof Invoice && $entity->getId() === null) {
                setEntityId($entity, $newId);
            }
            $persisted[] = $entity;
        });
    $em->shouldReceive('flush')
        ->atLeast()->once();

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService([
        'system' => $systemService,
        'email' => $emailService,
    ]));
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    $result = $serviceMock->refundInvoice($invoiceModel, 'customNote');
    expect($result)->toBeInt()->toBe($newId);
    expect($invoiceModel->getStatus())->toBe(Invoice::STATUS_REFUNDED);
    expect($events)->toHaveCount(2)
        ->and($events[0])->toBeInstanceOf(BeforeAdminInvoiceRefundEvent::class)
        ->and($events[0]->invoiceId)->toBe($newId)
        ->and($events[1])->toBeInstanceOf(AfterAdminInvoiceRefundEvent::class)
        ->and($events[1]->invoiceId)->toBe($newId);

    $creditNote = null;
    foreach ($persisted as $entity) {
        if ($entity instanceof Invoice && $entity->getId() === $newId && $entity !== $invoiceModel) {
            $creditNote = $entity;
        }
    }
    expect($creditNote)->not->toBeNull();
    expect($creditNote->getCreditNoteForInvoiceId())->toBe($invoiceModel->getId());
    // Negative invoices continue the invoice numbering, so they carry the
    // invoice serie - never the credit-note serie, which has its own counter.
    expect($creditNote->getSerie())->toBe('FOSS');
    expect($creditNote->getNr())->toBe('42');
});

test('refunds invoice with credit note logic and reserved numbering', function (): void {
    $newId = 2;
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotal')->andReturn(20.0);
    $serviceMock->shouldReceive('getTax')->andReturn(0.0);
    $serviceMock->shouldReceive('countIncome')->once();
    $serviceMock->shouldReceive('addNote')->times(2);
    $serviceMock->shouldReceive('toApiArray')->andReturn(['id' => $newId, 'total' => -20.0]);
    $serviceMock->shouldReceive('extendInvoiceHashLifetime')->once();

    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5]);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);
    setEntityId($invoiceModel, 9);

    $invoiceItemModel = createEntity(InvoiceItem::class, []);

    $events = [];
    $eventDispatcher = new class($events) {
        public function __construct(private array &$events)
        {
        }

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_refund_logic', 'manual')
        ->andReturn('credit_note');
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_number_padding')
        ->andReturn(5);
    $systemService->shouldReceive('getCompany')
        ->andReturn([]);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_hash_lifetime_days', '90')
        ->andReturn(90);
    $systemService->shouldReceive('reserveNextNumericParamValue')
        ->once()
        ->with('invoice_cn_starting_number', 1)
        ->andReturn(7);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_cn_series', 'CN-')
        ->andReturn('CN-');
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_email_attach_pdf')
        ->andReturn(false);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')->once();

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->andReturn([$invoiceItemModel]);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('lockAndGetStatus')
        ->once()
        ->with(9)
        ->andReturn(Invoice::STATUS_PAID);
    $invoiceRepo->shouldReceive('findBy')->andReturn([]);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $creditNote = null;
    $em->shouldReceive('persist')
        ->atLeast()->once()
        ->andReturnUsing(function (object $entity) use ($newId, &$creditNote): void {
            if ($entity instanceof Invoice && $entity->getId() === null) {
                setEntityId($entity, $newId);
            }
            if ($entity instanceof Invoice && $entity->getStatus() === Invoice::STATUS_REFUNDED && $entity->getId() === $newId) {
                $creditNote = $entity;
            }
        });
    $em->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService([
        'system' => $systemService,
        'email' => $emailService,
    ]));
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    expect($serviceMock->refundInvoice($invoiceModel))->toBe($newId);
    expect($events)->toHaveCount(2)
        ->and($events[0])->toBeInstanceOf(BeforeAdminInvoiceRefundEvent::class)
        ->and($events[0]->invoiceId)->toBe(9)
        ->and($events[1])->toBeInstanceOf(AfterAdminInvoiceRefundEvent::class)
        ->and($events[1]->invoiceId)->toBe(9);
    expect($invoiceModel->getStatus())->toBe(Invoice::STATUS_REFUNDED);
    expect($creditNote)->not->toBeNull();
    expect($creditNote->getSerie())->toBe('CN-');
    expect($creditNote->getNr())->toBe('7');
    expect($creditNote->getCreditNoteForInvoiceId())->toBe($invoiceModel->getId());
});

test('refundInvoice keeps the refund successful when notification delivery fails', function (): void {
    $newId = 2;
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotal')->andReturn(20.0);
    $serviceMock->shouldReceive('getTax')->andReturn(0.0);
    $serviceMock->shouldReceive('countIncome')->once();
    $serviceMock->shouldReceive('addNote')->times(2);
    $serviceMock->shouldReceive('toApiArray')->andReturn(['id' => $newId, 'total' => -20.0]);

    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5]);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);
    setEntityId($invoiceModel, 9);

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_refund_logic', 'manual')
        ->andReturn('credit_note');
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_hash_lifetime_days', '90')
        ->andReturn(90);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_email_attach_pdf')
        ->andReturn(false);
    $systemService->shouldReceive('reserveNextNumericParamValue')
        ->once()
        ->with('invoice_cn_starting_number', 1)
        ->andReturn(7);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_cn_series', 'CN-')
        ->andReturn('CN-');

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')
        ->once()
        ->andThrow(new RuntimeException('queue failed'));

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->andReturn([]);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('lockAndGetStatus')
        ->once()
        ->with(9)
        ->andReturn(Invoice::STATUS_PAID);
    $invoiceRepo->shouldReceive('findBy')->andReturn([]);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $em->shouldReceive('persist')
        ->atLeast()->once()
        ->andReturnUsing(function (object $entity) use ($newId): void {
            if ($entity instanceof Invoice && $entity->getId() === null) {
                setEntityId($entity, $newId);
            }
        });
    $em->shouldReceive('flush')->atLeast()->once();

    $events = [];
    $eventDispatcher = new class($events) {
        public function __construct(private array &$events)
        {
        }

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };
    $logger = new Tests\Helpers\TestLogger();

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService([
        'system' => $systemService,
        'email' => $emailService,
    ]));
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = $logger;

    $serviceMock->setDi($di);
    expect($serviceMock->refundInvoice($invoiceModel))->toBe($newId)
        ->and($invoiceModel->getStatus())->toBe(Invoice::STATUS_REFUNDED);
    expect($events)->toHaveCount(2)
        ->and($events[0])->toBeInstanceOf(BeforeAdminInvoiceRefundEvent::class)
        ->and($events[0]->invoiceId)->toBe(9)
        ->and($events[1])->toBeInstanceOf(AfterAdminInvoiceRefundEvent::class)
        ->and($events[1]->invoiceId)->toBe(9);

    $emailErrors = array_filter(
        $logger->calls,
        static fn (array $call): bool => ($call['method'] ?? null) === 'error' && ($call['channel'] ?? null) === 'email'
    );
    expect($emailErrors)->not->toBeEmpty();
});

test('refundInvoice in manual mode records an offline refund document', function (): void {
    $newId = 2;
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotal')->andReturn(20.0);
    $serviceMock->shouldReceive('getTax')->andReturn(0.0);
    $serviceMock->shouldReceive('countIncome')->once();
    $serviceMock->shouldReceive('toApiArray')->andReturn(['id' => $newId, 'total' => -20.0]);
    $serviceMock->shouldReceive('extendInvoiceHashLifetime')->once();

    $notes = [];
    $serviceMock->shouldReceive('addNote')
        ->atLeast()->twice()
        ->andReturnUsing(function (Invoice $model, string $note) use (&$notes): bool {
            $notes[] = $note;

            return true;
        });

    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5]);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);
    setEntityId($invoiceModel, 9);

    $invoiceItemModel = createEntity(InvoiceItem::class, []);

    $events = [];
    $eventDispatcher = new class($events) {
        public function __construct(private array &$events)
        {
        }

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_refund_logic', 'manual')
        ->andReturn('manual');
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_number_padding')
        ->andReturn(5);
    $systemService->shouldReceive('getCompany')
        ->andReturn([]);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_hash_lifetime_days', '90')
        ->andReturn(90);
    $systemService->shouldReceive('reserveNextNumericParamValue')
        ->once()
        ->with('invoice_cn_starting_number', 1)
        ->andReturn(7);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_cn_series', 'CN-')
        ->andReturn('CN-');
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_email_attach_pdf')
        ->andReturn(false);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')->once();

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->andReturn([$invoiceItemModel]);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('lockAndGetStatus')
        ->once()
        ->with(9)
        ->andReturn(Invoice::STATUS_PAID);
    $invoiceRepo->shouldReceive('findBy')->andReturn([]);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $creditNote = null;
    $journalStatements = [];
    $journalConnection = Mockery::mock(Connection::class);
    $journalConnection->shouldReceive('fetchAssociative')->byDefault()->andReturn(false);
    $journalConnection->shouldReceive('isTransactionActive')->byDefault()->andReturn(false);
    $journalConnection->shouldReceive('getDatabasePlatform')
        ->andReturn(Mockery::mock(Doctrine\DBAL\Platforms\MySQLPlatform::class));
    $journalConnection->shouldReceive('fetchOne')
        ->andReturn(1);
    $journalConnection->shouldReceive('executeStatement')
        ->with('SELECT RELEASE_LOCK(:name)', Mockery::any())
        ->andReturn(1);
    $journalConnection->shouldReceive('transactional')
        ->atLeast()->once()
        ->andReturnUsing(function (callable $callback) use ($journalConnection, &$journalStatements): void {
            $journalConnection->shouldReceive('executeStatement')
                ->atLeast()->once()
                ->andReturnUsing(function (string $sql, array $params) use (&$journalStatements): void {
                    $journalStatements[] = [$sql, $params];
                });
            $callback($journalConnection);
        });
    $em->shouldReceive('getConnection')->andReturn($journalConnection);
    $em->shouldReceive('persist')
        ->atLeast()->once()
        ->andReturnUsing(function (object $entity) use ($newId, &$creditNote): void {
            if ($entity instanceof Invoice && $entity->getId() === null) {
                setEntityId($entity, $newId);
            }
            if ($entity instanceof Invoice && $entity->getStatus() === Invoice::STATUS_REFUNDED && $entity->getId() === $newId) {
                $creditNote = $entity;
            }
        });
    $em->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService([
        'system' => $systemService,
        'email' => $emailService,
    ]));
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    expect($serviceMock->refundInvoice($invoiceModel))->toBe($newId);
    expect($events)->toHaveCount(2)
        ->and($events[0])->toBeInstanceOf(BeforeAdminInvoiceRefundEvent::class)
        ->and($events[0]->invoiceId)->toBe(9)
        ->and($events[1])->toBeInstanceOf(AfterAdminInvoiceRefundEvent::class)
        ->and($events[1]->invoiceId)->toBe(9);
    expect($invoiceModel->getStatus())->toBe(Invoice::STATUS_REFUNDED);
    // The offline refund follows credit-note numbering, never the invoice series.
    expect($creditNote)->not->toBeNull();
    expect($creditNote->getSerie())->toBe('CN-');
    expect($creditNote->getNr())->toBe('7');
    expect($creditNote->getCreditNoteForInvoiceId())->toBe($invoiceModel->getId());
    // The document is marked as an offline refund, on the note and in the journal.
    expect($notes)->toContain('Offline refund: the amount was returned outside FOSSBilling; this credit note records it.');
    expect($journalStatements)->toHaveCount(1);
    $journalParams = $journalStatements[0][1];
    expect($journalParams['type'])->toBe(InvoiceEvent::TYPE_REFUNDED);
    $journalSnapshot = json_decode($journalParams['snapshot'], true);
    expect($journalSnapshot['offline'] ?? null)->toBeTrue();
    expect($journalSnapshot['credit_note_id'] ?? null)->toBe($newId);
});

test('refundInvoice refuses invoices that are not paid', function (): void {
    foreach ([Invoice::STATUS_UNPAID, Invoice::STATUS_REFUNDED, Invoice::STATUS_CANCELED] as $status) {
        $service = new Service();
        $invoice = createEntity(Invoice::class, ['id' => 10]);
        $invoice->setStatus($status);

        $systemMock = Mockery::mock(SystemService::class);
        $systemMock->shouldReceive('getParamValue')
            ->with('invoice_refund_logic', 'manual')
            ->andReturn('credit_note');
        $systemMock->shouldReceive('getParamValue')
            ->with('invoice_number_padding')
            ->andReturn(5);
        $systemMock->shouldReceive('getCompany')
            ->andReturn([]);
        $systemMock->shouldReceive('getParamValue')
            ->with('invoice_hash_lifetime_days', '90')
            ->andReturn(90);
        $systemMock->shouldReceive('reserveNextNumericParamValue')
            ->never();

        $di = container();
        $invoiceRepo = $di['em']->getRepository(Invoice::class);
        $invoiceRepo->shouldReceive('lockAndGetStatus')
            ->never();
        $di['mod_service'] = $di->protect(moduleService(['system' => $systemMock]));
        $service->setDi($di);

        expect(fn () => $service->refundInvoice($invoice))
            ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Only paid invoices can be refunded');
    }
});

test('updates an invoice', function (): void {
    $data = [
        'gateway_id' => '',
        'taxname' => '',
        'taxrate' => '',
        'status' => '',
        'notes' => '',
        'text_1' => '',
        'text_2' => '',
        'due_at' => '',
        'paid_at' => '',
        'buyer_first_name' => '',
        'buyer_last_name' => '',
        'buyer_company' => '',
        'buyer_company_vat' => '',
        'buyer_company_number' => '',
        'buyer_address' => '',
        'buyer_city' => '',
        'buyer_state' => '',
        'buyer_country' => '',
        'buyer_phone' => '',
        'buyer_email' => '',
        'buyer_zip' => '',
        'seller_company' => '',
        'seller_address' => '',
        'seller_phone' => '',
        'seller_email' => '',
        'seller_company_vat' => '',
        'seller_company_number' => '',
        'issued' => '',
        'items' => [0 => []],
        'new_item' => ['title' => 'new Item'],
    ];

    $invoiceModel = createEntity(Invoice::class);

    $invoiceItemModel = createEntity(InvoiceItem::class, []);

    $eventDispatcher = new class {
        public array $events = [];

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $itemInvoiceServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $itemInvoiceServiceMock->shouldReceive('addNew')
        ->atLeast()->once();
    $itemInvoiceServiceMock->shouldReceive('update')
        ->atLeast()->once();

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn($invoiceItemModel);
    $em->shouldReceive('persist')
        ->atLeast()->once();
    $em->shouldReceive('flush')
        ->atLeast()->once();

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $itemInvoiceServiceMock);
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->setDi($di);

    $serviceMock->shouldReceive('recordJournalEvent')
        ->once()
        ->withArgs(fn ($model, string $type, ?array $extra): bool => $type === InvoiceEvent::TYPE_UPDATED
            && is_array($extra['changed_fields'] ?? null));

    $result = $serviceMock->updateInvoice($invoiceModel, $data);
    expect($result)->toBeTrue()
        // Snapshot params are ignored: parties freeze at issuance, and drafts
        // carry no snapshot to correct.
        ->and($invoiceModel->getBuyerFirstName())->toBeNull()
        ->and($invoiceModel->getSellerCompany())->toBeNull()
        ->and($eventDispatcher->events)->toHaveCount(2)
        ->and($eventDispatcher->events[0])->toBeInstanceOf(BeforeAdminInvoiceUpdateEvent::class)
        ->and($eventDispatcher->events[0]->invoiceId)->toBe((int) $invoiceModel->getId())
        ->and($eventDispatcher->events[0]->changedFields)->toBe(['due_at', 'gateway_id', 'issued', 'items', 'new_item', 'notes', 'paid_at', 'status', 'taxname', 'taxrate', 'text_1', 'text_2'])
        // Stale buyer/seller keys are ignored, so they must not appear as changed.
        ->and($eventDispatcher->events[0]->changedFields)->not->toContain('buyer_email', 'seller_email')
        ->and($eventDispatcher->events[1])->toBeInstanceOf(AfterAdminInvoiceUpdateEvent::class)
        ->and($eventDispatcher->events[1]->invoiceId)->toBe((int) $invoiceModel->getId());
});

test('removes an invoice', function (): void {
    $service = new Service();
    $invoiceModel = createEntity(Invoice::class);

    $invoiceItemModel = createEntity(InvoiceItem::class, []);

    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('executeStatement')
        ->atLeast()->once();
    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')
        ->atLeast()->once()
        ->andReturn([$invoiceItemModel]);
    $em->shouldReceive('remove')
        ->atLeast()->once();
    $em->shouldReceive('flush')
        ->atLeast()->once();

    // Regression coverage: transaction.invoice_id would be a real FK if MySQL ever adopted the
    // entity-metadata-driven schema generator - this cleanup used to be missing entirely, which
    // would make a real FK constraint reject the delete outright. Confirmed against a live
    // MariaDB container with FK enforcement during the unification scoping audit.
    $transactionRepo = Mockery::mock(TransactionRepository::class);
    $transactionRepo->shouldReceive('detachFromInvoice')->once()->with((int) $invoiceModel->getId(), false);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($transactionRepo);

    $journalRepo = Mockery::mock(InvoiceEventRepository::class);
    $journalRepo->shouldReceive('deleteByInvoiceId')->once()->with((int) $invoiceModel->getId())->andReturn(0);
    $em->shouldReceive('getRepository')->with(InvoiceEvent::class)->andReturn($journalRepo);

    $di = container();
    $di['em'] = $em;
    $em->shouldReceive('getConnection')->andReturn($connection);

    $service->setDi($di);

    $result = $service->rmInvoice($invoiceModel);
    expect($result)->toBeTrue();
});

test('rmInvoice keeps an unpaid invoice a paid linked order still points at', function (bool $issued): void {
    $service = new Service();
    $invoiceModel = createEntity(Invoice::class);
    setEntityId($invoiceModel, 55);
    $invoiceModel->setStatus(Invoice::STATUS_UNPAID);
    $invoiceModel->setIssued($issued);

    [$em] = invoiceItemEmAndRepo();

    $connection = Mockery::mock(Connection::class)->shouldIgnoreMissing();
    $connection->shouldReceive('fetchFirstColumn')
        ->once()
        ->globally()->ordered()
        ->withArgs(fn (string $sql, array $params): bool => str_contains($sql, 'unpaid_invoice_id') && $params === ['invoice_id' => 55])
        ->andReturn([7, 8]);
    $em->shouldReceive('getConnection')->andReturn($connection);
    $systemService = Mockery::mock(SystemService::class);
    if ($issued) {
        $systemService->shouldReceive('getParamValue')->once()->globally()->ordered()->with('invoice_immutability', null)->andReturn('relaxed');
    }

    // The second linked order is the one with money against it; the check must
    // look past the first, and the refusal must stop the removal outright.
    $orderRepository = Mockery::mock(OrderRepository::class);
    $orderRepository->shouldReceive('hasPaidInvoiceItem')->once()->globally()->ordered()->with(7)->andReturn(false);
    $orderRepository->shouldReceive('hasPaidInvoiceItem')->once()->globally()->ordered()->with(8)->andReturn(true);
    $em->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepository);

    $em->shouldNotReceive('remove');
    $em->shouldNotReceive('flush');
    // The guard runs before any deletion effect: the unpaid_invoice_id links
    // and the journal must be untouched, not just the ORM removals.
    $connection->shouldNotReceive('executeStatement');

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['system' => $systemService]));

    $service->setDi($di);

    expect($service->rmInvoice($invoiceModel, true, false, true))->toBeFalse();
})->with(['unissued draft' => false, 'issued invoice in relaxed mode' => true]);

test('rmInvoice distinguishes invoice-wide and order-specific cutoff refusals', function (?string $dueAt, string $orderCreatedAt, ?bool $expected): void {
    $invoice = createEntity(Invoice::class, ['id' => 55, 'status' => Invoice::STATUS_UNPAID]);
    $invoice->setDueAt(new DateTimeImmutable('2026-01-01'));

    $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $connection->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, status TEXT, due_at TEXT)');
    $connection->executeStatement('CREATE TABLE client_order (id INTEGER PRIMARY KEY, unpaid_invoice_id INTEGER, status TEXT, created_at TEXT)');
    $connection->insert('invoice', ['id' => 55, 'status' => Invoice::STATUS_UNPAID, 'due_at' => $dueAt]);
    $connection->insert('client_order', ['id' => 7, 'unpaid_invoice_id' => 55, 'status' => Order::STATUS_PENDING_SETUP, 'created_at' => $orderCreatedAt]);

    [$em] = invoiceItemEmAndRepo();
    $em->shouldReceive('getConnection')->andReturn($connection);
    $em->shouldReceive('refresh')->once()->with($invoice, Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE)->andReturnUsing(static function (Invoice $invoice) use ($dueAt): void {
        $invoice->setDueAt($dueAt === null ? null : new DateTimeImmutable($dueAt));
    });
    $em->shouldNotReceive('remove', 'flush');

    $di = container();
    $di['em'] = $em;
    $service = new Service();
    $service->setDi($di);

    $detachedOrderIds = null;
    $staleOrder = ['id' => 7, 'cutoff' => new DateTimeImmutable('2026-02-01')];
    expect($service->deleteInvoiceByAdmin($invoice, true, $detachedOrderIds, $staleOrder))->toBe($expected)
        ->and($detachedOrderIds)->toBeNull()
        ->and($connection->fetchOne('SELECT unpaid_invoice_id FROM client_order WHERE id = 7'))->toBe(55);
})->with([
    'due date extended' => ['2026-02-02 00:00:00', '2026-01-01 00:00:00', false],
    'due date removed and order is recent' => [null, '2026-02-02 00:00:00', null],
]);

test('rmInvoice deletes a draft when no linked order has a paid item', function (): void {
    $service = new Service();
    $invoiceModel = createEntity(Invoice::class);
    setEntityId($invoiceModel, 55);

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();

    $connection = Mockery::mock(Connection::class)->shouldIgnoreMissing();
    $connection->shouldReceive('fetchFirstColumn')->once()->andReturn([7]);
    $connection->shouldReceive('fetchOne')->once()->withArgs(fn (string $sql, array $params): bool => str_contains($sql, 'COALESCE(i.due_at, o.created_at) < :cutoff')
        && $params['order_id'] === 7 && $params['cutoff'] === '2026-02-01 00:00:00')->andReturn(1);
    $connection->shouldReceive('executeStatement')->atLeast()->once();
    $em->shouldReceive('getConnection')->andReturn($connection);

    $orderRepository = Mockery::mock(OrderRepository::class);
    $orderRepository->shouldReceive('hasPaidInvoiceItem')->once()->with(7)->andReturn(false);
    $em->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepository);

    $invoiceItemRepo->shouldReceive('findByInvoiceId')->atLeast()->once()->andReturn([]);
    $em->shouldReceive('remove')->atLeast()->once();
    $em->shouldReceive('flush')->atLeast()->once();

    $transactionRepo = Mockery::mock(TransactionRepository::class);
    $transactionRepo->shouldReceive('detachFromInvoice')->once()->with(55, false);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($transactionRepo);

    $journalRepo = Mockery::mock(InvoiceEventRepository::class);
    $journalRepo->shouldReceive('deleteByInvoiceId')->once()->with(55);
    $em->shouldReceive('getRepository')->with(InvoiceEvent::class)->andReturn($journalRepo);

    $di = container();
    $di['em'] = $em;

    $service->setDi($di);

    $detachedOrderIds = null;
    $staleOrder = ['id' => 7, 'cutoff' => new DateTimeImmutable('2026-02-01')];
    expect($service->rmInvoice($invoiceModel, true, false, true, $detachedOrderIds, $staleOrder))->toBeTrue()
        ->and($detachedOrderIds)->toBe([7]);
});

test('removing an issued invoice keeps its journal as the audit trail', function (): void {
    $service = new Service();
    $invoiceModel = createEntity(Invoice::class);
    $invoiceModel->setIssued(true);
    $invoiceModel->setStatus(Invoice::STATUS_UNPAID);

    $invoiceItemModel = createEntity(InvoiceItem::class, []);

    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('executeStatement')
        ->atLeast()->once();
    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')
        ->atLeast()->once()
        ->andReturn([$invoiceItemModel]);
    $em->shouldReceive('remove')
        ->atLeast()->once();
    $em->shouldReceive('flush')
        ->atLeast()->once();

    $transactionRepo = Mockery::mock(TransactionRepository::class);
    $transactionRepo->shouldReceive('detachFromInvoice')->once()->with((int) $invoiceModel->getId(), false);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($transactionRepo);

    // Relaxed-mode deletion of a numbered document must not take the only
    // record of its lifecycle with it; erasure is the exception, not this path.
    $journalRepo = Mockery::mock(InvoiceEventRepository::class);
    $journalRepo->shouldNotReceive('deleteByInvoiceId');
    $em->shouldReceive('getRepository')->with(InvoiceEvent::class)->andReturn($journalRepo);

    $di = container();
    $di['em'] = $em;
    $em->shouldReceive('getConnection')->andReturn($connection);

    $service->setDi($di);

    $result = $service->rmInvoice($invoiceModel);
    expect($result)->toBeTrue();
});

test('rmByClient erases invoices in any state, bypassing deletion guards', function (): void {
    $paid = createEntity(Invoice::class);
    setEntityId($paid, 20);
    $paid->setIssued(true);
    $paid->setStatus(Invoice::STATUS_PAID);

    $draft = createEntity(Invoice::class);
    setEntityId($draft, 21);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    // Paid invoices are never deletable via the admin path; client erasure
    // bypasses that guard intentionally, and anonymizes the surviving
    // transaction rows instead of leaving personal data behind.
    $serviceMock->shouldReceive('rmInvoice')
        ->once()
        ->with($paid, false, true)
        ->andReturn(true);
    $serviceMock->shouldReceive('rmInvoice')
        ->once()
        ->with($draft, false, true)
        ->andReturn(true);

    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('findByClientId')
        ->once()
        ->with(5)
        ->andReturn([$paid, $draft]);

    $client = createEntity(Client::class);
    setEntityId($client, 5);

    $serviceMock->setDi($di);
    $serviceMock->rmByClient($client);
});

test('deletes invoice by admin', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('rmInvoice')
        ->once()
        ->andReturn(true);

    $invoiceModel = createEntity(Invoice::class);

    $eventDispatcher = new class {
        public array $events = [];

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $di = container();
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);

    $result = $serviceMock->deleteInvoiceByAdmin($invoiceModel);
    expect($result)->toBeTrue()
        ->and($eventDispatcher->events)->toHaveCount(2)
        ->and($eventDispatcher->events[0])->toBeInstanceOf(BeforeAdminInvoiceDeleteEvent::class)
        ->and($eventDispatcher->events[0]->invoiceId)->toBe((int) $invoiceModel->getId())
        ->and($eventDispatcher->events[1])->toBeInstanceOf(AfterAdminInvoiceDeleteEvent::class)
        ->and($eventDispatcher->events[1]->invoiceId)->toBe((int) $invoiceModel->getId());
});

test('renews an invoice', function (): void {
    $newId = 2;
    $invoiceModel = createEntity(Invoice::class);

    $invoiceModel->id = $newId;

    $clientOrder = createEntity(Order::class);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('issueInvoice')
        ->once();
    $serviceMock->shouldReceive('generateForOrder')
        ->once()
        ->andReturn($invoiceModel);

    $eventDispatcher = new class {
        public array $events = [];

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $di = container();
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    $result = $serviceMock->renewInvoice($clientOrder, []);
    expect($result)->toBeInt()->toBe($newId)
        ->and($eventDispatcher->events)->toHaveCount(2)
        ->and($eventDispatcher->events[0])->toBeInstanceOf(BeforeAdminGenerateRenewalInvoiceEvent::class)
        ->and($eventDispatcher->events[0]->orderId)->toBe((int) $clientOrder->getId())
        ->and($eventDispatcher->events[1])->toBeInstanceOf(AfterAdminGenerateRenewalInvoiceEvent::class)
        ->and($eventDispatcher->events[1]->orderId)->toBe((int) $clientOrder->getId())
        ->and($eventDispatcher->events[1]->invoiceId)->toBe($newId);
});

test('processes batch pay with credits', function (): void {
    $service = new Service();
    $invoiceModel = createEntity(Invoice::class);
    setEntityId($invoiceModel, 1);
    $failingModel = createEntity(Invoice::class);
    setEntityId($failingModel, 2);
    $skippedModel = createEntity(Invoice::class);
    setEntityId($skippedModel, 3);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('findAllUnpaid')
        ->atLeast()->once()
        ->andReturn([['id' => 1], ['id' => 2], ['id' => 3]]);
    $serviceMock->shouldReceive('tryPayWithCredits')
        ->once()
        ->with($invoiceModel)
        ->andReturn(true);
    $serviceMock->shouldReceive('tryPayWithCredits')
        ->once()
        ->with($failingModel)
        ->andThrow(new Exception('balance lock timeout'));
    $serviceMock->shouldReceive('tryPayWithCredits')
        ->once()
        ->with($skippedModel)
        ->andReturn(false);

    $di = container();
    $invoiceRepo = $di['em']->getRepository(Invoice::class);
    $invoiceRepo->shouldReceive('findBy')
        ->andReturn([$invoiceModel, $failingModel, $skippedModel]);
    $invoiceRepo->shouldReceive('find')->with(1)->andReturn($invoiceModel);
    $invoiceRepo->shouldReceive('find')->with(2)->andReturn($failingModel);
    $invoiceRepo->shouldReceive('find')->with(3)->andReturn($skippedModel);
    $di['em']->shouldReceive('isOpen')->andReturn(true);
    $logger = new Tests\Helpers\TestLogger();
    $di['logger'] = $logger;

    $serviceMock->setDi($di);
    $result = $serviceMock->doBatchPayWithCredits([]);
    expect($result)->toBeBool()->toBeTrue()
        // Failures are recorded per invoice instead of swallowed, and the
        // summary reports the outcome counts.
        ->and($logger->calls)->toContain([
            'method' => 'warning',
            'params' => ['Failed to cover invoice #{id} with client credits: {message}', ['id' => 2, 'message' => 'balance lock timeout']],
        ])
        ->and($logger->calls)->toContain([
            'method' => 'info',
            'params' => ['Covered {covered} of {total} unpaid invoices with client credits ({skipped} skipped, {failed} failed).', ['covered' => 1, 'total' => 3, 'skipped' => 1, 'failed' => 1]],
        ]);
});

test('pays invoice with credits', function (): void {
    $service = new Service();
    $invoiceModel = createEntity(Invoice::class);
    setEntityId($invoiceModel, 1);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('tryPayWithCredits')
        ->once()
        ->with($invoiceModel)
        ->andReturn(true);

    $logger = new Tests\Helpers\TestLogger();
    $di = container();
    $di['logger'] = $logger;

    $serviceMock->setDi($di);
    $result = $serviceMock->payInvoiceWithCredits($invoiceModel);
    expect($result)->toBeTrue()
        ->and($logger->calls)->toContain([
            'method' => 'info',
            'params' => ['Covered invoice #{id} with client credits.', ['id' => 1]],
        ]);
});

test('pay with credits reports failure instead of claiming success', function (): void {
    $service = new Service();
    $invoiceModel = createEntity(Invoice::class);
    setEntityId($invoiceModel, 1);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('tryPayWithCredits')
        ->once()
        ->with($invoiceModel)
        ->andReturn(false);

    $logger = new Tests\Helpers\TestLogger();
    $di = container();
    $di['logger'] = $logger;

    $serviceMock->setDi($di);
    $result = $serviceMock->payInvoiceWithCredits($invoiceModel);
    expect($result)->toBeFalse()
        ->and($logger->calls)->toContain([
            'method' => 'warning',
            'params' => ['Could not cover invoice #{id} with client credits: insufficient balance, or the invoice is unissued, already paid, or awaiting order deletion recovery.', ['id' => 1]],
        ]);
});

test('returns existing invoice when generating for order with unpaid invoice', function (): void {
    $service = new Service();
    $clientOrder = createEntity(Order::class, ['unpaidInvoiceId' => 2]);

    $invoiceModel = createEntity(Invoice::class);

    $invoiceModel->status = Invoice::STATUS_UNPAID;

    $di = container();
    $di['em']->shouldReceive('contains')->byDefault()->with(Mockery::type(Order::class))->andReturn(true);
    $invoiceRepo = $di['em']->getRepository(Invoice::class);
    $invoiceRepo->shouldReceive('find')
        ->with(2)
        ->andReturn($invoiceModel);

    $service->setDi($di);
    $result = $service->generateForOrder($clientOrder);
    expect($result)->toBeInstanceOf(Invoice::class);
});

test('clears stale paid invoice reference when generating for order', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('setInvoiceDefaults')
        ->once();

    $clientOrder = createEntity(Order::class, [
        'client_id' => 1,
        'unpaidInvoiceId' => 2,
        'price' => 10,
        'quantity' => 1,
    ]);

    $paidInvoice = createEntity(Invoice::class);

    $paidInvoice->status = Invoice::STATUS_PAID;

    $newInvoice = createEntity(Invoice::class);

    $orderServiceMock = Mockery::mock(OrderService::class);
    $orderServiceMock->shouldReceive('unsetUnpaidInvoice')
        ->with($clientOrder)
        ->once();

    $invoiceItemServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $invoiceItemServiceMock->shouldReceive('generateFromOrder')
        ->with(Mockery::type(Invoice::class), $clientOrder, InvoiceItem::TASK_RENEW, 10, Mockery::type('array'), true)
        ->once();

    $di = container();
    $di['em']->shouldReceive('contains')->byDefault()->with(Mockery::type(Order::class))->andReturn(true);
    $invoiceRepo = $di['em']->getRepository(Invoice::class);
    $invoiceRepo->shouldReceive('find')
        ->with(2)
        ->andReturn($paidInvoice);
    $di['em']->shouldReceive('persist')->atLeast()->once();
    $di['em']->shouldReceive('flush')->atLeast()->once();
    $di['mod_service'] = $di->protect(function (string $module, ?string $submodule = null) use ($orderServiceMock, $invoiceItemServiceMock): Mockery\MockInterface {
        if ($module === 'Order') {
            return $orderServiceMock;
        }

        if ($module === 'Invoice' && $submodule === 'InvoiceItem') {
            return $invoiceItemServiceMock;
        }

        throw new RuntimeException(sprintf('Unexpected mod_service request: module "%s", submodule "%s"', $module, (string) $submodule));
    });

    $serviceMock->setDi($di);

    $result = $serviceMock->generateForOrder($clientOrder);

    expect($result)->toBeInstanceOf(Invoice::class);
});

test('generates invoice for order', function (): void {
    $service = new Service();
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('setInvoiceDefaults')
        ->once();

    $orderModel = createEntity(Order::class, ['client_id' => 1, 'price' => 10, 'promoRecurring' => true]);

    $invoiceModel = createEntity(Invoice::class);

    $invoiceItemServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $invoiceItemServiceMock->shouldReceive('generateFromOrder')
        ->atLeast()->once();

    $di = container();
    $di['em']->shouldReceive('contains')->byDefault()->with(Mockery::type(Order::class))->andReturn(true);
    $di['em']->shouldReceive('persist')->atLeast()->once();
    $di['em']->shouldReceive('flush')->atLeast()->once();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $invoiceItemServiceMock);

    $serviceMock->setDi($di);
    $result = $serviceMock->generateForOrder($orderModel);
    expect($result)->toBeInstanceOf(Invoice::class);
});

test('generates invoice for active order using the order price, not the product price', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('setInvoiceDefaults')
        ->once();

    $orderModel = createEntity(Order::class, [
        'client_id' => 1,
        'status' => Order::STATUS_ACTIVE,
        'productId' => 5,
        'currency' => 'USD',
        'price' => 25,
        'quantity' => 1,
    ]);

    $invoiceModel = createEntity(Invoice::class);

    $product = Mockery::mock(Product::class)->makePartial();
    $product->shouldReceive('getType')->andReturn('hosting');

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('findProductById')
        ->with(5)
        ->once()
        ->andReturn($product);
    $productService->shouldReceive('getProductRenewalLineConfig')
        ->never();

    $invoiceItemServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $invoiceItemServiceMock->shouldReceive('generateFromOrder')
        ->with(Mockery::type(Invoice::class), $orderModel, InvoiceItem::TASK_RENEW, 25, Mockery::on(fn ($line): bool => $line['price'] == 25 && $line['quantity'] === 1), true)
        ->once();

    $di = container();
    $di['em']->shouldReceive('contains')->byDefault()->with(Mockery::type(Order::class))->andReturn(true);
    $di['em']->shouldReceive('persist')->atLeast()->once();
    $di['em']->shouldReceive('flush')->atLeast()->once();
    $di['mod_service'] = $di->protect(function (string $module) use ($productService, $invoiceItemServiceMock): Mockery\MockInterface {
        if ($module === 'Product') {
            return $productService;
        }

        return $invoiceItemServiceMock;
    });

    $serviceMock->setDi($di);
    $result = $serviceMock->generateForOrder($orderModel);
    expect($result)->toBeInstanceOf(Invoice::class);
});

test('generates domain renewal invoice with renewal title containing the domain', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('setInvoiceDefaults')
        ->once();

    $orderConfig = ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com'];
    $orderModel = createEntity(Order::class, [
        'client_id' => 1,
        'status' => Order::STATUS_ACTIVE,
        'productId' => 5,
        'currency' => 'USD',
        'price' => 25,
        'quantity' => 1,
        'title' => 'Domain registration (example.com)',
        'config' => $orderConfig,
    ]);

    $product = Mockery::mock(Product::class)->makePartial();
    $product->shouldReceive('getType')->andReturn(ProductService::DOMAIN);

    $domainService = Mockery::mock(Box\Mod\Servicedomain\Service::class);
    $domainService->shouldReceive('getRenewalTitle')
        ->with($orderConfig)
        ->once()
        ->andReturn('Domain renewal (example.com)');

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('hasFreeDomainRenewal')->byDefault()->andReturnFalse();
    $productService->shouldReceive('findProductById')
        ->with(5)
        ->once()
        ->andReturn($product);
    $productService->shouldReceive('getDomainRenewalConfig')
        ->with($orderModel)
        ->once()
        ->andReturn($orderConfig);
    $productService->shouldReceive('getProductRenewalLineConfig')
        ->with($product, $orderConfig)
        ->once()
        ->andReturn(['price' => 12.0, 'quantity' => 1]);
    $productService->shouldReceive('getProductModuleService')
        ->with($product)
        ->once()
        ->andReturn($domainService);
    $productService->shouldReceive('hasFreeDomainRenewal')
        ->once()
        ->andReturn(false);
    $productService->shouldReceive('isFreeDomainRenewalOffered')->once()->andReturn(false);

    $currencyServiceMock = Mockery::mock(CurrencyService::class);
    $currencyRepository = Mockery::mock(CurrencyRepository::class);
    $currencyRepository->shouldReceive('getRateByCode')->with('USD')->andReturn(1.0);
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->andReturn($currencyRepository);

    $invoiceItemServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $invoiceItemServiceMock->shouldReceive('generateFromOrder')
        ->with(Mockery::type(Invoice::class), $orderModel, InvoiceItem::TASK_RENEW, 12.0, Mockery::on(fn ($line): bool => ($line['title'] ?? null) === 'Domain renewal (example.com)'), true)
        ->once();

    $di = container();
    $di['em']->shouldReceive('contains')->byDefault()->with(Mockery::type(Order::class))->andReturn(true);
    $di['em']->shouldReceive('persist')->atLeast()->once();
    $di['em']->shouldReceive('flush')->atLeast()->once();
    $di['mod_service'] = $di->protect(function (string $module, ?string $sub = null) use ($productService, $currencyServiceMock, $invoiceItemServiceMock): Mockery\MockInterface {
        if ($module === 'Product') {
            return $productService;
        }

        if ($module === 'Currency') {
            return $currencyServiceMock;
        }

        return $invoiceItemServiceMock;
    });

    $serviceMock->setDi($di);
    $result = $serviceMock->generateForOrder($orderModel);
    expect($result)->toBeInstanceOf(Invoice::class);
});

test('bills a domain renewal for the order period, not the period in its config', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('setInvoiceDefaults')
        ->once();

    $orderConfig = ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com', 'period' => '1Y'];
    $orderModel = createEntity(Order::class, [
        'client_id' => 1,
        'status' => Order::STATUS_ACTIVE,
        'productId' => 5,
        'currency' => 'USD',
        'price' => 25,
        'quantity' => 1,
        'period' => '2Y',
        'title' => 'Domain registration (example.com)',
        'config' => $orderConfig,
    ]);

    $product = Mockery::mock(Product::class)->makePartial();
    $product->shouldReceive('getType')->andReturn(ProductService::DOMAIN);

    $domainService = Mockery::mock(Box\Mod\Servicedomain\Service::class);
    $domainService->shouldReceive('getRenewalTitle')
        ->with(Mockery::type('array'))
        ->once()
        ->andReturn('Domain renewal (example.com)');

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('hasFreeDomainRenewal')->byDefault()->andReturnFalse();
    $productService->shouldReceive('findProductById')
        ->with(5)
        ->once()
        ->andReturn($product);
    $renewalConfig = ['period' => '2Y'] + $orderConfig;
    $productService->shouldReceive('getDomainRenewalConfig')
        ->with($orderModel)
        ->once()
        ->andReturn($renewalConfig);
    $productService->shouldReceive('getProductRenewalLineConfig')
        ->with($product, $renewalConfig)
        ->once()
        ->andReturn(['price' => 12.0, 'quantity' => 2]);
    $productService->shouldReceive('getProductModuleService')
        ->with($product)
        ->once()
        ->andReturn($domainService);
    $productService->shouldReceive('hasFreeDomainRenewal')
        ->once()
        ->andReturn(false);
    $productService->shouldReceive('isFreeDomainRenewalOffered')->once()->andReturn(false);

    $currencyServiceMock = Mockery::mock(CurrencyService::class);
    $currencyRepository = Mockery::mock(CurrencyRepository::class);
    $currencyRepository->shouldReceive('getRateByCode')->with('USD')->andReturn(1.0);
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->andReturn($currencyRepository);

    $invoiceItemServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $invoiceItemServiceMock->shouldReceive('generateFromOrder')
        ->with(Mockery::type(Invoice::class), $orderModel, InvoiceItem::TASK_RENEW, 12.0, Mockery::on(fn ($line): bool => ($line['quantity'] ?? null) === 2), true)
        ->once();

    $di = container();
    $di['em']->shouldReceive('contains')->byDefault()->with(Mockery::type(Order::class))->andReturn(true);
    $di['em']->shouldReceive('persist')->atLeast()->once();
    $di['em']->shouldReceive('flush')->atLeast()->once();
    $di['mod_service'] = $di->protect(function (string $module, ?string $sub = null) use ($productService, $currencyServiceMock, $invoiceItemServiceMock): Mockery\MockInterface {
        if ($module === 'Product') {
            return $productService;
        }

        if ($module === 'Currency') {
            return $currencyServiceMock;
        }

        return $invoiceItemServiceMock;
    });

    $serviceMock->setDi($di);
    $result = $serviceMock->generateForOrder($orderModel);
    expect($result)->toBeInstanceOf(Invoice::class);
});

test('generates invoice for zero amount order', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('setInvoiceDefaults')
        ->once();

    $orderModel = createEntity(Order::class, [
        'client_id' => 1,
        'price' => 0,
        'quantity' => 1,
        'currency' => 'USD',
    ]);

    $invoiceModel = createEntity(Invoice::class);

    $invoiceItemServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $invoiceItemServiceMock->shouldReceive('generateFromOrder')
        ->atLeast()->once();

    $di = container();
    $di['em']->shouldReceive('contains')->byDefault()->with(Mockery::type(Order::class))->andReturn(true);
    $di['em']->shouldReceive('persist')->atLeast()->once();
    $di['em']->shouldReceive('flush')->atLeast()->once();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $invoiceItemServiceMock);

    $serviceMock->setDi($di);
    $result = $serviceMock->generateForOrder($orderModel);
    expect($result)->toBeInstanceOf(Invoice::class);
});

test('throws exception when generating invoice for negative amount order', function (): void {
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('resetEntityManager')->once();
    $clientOrder = createEntity(Order::class, ['price' => -1, 'quantity' => 1]);
    $di = container();
    $di['em']->shouldReceive('contains')->with($clientOrder)->andReturn(true);
    $service->setDi($di);

    expect(fn (): Invoice => $service->generateForOrder($clientOrder))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class, 'Invoices are not generated for negative amount orders.');
});

test('renewal generation requests deferred email only from cron', function (bool $isCron): void {
    $order = createEntity(Order::class, ['id' => 1, 'client_id' => 7]);
    $invoiceModel = createEntity(Invoice::class);
    $subscriptionService = Mockery::mock(ServiceSubscription::class);

    $orderService = Mockery::mock(OrderService::class);
    $orderService->shouldReceive('getSoonExpiringActiveOrders')->atLeast()->once()->andReturn([['id' => 1]]);

    $orderRepoMock = Mockery::mock(OrderRepository::class);
    $orderRepoMock->shouldReceive('findBy')->atLeast()->once()->andReturn([$order]);
    $orderRepoMock->shouldReceive('find')->andReturn($order);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('shouldMergeRenewalsForOrder')->once()->with($order)->andReturn(false);
    $serviceMock->shouldReceive('generateForOrder')->once()->with($order, null, true, false, Mockery::type('string'))->andReturn($invoiceModel);
    $serviceMock->shouldReceive('issueInvoice')->once()->with($invoiceModel, Mockery::on(
        fn (array $data): bool => $data['defer_renewal_notification'] === $isCron
            && !array_key_exists('issue_notification_not_before', $data)
    ))->andReturnTrue();
    $serviceMock->shouldNotReceive('getRenewalInvoiceNotificationNotBefore');

    $di = container();
    $di['is_cron'] = $isCron;
    $di['em']->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $di['mod_service'] = $di->protect(fn ($name, $sub = '') => match ([$name, $sub]) {
        ['Order', ''] => $orderService,
        ['Invoice', 'Subscription'] => $subscriptionService,
        default => throw new RuntimeException("Unexpected service: {$name}/{$sub}"),
    });
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    expect($serviceMock->generateInvoicesForExpiringOrders())->toBeTrue();
})->with([
    'cron' => [true],
    'non-cron' => [false],
]);

test('renewal draft retries defer only the created email before send time', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 5]);

    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('fetchFirstColumn')->once()->andReturn([5]);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('find')->once()->with(5)->andReturn($invoice);
    $orderService = Mockery::mock(OrderService::class);
    $orderService->shouldReceive('getSoonExpiringActiveOrders')->once()->andReturn([]);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('issueInvoice')->once()->with($invoice, Mockery::on(
        fn (array $data): bool => $data['defer_renewal_notification'] === true
            && !array_key_exists('issue_notification_not_before', $data)
    ))->andReturnTrue();
    $serviceMock->shouldNotReceive('getRenewalInvoiceNotificationNotBefore');

    $di = container();
    $di['is_cron'] = true;
    $di['em']->shouldReceive('getConnection')->andReturn($connection);
    $di['em']->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $di['mod_service'] = $di->protect(fn ($name) => match ($name) {
        'Order' => $orderService,
        default => throw new RuntimeException("Unexpected service: {$name}"),
    });
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    expect($serviceMock->generateInvoicesForExpiringOrders())->toBeTrue();
});

test('returns true when no expiring orders found', function (): void {
    $service = new Service();
    $orderService = Mockery::mock(OrderService::class);
    $orderService->shouldReceive('getSoonExpiringActiveOrders')
        ->atLeast()->once()
        ->andReturn([]);

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderService);

    $service->setDi($di);
    $result = $service->generateInvoicesForExpiringOrders();
    expect($result)->toBeBool()->toBeTrue();
});

test('batch activation continues past an item failure while the manager stays open', function (): void {
    $service = new Service();
    $first = createEntity(InvoiceItem::class, []);
    $second = createEntity(InvoiceItem::class, []);

    $itemInvoiceServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $itemInvoiceServiceMock->shouldReceive('getAllNotExecutePaidItems')
        ->atLeast()->once()
        ->andReturn([['id' => 1], ['id' => 2]]);
    $itemInvoiceServiceMock->shouldReceive('executeTask')
        ->once()
        ->with($first)
        ->andThrow(new Exception('first item failed'));
    $itemInvoiceServiceMock->shouldReceive('executeTask')
        ->once()
        ->with($second);

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('find')
        ->twice()
        ->andReturn($first, $second);

    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getDatabasePlatform')
        ->andReturn(Mockery::mock(Doctrine\DBAL\Platforms\MySQLPlatform::class));
    $connection->shouldReceive('transactional')
        ->twice()
        ->andReturnUsing(fn (callable $func) => $func($connection));
    $connection->shouldReceive('fetchOne')
        ->twice()
        ->andReturn(InvoiceItem::STATUS_PENDING_SETUP);
    $em->shouldReceive('getConnection')->andReturn($connection);
    // The manager stays open: the failure is isolated with a clear and the
    // batch continues instead of breaking.
    $em->shouldReceive('isOpen')->once()->andReturn(true);
    $em->shouldReceive('clear')->once();

    $logger = new Tests\Helpers\TestLogger();

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $itemInvoiceServiceMock);
    $di['logger'] = $logger;

    $service->setDi($di);
    expect($service->doBatchPaidInvoiceActivation())->toBeTrue()
        ->and($logger->calls)->toContain([
            'method' => 'error',
            'params' => ['first item failed'],
        ]);
});

test('generates invoices for expiring orders', function (): void {
    $service = new Service();
    $clientOrder = createEntity(Order::class);

    $invoiceModel = createEntity(Invoice::class);

    $newId = 4;
    $invoiceModel->id = $newId;

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('issueInvoice')
        ->once();
    $serviceMock->shouldReceive('generateForOrder')
        ->once()
        ->andReturn($invoiceModel);

    $orderService = Mockery::mock(OrderService::class);
    $orderService->shouldReceive('getSoonExpiringActiveOrders')
        ->atLeast()->once()
        ->andReturn([['id' => 1]]);

    $orderRepoMock = Mockery::mock(OrderRepository::class);
    $orderRepoMock->shouldReceive('findBy')
        ->atLeast()->once()
        ->andReturn([$clientOrder]);
    $orderRepoMock->shouldReceive('find')->andReturnUsing(fn ($id) => array_values(array_filter([$clientOrder], fn (Order $order): bool => $order->getId() === $id))[0] ?? null);

    $di = container();
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('find')->andReturn($invoiceModel);
    $di['em']->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $di['em']->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderService);
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    $result = $serviceMock->generateInvoicesForExpiringOrders();
    expect($result)->toBeBool()->toBeTrue();
});

function mergeRenewalCheckService(array $metaPairs, ?object $client, mixed $global): Service
{
    $metaRepo = Mockery::mock(OrderMetaRepository::class);
    $metaRepo->shouldReceive('getPairsForOrder')->andReturn($metaPairs);

    $orderService = Mockery::mock(OrderService::class);
    $orderService->shouldReceive('getOrderMetaRepository')->andReturn($metaRepo);

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_merge_renewals', false)->andReturn($global);

    $clientRepo = Mockery::mock(ClientRepository::class);
    $clientRepo->shouldReceive('find')->andReturn($client);

    $di = container();
    $di['em']->shouldReceive('getRepository')->with(Client::class)->andReturn($clientRepo);
    $di['mod_service'] = $di->protect(fn ($name) => match ($name) {
        'Order' => $orderService,
        'system' => $systemService,
        default => throw new RuntimeException("Unexpected service: {$name}"),
    });

    $service = new Service();
    $service->setDi($di);

    return $service;
}

test('per-order merge override wins over the client preference and the global setting', function (): void {
    $forcedOn = mergeRenewalCheckService(
        [OrderService::META_MERGE_RENEWALS => '1'],
        createEntity(Client::class, ['merge_renewals' => false]),
        false
    );
    $forcedOff = mergeRenewalCheckService(
        [OrderService::META_MERGE_RENEWALS => '0'],
        createEntity(Client::class, ['merge_renewals' => true]),
        true
    );

    expect($forcedOn->shouldMergeRenewalsForOrder(createEntity(Order::class, ['id' => 1, 'client_id' => 2])))->toBeTrue()
        ->and($forcedOff->shouldMergeRenewalsForOrder(createEntity(Order::class, ['id' => 3, 'client_id' => 4])))->toBeFalse();
});

test('client merge preference wins over the global setting', function (): void {
    $clientOn = mergeRenewalCheckService([], createEntity(Client::class, ['merge_renewals' => true]), false);
    $clientOff = mergeRenewalCheckService([], createEntity(Client::class, ['merge_renewals' => false]), true);

    expect($clientOn->shouldMergeRenewalsForOrder(createEntity(Order::class, ['id' => 1, 'client_id' => 2])))->toBeTrue()
        ->and($clientOff->shouldMergeRenewalsForOrder(createEntity(Order::class, ['id' => 3, 'client_id' => 4])))->toBeFalse();
});

test('global merge setting applies when neither the order nor the client overrides', function (): void {
    $globalOn = mergeRenewalCheckService([], createEntity(Client::class), '1');
    $globalOff = mergeRenewalCheckService([], createEntity(Client::class), false);
    $missingClient = mergeRenewalCheckService([], null, true);

    expect($globalOn->shouldMergeRenewalsForOrder(createEntity(Order::class, ['id' => 1, 'client_id' => 2])))->toBeTrue()
        ->and($globalOff->shouldMergeRenewalsForOrder(createEntity(Order::class, ['id' => 3, 'client_id' => 4])))->toBeFalse()
        ->and($missingClient->shouldMergeRenewalsForOrder(createEntity(Order::class, ['id' => 5, 'client_id' => 6])))->toBeTrue();
});

test('renewal batch merges mergeable orders sharing a bucket into one invoice', function (): void {
    $first = createEntity(Order::class, ['id' => 1, 'client_id' => 7, 'currency' => 'USD', 'period' => '1M', 'expires_at' => '2026-10-01 00:00:00']);
    $second = createEntity(Order::class, ['id' => 2, 'client_id' => 7, 'currency' => 'USD', 'period' => '1M', 'expires_at' => '2026-10-01 00:00:00']);
    $invoiceModel = createEntity(Invoice::class);

    $subscriptionService = Mockery::mock(ServiceSubscription::class);
    $subscriptionService->shouldReceive('hasUncanceledSubscriptionForOrder')->twice()->andReturn(false);

    $orderService = Mockery::mock(OrderService::class);
    $orderService->shouldReceive('getSoonExpiringActiveOrders')->atLeast()->once()->andReturn([['id' => 1], ['id' => 2]]);

    $orderRepoMock = Mockery::mock(OrderRepository::class);
    $orderRepoMock->shouldReceive('findBy')->atLeast()->once()->andReturn([$first, $second]);
    $orderRepoMock->shouldReceive('find')->andReturnUsing(fn ($id) => array_values(array_filter([$first, $second], fn (Order $order): bool => $order->getId() === $id))[0] ?? null);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('shouldMergeRenewalsForOrder')->twice()->andReturn(true);
    $serviceMock->shouldReceive('generateMergedInvoiceForOrders')->once()->with([$first, $second], true, Mockery::type('string'))->andReturn($invoiceModel);
    $serviceMock->shouldReceive('issueInvoice')->once();
    $serviceMock->shouldNotReceive('generateForOrder');

    $di = container();
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('find')->andReturn($invoiceModel);
    $di['em']->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $di['em']->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $di['mod_service'] = $di->protect(fn ($name, $sub = '') => match ([$name, $sub]) {
        ['Order', ''] => $orderService,
        ['Invoice', 'Subscription'] => $subscriptionService,
        default => throw new RuntimeException("Unexpected service: {$name}/{$sub}"),
    });
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    expect($serviceMock->generateInvoicesForExpiringOrders())->toBeTrue();
});

test('renewal batch keeps subscription-backed orders on the single-invoice path', function (): void {
    $order = createEntity(Order::class, ['id' => 1, 'client_id' => 7]);
    $invoiceModel = createEntity(Invoice::class);

    $subscriptionService = Mockery::mock(ServiceSubscription::class);
    $subscriptionService->shouldReceive('hasUncanceledSubscriptionForOrder')->once()->with($order)->andReturn(true);

    $orderService = Mockery::mock(OrderService::class);
    $orderService->shouldReceive('getSoonExpiringActiveOrders')->atLeast()->once()->andReturn([['id' => 1]]);

    $orderRepoMock = Mockery::mock(OrderRepository::class);
    $orderRepoMock->shouldReceive('findBy')->atLeast()->once()->andReturn([$order]);
    $orderRepoMock->shouldReceive('find')->andReturnUsing(fn ($id) => array_values(array_filter([$order], fn (Order $order): bool => $order->getId() === $id))[0] ?? null);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('shouldMergeRenewalsForOrder')->once()->with($order)->andReturn(true);
    $serviceMock->shouldReceive('generateForOrder')->once()->with($order, null, true, false, Mockery::type('string'))->andReturn($invoiceModel);
    $serviceMock->shouldReceive('issueInvoice')->once();
    $serviceMock->shouldNotReceive('generateMergedInvoiceForOrders');

    $di = container();
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('find')->andReturn($invoiceModel);
    $di['em']->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $di['em']->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $di['mod_service'] = $di->protect(fn ($name, $sub = '') => match ([$name, $sub]) {
        ['Order', ''] => $orderService,
        ['Invoice', 'Subscription'] => $subscriptionService,
        default => throw new RuntimeException("Unexpected service: {$name}/{$sub}"),
    });
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    expect($serviceMock->generateInvoicesForExpiringOrders())->toBeTrue();
});

test('renewal batch invoices different billing periods separately', function (): void {
    $monthly = createEntity(Order::class, ['id' => 1, 'client_id' => 7, 'currency' => 'USD', 'period' => '1M', 'expires_at' => '2026-10-01 00:00:00']);
    $yearly = createEntity(Order::class, ['id' => 2, 'client_id' => 7, 'currency' => 'USD', 'period' => '1Y', 'expires_at' => '2026-10-01 00:00:00']);
    $invoiceModel = createEntity(Invoice::class);

    $subscriptionService = Mockery::mock(ServiceSubscription::class);
    $subscriptionService->shouldReceive('hasUncanceledSubscriptionForOrder')->twice()->andReturn(false);

    $orderService = Mockery::mock(OrderService::class);
    $orderService->shouldReceive('getSoonExpiringActiveOrders')->atLeast()->once()->andReturn([['id' => 1], ['id' => 2]]);

    $orderRepoMock = Mockery::mock(OrderRepository::class);
    $orderRepoMock->shouldReceive('findBy')->atLeast()->once()->andReturn([$monthly, $yearly]);
    $orderRepoMock->shouldReceive('find')->andReturnUsing(fn ($id) => array_values(array_filter([$monthly, $yearly], fn (Order $order): bool => $order->getId() === $id))[0] ?? null);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('shouldMergeRenewalsForOrder')->twice()->andReturn(true);
    $serviceMock->shouldReceive('generateForOrder')->twice()->andReturn($invoiceModel);
    $serviceMock->shouldReceive('issueInvoice')->twice();
    $serviceMock->shouldNotReceive('generateMergedInvoiceForOrders');

    $di = container();
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('find')->andReturn($invoiceModel);
    $di['em']->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $di['em']->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $di['mod_service'] = $di->protect(fn ($name, $sub = '') => match ([$name, $sub]) {
        ['Order', ''] => $orderService,
        ['Invoice', 'Subscription'] => $subscriptionService,
        default => throw new RuntimeException("Unexpected service: {$name}/{$sub}"),
    });
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    expect($serviceMock->generateInvoicesForExpiringOrders())->toBeTrue();
});

test('renewal batch retries each order singly when merged generation fails', function (): void {
    $first = createEntity(Order::class, ['id' => 1, 'client_id' => 7]);
    $second = createEntity(Order::class, ['id' => 2, 'client_id' => 7]);
    $invoiceModel = createEntity(Invoice::class);

    $subscriptionService = Mockery::mock(ServiceSubscription::class);
    $subscriptionService->shouldReceive('hasUncanceledSubscriptionForOrder')->twice()->andReturn(false);

    $orderService = Mockery::mock(OrderService::class);
    $orderService->shouldReceive('getSoonExpiringActiveOrders')->atLeast()->once()->andReturn([['id' => 1], ['id' => 2]]);

    $orderRepoMock = Mockery::mock(OrderRepository::class);
    $orderRepoMock->shouldReceive('findBy')->atLeast()->once()->andReturn([$first, $second]);
    $orderRepoMock->shouldReceive('find')->andReturnUsing(fn ($id) => array_values(array_filter([$first, $second], fn (Order $order): bool => $order->getId() === $id))[0] ?? null);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('shouldMergeRenewalsForOrder')->twice()->andReturn(true);
    $serviceMock->shouldReceive('generateMergedInvoiceForOrders')->once()->with([$first, $second], true, Mockery::type('string'))->andThrow(new Exception('second order has no rate'));
    $serviceMock->shouldReceive('generateForOrder')->twice()->andReturn($invoiceModel);
    $serviceMock->shouldReceive('issueInvoice')->twice();

    $di = container();
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('find')->andReturn($invoiceModel);
    $di['em']->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $di['em']->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $di['em']->shouldReceive('isOpen')->andReturn(true);
    $di['mod_service'] = $di->protect(fn ($name, $sub = '') => match ([$name, $sub]) {
        ['Order', ''] => $orderService,
        ['Invoice', 'Subscription'] => $subscriptionService,
        default => throw new RuntimeException("Unexpected service: {$name}/{$sub}"),
    });
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    expect($serviceMock->generateInvoicesForExpiringOrders())->toBeTrue();
});

test('renewal batch resets the manager and stops when merged generation closes it', function (): void {
    $first = createEntity(Order::class, ['id' => 1, 'client_id' => 7]);
    $second = createEntity(Order::class, ['id' => 2, 'client_id' => 7]);

    $subscriptionService = Mockery::mock(ServiceSubscription::class);
    $subscriptionService->shouldReceive('hasUncanceledSubscriptionForOrder')->twice()->andReturn(false);

    $orderService = Mockery::mock(OrderService::class);
    $orderService->shouldReceive('getSoonExpiringActiveOrders')->atLeast()->once()->andReturn([['id' => 1], ['id' => 2]]);

    $orderRepoMock = Mockery::mock(OrderRepository::class);
    $orderRepoMock->shouldReceive('findBy')->atLeast()->once()->andReturn([$first, $second]);
    $orderRepoMock->shouldReceive('find')->andReturnUsing(fn ($id) => array_values(array_filter([$first, $second], fn (Order $order): bool => $order->getId() === $id))[0] ?? null);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('shouldMergeRenewalsForOrder')->twice()->andReturn(true);
    $serviceMock->shouldReceive('generateMergedInvoiceForOrders')->once()->with([$first, $second], true, Mockery::type('string'))->andThrow(new Exception('flush failed'));
    $serviceMock->shouldReceive('resetEntityManager')->once();
    $serviceMock->shouldNotReceive('generateForOrder', 'issueInvoice');

    $di = container();
    $di['em']->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $di['em']->shouldReceive('isOpen')->andReturn(false);
    $di['mod_service'] = $di->protect(fn ($name, $sub = '') => match ([$name, $sub]) {
        ['Order', ''] => $orderService,
        ['Invoice', 'Subscription'] => $subscriptionService,
        default => throw new RuntimeException("Unexpected service: {$name}/{$sub}"),
    });
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    expect($serviceMock->generateInvoicesForExpiringOrders())->toBeTrue();
});

test('renewal batch does not regenerate when issuance fails', function (): void {
    $first = createEntity(Order::class, ['id' => 1, 'client_id' => 7]);
    $second = createEntity(Order::class, ['id' => 2, 'client_id' => 7]);
    $invoiceModel = createEntity(Invoice::class);

    $subscriptionService = Mockery::mock(ServiceSubscription::class);
    $subscriptionService->shouldReceive('hasUncanceledSubscriptionForOrder')->twice()->andReturn(false);

    $orderService = Mockery::mock(OrderService::class);
    $orderService->shouldReceive('getSoonExpiringActiveOrders')->atLeast()->once()->andReturn([['id' => 1], ['id' => 2]]);

    $orderRepoMock = Mockery::mock(OrderRepository::class);
    $orderRepoMock->shouldReceive('findBy')->atLeast()->once()->andReturn([$first, $second]);
    $orderRepoMock->shouldReceive('find')->andReturnUsing(fn ($id) => array_values(array_filter([$first, $second], fn (Order $order): bool => $order->getId() === $id))[0] ?? null);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('shouldMergeRenewalsForOrder')->twice()->andReturn(true);
    $serviceMock->shouldReceive('generateMergedInvoiceForOrders')->once()->with([$first, $second], true, Mockery::type('string'))->andReturn($invoiceModel);
    $serviceMock->shouldReceive('issueInvoice')->once()->andThrow(new Exception('gateway credits failed'));
    $serviceMock->shouldNotReceive('generateForOrder');

    $di = container();
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('find')->andReturn($invoiceModel);
    $di['em']->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $di['em']->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $di['mod_service'] = $di->protect(fn ($name, $sub = '') => match ([$name, $sub]) {
        ['Order', ''] => $orderService,
        ['Invoice', 'Subscription'] => $subscriptionService,
        default => throw new RuntimeException("Unexpected service: {$name}/{$sub}"),
    });
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    expect($serviceMock->generateInvoicesForExpiringOrders())->toBeTrue();
});

test('renewal batch falls back to the single-invoice path when the merge check fails', function (): void {
    $order = createEntity(Order::class, ['id' => 1, 'client_id' => 7]);
    $invoiceModel = createEntity(Invoice::class);

    $orderService = Mockery::mock(OrderService::class);
    $orderService->shouldReceive('getSoonExpiringActiveOrders')->atLeast()->once()->andReturn([['id' => 1]]);

    $orderRepoMock = Mockery::mock(OrderRepository::class);
    $orderRepoMock->shouldReceive('findBy')->atLeast()->once()->andReturn([$order]);
    $orderRepoMock->shouldReceive('find')->andReturnUsing(fn ($id) => array_values(array_filter([$order], fn (Order $order): bool => $order->getId() === $id))[0] ?? null);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('shouldMergeRenewalsForOrder')->once()->andThrow(new Exception('meta store unavailable'));
    $serviceMock->shouldReceive('generateForOrder')->once()->with($order, null, true, false, Mockery::type('string'))->andReturn($invoiceModel);
    $serviceMock->shouldReceive('issueInvoice')->once();
    $serviceMock->shouldNotReceive('generateMergedInvoiceForOrders');

    $di = container();
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('find')->andReturn($invoiceModel);
    $di['em']->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $di['em']->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderService);
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    expect($serviceMock->generateInvoicesForExpiringOrders())->toBeTrue();
});

test('merged renewal invoice carries exactly one line per order and falls due with the latest expiry', function (): void {
    $first = createEntity(Order::class, [
        'id' => 1, 'client_id' => 7, 'currency' => 'USD', 'period' => '1M',
        'price' => '10.00', 'quantity' => 1, 'expires_at' => '2026-10-01 00:00:00',
    ]);
    $second = createEntity(Order::class, [
        'id' => 2, 'client_id' => 7, 'currency' => 'USD', 'period' => '1M',
        'price' => '20.00', 'quantity' => 1, 'expires_at' => '2026-10-05 00:00:00',
    ]);
    $client = createEntity(Client::class);
    setEntityId($client, 7);

    $clientRepo = Mockery::mock(ClientRepository::class);
    $clientRepo->shouldReceive('find')->with(7)->andReturn($client);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(Client::class)->andReturn($clientRepo);
    $em->shouldReceive('persist');
    $em->shouldReceive('flush');
    $em->shouldReceive('wrapInTransaction')->once()->andReturnUsing(static fn (callable $run): mixed => $run());

    $lineCalls = [];
    $invoiceItemService = Mockery::mock(ServiceInvoiceItem::class);
    $invoiceItemService->shouldReceive('generateFromOrder')
        ->twice()
        ->andReturnUsing(function (Invoice $proforma, Order $order) use (&$lineCalls): void {
            // Each order contributes exactly one line to the shared draft:
            // the #1969 duplication shape would call twice for one order.
            $lineCalls[] = [(int) $order->getId(), $proforma];
        });

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('setInvoiceDefaults')->once();
    $serviceMock->shouldReceive('recordJournalEvent')->once();

    $em->shouldReceive('getConnection')->andReturn(container()['em']->getConnection());
    $di = container();
    $em->shouldReceive('contains')->with(Mockery::type(Order::class))->andReturn(true);
    $em->shouldReceive('refresh')->with(Mockery::type(Order::class));
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn ($name, $sub = '') => match ([$name, $sub]) {
        ['Invoice', 'InvoiceItem'] => $invoiceItemService,
        default => throw new RuntimeException("Unexpected service: {$name}/{$sub}"),
    });
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    $invoice = $serviceMock->generateMergedInvoiceForOrders([$first, $second]);

    expect($lineCalls)->toHaveCount(2)
        ->and(array_map(fn (array $call): int => $call[0], $lineCalls))->toBe([1, 2])
        ->and($lineCalls[0][1])->toBe($lineCalls[1][1])
        ->and($lineCalls[0][1])->toBe($invoice)
        ->and($invoice->getCurrency())->toBe('USD')
        ->and($invoice->getDueAt()?->format('Y-m-d'))->toBe('2026-10-05')
        ->and($invoice->isIssued())->toBeFalse();
});

test('merged renewal invoice requires at least one order', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->setDi(container());

    expect(fn (): Invoice => $serviceMock->generateMergedInvoiceForOrders([]))->toThrow(FOSSBilling\Core\Exception\InformationException::class);
});

test('merged renewal invoice resolves every line before persisting anything', function (): void {
    $good = createEntity(Order::class, [
        'id' => 1, 'client_id' => 7, 'currency' => 'USD', 'period' => '1M',
        'price' => '10.00', 'quantity' => 1, 'expires_at' => '2026-10-01 00:00:00',
    ]);
    $bad = createEntity(Order::class, [
        'id' => 2, 'client_id' => 7, 'currency' => 'USD', 'period' => '1M',
        'price' => '-5.00', 'quantity' => 1, 'expires_at' => '2026-10-01 00:00:00',
    ]);
    $client = createEntity(Client::class);
    setEntityId($client, 7);

    $clientRepo = Mockery::mock(ClientRepository::class);
    $clientRepo->shouldReceive('find')->with(7)->andReturn($client);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(Client::class)->andReturn($clientRepo);
    $em->shouldNotReceive('persist', 'wrapInTransaction');

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $em->shouldReceive('getConnection')->andReturn(container()['em']->getConnection());
    $di = container();
    $em->shouldReceive('contains')->with(Mockery::type(Order::class))->andReturn(true);
    $em->shouldReceive('refresh')->with(Mockery::type(Order::class));
    $di['em'] = $em;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    expect(fn (): Invoice => $serviceMock->generateMergedInvoiceForOrders([$good, $bad]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'negative amount');
});

test('activates paid invoices in batch', function (): void {
    $service = new Service();
    $invoiceItemModel = createEntity(InvoiceItem::class, []);

    $itemInvoiceServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $itemInvoiceServiceMock->shouldReceive('executeTask')
        ->with($invoiceItemModel);
    $itemInvoiceServiceMock->shouldReceive('getAllNotExecutePaidItems')
        ->atLeast()->once()
        ->andReturn([['id' => 1]]);

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn($invoiceItemModel);

    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getDatabasePlatform')
        ->andReturn(Mockery::mock(Doctrine\DBAL\Platforms\MySQLPlatform::class));
    $connection->shouldReceive('transactional')
        ->once()
        ->andReturnUsing(fn (callable $func) => $func($connection));
    $connection->shouldReceive('fetchOne')
        ->with('SELECT status FROM invoice_item WHERE id = :id FOR UPDATE', ['id' => 1])
        ->andReturn(InvoiceItem::STATUS_PENDING_SETUP);
    $em->shouldReceive('getConnection')->andReturn($connection);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $itemInvoiceServiceMock);
    $di['logger'] = new Tests\Helpers\TestLogger();

    $service->setDi($di);
    $result = $service->doBatchPaidInvoiceActivation();
    expect($result)->toBeBool()->toBeTrue();
});

test('handles exception during batch paid invoice activation', function (): void {
    $service = new Service();
    $invoiceItemModel = createEntity(InvoiceItem::class, []);

    $itemInvoiceServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $itemInvoiceServiceMock->shouldReceive('executeTask')
        ->with($invoiceItemModel)
        ->andThrow(new FOSSBilling\Core\Exception\BaseException('testing exception..'));
    $itemInvoiceServiceMock->shouldReceive('getAllNotExecutePaidItems')
        ->atLeast()->once()
        ->andReturn([['id' => 1]]);

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn($invoiceItemModel);

    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getDatabasePlatform')
        ->andReturn(Mockery::mock(Doctrine\DBAL\Platforms\MySQLPlatform::class));
    $connection->shouldReceive('transactional')
        ->once()
        ->andReturnUsing(fn (callable $func) => $func($connection));
    $connection->shouldReceive('fetchOne')
        ->with('SELECT status FROM invoice_item WHERE id = :id FOR UPDATE', ['id' => 1])
        ->andReturn(InvoiceItem::STATUS_PENDING_SETUP);
    $em->shouldReceive('getConnection')->andReturn($connection);
    // The exception did not close the EM, so recovery continues: clear and proceed.
    $em->shouldReceive('isOpen')->once()->andReturn(true);
    $em->shouldReceive('clear')->once();

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $itemInvoiceServiceMock);
    $di['logger'] = new Tests\Helpers\TestLogger();

    $service->setDi($di);
    $result = $service->doBatchPaidInvoiceActivation();
    expect($result)->toBeBool()->toBeTrue();
});

test('resets the EntityManager when it closes mid-batch so later consumers keep working', function (): void {
    // A flush failure inside executeTask closes the ORM EntityManager. The batch must
    // stop, and the closed manager must be replaced so the rest of the cron run can
    // keep writing (a later consumer reads from the replacement, not the dead EM).
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $invoiceItemModel = createEntity(InvoiceItem::class, []);

    $itemInvoiceServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $itemInvoiceServiceMock->shouldReceive('getAllNotExecutePaidItems')
        ->once()
        ->andReturn([['id' => 1], ['id' => 2]]);
    // Only the first item is attempted; the batch breaks before the second.
    $itemInvoiceServiceMock->shouldReceive('executeTask')
        ->once()
        ->with($invoiceItemModel)
        ->andThrow(new Exception('flush failure closed the EM'));

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('find')
        ->once()
        ->andReturn($invoiceItemModel);

    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getDatabasePlatform')
        ->andReturn(Mockery::mock(Doctrine\DBAL\Platforms\MySQLPlatform::class));
    $connection->shouldReceive('transactional')
        ->once()
        ->andReturnUsing(fn (callable $func) => $func($connection));
    $connection->shouldReceive('fetchOne')
        ->with('SELECT status FROM invoice_item WHERE id = :id FOR UPDATE', ['id' => 1])
        ->andReturn(InvoiceItem::STATUS_PENDING_SETUP);
    $em->shouldReceive('getConnection')->andReturn($connection);
    $em->shouldReceive('isOpen')->once()->andReturn(false);
    $em->shouldNotReceive('clear');

    $replacementEm = Mockery::mock(EntityManagerInterface::class);
    $replacementEm->shouldReceive('isOpen')->andReturn(true);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $itemInvoiceServiceMock);
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->shouldReceive('resetEntityManager')->once()->andReturnUsing(function () use ($di, $replacementEm): void {
        unset($di['em']);
        $di['em'] = $replacementEm;
    });
    $service->setDi($di);

    expect($service->doBatchPaidInvoiceActivation())->toBeTrue();
    // The closed manager is gone; later cron consumers see the open replacement.
    expect($di['em'])->toBe($replacementEm);
    expect($di['em']->isOpen())->toBeTrue();
});

test('resetEntityManager invalidates both cached repositories so they re-resolve from the replacement', function (): void {
    // Exercises the real resetEntityManager() body (only the factory seam is mocked),
    // verifying that both lazily-cached repositories are dropped and re-resolve from
    // the replacement EntityManager rather than the closed one.
    $initialItemRepo = Mockery::mock(InvoiceItemRepository::class);
    $initialInvoiceRepo = Mockery::mock(InvoiceRepository::class);
    $initialEm = Mockery::mock(EntityManagerInterface::class);
    $initialEm->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($initialItemRepo);
    $initialEm->shouldReceive('getRepository')->with(Invoice::class)->andReturn($initialInvoiceRepo);
    $initialEm->shouldReceive('getConnection')->once()->andReturn(Mockery::mock(Connection::class));

    $replacementItemRepo = Mockery::mock(InvoiceItemRepository::class);
    $replacementInvoiceRepo = Mockery::mock(InvoiceRepository::class);
    $replacementEm = Mockery::mock(EntityManagerInterface::class);
    $replacementEm->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($replacementItemRepo);
    $replacementEm->shouldReceive('getRepository')->with(Invoice::class)->andReturn($replacementInvoiceRepo);

    $di = container();
    $di['em'] = $initialEm;

    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('createEntityManager')->once()->with(Mockery::type(Connection::class))->andReturn($replacementEm);
    $service->setDi($di);

    // Prime both caches from the initial EM.
    expect($service->getInvoiceItemRepository())->toBe($initialItemRepo);
    expect($service->getInvoiceRepository())->toBe($initialInvoiceRepo);

    // Trigger the real reset flow; only the factory seam is intercepted.
    (new ReflectionMethod(Service::class, 'resetEntityManager'))->invoke($service);

    // Both repositories now come from the replacement EntityManager.
    expect($service->getInvoiceItemRepository())->toBe($replacementItemRepo);
    expect($service->getInvoiceRepository())->toBe($replacementInvoiceRepo);
    expect($di['em'])->toBe($replacementEm);
});

test('skips invoice items already finalized by another process during batch activation', function (): void {
    $service = new Service();

    $itemInvoiceServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $itemInvoiceServiceMock->shouldReceive('getAllNotExecutePaidItems')
        ->atLeast()->once()
        ->andReturn([['id' => 1]]);
    $itemInvoiceServiceMock->shouldNotReceive('executeTask');

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('find')->once()->andReturn(createEntity(InvoiceItem::class));

    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getDatabasePlatform')
        ->andReturn(Mockery::mock(Doctrine\DBAL\Platforms\MySQLPlatform::class));
    $connection->shouldReceive('transactional')
        ->once()
        ->andReturnUsing(fn (callable $func): mixed => $func($connection));
    $connection->shouldReceive('fetchOne')
        ->with('SELECT status FROM invoice_item WHERE id = :id FOR UPDATE', ['id' => 1])
        ->andReturn(InvoiceItem::STATUS_FAILED);
    $em->shouldReceive('getConnection')->andReturn($connection);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $itemInvoiceServiceMock);
    $di['logger'] = new Tests\Helpers\TestLogger();

    $service->setDi($di);
    expect($service->doBatchPaidInvoiceActivation())->toBeTrue();
});

test('sends reminders in batch at most once per day', function (): void {
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('doBatchInvokeDueEvent')
        ->once()
        ->with(['once_per_day' => true])
        ->andReturnTrue();

    $dispatchedEvents = [];
    $eventDispatcher = new EventDispatcher();
    $eventDispatcher->addListener(BeforeAdminInvoiceSendRemindersEvent::class, static function (BeforeAdminInvoiceSendRemindersEvent $event) use (&$dispatchedEvents): void {
        $dispatchedEvents[] = $event;
    });

    $logger = new Tests\Helpers\TestLogger();

    $di = container();
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = $logger;

    $service->setDi($di);
    $result = $service->doBatchRemindersSend();
    expect($result)->toBeTrue()
        ->and($dispatchedEvents)->toHaveCount(1)
        ->and($dispatchedEvents[0])->toBeInstanceOf(BeforeAdminInvoiceSendRemindersEvent::class)
        ->and($logger->calls)->toContain([
            'method' => 'info',
            'params' => ['Executed action to send invoice payment reminders.'],
        ]);
});

test('does not log reminder batch as executed when it is throttled', function (): void {
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('doBatchInvokeDueEvent')
        ->once()
        ->with(['once_per_day' => true])
        ->andReturnFalse();
    $service->shouldReceive('doBatchInvokePendingReminderEvents')
        ->once()
        ->andReturnFalse();

    $dispatchedEvents = [];
    $eventDispatcher = new EventDispatcher();
    $eventDispatcher->addListener(BeforeAdminInvoiceSendRemindersEvent::class, static function (BeforeAdminInvoiceSendRemindersEvent $event) use (&$dispatchedEvents): void {
        $dispatchedEvents[] = $event;
    });

    $logger = new Tests\Helpers\TestLogger();
    $di = container();
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = $logger;
    $service->setDi($di);

    expect($service->doBatchRemindersSend())->toBeFalse()
        ->and($logger->calls)->toBeEmpty()
        ->and($dispatchedEvents)->toHaveCount(1);
});

test('fires due events via the pending reminder fallback when the primary batch is throttled', function (): void {
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('doBatchInvokeDueEvent')
        ->once()
        ->with(['once_per_day' => true])
        ->andReturnFalse();

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_reminder_before_due_days', '')
        ->andReturn('7');
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_reminder_after_due_days', '5')
        ->andReturn('5');

    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getDatabasePlatform')
        ->andReturn(new Doctrine\DBAL\Platforms\MySQLPlatform());
    $connection->shouldReceive('fetchAllAssociative')
        ->twice()
        ->andReturn([['id' => 2, 'days_left' => 7]], []);

    $dispatchedEvents = [];
    $eventDispatcher = new EventDispatcher();
    $eventDispatcher->addListener(BeforeAdminInvoiceSendRemindersEvent::class, static function (BeforeAdminInvoiceSendRemindersEvent $event) use (&$dispatchedEvents): void {
        $dispatchedEvents[] = $event;
    });
    $eventDispatcher->addListener(BeforeInvoiceIsDueEvent::class, static function (BeforeInvoiceIsDueEvent $event) use (&$dispatchedEvents): void {
        $dispatchedEvents[] = $event;
    });

    $di = container();
    $di['event_dispatcher'] = $eventDispatcher;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $systemService);
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['em']->shouldReceive('getConnection')->andReturn($connection);
    $service->setDi($di);

    expect($service->doBatchRemindersSend())->toBeTrue()
        ->and($dispatchedEvents)->toHaveCount(2)
        ->and($dispatchedEvents[0])->toBeInstanceOf(BeforeAdminInvoiceSendRemindersEvent::class)
        ->and($dispatchedEvents[1])->toEqual(new BeforeInvoiceIsDueEvent(2, 7, [7]));
});

test('guards the primary reminder batch throttle while the fallback still dispatches', function (): void {
    $lastInvocation = date('Y-m-d H:i:s');

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->times(3)
        ->with('invoice_overdue_invoked')
        ->andReturn(null, $lastInvocation, $lastInvocation);
    $systemService->shouldReceive('getParamValue')
        ->twice()
        ->with('invoice_reminder_before_due_days', '')
        ->andReturn('7');
    $systemService->shouldReceive('getParamValue')
        ->twice()
        ->with('invoice_reminder_after_due_days', '5')
        ->andReturn('5');
    $systemService->shouldReceive('setParamValue')
        ->once()
        ->with('invoice_overdue_invoked', Mockery::type('string'));

    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getDatabasePlatform')
        ->andReturn(new Doctrine\DBAL\Platforms\MySQLPlatform());
    $connection->shouldReceive('fetchAllAssociative')
        ->times(4)
        ->andReturn([['id' => 1, 'days_left' => 7]], [], [], []);

    $dispatchedEvents = [];
    $eventDispatcher = new EventDispatcher();
    $eventDispatcher->addListener(BeforeAdminInvoiceSendRemindersEvent::class, static function (BeforeAdminInvoiceSendRemindersEvent $event) use (&$dispatchedEvents): void {
        $dispatchedEvents[] = $event;
    });
    $eventDispatcher->addListener(BeforeInvoiceIsDueEvent::class, static function (BeforeInvoiceIsDueEvent $event) use (&$dispatchedEvents): void {
        $dispatchedEvents[] = $event;
    });

    $di = container();
    $di['event_dispatcher'] = $eventDispatcher;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $systemService);
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['em']->shouldReceive('getConnection')->andReturn($connection);

    $service = new Service();
    $service->setDi($di);

    // Primary batch runs, then is throttled on the direct call, then the fallback still
    // dispatches due events (broadly, for any listener) even though the primary is throttled.
    expect($service->doBatchRemindersSend())->toBeTrue()
        ->and($service->doBatchInvokeDueEvent([]))->toBeFalse()
        ->and($service->doBatchRemindersSend())->toBeTrue()
        ->and($dispatchedEvents)->toHaveCount(3)
        ->and($dispatchedEvents[0])->toBeInstanceOf(BeforeAdminInvoiceSendRemindersEvent::class)
        ->and($dispatchedEvents[1])->toEqual(new BeforeInvoiceIsDueEvent(1, 7, [7]))
        ->and($dispatchedEvents[2])->toBeInstanceOf(BeforeAdminInvoiceSendRemindersEvent::class);
});

test('invokes due event in batch', function (): void {
    $service = new Service();
    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_overdue_invoked')
        ->andReturn(null);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_reminder_before_due_days', '')
        ->andReturn('14, 7, 1');
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_reminder_after_due_days', '5')
        ->andReturn('5');
    $systemService->shouldReceive('setParamValue')
        ->atLeast()->once();

    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getDatabasePlatform')
        ->andReturn(new Doctrine\DBAL\Platforms\MySQLPlatform());
    $connection->shouldReceive('fetchAllAssociative')
        ->twice()
        ->andReturn([['id' => 1, 'days_left' => 7]], [['id' => 2, 'days_passed' => 5]]);

    $dispatchedEvents = [];
    $eventDispatcher = new EventDispatcher();
    $eventDispatcher->addListener(BeforeInvoiceIsDueEvent::class, static function (BeforeInvoiceIsDueEvent $event) use (&$dispatchedEvents): void {
        $dispatchedEvents[] = $event;
    });
    $eventDispatcher->addListener(AfterInvoiceIsDueEvent::class, static function (AfterInvoiceIsDueEvent $event) use (&$dispatchedEvents): void {
        $dispatchedEvents[] = $event;
    });

    $di = container();
    $di['event_dispatcher'] = $eventDispatcher;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $systemService);
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['em']->shouldReceive('getConnection')->andReturn($connection);
    $service->setDi($di);

    expect($service->doBatchInvokeDueEvent([]))->toBeTrue()
        ->and($dispatchedEvents)->toHaveCount(2)
        ->and($dispatchedEvents[0])->toEqual(new BeforeInvoiceIsDueEvent(1, 7, [1, 7, 14]))
        ->and($dispatchedEvents[1])->toEqual(new AfterInvoiceIsDueEvent(2, 5, [5]));
});

test('protects from sending reminders to paid invoices', function (): void {
    $service = new Service();
    $invoiceModel = createEntity(Invoice::class);

    $invoiceModel->status = Invoice::STATUS_PAID;

    $result = $service->sendInvoiceReminder($invoiceModel);
    expect($result)->toBeBool()->toBeTrue();
});

test('parses invoice reminder intervals', function (): void {
    $service = new Service();

    expect($service->parseInvoiceReminderIntervals('14, 7 1,7, 0, no'))
        ->toBe([1, 7, 14]);
});

test('records an invoice reminder and dispatches typed events', function (): void {
    $service = new Service();
    $invoiceModel = createEntity(Invoice::class, ['id' => 9]);

    $dispatchedEvents = [];
    $eventDispatcher = new EventDispatcher();
    $eventDispatcher->addListener(BeforeAdminInvoiceSendReminderEvent::class, static function (BeforeAdminInvoiceSendReminderEvent $event) use (&$dispatchedEvents): void {
        $dispatchedEvents[] = $event;
    });
    $eventDispatcher->addListener(AfterAdminInvoiceReminderRecordedEvent::class, static function (AfterAdminInvoiceReminderRecordedEvent $event) use (&$dispatchedEvents): void {
        $dispatchedEvents[] = $event;
    });

    $di = container();
    // Reminder claim, hash-lifetime extension, and journal row persist separately.
    $di['em']->shouldReceive('persist')->atLeast()->twice();
    $di['em']->shouldReceive('flush')->atLeast()->twice();
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    expect($service->sendInvoiceReminder($invoiceModel))->toBeTrue()
        ->and($dispatchedEvents)->toHaveCount(2)
        ->and($dispatchedEvents[0])->toEqual(new BeforeAdminInvoiceSendReminderEvent(9))
        ->and($dispatchedEvents[1])->toEqual(new AfterAdminInvoiceReminderRecordedEvent(9));
});

test('a failing reminder observer cannot prevent the built-in email attempt or retry a recorded reminder', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 9]);
    $calls = [];

    $events = new EventDispatcher();
    $events->addListener(AfterAdminInvoiceReminderRecordedEvent::class, static function () use (&$calls): void {
        $calls[] = 'observer';

        throw new RuntimeException('Extension listener failed');
    }, 100);

    $di = container();
    $di['em']->shouldReceive('persist')->once()->with($invoice);
    $di['em']->shouldReceive('flush')->once();
    $di['event_dispatcher'] = $events;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('sendInvoiceReminderEmail')
        ->once()
        ->with(Mockery::on(static fn (AfterAdminInvoiceReminderRecordedEvent $event): bool => $event->invoiceId === 9))
        ->andReturnUsing(static function () use (&$calls): void {
            $calls[] = 'email';
        });
    $service->shouldReceive('recordJournalEvent')
        ->once()
        ->with($invoice, InvoiceEvent::TYPE_REMINDER);
    $service->setDi($di);

    expect($service->sendInvoiceReminder($invoice))->toBeTrue()
        ->and($calls)->toBe(['email', 'observer'])
        ->and($invoice->getRemindedAt())->toBeInstanceOf(DateTimeInterface::class);
});

test('counts invoices', function (): void {
    $service = new Service();
    $sqlResult = [
        ['status' => Invoice::STATUS_PAID,
            'counter' => 2],
    ];
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('fetchAllAssociative')
        ->atLeast()->once()
        ->andReturn($sqlResult);

    $di = container();
    $di['em']->shouldReceive('getConnection')->andReturn($connection);

    $service->setDi($di);
    $result = $service->counter();
    expect($result)->toBeArray();
});

test('throws exception when generating funds invoice without active order', function (): void {
    $service = new Service();
    $clientModel = createEntity(Client::class);

    expect(fn (): Invoice => $service->generateFundsInvoice($clientModel, 10))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class, 'You must have at least one active order before you can add funds so you cannot proceed at the current time!');
});

test('throws exception when generating funds invoice while the feature is disabled', function (): void {
    $service = new Service();
    $clientModel = createEntity(Client::class, ['currency' => 'EUR']);

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->once()
        ->with('funds_enabled', true)
        ->andReturn('0');

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $systemService);

    $service->setDi($di);

    expect(fn (): Invoice => $service->generateFundsInvoice($clientModel, 10))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class, 'Adding funds to the account balance is currently disabled');
});

test('throws exception when generating funds invoice below minimum amount', function (): void {
    $service = new Service();
    $clientModel = createEntity(Client::class, ['currency' => 'EUR']);
    $fundsAmount = 2;

    $minAmount = 10;
    $maxAmount = 50;
    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('funds_enabled', true)->andReturn(true);
    $systemService->shouldReceive('getParamValue')->with('funds_min_amount', null)->andReturn($minAmount);
    $systemService->shouldReceive('getParamValue')->with('funds_max_amount', null)->andReturn($maxAmount);

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $systemService);

    $service->setDi($di);

    expect(fn (): Invoice => $service->generateFundsInvoice($clientModel, $fundsAmount))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class, 'Amount must be at least ' . $minAmount);
});

test('throws exception when generating funds invoice above maximum amount', function (): void {
    $service = new Service();
    $clientModel = createEntity(Client::class, ['currency' => 'EUR']);
    $fundsAmount = 200;

    $minAmount = 10;
    $maxAmount = 50;
    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('funds_enabled', true)->andReturn(true);
    $systemService->shouldReceive('getParamValue')->with('funds_min_amount', null)->andReturn($minAmount);
    $systemService->shouldReceive('getParamValue')->with('funds_max_amount', null)->andReturn($maxAmount);

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $systemService);

    $service->setDi($di);

    expect(fn (): Invoice => $service->generateFundsInvoice($clientModel, $fundsAmount))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class, 'Amount cannot exceed ' . $maxAmount);
});

test('generates funds invoice', function (): void {
    $service = new Service();
    $invoiceModel = createEntity(Invoice::class);

    $clientModel = createEntity(Client::class, ['currency' => 'EUR']);
    setEntityId($clientModel, 7);
    $fundsAmount = 20;

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('setInvoiceDefaults')
        ->atLeast()->once();

    $serviceMock->shouldReceive('getNextInvoiceNumber')->once()->andReturn(42);

    $minAmount = 10;
    $maxAmount = 50;

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('funds_enabled', true)->andReturn(true);
    $systemService->shouldReceive('getParamValue')->with('funds_min_amount', null)->andReturn($minAmount);
    $systemService->shouldReceive('getParamValue')->with('funds_max_amount', null)->andReturn($maxAmount);
    $systemService->shouldReceive('getParamValue')->with('invoice_auto_issue', true)->andReturn(true);
    $systemService->shouldReceive('getParamValue')->with('invoice_series')->andReturn('INV');
    $systemService->shouldReceive('getCompany')
        ->atLeast()->once()
        ->andReturn([
            'name' => 'Acme',
            'vat_number' => 'VAT1',
            'number' => 'NUM1',
            'address_1' => 'Street',
            'address_2' => '',
            'address_3' => '',
            'tel' => '123',
            'email' => 'acme@example.com',
        ]);

    $itemInvoiceServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $itemInvoiceServiceMock->shouldReceive('generateForAddFunds')
        ->atLeast()->once();

    $clientServiceMock = Mockery::mock(ClientService::class);
    $clientServiceMock->shouldReceive('toApiArray')
        ->atLeast()->once()
        ->andReturn([
            'first_name' => 'John',
            'last_name' => 'Doe',
            'company' => 'JD Inc',
            'company_vat' => 'VAT2',
            'company_number' => 'NUM2',
            'address_1' => 'Street 1',
            'address_2' => '',
            'city' => 'Springfield',
            'state' => 'IL',
            'country' => 'US',
            'phone_cc' => '1',
            'phone' => '5551234',
            'email' => 'john@example.com',
            'postcode' => '12345',
        ]);

    $di = container();
    $di['em']->shouldReceive('persist')->atLeast()->once();
    $di['em']->shouldReceive('flush')->atLeast()->once();
    $di['mod_service'] = $di->protect(function ($serviceName, $sub = '') use ($systemService, $itemInvoiceServiceMock, $clientServiceMock) {
        if ($serviceName == 'system') {
            return $systemService;
        }
        if ($serviceName == 'Client') {
            return $clientServiceMock;
        }
        if ($sub == 'InvoiceItem') {
            return $itemInvoiceServiceMock;
        }
    });

    $serviceMock->setDi($di);

    $result = $serviceMock->generateFundsInvoice($clientModel, $fundsAmount);
    expect($result)->toBeInstanceOf(Invoice::class)
        // Auto-issued funds invoices are born issued, so the parties must be
        // frozen at creation rather than waiting for the issue path.
        ->and($result->isIssued())->toBeTrue()
        ->and($result->getNr())->toBe('42')
        ->and($result->getSerie())->toBe('INV')
        ->and($result->getIssueNotificationState())->toBe(2)
        ->and($result->getSellerCompany())->toBe('Acme')
        ->and($result->getBuyerFirstName())->toBe('John')
        ->and($result->getBuyerEmail())->toBe('john@example.com');
});

test('isFundsEnabled defaults to true when the setting was never saved', function (): void {
    $service = new Service();

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->once()
        ->with('funds_enabled', true)
        ->andReturn(true);

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $systemService);

    $service->setDi($di);

    expect($service->isFundsEnabled())->toBeTrue();
});

test('isFundsEnabled returns false when explicitly disabled', function (): void {
    $service = new Service();

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->once()
        ->with('funds_enabled', true)
        ->andReturn('0');

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $systemService);

    $service->setDi($di);

    expect($service->isFundsEnabled())->toBeFalse();
});

test('throws exception when processing invoice not found', function (): void {
    $service = new Service();
    $data = [
        'hash' => 'hashString',
        'gateway_id' => 2,
    ];

    $di = container();

    $service->setDi($di);

    expect(fn (): array => $service->processInvoice($data))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Invoice not found');
});

test('throws exception when processing invoice with gateway not found', function (): void {
    $service = new Service();
    $data = [
        'hash' => 'hashString',
        'gateway_id' => 2,
    ];

    $invoiceModel = createEntity(Invoice::class);

    $di = container();
    $invoiceRepo = $di['em']->getRepository(Invoice::class);
    $invoiceRepo->shouldReceive('findByHash')
        ->with('hashString')
        ->andReturn($invoiceModel);
    $gatewayRepo = $di['em']->getRepository(PayGateway::class);
    $gatewayRepo->shouldReceive('find')
        ->atLeast()->once()
        ->with(2)
        ->andReturn(null);

    $service->setDi($di);

    expect(fn (): array => $service->processInvoice($data))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Payment method not found');
});

test('throws exception when processing invoice with gateway not enabled', function (): void {
    $service = new Service();
    $data = [
        'hash' => 'hashString',
        'gateway_id' => 2,
    ];

    $invoiceModel = createEntity(Invoice::class);

    $payGatewayModel = createEntity(PayGateway::class, ['id' => 2, 'enabled' => false]);

    $di = container();
    $invoiceRepo = $di['em']->getRepository(Invoice::class);
    $invoiceRepo->shouldReceive('findByHash')
        ->with('hashString')
        ->andReturn($invoiceModel);
    $gatewayRepo = $di['em']->getRepository(PayGateway::class);
    $gatewayRepo->shouldReceive('find')
        ->atLeast()->once()
        ->with(2)
        ->andReturn($payGatewayModel);

    $service->setDi($di);

    expect(fn (): array => $service->processInvoice($data))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class, 'Payment method not enabled');
});

test('throws exception when processing a canceled or replaced invoice', function (): void {
    $canceled = createEntity(Invoice::class);
    $canceled->setStatus(Invoice::STATUS_CANCELED);

    $replaced = createEntity(Invoice::class);
    $replaced->setStatus(Invoice::STATUS_UNPAID);
    $replaced->setReplacedByInvoiceId(11);

    $paid = createEntity(Invoice::class);
    $paid->setStatus(Invoice::STATUS_PAID);

    foreach ([[$canceled, 'canceled and cannot be paid'], [$replaced, 'canceled and cannot be paid'], [$paid, 'already paid']] as [$invoiceModel, $message]) {
        $service = new Service();
        $data = [
            'hash' => 'hashString',
            'gateway_id' => 2,
        ];

        $di = container();
        $invoiceRepo = $di['em']->getRepository(Invoice::class);
        $invoiceRepo->shouldReceive('findByHash')
            ->with('hashString')
            ->andReturn($invoiceModel);
        $gatewayRepo = $di['em']->getRepository(PayGateway::class);
        $gatewayRepo->shouldNotReceive('find');

        $service->setDi($di);

        expect(fn (): array => $service->processInvoice($data))
            ->toThrow(FOSSBilling\Core\Exception\InformationException::class, $message);
    }
});

test('processes an invoice', function (): void {
    $service = new Service();
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getPaymentInvoice')
        ->atLeast()->once()
        ->andReturn(new Payment_Invoice());
    $serviceMock->shouldReceive('getAmountPaid')->andReturn(0.0);

    $data = [
        'hash' => 'hashString',
        'gateway_id' => 2,
    ];

    $invoiceModel = createEntity(Invoice::class);

    $payGatewayModel = createEntity(PayGateway::class, ['id' => 2, 'enabled' => true]);

    $di = container();
    $invoiceRepo = $di['em']->getRepository(Invoice::class);
    $invoiceRepo->shouldReceive('findByHash')
        ->with('hashString')
        ->andReturn($invoiceModel);
    $gatewayRepo = $di['em']->getRepository(PayGateway::class);
    $gatewayRepo->shouldReceive('find')
        ->atLeast()->once()
        ->with(2)
        ->andReturn($payGatewayModel);

    $subscribeService = Mockery::mock(ServiceSubscription::class);
    $subscribeService->shouldReceive('isSubscribable')
        ->atLeast()->once()
        ->andReturn(true);

    $payGatewayService = Mockery::mock(ServicePayGateway::class);
    $payGatewayService->shouldReceive('canPerformRecurrentPayment')
        ->atLeast()->once()
        ->andReturn(true);

    $adapterMock = Mockery::mock('\Payment_Adapter_Dummy');
    $adapterMock->shouldReceive('getConfig')
        ->atLeast()->once()
        ->andReturn([]);
    $adapterMock->shouldReceive('recurrentPayment')
        ->atLeast()->once()
        ->andReturn(['type' => 'html', 'result' => 'test']);
    $adapterMock->shouldReceive('getType')
        ->atLeast()->once()
        ->andReturn('html');
    $adapterMock->shouldReceive('getServiceURL')
        ->atLeast()->once()
        ->andReturn('http://example.com/payment');

    $payGatewayService->shouldReceive('getPaymentAdapter')
        ->atLeast()->once()
        ->andReturn($adapterMock);

    $di['mod_service'] = $di->protect(function ($serviceName, $sub = '') use ($payGatewayService, $subscribeService) {
        if ($sub == 'PayGateway') {
            return $payGatewayService;
        }
        if ($sub == 'Subscription') {
            return $subscribeService;
        }
        if ($sub == 'GatewayFees') {
            return Mockery::mock(ServiceGatewayFees::class)->shouldIgnoreMissing();
        }
    });
    $di['api_admin'] = new FOSSBilling\Core\Api\Proxy(\Tests\Helpers\admin());
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    $result = $serviceMock->processInvoice($data);

    expect($result)->toBeArray();
    expect($result)->toHaveKey('type');
    expect($result)->toHaveKey('service_url');
    expect($result)->toHaveKey('subscription');
    expect($result)->toHaveKey('result');
});

test('paypal email html generation does not require admin api invoice access', function (): void {
    $adapter = new Payment_Adapter_PayPalEmail([
        'email' => 'payments@example.com',
        'test_mode' => false,
        'auto_redirect' => false,
        'thankyou_url' => 'https://example.com/invoice/thank-you/hash',
        'cancel_url' => 'https://example.com/invoice/hash',
        'notify_url' => 'https://example.com/ipn.php',
    ]);

    $invoiceModel = createEntity(Invoice::class);

    $invoiceService = Mockery::mock(Service::class);
    $invoiceService->shouldReceive('toApiArray')
        ->once()
        ->with($invoiceModel, true)
        ->andReturn([
            'id' => 1,
            'nr' => '1001',
            'serie' => 'INV-',
            'currency' => 'USD',
            'subtotal' => 10.00,
            'tax' => 0.00,
            'lines' => [
                ['title' => 'Hosting'],
            ],
        ]);

    $apiAdmin = Mockery::mock();
    $apiAdmin->shouldNotReceive('invoice_get');

    $di = container();
    $invoiceRepo = $di['em']->getRepository(Invoice::class);
    $invoiceRepo->shouldReceive('find')
        ->once()
        ->with(1)
        ->andReturn($invoiceModel);
    $di['mod_service'] = $di->protect(function ($serviceName) use ($invoiceService) {
        if ($serviceName === 'Invoice') {
            return $invoiceService;
        }
    });

    $adapter->setDi($di);

    $html = $adapter->getHtml($apiAdmin, 1, false);

    expect($html)->toContain('https://www.paypal.com/cgi-bin/webscr');
    expect($html)->toContain('payments@example.com');
    expect($html)->toContain('Pay with PayPal');
});

test('adds note to invoice', function (): void {
    $service = new Service();
    $note = 'test Note';

    $invoiceModel = createEntity(Invoice::class);

    $di = container();
    $di['em']->shouldReceive('persist')->atLeast()->once();
    $di['em']->shouldReceive('flush')->atLeast()->once();
    $service->setDi($di);

    $result = $service->addNote($invoiceModel, $note);
    expect($result)->toBeTrue();
});

test('finds all unpaid invoices', function (): void {
    $service = new Service();
    $invoiceModel = createEntity(Invoice::class);

    $getAllResult = [
        [
            'id' => 1,
            'client_id' => 1,
            'serie' => 'BB',
            'nr' => '00',
        ],
    ];
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('fetchAllAssociative')
        ->atLeast()->once()
        ->andReturn($getAllResult);

    $di = container();
    $di['em']->shouldReceive('getConnection')->andReturn($connection);
    $service->setDi($di);

    $result = $service->findAllUnpaid();
    expect($result)->toBeArray();
});

test('finds all paid invoices', function (): void {
    $service = new Service();
    $invoiceModel = createEntity(Invoice::class);

    $di = container();
    $invoiceRepo = $di['em']->getRepository(Invoice::class);
    $invoiceRepo->shouldReceive('findPaid')
        ->andReturn([$invoiceModel]);
    $service->setDi($di);

    $result = $service->findAllPaid();
    expect($result)->toBeArray();
    expect($result[0])->toBeInstanceOf(Invoice::class);
});

test('gets unpaid invoices late for', function (): void {
    $service = new Service();
    $invoiceModel = createEntity(Invoice::class);

    $di = container();
    $invoiceRepo = $di['em']->getRepository(Invoice::class);
    $invoiceRepo->shouldReceive('findUnpaidIssuedNotRemindedBefore')
        ->andReturn([$invoiceModel]);
    $service->setDi($di);

    $result = $service->getUnpaidInvoicesLateFor();
    expect($result)->toBeArray();
    expect($result[0])->toBeInstanceOf(Invoice::class);
});

test('gets buyer', function (): void {
    $service = new Service();
    $invoiceModel = createEntity(Invoice::class);

    $invoiceModel->buyer_first_name = 'John';
    $invoiceModel->buyer_last_name = 'Doe';
    $invoiceModel->buyer_email = 'john@example.com';

    $result = $service->getBuyer($invoiceModel);
    expect($result)->toBeArray();
    expect($result)->toHaveKey('first_name');
    expect($result)->toHaveKey('last_name');
    expect($result)->toHaveKey('email');
    expect($result['first_name'])->toBe('John');
    expect($result['last_name'])->toBe('Doe');
    expect($result['email'])->toBe('john@example.com');
});

test('checks if invoice type is deposit', function (): void {
    $service = new Service();
    $di = container();

    $modelInvoiceItem = createEntity(InvoiceItem::class, ['type' => InvoiceItem::TYPE_DEPOSIT]);

    $invoiceItems = [$modelInvoiceItem];

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')
        ->atLeast()->once()
        ->andReturn($invoiceItems);

    $di['em'] = $em;

    $modelInvoice = createEntity(Invoice::class);

    $service->setDi($di);
    $result = $service->isInvoiceTypeDeposit($modelInvoice);
    expect($result)->toBeTrue();
});

test('returns false when invoice type is not deposit', function (): void {
    $service = new Service();
    $di = container();

    $modelInvoiceItem = createEntity(InvoiceItem::class, ['type' => InvoiceItem::TYPE_ORDER]);

    $invoiceItems = [$modelInvoiceItem];

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')
        ->atLeast()->once()
        ->andReturn($invoiceItems);

    $di['em'] = $em;
    $service->setDi($di);

    $modelInvoice = createEntity(Invoice::class);

    $result = $service->isInvoiceTypeDeposit($modelInvoice);
    expect($result)->toBeFalse();
});

test('returns false when checking deposit with empty items', function (): void {
    $service = new Service();
    $di = container();

    $invoiceItems = [];

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')
        ->atLeast()->once()
        ->andReturn($invoiceItems);

    $di['em'] = $em;
    $service->setDi($di);

    $modelInvoice = createEntity(Invoice::class);

    $result = $service->isInvoiceTypeDeposit($modelInvoice);
    expect($result)->toBeFalse();
});

test('validatePaymentAmount passes for exact match', function (): void {
    $service = new Service();
    $di = container();
    $service->setDi($di);

    $service->validatePaymentAmount(50.00, 50.00);
    expect(true)->toBeTrue();
});

test('validatePaymentAmount passes within epsilon tolerance', function (): void {
    $service = new Service();
    $di = container();
    $service->setDi($di);

    $service->validatePaymentAmount(49.99, 50.00);
    expect(true)->toBeTrue();
});

test('validatePaymentAmount throws on underpayment', function (): void {
    $service = new Service();
    $di = container();
    $service->setDi($di);

    expect(fn () => $service->validatePaymentAmount(40.00, 50.00))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class);
});

test('validatePaymentAmount logs warning on significant overpayment', function (): void {
    $service = new Service();
    $logger = new Tests\Helpers\TestLogger();
    $di = container();
    $di['logger'] = $logger;
    $service->setDi($di);

    $service->validatePaymentAmount(60.00, 50.00);

    $warnings = array_filter($logger->calls, fn ($c): bool => $c['method'] === 'warning');
    expect($warnings)->not->toBeEmpty();
});

test('validatePaymentAmount does not warn for minor overpayment within tolerance', function (): void {
    $service = new Service();
    $logger = new Tests\Helpers\TestLogger();
    $di = container();
    $di['logger'] = $logger;
    $service->setDi($di);

    $service->validatePaymentAmount(50.50, 50.00);

    $warnings = array_filter($logger->calls, fn ($c): bool => $c['method'] === 'warning');
    expect($warnings)->toBeEmpty();
});

test('generateRenewalInvoiceForSubscriptionPayment returns null when subscription not found', function (): void {
    $service = new Service();

    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $result = $service->generateRenewalInvoiceForSubscriptionPayment('I-TEST123', 1, 2, 82);
    expect($result)->toBeNull();
});

test('generateRenewalInvoiceForSubscriptionPayment returns null when original order is not active', function (): void {
    $service = new Service();

    $subscription = createEntity(Subscription::class, ['id' => 7, 'relType' => 'invoice', 'relId' => 82]);

    $invoiceItem = createEntity(InvoiceItem::class, ['rel_id' => 82]);

    $originalOrder = createEntity(Order::class, ['status' => Order::STATUS_PENDING_SETUP]);

    $orderRepoMock = Mockery::mock(OrderRepository::class);
    $orderRepoMock->shouldReceive('find')
        ->with(82)
        ->andReturn($originalOrder);

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findOneByInvoiceIdAndType')
        ->with(82, InvoiceItem::TYPE_ORDER)
        ->andReturn($invoiceItem);
    $subscriptionRepo = Mockery::mock(SubscriptionRepository::class);
    $subscriptionRepo->shouldReceive('findOneBy')->once()->andReturn($subscription);
    $em->shouldReceive('getRepository')->with(Subscription::class)->andReturn($subscriptionRepo);
    $em->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);

    $di = container();
    $di['em'] = $em;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $result = $service->generateRenewalInvoiceForSubscriptionPayment('I-TEST123', 1, 2, 82);
    expect($result)->toBeNull();
});

test('markAsPaid transitions a deposit invoice to paid status', function (): void {
    $service = new Service();

    $depositInvoice = createEntity(Invoice::class);

    $depositInvoice->id = 89;
    $depositInvoice->status = Invoice::STATUS_UNPAID;
    $depositInvoice->issued = true;
    $depositInvoice->currency = 'USD';
    $depositInvoice->serie = 'FOSS';

    $depositItem = createEntity(InvoiceItem::class, ['id' => 96, 'type' => InvoiceItem::TYPE_DEPOSIT, 'task' => 'void']);

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')
        ->andReturn([$depositItem]);
    $em->shouldReceive('persist')
        ->atLeast()->once();
    $em->shouldReceive('flush')
        ->atLeast()->once();

    $systemService = Mockery::mock(SystemService::class);

    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->shouldReceive('toBaseCurrency')
        ->andReturn(30.0);
    $currencyRepo = Mockery::mock(CurrencyRepository::class);
    $currencyRepo->shouldReceive('getRateByCode')
        ->with('USD')
        ->andReturn(1.0);
    $currencyService->shouldReceive('getCurrencyRepository')
        ->andReturn($currencyRepo);

    $invoiceItemService = Mockery::mock(ServiceInvoiceItem::class);
    $invoiceItemService->shouldReceive('markAsPaid')
        ->atLeast()->once();
    $invoiceItemService->shouldReceive('getTotal')
        ->andReturn(30.0);

    $events = [];
    $eventDispatcher = new class($events) {
        public function __construct(private array &$events)
        {
        }

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $di = container();
    $di['em'] = $em;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $productService = Mockery::mock(ProductService::class)->shouldIgnoreMissing();
    $di['mod_service'] = $di->protect(fn ($name, $sub = '') => match ([$name, $sub]) {
        ['system', ''] => $systemService,
        ['currency', ''] => $currencyService,
        ['Invoice', 'InvoiceItem'] => $invoiceItemService,
        ['Product', ''], ['product', ''] => $productService,
        default => throw new RuntimeException("Unexpected service: {$name}/{$sub}"),
    });
    $di['event_dispatcher'] = $eventDispatcher;
    $service->setDi($di);

    $result = $service->markAsPaid($depositInvoice);

    expect($result)->toBeTrue();
    expect($depositInvoice->status)->toBe(Invoice::STATUS_PAID);
    expect($depositInvoice->serie)->toBe('FOSS');
    expect($depositInvoice->paid_at)->not->toBeNull();
    expect($events)->toHaveCount(1)
        ->and($events[0])->toBeInstanceOf(AfterAdminInvoicePaymentReceivedEvent::class)
        ->and($events[0]->invoiceId)->toBe(89);
});

test('getInvoicePdfAttachment returns null when the setting is disabled', function (): void {
    $service = new Service();

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_email_attach_pdf')
        ->atLeast()->once()
        ->andReturn(false);

    $di = container();
    $di['mod_service'] = $di->protect(fn ($name) => match ($name) {
        'system' => $systemService,
        default => throw new RuntimeException("Unexpected service: {$name}"),
    });
    $service->setDi($di);

    $invoiceModel = createEntity(Invoice::class);

    expect($service->getInvoicePdfAttachment($invoiceModel))->toBeNull();
});

test('an invoice PDF listener can supply the attachment without rendering', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 42]);
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('toApiArray')->once()->with($invoice, false)->andReturn(['serie_nr' => '42']);
    $service->shouldNotReceive('renderInvoicePdfContent');

    $system = Mockery::mock(SystemService::class);
    $system->shouldReceive('getParamValue')->with('invoice_email_attach_pdf')->andReturn(true);
    $di = container();
    $di['mod_service'] = $di->protect(static fn () => $system);
    $di['event_dispatcher'] = new EventDispatcher();
    $di['event_dispatcher']->addListener(BeforeInvoicePdfRenderEvent::class, static function (BeforeInvoicePdfRenderEvent $event): void {
        expect($event->invoiceId)->toBe(42);
        $event->setContent('%PDF-1.4 supplied');
    });
    $di['event_dispatcher']->addListener(BeforeInvoicePdfRenderEvent::class, static function (): void {
        throw new LogicException('A PDF has already been supplied.');
    });
    $service->setDi($di);

    expect($service->getInvoicePdfAttachment($invoice))->toBe([
        'content' => '%PDF-1.4 supplied',
        'name' => '42-42.pdf',
        'mime' => 'application/pdf',
    ]);
});

test('generatePDF authorizes each invoice before resolving PDFs with colliding filenames', function (bool $reverse): void {
    $numbers = [42 => 'INV/0007', 43 => 'INV-0007'];
    $originals = [42 => "%PDF-1.4\n%\x00\xAA\n%%EOF", 43 => "%PDF-1.4\n%\x00\xBB\n%%EOF"];
    if ($reverse) {
        $originals = array_reverse($originals, true);
    }

    $repository = Mockery::mock(InvoiceRepository::class);
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('getInvoiceRepository')->andReturn($repository);
    $service->shouldNotReceive('renderInvoicePdfContent');
    $system = Mockery::mock(SystemService::class);
    $system->shouldReceive('getParamValue')->with('invoice_email_attach_pdf')->andReturn(true);
    $di = container();
    $di['mod_service'] = $di->protect(static fn () => $system);
    $di['event_dispatcher'] = new EventDispatcher();
    $calls = [];
    $di['event_dispatcher']->addListener(BeforeInvoicePdfRenderEvent::class, static function (BeforeInvoicePdfRenderEvent $event) use ($originals, &$calls): void {
        $calls[] = ['pdf', $event->invoiceId];
        $event->setContent($originals[$event->invoiceId]);
    });
    $service->setDi($di);

    foreach ($originals as $id => $bytes) {
        $calls = [];
        $invoice = createEntity(Invoice::class, ['id' => $id]);
        $repository->shouldReceive('findByHash')->once()->with("hash-$id")->andReturn($invoice);
        $service->shouldReceive('checkInvoiceAuth')->once()->with($invoice, InvoiceOperation::READ)
            ->andReturnUsing(static function () use (&$calls, $id): void {
                $calls[] = ['auth', $id];
            });
        $service->shouldReceive('toApiArray')->with($invoice, false, null)->once()->andReturn(['serie_nr' => $numbers[$id]]);
        $service->shouldReceive('toApiArray')->with($invoice, false)->once()->andReturn(['serie_nr' => $numbers[$id]]);

        $response = $service->generatePDF("hash-$id", null);
        expect($calls)->toBe([['auth', $id], ['pdf', $id]])
            ->and($response->headers->get('Content-Disposition'))->toBe("inline; filename=INV-0007-{$id}.pdf")
            ->and($response->getContent())->toBe($bytes);

        expect($service->getInvoicePdfAttachment($invoice))->toBe([
            'content' => $bytes,
            'name' => "INV-0007-{$id}.pdf",
            'mime' => 'application/pdf',
        ]);
    }
})->with([false, true]);

test('an invoice PDF listener cannot supply empty content', function (): void {
    (new BeforeInvoicePdfRenderEvent(42))->setContent('');
})->throws(InvalidArgumentException::class);

test('getInvoicePdfAttachment builds a sanitized PDF attachment when enabled', function (string $serieNr, string $expectedName): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_email_attach_pdf')
        ->atLeast()->once()
        ->andReturn(true);

    $di = container();
    $di['event_dispatcher'] = new EventDispatcher();
    $di['mod_service'] = $di->protect(fn ($name) => match ($name) {
        'system' => $systemService,
        default => throw new RuntimeException("Unexpected service: {$name}"),
    });
    $serviceMock->setDi($di);

    $invoiceModel = createEntity(Invoice::class, ['id' => 42]);
    $invoiceData = ['serie_nr' => $serieNr];

    $serviceMock->shouldReceive('toApiArray')
        ->once()
        ->with($invoiceModel, false)
        ->andReturn($invoiceData);
    $serviceMock->shouldReceive('renderInvoicePdfContent')
        ->once()
        ->with($invoiceModel, $invoiceData)
        ->andReturn('%PDF-1.4 fake invoice contents');

    $result = $serviceMock->getInvoicePdfAttachment($invoiceModel);

    expect($result)->toBe([
        'content' => '%PDF-1.4 fake invoice contents',
        'name' => $expectedName,
        'mime' => 'application/pdf',
    ]);
})->with([
    'slash in series' => ['BB/2026/00042', 'BB-2026-00042-42.pdf'],
    'blank series' => ['   ', 'invoice-42.pdf'],
    'unusable series' => ['/ %', 'invoice-42.pdf'],
    'long series' => [str_repeat('A', 251), str_repeat('A', 248) . '-42.pdf'],
]);

test('getInvoicePdfAttachment returns null and logs when PDF generation fails', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_email_attach_pdf')
        ->atLeast()->once()
        ->andReturn(true);

    $di = container();
    $di['mod_service'] = $di->protect(fn ($name) => match ($name) {
        'system' => $systemService,
        default => throw new RuntimeException("Unexpected service: {$name}"),
    });
    $logger = new Tests\Helpers\TestLogger();
    $di['logger'] = $logger;
    $serviceMock->setDi($di);

    $invoiceModel = createEntity(Invoice::class);

    $serviceMock->shouldReceive('toApiArray')
        ->once()
        ->andThrow(new Exception('boom'));

    $result = $serviceMock->getInvoicePdfAttachment($invoiceModel);

    expect($result)->toBeNull();
    $errors = array_filter($logger->calls, fn ($c): bool => $c['method'] === 'error');
    expect($errors)->not->toBeEmpty();
});

test('exportCSV strips hash from numeric-array headers', function (): void {
    $service = new Service();

    $capturedHeaders = null;
    $factoryMock = Mockery::mock();
    $factoryMock->shouldReceive('create')
        ->once()
        ->andReturnUsing(function (string $table, string $name, array $headers) use (&$capturedHeaders): Symfony\Component\HttpFoundation\Response {
            $capturedHeaders = $headers;

            return new Symfony\Component\HttpFoundation\Response();
        });

    $di = container();
    $di['csv_response_factory'] = $factoryMock;
    $service->setDi($di);

    $service->exportCSV(['hash', 'id', 'buyer_email']);

    expect($capturedHeaders)->not->toContain('hash')
        ->and($capturedHeaders)->toContain('id')
        ->and($capturedHeaders)->toContain('buyer_email');
});

test('exportCSV falls back to defaults when only hash is requested', function (): void {
    $service = new Service();

    $capturedHeaders = null;
    $factoryMock = Mockery::mock();
    $factoryMock->shouldReceive('create')
        ->once()
        ->andReturnUsing(function (string $table, string $name, array $headers) use (&$capturedHeaders): Symfony\Component\HttpFoundation\Response {
            $capturedHeaders = $headers;

            return new Symfony\Component\HttpFoundation\Response();
        });

    $di = container();
    $di['csv_response_factory'] = $factoryMock;
    $service->setDi($di);

    $service->exportCSV(['hash']);

    expect($capturedHeaders)->toContain('id')
        ->and($capturedHeaders)->toContain('buyer_email')
        ->and($capturedHeaders)->not->toContain('hash');
});

test('promoAddToInvoice applies a promo to an order on an unpaid invoice', function (): void {
    $service = new Service();

    $invoice = createEntity(Invoice::class, ['id' => 10, 'client_id' => 3, 'currency' => 'USD']);
    $invoice->setStatus(Invoice::STATUS_UNPAID);

    $order = createEntity(Order::class, [
        'id' => 20,
        'client_id' => 3,
        'product_id' => 5,
        'price' => 100.0,
        'quantity' => 1,
        'discount' => 0.0,
        'currency' => 'USD',
        'config' => ['period' => '1Y'],
        'unpaid_invoice_id' => 10,
    ]);

    $client = createEntity(Client::class, ['id' => 3]);

    $promo = new Box\Mod\Product\Entity\Promo();
    $promoReflection = new ReflectionProperty($promo, 'id');
    $promoReflection->setValue($promo, 7);
    $promo->setCode('ADMIN10')->setRecurring(true)->setType(Box\Mod\Product\Entity\Promo::ABSOLUTE)->setValue(25);

    $product = new Product();
    $productReflection = new ReflectionProperty($product, 'id');
    $productReflection->setValue($product, 5);

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('promoCanBeApplied')->once()->with($promo)->andReturn(true);
    $productService->shouldReceive('isPromoAvailableForClientGroup')->once()->with($promo, $client)->andReturn(true);
    $productService->shouldReceive('canClientUsePromo')->once()->with($client, $promo)->andReturn(true);
    $productService->shouldReceive('findProductById')->once()->with(5)->andReturn($product);
    $productService->shouldReceive('isPromoApplicableToProduct')->once()->andReturn(true);
    $productService->shouldReceive('getProductDiscount')->once()->andReturn(25.0);
    $productService->shouldReceive('clientHasActivePromoApplicationForUpdate')->once()->with($client, $promo)->andReturn(false);
    $productService->shouldReceive('usePromo')->once()->with($promo);
    $productService->shouldReceive('createPromoRedemption')
        ->once()
        ->with(
            $promo,
            $client,
            $order,
            $invoice,
            Box\Mod\Product\Entity\PromoRedemption::PHASE_CHECKOUT,
            25.0,
            'USD',
            Mockery::any(),
            Box\Mod\Product\Entity\PromoRedemption::STATUS_RESERVED
        )
        ->andReturn(1);

    $currencyRepository = Mockery::mock(CurrencyRepository::class);
    $currencyRepository->shouldReceive('getRateByCode')->once()->with('USD')->andReturn(1.0);
    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->shouldReceive('getCurrencyRepository')->once()->andReturn($currencyRepository);

    $clientService = Mockery::mock(ClientService::class);
    $clientService->shouldReceive('isClientTaxable')->once()->with($client)->andReturn(false);

    $invoiceItemRepo = Mockery::mock(InvoiceItemRepository::class);
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->twice()->with(10)->andReturn([]);

    $em = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $em->shouldReceive('wrapInTransaction')->once()->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('persist')->atLeast()->once();
    $em->shouldReceive('flush')->atLeast()->once();

    // Client lookup.
    $clientRepo = Mockery::mock(ClientRepository::class);
    $clientRepo->shouldReceive('find')->once()->with(3)->andReturn($client);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('lockAndGetStatus')->once()->with(10)->andReturn(Invoice::STATUS_UNPAID);
    $em->shouldReceive('getRepository')->andReturnUsing(
        fn (string $class) => match ($class) {
            Client::class => $clientRepo,
            Invoice::class => $invoiceRepo,
            default => $invoiceItemRepo,
        }
    );

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService([
        'product' => $productService,
        'currency' => $currencyService,
        'client' => $clientService,
    ]));
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();
    $service->setDi($di);

    $amount = $service->promoAddToInvoice($invoice, $promo, $order);

    expect($amount)->toEqual(25.0);
    expect((float) $order->getDiscount())->toEqual(25.0);
    expect($order->getPromoId())->toBe(7);
    expect($order->isPromoRecurring())->toBeTrue();
});

test('promoAddToInvoice values a percentage promo from the invoice order line', function (): void {
    $service = new Service();

    $invoice = createEntity(Invoice::class, ['id' => 10, 'client_id' => 3, 'currency' => 'USD']);
    $invoice->setStatus(Invoice::STATUS_UNPAID);

    $order = createEntity(Order::class, [
        'id' => 20,
        'client_id' => 3,
        'product_id' => 5,
        'price' => 100.0,
        'quantity' => 1,
        'discount' => 0.0,
        'currency' => 'USD',
        'config' => ['period' => '1Y'],
        'unpaid_invoice_id' => 10,
    ]);

    $client = createEntity(Client::class, ['id' => 3]);

    $promo = new Box\Mod\Product\Entity\Promo();
    $promoReflection = new ReflectionProperty($promo, 'id');
    $promoReflection->setValue($promo, 7);
    $promo->setCode('ADMIN10')->setRecurring(true)->setType(Box\Mod\Product\Entity\Promo::PERCENTAGE)->setValue(10);

    $product = new Product();
    $productReflection = new ReflectionProperty($product, 'id');
    $productReflection->setValue($product, 5);

    // Repriced line (e.g. renewal): the 10% promo comes off 60.0, not the 100.0 order record.
    $orderLine = createEntity(InvoiceItem::class, [
        'id' => 31,
        'type' => InvoiceItem::TYPE_ORDER,
        'rel_id' => '20',
        'price' => 60.0,
        'quantity' => 1,
        'unit' => 'service',
    ]);

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('promoCanBeApplied')->once()->with($promo)->andReturn(true);
    $productService->shouldReceive('isPromoAvailableForClientGroup')->once()->with($promo, $client)->andReturn(true);
    $productService->shouldReceive('canClientUsePromo')->once()->with($client, $promo)->andReturn(true);
    $productService->shouldReceive('findProductById')->once()->with(5)->andReturn($product);
    $productService->shouldReceive('isPromoApplicableToProduct')->once()->andReturn(true);
    $productService->shouldNotReceive('getProductDiscount');
    $productService->shouldReceive('clientHasActivePromoApplicationForUpdate')->once()->with($client, $promo)->andReturn(false);
    $productService->shouldReceive('usePromo')->once()->with($promo);
    $productService->shouldReceive('createPromoRedemption')
        ->once()
        ->with(
            $promo,
            $client,
            $order,
            $invoice,
            Box\Mod\Product\Entity\PromoRedemption::PHASE_CHECKOUT,
            6.0,
            'USD',
            Mockery::any(),
            Box\Mod\Product\Entity\PromoRedemption::STATUS_RESERVED
        )
        ->andReturn(1);

    $currencyRepository = Mockery::mock(CurrencyRepository::class);
    $currencyRepository->shouldReceive('getRateByCode')->once()->with('USD')->andReturn(1.0);
    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->shouldReceive('getCurrencyRepository')->once()->andReturn($currencyRepository);

    $clientService = Mockery::mock(ClientService::class);
    $clientService->shouldReceive('isClientTaxable')->once()->with($client)->andReturn(false);

    $invoiceItemRepo = Mockery::mock(InvoiceItemRepository::class);
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->atLeast()->once()->with(10)->andReturn([$orderLine]);

    $em = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $em->shouldReceive('wrapInTransaction')->once()->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('persist')->atLeast()->once();
    $em->shouldReceive('flush')->atLeast()->once();

    $clientRepo = Mockery::mock(ClientRepository::class);
    $clientRepo->shouldReceive('find')->once()->with(3)->andReturn($client);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('lockAndGetStatus')->once()->with(10)->andReturn(Invoice::STATUS_UNPAID);
    $em->shouldReceive('getRepository')->andReturnUsing(
        fn (string $class) => match ($class) {
            Client::class => $clientRepo,
            Invoice::class => $invoiceRepo,
            default => $invoiceItemRepo,
        }
    );

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService([
        'product' => $productService,
        'currency' => $currencyService,
        'client' => $clientService,
    ]));
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();
    $service->setDi($di);

    $amount = $service->promoAddToInvoice($invoice, $promo, $order);

    expect($amount)->toEqual(6.0);
    expect((float) $order->getDiscount())->toEqual(6.0);
    expect($order->getPromoId())->toBe(7);
    expect($order->isPromoRecurring())->toBeTrue();
});

test('promoAddToInvoice refuses paid invoices', function (): void {
    $service = new Service();
    $service->setDi(container());

    $invoice = createEntity(Invoice::class, ['id' => 10]);
    $invoice->setStatus(Invoice::STATUS_PAID);
    $promo = new Box\Mod\Product\Entity\Promo();

    expect(fn () => $service->promoAddToInvoice($invoice, $promo))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Promotions can only be applied to unpaid invoices');
});

test('promoRemoveFromInvoice removes a recorded promo', function (): void {
    $service = new Service();

    $invoice = createEntity(Invoice::class, ['id' => 10, 'client_id' => 3, 'currency' => 'USD']);
    $invoice->setStatus(Invoice::STATUS_UNPAID);

    $order = createEntity(Order::class, [
        'id' => 20,
        'price' => 100.0,
        'quantity' => 1,
        'discount' => 25.0,
        'currency' => 'USD',
        'promo_id' => 7,
        'promo_recurring' => true,
        'promo_used' => 1,
        'unpaid_invoice_id' => 10,
    ]);

    $promo = new Box\Mod\Product\Entity\Promo();
    $promoReflection = new ReflectionProperty($promo, 'id');
    $promoReflection->setValue($promo, 7);
    $promo->setCode('ADMIN10')->setRecurring(true);

    $redemption = new Box\Mod\Product\Entity\PromoRedemption();
    $redemption->setPromo($promo)
        ->setPhase(Box\Mod\Product\Entity\PromoRedemption::PHASE_CHECKOUT)
        ->setStatus(Box\Mod\Product\Entity\PromoRedemption::STATUS_RESERVED)
        ->setDiscountAmount(25.0);

    $discountLine = createEntity(InvoiceItem::class, ['id' => 30, 'price' => -25.0, 'unit' => 'discount', 'rel_id' => '20']);

    $redemptionRepo = Mockery::mock(Box\Mod\Product\Repository\PromoRedemptionRepository::class);
    $redemptionRepo->shouldReceive('findBy')->once()->andReturn([$redemption]);
    // No remaining applications after the release.
    $redemptionRepo->shouldReceive('findBy')->once()->andReturn([]);

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('getPromoRedemptionRepository')->andReturn($redemptionRepo);
    $productService->shouldReceive('releaseCheckoutPromoRedemptions')
        ->once()
        ->with($order, $promo, 'admin_removed', $invoice)
        ->andReturn(1);

    $invoiceItemRepo = Mockery::mock(InvoiceItemRepository::class);
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->andReturn([$discountLine]);

    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('lockAndGetStatus')->once()->with(10)->andReturn(Invoice::STATUS_UNPAID);

    $em = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $em->shouldReceive('wrapInTransaction')->once()->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('persist')->atLeast()->once();
    $em->shouldReceive('remove')->once()->with($discountLine);
    $em->shouldReceive('flush')->atLeast()->once();
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($invoiceItemRepo);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['product' => $productService]));
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();
    $service->setDi($di);

    $amount = $service->promoRemoveFromInvoice($invoice, $promo, $order);

    expect($amount)->toEqual(25.0);
    expect((float) $order->getDiscount())->toEqual(0.0);
    expect($order->getPromoId())->toBeNull();
});

test('promoRemoveFromInvoice throws when the promo is not applied', function (): void {
    $service = new Service();

    $invoice = createEntity(Invoice::class, ['id' => 10]);
    $invoice->setStatus(Invoice::STATUS_UNPAID);
    $order = createEntity(Order::class, ['id' => 20, 'unpaid_invoice_id' => 10]);
    $promo = new Box\Mod\Product\Entity\Promo();

    $redemptionRepo = Mockery::mock(Box\Mod\Product\Repository\PromoRedemptionRepository::class);
    $redemptionRepo->shouldReceive('findBy')->once()->andReturn([]);

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('getPromoRedemptionRepository')->once()->andReturn($redemptionRepo);

    $em = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $em->shouldReceive('wrapInTransaction')->once()->andReturnUsing(fn (callable $callback): mixed => $callback());
    $invoiceItemRepo = Mockery::mock(InvoiceItemRepository::class)->shouldIgnoreMissing();
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($invoiceItemRepo);

    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('lockAndGetStatus')->once()->with(10)->andReturn(Invoice::STATUS_UNPAID);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['product' => $productService]));
    $service->setDi($di);

    expect(fn () => $service->promoRemoveFromInvoice($invoice, $promo, $order))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'This promotion is not applied to the selected order');
});

test('promoAddToInvoice aborts when the invoice is paid concurrently', function (): void {
    $service = new Service();

    $invoice = createEntity(Invoice::class, ['id' => 10, 'client_id' => 3, 'currency' => 'USD']);
    $invoice->setStatus(Invoice::STATUS_UNPAID);
    $order = createEntity(Order::class, [
        'id' => 20,
        'product_id' => 5,
        'price' => 100.0,
        'quantity' => 1,
        'currency' => 'USD',
        'config' => [],
        'unpaid_invoice_id' => 10,
    ]);
    $promo = new Box\Mod\Product\Entity\Promo();
    $promo->setType(Box\Mod\Product\Entity\Promo::ABSOLUTE)->setValue(25);

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('promoCanBeApplied')->once()->andReturn(true);
    $productService->shouldReceive('isPromoAvailableForClientGroup')->once()->andReturn(true);
    $productService->shouldReceive('canClientUsePromo')->once()->andReturn(true);
    $productService->shouldReceive('findProductById')->once()->andReturn(new Product());
    $productService->shouldReceive('isPromoApplicableToProduct')->once()->andReturn(true);
    $productService->shouldReceive('getProductDiscount')->once()->andReturn(25.0);
    $productService->shouldNotReceive('usePromo');

    $currencyRepository = Mockery::mock(CurrencyRepository::class);
    $currencyRepository->shouldReceive('getRateByCode')->once()->with('USD')->andReturn(1.0);
    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->shouldReceive('getCurrencyRepository')->once()->andReturn($currencyRepository);

    $client = createEntity(Client::class, ['id' => 3]);
    $clientRepo = Mockery::mock(ClientRepository::class);
    $clientRepo->shouldReceive('find')->once()->with(3)->andReturn($client);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    // A payment committed after the pre-check: the locked status is paid.
    $invoiceRepo->shouldReceive('lockAndGetStatus')->once()->with(10)->andReturn(Invoice::STATUS_PAID);

    $em = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $em->shouldReceive('wrapInTransaction')->once()->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->andReturnUsing(
        fn (string $class) => match ($class) {
            Client::class => $clientRepo,
            Invoice::class => $invoiceRepo,
            default => Mockery::mock(InvoiceItemRepository::class)->shouldIgnoreMissing(),
        }
    );

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService([
        'product' => $productService,
        'currency' => $currencyService,
    ]));
    $service->setDi($di);

    expect(fn () => $service->promoAddToInvoice($invoice, $promo, $order))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Promotions can only be applied to unpaid invoices');
});

test('promoRemoveFromInvoice aborts when the invoice is paid concurrently', function (): void {
    $service = new Service();

    $invoice = createEntity(Invoice::class, ['id' => 10]);
    $invoice->setStatus(Invoice::STATUS_UNPAID);
    $order = createEntity(Order::class, ['id' => 20, 'unpaid_invoice_id' => 10]);
    $promo = new Box\Mod\Product\Entity\Promo();

    $redemptionRepo = Mockery::mock(Box\Mod\Product\Repository\PromoRedemptionRepository::class);
    // The lock aborts before any redemption rows are read.
    $redemptionRepo->shouldNotReceive('findBy');

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('getPromoRedemptionRepository')->andReturn($redemptionRepo);
    $productService->shouldNotReceive('releaseCheckoutPromoRedemptions');

    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('lockAndGetStatus')->once()->with(10)->andReturn(Invoice::STATUS_PAID);

    $em = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $em->shouldReceive('wrapInTransaction')->once()->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['product' => $productService]));
    $service->setDi($di);

    expect(fn () => $service->promoRemoveFromInvoice($invoice, $promo, $order))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Promotions can only be removed from unpaid invoices');
});

test('getInvoicePromoApplications groups redemptions by promo and order', function (): void {
    $service = new Service();

    $invoice = createEntity(Invoice::class, ['id' => 10, 'currency' => 'USD']);
    $invoice->setStatus(Invoice::STATUS_UNPAID);

    $promo = new Box\Mod\Product\Entity\Promo();
    $promoReflection = new ReflectionProperty($promo, 'id');
    $promoReflection->setValue($promo, 7);
    $promo->setCode('ADMIN10');

    $reserved = new Box\Mod\Product\Entity\PromoRedemption();
    $reserved->setPromo($promo)->setClientOrderId(20)
        ->setPhase(Box\Mod\Product\Entity\PromoRedemption::PHASE_CHECKOUT)
        ->setStatus(Box\Mod\Product\Entity\PromoRedemption::STATUS_RESERVED)
        ->setDiscountAmount(15.0);
    $committed = new Box\Mod\Product\Entity\PromoRedemption();
    $committed->setPromo($promo)->setClientOrderId(21)
        ->setPhase(Box\Mod\Product\Entity\PromoRedemption::PHASE_CHECKOUT)
        ->setStatus(Box\Mod\Product\Entity\PromoRedemption::STATUS_COMMITTED)
        ->setDiscountAmount(10.0);

    $redemptionRepo = Mockery::mock(Box\Mod\Product\Repository\PromoRedemptionRepository::class);
    $redemptionRepo->shouldReceive('findBy')->once()->andReturn([$reserved, $committed]);

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('getPromoRedemptionRepository')->once()->andReturn($redemptionRepo);
    $productService->shouldReceive('findPromoById')->twice()->with(7)->andReturn($promo);
    $productService->shouldReceive('getPromoDiscountTitle')->twice()->andReturn('Promotional Code: ADMIN10');

    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['product' => $productService]));
    $service->setDi($di);

    $result = $service->getInvoicePromoApplications($invoice);

    expect($result)->toHaveCount(2);
    expect($result[0])->toMatchArray([
        'promo_id' => 7,
        'code' => 'ADMIN10',
        'order_id' => 20,
        'discount_amount' => 15.0,
        'removable' => true,
    ]);
    expect($result[1])->toMatchArray(['order_id' => 21, 'removable' => false]);
});
test('refundInvoice supports partial line refunds and flips to refunded at full', function (): void {
    $line1 = createEntity(InvoiceItem::class, ['price' => 60.0, 'quantity' => 1, 'taxed' => false]);
    setEntityId($line1, 11);
    $line2 = createEntity(InvoiceItem::class, ['price' => 40.0, 'quantity' => 1, 'taxed' => false]);
    setEntityId($line2, 12);

    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5]);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);
    setEntityId($invoiceModel, 10);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotal')->andReturn(100.0, 40.0, 100.0, 60.0);
    $serviceMock->shouldReceive('getTax')->andReturn(0.0);
    $serviceMock->shouldReceive('countIncome')->twice();
    $serviceMock->shouldReceive('addNote')->times(4);
    $serviceMock->shouldReceive('toApiArray')->andReturn(['id' => 1, 'total' => -40.0]);
    $serviceMock->shouldReceive('extendInvoiceHashLifetime')->twice();

    $events = [];
    $eventDispatcher = new class($events) {
        public function __construct(private array &$events)
        {
        }

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_refund_logic', 'manual')
        ->andReturn('credit_note');
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_hash_lifetime_days', '90')
        ->andReturn(90);
    $systemService->shouldReceive('reserveNextNumericParamValue')
        ->twice()
        ->with('invoice_cn_starting_number', 1)
        ->andReturn(7, 8);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_cn_series', 'CN-')
        ->andReturn('CN-');
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_number_padding')
        ->andReturn(5);
    $systemService->shouldReceive('getCompany')
        ->andReturn([]);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_hash_lifetime_days', '90')
        ->andReturn(90);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_email_attach_pdf')
        ->andReturn(false);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_hash_lifetime_days', '90')
        ->andReturn(90);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')->twice();

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->andReturn([$line1, $line2]);
    $newEntities = [];
    $em->shouldReceive('persist')->atLeast()->once()->andReturnUsing(
        function (object $entity) use ($invoiceModel, &$newEntities): void {
            if ($entity instanceof Invoice && $entity !== $invoiceModel && !in_array($entity, $newEntities, true)) {
                $newEntities[] = $entity;
                setEntityId($entity, 100 + count($newEntities));
            }
        }
    );
    $em->shouldReceive('flush')->atLeast()->once();

    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('lockAndGetStatus')->andReturn(Invoice::STATUS_PAID);
    $invoiceRepo->shouldReceive('findBy')->andReturn([]);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService([
        'system' => $systemService,
        'email' => $emailService,
    ]));
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    expect($serviceMock->refundInvoice($invoiceModel, null, [12 => 1]))->toBeInt();
    expect($events)->toHaveCount(2)
        ->and($events[0])->toBeInstanceOf(BeforeAdminInvoiceRefundEvent::class)
        ->and($events[0]->invoiceId)->toBe(10)
        ->and($events[1])->toBeInstanceOf(AfterAdminInvoiceRefundEvent::class)
        ->and($events[1]->invoiceId)->toBe(10);
    expect($invoiceModel->getStatus())->toBe(Invoice::STATUS_PAID);
    expect((float) $invoiceModel->getRefund())->toEqual(40.0);
    expect($newEntities)->toHaveCount(1);
    expect($newEntities[0]->getCreditNoteForInvoiceId())->toBe(10);

    expect($serviceMock->refundInvoice($invoiceModel, null, [11 => 1]))->toBeInt();
    expect($events)->toHaveCount(4)
        ->and($events[2])->toBeInstanceOf(BeforeAdminInvoiceRefundEvent::class)
        ->and($events[2]->invoiceId)->toBe(10)
        ->and($events[3])->toBeInstanceOf(AfterAdminInvoiceRefundEvent::class)
        ->and($events[3]->invoiceId)->toBe(10);
    expect($invoiceModel->getStatus())->toBe(Invoice::STATUS_REFUNDED);
    expect((float) $invoiceModel->getRefund())->toEqual(100.0);
    expect($newEntities)->toHaveCount(2);
});

test('refundInvoice validates partial refund input', function (): void {
    $line = createEntity(InvoiceItem::class, ['price' => 60.0, 'quantity' => 2, 'taxed' => false]);
    setEntityId($line, 11);
    $discount = createEntity(InvoiceItem::class, ['price' => -10.0, 'quantity' => 1, 'taxed' => false]);
    setEntityId($discount, 12);

    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5]);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);
    setEntityId($invoiceModel, 10);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotal')->andReturn(110.0, 60.0);
    $serviceMock->shouldReceive('getTax')->andReturn(0.0);

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->andReturn([$line, $discount]);
    $em->shouldNotReceive('persist', 'flush');

    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('lockAndGetStatus')->andReturn(Invoice::STATUS_PAID);
    $invoiceRepo->shouldReceive('findBy')->andReturn([]);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);

    $clientRepo = Mockery::mock(ClientRepository::class);
    $clientRepo->shouldReceive('find')->andReturn(null);
    $em->shouldReceive('getRepository')->with(Client::class)->andReturn($clientRepo);

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_refund_logic', 'manual')
        ->andReturn('credit_note');
    $systemService->shouldReceive('reserveNextNumericParamValue')
        ->andReturn(7);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_cn_series', 'CN-')
        ->andReturn('CN-');
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_hash_lifetime_days', '90')
        ->andReturn(90);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_number_padding')
        ->andReturn(5);
    $systemService->shouldReceive('getCompany')
        ->andReturn([]);

    $events = [];
    $eventDispatcher = new class($events) {
        public function __construct(private array &$events)
        {
        }

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['system' => $systemService]));
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->refundInvoice($invoiceModel, null, [99 => 1]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'was not found');
    expect(fn () => $serviceMock->refundInvoice($invoiceModel, null, [12 => 1]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Only charge lines');
    expect(fn () => $serviceMock->refundInvoice($invoiceModel, null, [11 => 5]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'exceeds the remaining refundable quantity');
    expect(fn () => $serviceMock->refundInvoice($invoiceModel, null, [11 => 0]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'No invoice lines selected');
    expect($events)->toHaveCount(4);
    foreach ($events as $event) {
        expect($event)->toBeInstanceOf(BeforeAdminInvoiceRefundEvent::class)
            ->and($event->invoiceId)->toBe(10);
    }
});

test('debitInvoice issues a payable debit note linked to the original', function (): void {
    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5, 'currency' => 'USD']);
    $invoiceModel->setIssued(true);
    $invoiceModel->setStatus(Invoice::STATUS_UNPAID);
    setEntityId($invoiceModel, 10);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('countIncome')->once();
    $serviceMock->shouldReceive('addNote')->times(3);
    $serviceMock->shouldReceive('toApiArray')->andReturn(['id' => 1, 'total' => 25.0]);
    $serviceMock->shouldReceive('extendInvoiceHashLifetime')->once();

    $eventDispatcher = new class {
        public array $events = [];

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_due_days')
        ->andReturn('5');
    $systemService->shouldReceive('reserveNextNumericParamValue')
        ->once()
        ->with('invoice_dn_starting_number', 1)
        ->andReturn(3);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_dn_series', 'DN-')
        ->andReturn('DN-');
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_hash_lifetime_days', '90')
        ->andReturn(90);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_number_padding')
        ->andReturn(5);
    $systemService->shouldReceive('getCompany')
        ->andReturn([]);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_email_attach_pdf')
        ->andReturn(false);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')
        ->once()
        ->withArgs(fn (array $email): bool => $email['code'] === 'mod_invoice_debited'
            && isset($email['invoice'], $email['original_invoice']));

    $em = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $debitNote = null;
    $em->shouldReceive('persist')->atLeast()->once()->andReturnUsing(
        function (object $entity) use ($invoiceModel, &$debitNote): void {
            if ($entity instanceof Invoice && $entity !== $invoiceModel) {
                $debitNote = $entity;
                setEntityId($entity, 55);
            }
        }
    );
    $em->shouldReceive('flush')->atLeast()->once();

    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('lockAndGetState')
        ->andReturn(['status' => Invoice::STATUS_UNPAID, 'issued' => true]);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService([
        'system' => $systemService,
        'email' => $emailService,
    ]));
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    $items = [
        ['title' => 'Undercharge correction', 'price' => 25, 'quantity' => 1, 'taxed' => false],
        ['title' => '', 'price' => 10, 'quantity' => 1],
    ];
    expect($serviceMock->debitInvoice($invoiceModel, $items, 'customNote'))->toBe(55);
    expect($invoiceModel->getStatus())->toBe(Invoice::STATUS_UNPAID);
    expect($eventDispatcher->events)->toHaveCount(2)
        ->and($eventDispatcher->events[0])->toBeInstanceOf(BeforeAdminInvoiceDebitEvent::class)
        ->and($eventDispatcher->events[0]->invoiceId)->toBe(10)
        ->and($eventDispatcher->events[1])->toBeInstanceOf(AfterAdminInvoiceDebitEvent::class)
        ->and($eventDispatcher->events[1]->invoiceId)->toBe(10)
        ->and($eventDispatcher->events[1]->debitNoteId)->toBe(55);

    expect($debitNote)->not->toBeNull();
    expect($debitNote->getStatus())->toBe(Invoice::STATUS_UNPAID);
    expect($debitNote->isIssued())->toBeTrue();
    expect($debitNote->getDebitNoteForInvoiceId())->toBe(10);
    expect($debitNote->getSerie())->toBe('DN-');
    expect($debitNote->getNr())->toBe('3');
});

test('debitInvoice refuses ineligible invoices and lines', function (): void {
    $cases = [
        'unissued' => [false, Invoice::STATUS_UNPAID, null, [['title' => 'X', 'price' => 5]]],
        'canceled' => [true, Invoice::STATUS_CANCELED, null, [['title' => 'X', 'price' => 5]]],
        'refunded' => [true, Invoice::STATUS_REFUNDED, null, [['title' => 'X', 'price' => 5]]],
        'credit note' => [true, Invoice::STATUS_REFUNDED, 7, [['title' => 'X', 'price' => 5]]],
    ];

    foreach ($cases as [$issued, $status, $creditLink, $items]) {
        $service = new Service();
        $invoice = createEntity(Invoice::class, ['clientId' => 5]);
        $invoice->setIssued($issued);
        $invoice->setStatus($status);
        $invoice->setCreditNoteForInvoiceId($creditLink);
        setEntityId($invoice, 10);

        $di = container();
        $service->setDi($di);

        expect(fn () => $service->debitInvoice($invoice, $items))
            ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Only issued unpaid or paid invoices can be debited');
    }

    $service = new Service();
    $invoice = createEntity(Invoice::class, ['clientId' => 5]);
    $invoice->setIssued(true);
    $invoice->setStatus(Invoice::STATUS_UNPAID);
    setEntityId($invoice, 10);
    $di = container();
    $service->setDi($di);

    expect(fn () => $service->debitInvoice($invoice, []))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'No debit lines given');
    expect(fn () => $service->debitInvoice($invoice, [['title' => '   ', 'price' => 5]]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'No debit lines given');
    expect(fn () => $service->debitInvoice($invoice, [['title' => 'X', 'price' => 0]]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'positive amount');
});

test('isInvoiceEditable gates issued invoices by setting', function (): void {
    // [issued, status, mode, expected]
    $cases = [
        [false, Invoice::STATUS_UNPAID, 'strict', true],
        [false, Invoice::STATUS_UNPAID, 'relaxed', true],
        [true, Invoice::STATUS_UNPAID, 'strict', false],
        [true, Invoice::STATUS_UNPAID, 'relaxed', true],
        [true, Invoice::STATUS_PAID, 'relaxed', false],
        [false, Invoice::STATUS_PAID, 'relaxed', false],
        [true, Invoice::STATUS_REFUNDED, 'relaxed', false],
        [true, Invoice::STATUS_CANCELED, 'relaxed', false],
    ];

    foreach ($cases as [$issued, $status, $mode, $expected]) {
        $service = new Service();
        $invoice = createEntity(Invoice::class);
        $invoice->setIssued($issued);
        $invoice->setStatus($status);

        $systemMock = Mockery::mock(SystemService::class);
        $systemMock->shouldReceive('getParamValue')->with('invoice_immutability', null)->andReturn($mode);

        $di = container();
        $di['mod_service'] = $di->protect(moduleService(['system' => $systemMock]));
        $service->setDi($di);

        expect($service->isInvoiceEditable($invoice))->toBe($expected);
    }
});

test('isImmutabilityRelaxed falls back to legacy keys before migration', function (): void {
    $service = new Service();
    $systemMock = Mockery::mock(SystemService::class);
    $systemMock->shouldReceive('getParamValue')->with('invoice_immutability', null)->andReturn(null);
    $systemMock->shouldReceive('getParamValue')->with('invoice_allow_edit_unpaid', false)->andReturn('1');
    $systemMock->shouldReceive('getParamValue')->with('invoice_allow_delete_approved', false)->andReturn('0');

    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['system' => $systemMock]));
    $service->setDi($di);

    expect($service->isImmutabilityRelaxed())->toBeTrue();

    $migratedMock = Mockery::mock(SystemService::class);
    $migratedMock->shouldReceive('getParamValue')->with('invoice_immutability', null)->andReturn('strict');
    $migratedMock->shouldNotReceive('getParamValue')->with('invoice_allow_edit_unpaid', Mockery::any());
    $migratedMock->shouldNotReceive('getParamValue')->with('invoice_allow_delete_approved', Mockery::any());

    $migratedDi = container();
    $migratedDi['mod_service'] = $migratedDi->protect(moduleService(['system' => $migratedMock]));
    $service->setDi($migratedDi);

    expect($service->isImmutabilityRelaxed())->toBeFalse();
});

test('updateInvoice refuses to edit a locked invoice', function (): void {
    foreach ([Invoice::STATUS_UNPAID, Invoice::STATUS_PAID] as $status) {
        $service = new Service();
        $invoice = createEntity(Invoice::class, ['id' => 10]);
        $invoice->setIssued(true);
        $invoice->setStatus($status);

        $systemMock = Mockery::mock(SystemService::class);
        $systemMock->shouldReceive('getParamValue')->andReturn(false);

        $di = container();
        $di['mod_service'] = $di->protect(moduleService(['system' => $systemMock]));
        $service->setDi($di);

        expect(fn () => $service->updateInvoice($invoice, ['notes' => 'Edited']))
            ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'can no longer be edited');
    }
});

test('updateInvoice resends an issued invoice after editing it', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 10, 'clientId' => 5]);
    $invoice->setIssued(true);
    $invoice->setStatus(Invoice::STATUS_UNPAID);

    $systemMock = Mockery::mock(SystemService::class);
    $systemMock->shouldReceive('getParamValue')->with('invoice_immutability', null)->andReturn('relaxed');

    $itemInvoiceServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $itemInvoiceServiceMock->shouldNotReceive('addNew', 'update');

    [$em] = invoiceItemEmAndRepo();
    $eventDispatcher = new class {
        public array $events = [];

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService([
        'system' => $systemMock,
        'invoice:invoiceitem' => $itemInvoiceServiceMock,
    ]));
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('resendUpdatedInvoice')->once()->with($invoice);
    $serviceMock->setDi($di);

    expect($serviceMock->updateInvoice($invoice, ['notes' => 'Edited']))->toBeTrue()
        ->and($eventDispatcher->events)->toHaveCount(2)
        ->and($eventDispatcher->events[0]->changedFields)->toBe(['notes'])
        ->and($eventDispatcher->events[1])->toBeInstanceOf(AfterAdminInvoiceUpdateEvent::class);
});

test('updateInvoice does not resend a draft invoice', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 10, 'clientId' => 5]);
    $invoice->setIssued(false);
    $invoice->setStatus(Invoice::STATUS_UNPAID);

    $itemInvoiceServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $itemInvoiceServiceMock->shouldNotReceive('addNew', 'update');

    [$em] = invoiceItemEmAndRepo();
    $eventDispatcher = new class {
        public array $events = [];

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['invoice:invoiceitem' => $itemInvoiceServiceMock]));
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldNotReceive('resendUpdatedInvoice');
    $serviceMock->setDi($di);

    expect($serviceMock->updateInvoice($invoice, ['notes' => 'Edited']))->toBeTrue()
        ->and($eventDispatcher->events)->toHaveCount(2)
        ->and($eventDispatcher->events[0]->changedFields)->toBe(['notes'])
        ->and($eventDispatcher->events[1])->toBeInstanceOf(AfterAdminInvoiceUpdateEvent::class);
});

test('deleteInvoiceByAdmin only deletes unissued unpaid invoices', function (): void {
    $locked = [
        [true, Invoice::STATUS_UNPAID],
        [false, Invoice::STATUS_PAID],
        [true, Invoice::STATUS_PAID],
        [true, Invoice::STATUS_CANCELED],
    ];
    foreach ($locked as [$issued, $status]) {
        $service = new Service();
        $invoice = createEntity(Invoice::class, ['id' => 10]);
        $invoice->setIssued($issued);
        $invoice->setStatus($status);

        $systemMock = Mockery::mock(SystemService::class);
        $systemMock->shouldReceive('getParamValue')->with('invoice_immutability', null)->andReturn('strict');

        $di = container();
        $di['mod_service'] = $di->protect(moduleService(['system' => $systemMock]));
        $service->setDi($di);

        expect(fn () => $service->deleteInvoiceByAdmin($invoice))
            ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Only unissued, unpaid invoices (drafts) can be deleted');
    }

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $invoice = createEntity(Invoice::class, ['id' => 10]);
    $invoice->setIssued(false);
    $invoice->setStatus(Invoice::STATUS_UNPAID);

    $eventDispatcher = new class {
        public array $events = [];

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $di = container();
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);
    $serviceMock->shouldReceive('rmInvoice')->once()->with($invoice, true, false, false, null, null)->andReturn(true);

    expect($serviceMock->deleteInvoiceByAdmin($invoice))->toBeTrue()
        ->and($eventDispatcher->events)->toHaveCount(2)
        ->and($eventDispatcher->events[0])->toBeInstanceOf(BeforeAdminInvoiceDeleteEvent::class)
        ->and($eventDispatcher->events[1])->toBeInstanceOf(AfterAdminInvoiceDeleteEvent::class);
});

test('deleteInvoiceByAdmin reports a cleanup refusal instead of a delete', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 10]);
    $invoice->setIssued(false);
    $invoice->setStatus(Invoice::STATUS_UNPAID);

    $eventDispatcher = new class {
        public array $events = [];

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('rmInvoice')
        ->once()
        ->with($invoice, true, false, true, null, null)
        ->andReturn(false);

    $di = container();
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    expect($serviceMock->deleteInvoiceByAdmin($invoice, true))->toBeFalse()
        // The intent event still fires, but a policy skip is not a removal, so
        // no completion event and no journal entry claim one happened.
        ->and($eventDispatcher->events)->toHaveCount(1)
        ->and($eventDispatcher->events[0])->toBeInstanceOf(BeforeAdminInvoiceDeleteEvent::class);
});

test('debitInvoice writes nothing when lines are invalid', function (): void {
    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5]);
    $invoiceModel->setIssued(true);
    $invoiceModel->setStatus(Invoice::STATUS_UNPAID);
    setEntityId($invoiceModel, 10);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $eventDispatcher = new class {
        public array $events = [];

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    // Strict entity manager: any write attempt fails the test.
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldNotReceive('wrapInTransaction', 'persist', 'flush');

    $di = container();
    $di['em'] = $em;
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->debitInvoice($invoiceModel, [['title' => 'X', 'price' => 0]]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'positive amount');
    expect(fn () => $serviceMock->debitInvoice($invoiceModel, [['title' => '', 'price' => 5]]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'No debit lines given');
    expect($eventDispatcher->events)->toHaveCount(2)
        ->and($eventDispatcher->events[0])->toBeInstanceOf(BeforeAdminInvoiceDebitEvent::class)
        ->and($eventDispatcher->events[1])->toBeInstanceOf(BeforeAdminInvoiceDebitEvent::class);
});

test('refundInvoice enforces per-line remaining quantities across partials', function (): void {
    $line = createEntity(InvoiceItem::class, ['price' => 40.0, 'quantity' => 1, 'taxed' => false]);
    setEntityId($line, 12);

    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5]);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);
    setEntityId($invoiceModel, 10);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    // The original totals 40 while the credit note only credits 20, so the
    // first refund stays partial and the repeat hits the remaining check.
    $serviceMock->shouldReceive('getTotal')->andReturn(40.0, 20.0);
    $serviceMock->shouldReceive('getTax')->andReturn(0.0);
    $serviceMock->shouldReceive('countIncome')->once();
    $serviceMock->shouldReceive('addNote')->twice();
    $serviceMock->shouldReceive('toApiArray')->andReturn(['id' => 1, 'total' => -40.0]);
    $serviceMock->shouldReceive('extendInvoiceHashLifetime')->once();

    $events = [];
    $eventDispatcher = new class($events) {
        public function __construct(private array &$events)
        {
        }

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_refund_logic', 'manual')
        ->andReturn('credit_note');
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_hash_lifetime_days', '90')
        ->andReturn(90);
    $systemService->shouldReceive('reserveNextNumericParamValue')
        ->andReturn(7);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_cn_series', 'CN-')
        ->andReturn('CN-');
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_number_padding')
        ->andReturn(5);
    $systemService->shouldReceive('getCompany')
        ->andReturn([]);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_email_attach_pdf')
        ->andReturn(false);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')->once();

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->andReturn([$line]);
    $em->shouldReceive('persist')->atLeast()->once();
    $em->shouldReceive('flush')->atLeast()->once();

    $creditedItem = createEntity(InvoiceItem::class, ['quantity' => 1]);
    $creditedItem->setRefundedItemId(12);

    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('lockAndGetStatus')->andReturn(Invoice::STATUS_PAID);
    $invoiceRepo->shouldReceive('findBy')->andReturn([], [$creditedItem]);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService([
        'system' => $systemService,
        'email' => $emailService,
    ]));
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    expect($serviceMock->refundInvoice($invoiceModel, null, [12 => 1]))->toBeInt();
    expect($events)->toHaveCount(2)
        ->and($events[0])->toBeInstanceOf(BeforeAdminInvoiceRefundEvent::class)
        ->and($events[0]->invoiceId)->toBe(10)
        ->and($events[1])->toBeInstanceOf(AfterAdminInvoiceRefundEvent::class)
        ->and($events[1]->invoiceId)->toBe(10);
    expect(fn () => $serviceMock->refundInvoice($invoiceModel, null, [12 => 1]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'remaining');
    expect($events)->toHaveCount(3)
        ->and($events[2])->toBeInstanceOf(BeforeAdminInvoiceRefundEvent::class)
        ->and($events[2]->invoiceId)->toBe(10);
});

test('attachOrderToInvoice attaches an existing pending order as an order line', function (): void {
    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5, 'currency' => 'USD']);
    $invoiceModel->setIssued(true);
    $invoiceModel->setStatus(Invoice::STATUS_UNPAID);
    setEntityId($invoiceModel, 10);

    $order = createEntity(Order::class, ['clientId' => 5, 'currency' => 'USD']);
    $order->setStatus(Order::STATUS_PENDING_SETUP);
    setEntityId($order, 42);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('resendUpdatedInvoice')->once()->with($invoiceModel);
    $serviceMock->shouldReceive('addNote')->once()->with($invoiceModel, 'Order #42 attached.');

    $eventDispatcher = new class {
        public array $events = [];

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_immutability', null)->andReturn('relaxed');

    $invoiceItemServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $invoiceItemServiceMock->shouldReceive('generateFromOrder')->once()->andReturnNull();

    $orderRepo = Mockery::mock(OrderRepository::class);
    $orderRepo->shouldReceive('find')->with(42)->andReturn($order);
    $orderRepo->shouldReceive('lockAndGetUnpaidInvoiceId')->once()->with(42, true)->andReturnNull();

    $em = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository(['status' => Invoice::STATUS_UNPAID, 'issued' => true]));
    $em->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepo);
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('getConnection')->andReturn(Mockery::mock(Connection::class)->shouldIgnoreMissing());

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService([
        'system' => $systemService,
        'invoice:invoiceitem' => $invoiceItemServiceMock,
    ]));
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    expect($serviceMock->attachOrderToInvoice($invoiceModel, ['order_id' => 42]))->toBe(42)
        ->and($eventDispatcher->events)->toHaveCount(2)
        ->and($eventDispatcher->events[0])->toBeInstanceOf(BeforeAdminInvoiceAttachOrderEvent::class)
        ->and($eventDispatcher->events[0]->invoiceId)->toBe(10)
        ->and($eventDispatcher->events[1])->toBeInstanceOf(AfterAdminInvoiceAttachOrderEvent::class)
        ->and($eventDispatcher->events[1]->invoiceId)->toBe(10)
        ->and($eventDispatcher->events[1]->orderId)->toBe(42);
});

test('attachOrderToInvoice does not resend a draft invoice', function (): void {
    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5, 'currency' => 'USD']);
    $invoiceModel->setIssued(false);
    $invoiceModel->setStatus(Invoice::STATUS_UNPAID);
    setEntityId($invoiceModel, 11);

    $order = createEntity(Order::class, ['clientId' => 5, 'currency' => 'USD']);
    $order->setStatus(Order::STATUS_PENDING_SETUP);
    setEntityId($order, 42);

    // Drafts are always editable without the opt-in setting, and sending is
    // left to the issue path.
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldNotReceive('resendUpdatedInvoice');
    $serviceMock->shouldReceive('addNote')->once()->with($invoiceModel, 'Order #42 attached.');

    $eventDispatcher = new class {
        public array $events = [];

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $invoiceItemServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $invoiceItemServiceMock->shouldReceive('generateFromOrder')->once()->andReturnNull();

    $orderRepo = Mockery::mock(OrderRepository::class);
    $orderRepo->shouldReceive('find')->with(42)->andReturn($order);
    $orderRepo->shouldReceive('lockAndGetUnpaidInvoiceId')->once()->with(42, true)->andReturnNull();

    $em = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository(['status' => Invoice::STATUS_UNPAID, 'issued' => false]));
    $em->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepo);
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('getConnection')->andReturn(Mockery::mock(Connection::class)->shouldIgnoreMissing());

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService([
        'invoice:invoiceitem' => $invoiceItemServiceMock,
    ]));
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    expect($serviceMock->attachOrderToInvoice($invoiceModel, ['order_id' => 42]))->toBe(42)
        ->and($eventDispatcher->events)->toHaveCount(2)
        ->and($eventDispatcher->events[0])->toBeInstanceOf(BeforeAdminInvoiceAttachOrderEvent::class)
        ->and($eventDispatcher->events[0]->invoiceId)->toBe(11)
        ->and($eventDispatcher->events[1])->toBeInstanceOf(AfterAdminInvoiceAttachOrderEvent::class)
        ->and($eventDispatcher->events[1]->invoiceId)->toBe(11)
        ->and($eventDispatcher->events[1]->orderId)->toBe(42);
});

test('attachOrderToInvoice refuses locked invoices and invalid orders', function (): void {
    // Locked invoice is rejected before any write.
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    $eventDispatcher = new class {
        public array $events = [];

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_immutability', null)->andReturn('strict');

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldNotReceive('wrapInTransaction', 'persist', 'flush');

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['system' => $systemService]));
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    $locked = createEntity(Invoice::class, ['clientId' => 5]);
    $locked->setIssued(true);
    $locked->setStatus(Invoice::STATUS_UNPAID);
    setEntityId($locked, 10);

    expect(fn () => $serviceMock->attachOrderToInvoice($locked, ['order_id' => 42]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'can no longer be edited');

    // Payload shape is validated before anything is written.
    $editable = createEntity(Invoice::class, ['clientId' => 5, 'currency' => 'USD']);
    $editable->setIssued(false);
    $editable->setStatus(Invoice::STATUS_UNPAID);
    setEntityId($editable, 11);

    expect(fn () => $serviceMock->attachOrderToInvoice($editable, []))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Product was not passed');
    expect(fn () => $serviceMock->attachOrderToInvoice($editable, ['order_id' => 42, 'product_id' => 7]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'either an order or product');

    // Order state is validated inside the transaction; the line is never added.
    $cases = [
        'foreign client' => [['clientId' => 6, 'currency' => 'USD', 'status' => Order::STATUS_PENDING_SETUP, 'invoice' => null], 'does not belong'],
        'already attached' => [['clientId' => 5, 'currency' => 'USD', 'status' => Order::STATUS_PENDING_SETUP, 'invoice' => 9], 'already attached'],
        'not pending' => [['clientId' => 5, 'currency' => 'USD', 'status' => Order::STATUS_ACTIVE, 'invoice' => null], 'Only pending orders'],
        'currency mismatch' => [['clientId' => 5, 'currency' => 'EUR', 'status' => Order::STATUS_PENDING_SETUP, 'invoice' => null], 'currency'],
    ];

    foreach ($cases as [$props, $message]) {
        $order = createEntity(Order::class, ['clientId' => $props['clientId'], 'currency' => $props['currency']]);
        $order->setStatus($props['status']);
        $order->setUnpaidInvoiceId($props['invoice']);
        setEntityId($order, 42);

        $orderRepo = Mockery::mock(OrderRepository::class);
        $orderRepo->shouldReceive('find')->with(42)->andReturn($order);
        $orderRepo->shouldReceive('lockAndGetUnpaidInvoiceId')->once()->with(42, true)->andReturnNull();

        $txEm = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
        $txEm->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
        $txEm->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository(['status' => Invoice::STATUS_UNPAID, 'issued' => false]));
        $txEm->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepo);
        $txEm->shouldReceive('refresh')->byDefault();
        $txEm->shouldReceive('getConnection')->andReturn(Mockery::mock(Connection::class)->shouldIgnoreMissing());

        $itemService = Mockery::mock(ServiceInvoiceItem::class);
        $itemService->shouldNotReceive('generateFromOrder');

        $txDi = container();
        $txDi['em'] = $txEm;
        $txDi['mod_service'] = $txDi->protect(moduleService(['invoice:invoiceitem' => $itemService]));
        $txDi['event_dispatcher'] = $eventDispatcher;
        $txDi['logger'] = new Tests\Helpers\TestLogger();
        $serviceMock->setDi($txDi);

        expect(fn () => $serviceMock->attachOrderToInvoice($editable, ['order_id' => 42]))
            ->toThrow(FOSSBilling\Core\Exception\InformationException::class, $message);
    }

    expect($eventDispatcher->events)->toHaveCount(7);
    foreach ($eventDispatcher->events as $event) {
        expect($event)->toBeInstanceOf(BeforeAdminInvoiceAttachOrderEvent::class);
    }
});

test('reissueInvoice cancels the original and moves its lines to a numbered replacement', function (): void {
    $dueAt = new DateTimeImmutable('2026-10-01 00:00:00');
    $original = createEntity(Invoice::class, ['clientId' => 5, 'currency' => 'USD']);
    $original->setIssued(true);
    $original->setStatus(Invoice::STATUS_UNPAID);
    $original->setDueAt($dueAt);
    setEntityId($original, 10);

    $orderLine = createEntity(InvoiceItem::class, ['price' => 100.0, 'quantity' => 1, 'taxed' => false]);
    $orderLine->setType(InvoiceItem::TYPE_ORDER);
    $orderLine->setRelId('42');
    $orderLine->setTask(InvoiceItem::TASK_ACTIVATE);
    $orderLine->setTitle('E2E hosting');
    setEntityId($orderLine, 20);

    $customLine = createEntity(InvoiceItem::class, ['price' => -10.0, 'quantity' => 1, 'taxed' => false]);
    $customLine->setType(InvoiceItem::TYPE_CUSTOM);
    $customLine->setTask(InvoiceItem::TASK_VOID);
    $customLine->setTitle('E2E discount');
    setEntityId($customLine, 21);

    $orphanDiscount = createEntity(InvoiceItem::class, ['price' => -5.0, 'quantity' => 1, 'taxed' => false]);
    $orphanDiscount->setType(InvoiceItem::TYPE_CUSTOM);
    $orphanDiscount->setTask(InvoiceItem::TASK_VOID);
    $orphanDiscount->setTitle('Discount: orphan');
    $orphanDiscount->setUnit('discount');
    $orphanDiscount->setRelId('43');
    setEntityId($orphanDiscount, 22);

    $order = createEntity(Order::class, ['clientId' => 5, 'currency' => 'USD']);
    $order->setStatus(Order::STATUS_PENDING_SETUP);
    setEntityId($order, 42);

    // Points at the original without a line, but its discount line below
    // was copied: the backing redemption moves with the discount.
    $straggler = createEntity(Order::class, ['clientId' => 5, 'currency' => 'USD']);
    $straggler->setStatus(Order::STATUS_PENDING_SETUP);
    setEntityId($straggler, 43);

    // Points at the original with no copied discount: its promo hold is
    // freed and it is unpointed so it invoices normally again.
    $naked = createEntity(Order::class, ['clientId' => 5, 'currency' => 'USD']);
    $naked->setStatus(Order::STATUS_PENDING_SETUP);
    setEntityId($naked, 44);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('resendUpdatedInvoice')->once();
    $serviceMock->shouldReceive('addNote')->twice();

    $eventDispatcher = new class {
        public array $events = [];

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('reserveNextNumericParamValue')->with('invoice_starting_number')->andReturn(8);
    $systemService->shouldReceive('getParamValue')->with('invoice_series')->andReturn('FB-');
    $systemService->shouldReceive('getParamValue')->with('invoice_hash_lifetime_days', '90')->andReturn(90);
    $systemService->shouldReceive('getParamValue')->with('invoice_send_cancel_email', '0')->andReturn('1');

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('transferReservedPromoRedemptionsForOrders')->once()->with([42, 43], Mockery::type(Invoice::class));
    $productService->shouldReceive('releaseReservedPromoRedemptionsForOrder')->once()->with($naked, 'invoice_reissued');

    $orderService = Mockery::mock(OrderService::class);
    $replacement = null;
    $orderService->shouldReceive('setUnpaidInvoice')->once()->withArgs(
        function (Order $o, Invoice $inv) use ($order, &$replacement): bool {
            $replacement = $inv;

            return $o === $order && $inv instanceof Invoice;
        }
    );
    $orderService->shouldReceive('unsetUnpaidInvoice')->twice();

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')
        ->once()
        ->withArgs(fn (array $email): bool => $email['code'] === 'mod_invoice_canceled'
            && ($email['replacement_invoice']['id'] ?? null) === 11);

    $invoiceItemRepo = Mockery::mock(InvoiceItemRepository::class);
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->with(10)->andReturn([$orderLine, $customLine, $orphanDiscount]);

    $orderRepo = Mockery::mock(OrderRepository::class);
    $orderRepo->shouldReceive('find')->with(42)->andReturn($order);
    $orderRepo->shouldReceive('findByUnpaidInvoiceId')->with(10)->andReturn([$straggler, $naked]);
    $orderService->shouldReceive('getOrderRepository')->andReturn($orderRepo);

    $em = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $em->shouldReceive('getConnection')->andReturn(container()['em']->getConnection());
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository(['status' => Invoice::STATUS_UNPAID, 'issued' => true]));
    $em->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepo);
    $em->shouldReceive('refresh')->byDefault();
    $newInvoice = null;
    $copiedItems = [];
    $em->shouldReceive('persist')->atLeast()->once()->andReturnUsing(
        function (object $entity) use ($original, &$newInvoice, &$copiedItems): void {
            if ($entity instanceof Invoice && $entity !== $original) {
                $newInvoice = $entity;
                setEntityId($entity, 11);
            }
            if ($entity instanceof InvoiceItem) {
                $copiedItems[] = $entity;
            }
        }
    );
    $em->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService([
        'system' => $systemService,
        'product' => $productService,
        'order' => $orderService,
        'email' => $emailService,
    ]));
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);
    $serviceMock->shouldReceive('getInvoiceItemRepository')->andReturn($invoiceItemRepo);
    $serviceMock->shouldReceive('toApiArray')
        ->atLeast()->once()
        ->andReturnUsing(static fn (Invoice $inv): array => ['id' => $inv->getId()]);
    $serviceMock->shouldReceive('withBillingRecipient')
        ->atLeast()->once()
        ->andReturnUsing(static fn (array $email): array => $email);
    $serviceMock->shouldReceive('getInvoicePdfAttachment')->atLeast()->once()->andReturnNull();
    $serviceMock->shouldReceive('recordJournalEvent')
        ->once()
        ->with($original, InvoiceEvent::TYPE_REISSUED, Mockery::type('array'));

    expect($serviceMock->reissueInvoice($original, []))->toBe(11)
        ->and($eventDispatcher->events)->toHaveCount(2)
        ->and($eventDispatcher->events[0])->toBeInstanceOf(BeforeAdminInvoiceReissueEvent::class)
        ->and($eventDispatcher->events[0]->invoiceId)->toBe(10)
        ->and($eventDispatcher->events[1])->toBeInstanceOf(AfterAdminInvoiceReissueEvent::class)
        ->and($eventDispatcher->events[1]->invoiceId)->toBe(10)
        ->and($eventDispatcher->events[1]->replacementInvoiceId)->toBe(11);
    expect($original->getStatus())->toBe(Invoice::STATUS_CANCELED);
    expect($original->getReplacedByInvoiceId())->toBe(11);

    expect($newInvoice)->not->toBeNull();
    expect($newInvoice->getReplacesInvoiceId())->toBe(10);
    expect($newInvoice->isIssued())->toBeTrue();
    expect($newInvoice->getStatus())->toBe(Invoice::STATUS_UNPAID);
    expect($newInvoice->getNr())->toBe('8');
    expect($newInvoice->getSerie())->toBe('FB-');
    expect($newInvoice->getDueAt())->toBe($dueAt);
    expect($replacement)->toBe($newInvoice);

    // Copied lines keep their legacy rel_id and gain the derived order_id,
    // so the typed linkage survives even when the source predates backfill.
    expect($copiedItems)->toHaveCount(3);
    $copiedByRelId = [];
    foreach ($copiedItems as $copied) {
        $copiedByRelId[(string) $copied->getRelId()] = $copied;
    }
    expect($copiedByRelId['42']->getOrderId())->toBe(42);
    expect($copiedByRelId['43']->getOrderId())->toBe(43);
    expect($copiedByRelId['']->getOrderId())->toBeNull();
});

test('reissueInvoice uses the validated order for both links', function (string $legacyId, ?int $typedId): void {
    $original = createEntity(Invoice::class, ['clientId' => 5, 'currency' => 'USD']);
    $original->setIssued(true);
    $original->setStatus(Invoice::STATUS_UNPAID);
    setEntityId($original, 10);

    $orderLine = createEntity(InvoiceItem::class, ['price' => 100.0, 'quantity' => 1, 'taxed' => false]);
    $orderLine->setType(InvoiceItem::TYPE_ORDER);
    $orderLine->setRelId($legacyId);
    $orderLine->setOrderId($typedId);
    $orderLine->setTask(InvoiceItem::TASK_ACTIVATE);
    setEntityId($orderLine, 20);

    $order = createEntity(Order::class, ['clientId' => 5]);
    setEntityId($order, 7);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('resendUpdatedInvoice')->once();
    $serviceMock->shouldReceive('addNote')->twice();
    $serviceMock->shouldReceive('recordJournalEvent')->once();

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('reserveNextNumericParamValue')->with('invoice_starting_number')->andReturn(8);
    $systemService->shouldReceive('getParamValue')->with('invoice_series')->andReturn('FB-');
    $systemService->shouldReceive('getParamValue')->with('invoice_hash_lifetime_days', '90')->andReturn(90);
    $systemService->shouldReceive('getParamValue')->with('invoice_send_cancel_email', '0')->andReturn('0');

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('transferReservedPromoRedemptionsForOrders')->once()->with([7], Mockery::type(Invoice::class));

    $orderService = Mockery::mock(OrderService::class);
    $orderService->shouldReceive('setUnpaidInvoice')->once()->with($order, Mockery::type(Invoice::class));

    $invoiceItemRepo = Mockery::mock(InvoiceItemRepository::class);
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->with(10)->andReturn([$orderLine]);

    $orderRepo = Mockery::mock(OrderRepository::class);
    $orderRepo->shouldReceive('find')->with(7)->andReturn($order);
    $orderRepo->shouldReceive('findByUnpaidInvoiceId')->with(10)->andReturn([]);
    $orderService->shouldReceive('getOrderRepository')->andReturn($orderRepo);

    $em = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $em->shouldReceive('getConnection')->andReturn(container()['em']->getConnection());
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository(['status' => Invoice::STATUS_UNPAID, 'issued' => true]));
    $em->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepo);
    $copiedItems = [];
    $em->shouldReceive('persist')->atLeast()->once()->andReturnUsing(
        function (object $entity) use (&$copiedItems): void {
            if ($entity instanceof InvoiceItem) {
                $copiedItems[] = $entity;
            }
        }
    );
    $em->shouldReceive('flush')->atLeast()->once();

    $eventDispatcher = new class {
        public array $events = [];

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService([
        'system' => $systemService,
        'product' => $productService,
        'order' => $orderService,
    ]));
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);
    $serviceMock->shouldReceive('getInvoiceItemRepository')->andReturn($invoiceItemRepo);

    expect($serviceMock->reissueInvoice($original, []))->toBeInt()
        ->and($copiedItems)->toHaveCount(1)
        ->and($copiedItems[0]->getRelId())->toBe('7')
        ->and($copiedItems[0]->getOrderId())->toBe(7);
})->with([
    'padded historical link' => ['07', null],
    'typed link overrides legacy value' => ['8', 7],
]);

test('reissueInvoice refuses an order line whose reference names no order', function (): void {
    $original = createEntity(Invoice::class, ['clientId' => 5, 'currency' => 'USD']);
    $original->setIssued(true);
    $original->setStatus(Invoice::STATUS_UNPAID);
    setEntityId($original, 10);

    // A loose cast would read this as order 7 and link the wrong order to the
    // replacement. The derivation rule resolves it to nothing, so the reissue
    // is refused before anything is replaced.
    $orderLine = createEntity(InvoiceItem::class, ['price' => 100.0, 'quantity' => 1, 'taxed' => false]);
    $orderLine->setType(InvoiceItem::TYPE_ORDER);
    $orderLine->setRelId('7.5');
    setEntityId($orderLine, 20);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('reserveNextNumericParamValue')->with('invoice_starting_number')->andReturn(8);
    $systemService->shouldReceive('getParamValue')->with('invoice_series')->andReturn('FB-');
    $systemService->shouldReceive('getParamValue')->with('invoice_hash_lifetime_days', '90')->andReturn(90);

    $productService = Mockery::mock(ProductService::class);
    $orderService = Mockery::mock(OrderService::class);

    $invoiceItemRepo = Mockery::mock(InvoiceItemRepository::class);
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->with(10)->andReturn([$orderLine]);

    // The reference resolves to nothing, so no order lookup runs at all.
    $orderRepo = Mockery::mock(OrderRepository::class);
    $orderRepo->shouldNotReceive('find');
    $orderService->shouldReceive('getOrderRepository')->andReturn($orderRepo);

    $em = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $em->shouldReceive('getConnection')->andReturn(container()['em']->getConnection());
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository(['status' => Invoice::STATUS_UNPAID, 'issued' => true]));
    $em->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepo);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService([
        'system' => $systemService,
        'product' => $productService,
        'order' => $orderService,
    ]));
    $di['event_dispatcher'] = new class {
        public array $events = [];

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);
    $serviceMock->shouldReceive('getInvoiceItemRepository')->andReturn($invoiceItemRepo);

    expect(fn () => $serviceMock->reissueInvoice($original, []))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Order #7.5 attached to this invoice could not be found');
});

test('reissueInvoice refuses drafts, paid invoices, notes, and double reissue', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    $eventDispatcher = new class {
        public array $events = [];

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldNotReceive('wrapInTransaction', 'persist', 'flush');

    $di = container();
    $di['em'] = $em;
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    $draft = createEntity(Invoice::class, ['clientId' => 5]);
    $draft->setIssued(false);
    $draft->setStatus(Invoice::STATUS_UNPAID);
    setEntityId($draft, 10);
    expect(fn () => $serviceMock->reissueInvoice($draft))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Only issued unpaid');

    $paid = createEntity(Invoice::class, ['clientId' => 5]);
    $paid->setIssued(true);
    $paid->setStatus(Invoice::STATUS_PAID);
    setEntityId($paid, 10);
    expect(fn () => $serviceMock->reissueInvoice($paid))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Only issued unpaid');

    $note = createEntity(Invoice::class, ['clientId' => 5]);
    $note->setIssued(true);
    $note->setStatus(Invoice::STATUS_REFUNDED);
    $note->setCreditNoteForInvoiceId(7);
    setEntityId($note, 10);
    expect(fn () => $serviceMock->reissueInvoice($note))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Only issued unpaid');

    $already = createEntity(Invoice::class, ['clientId' => 5]);
    $already->setIssued(true);
    $already->setStatus(Invoice::STATUS_UNPAID);
    $already->setReplacedByInvoiceId(11);
    setEntityId($already, 10);
    expect(fn () => $serviceMock->reissueInvoice($already))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'already been reissued');

    expect($eventDispatcher->events)->toHaveCount(4);
    foreach ($eventDispatcher->events as $event) {
        expect($event)->toBeInstanceOf(BeforeAdminInvoiceReissueEvent::class)
            ->and($event->invoiceId)->toBe(10);
    }
});

test('cancelInvoice voids an issued unpaid invoice without replacement', function (): void {
    $original = createEntity(Invoice::class, ['clientId' => 5, 'currency' => 'USD']);
    $original->setIssued(true);
    $original->setStatus(Invoice::STATUS_UNPAID);
    setEntityId($original, 10);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    $eventDispatcher = new class {
        public array $events = [];

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('releaseReservedPromoRedemptionsForInvoice')->once()->with($original, 'invoice_canceled');
    $productService->shouldReceive('releaseReservedStockForInvoice')->once()->with($original, 'invoice_canceled');

    $txRepo = Mockery::mock(TransactionRepository::class);
    $txRepo->shouldReceive('detachFromInvoice')->once()->with(10);

    $invoiceRepo = invoiceLockingRepository(['status' => Invoice::STATUS_UNPAID, 'issued' => true]);
    $invoiceRepo->shouldReceive('find')->with(10)->andReturn($original);

    $em = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($txRepo);
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('persist')->atLeast()->once();
    $em->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['product' => $productService]));
    $di['event_dispatcher'] = $eventDispatcher;
    $logger = new Tests\Helpers\TestLogger();
    $di['logger'] = $logger;
    $serviceMock->setDi($di);
    $serviceMock->shouldReceive('recordJournalEvent')
        ->once()
        ->with($original, InvoiceEvent::TYPE_CANCELED, ['reason' => 'Client gone']);

    expect($serviceMock->cancelInvoice($original, ['reason' => 'Client gone']))->toBeTrue()
        ->and($original->getStatus())->toBe(Invoice::STATUS_CANCELED)
        ->and($eventDispatcher->events)->toHaveCount(2)
        ->and($eventDispatcher->events[0])->toBeInstanceOf(BeforeAdminInvoiceCancelEvent::class)
        ->and($eventDispatcher->events[0]->invoiceId)->toBe(10)
        ->and($eventDispatcher->events[1])->toBeInstanceOf(AfterAdminInvoiceCancelEvent::class)
        ->and($eventDispatcher->events[1]->invoiceId)->toBe(10)
        // Staff activity feed entry (via the logger bridge).
        ->and($logger->calls)->toContain([
            'method' => 'info',
            'params' => ['Canceled invoice #{invoice_id} without replacement', ['invoice_id' => 10]],
        ]);
});

test('cancelInvoice emails the client when void notifications are opted in', function (): void {
    $original = createEntity(Invoice::class, ['clientId' => 5, 'currency' => 'USD']);
    $original->setIssued(true);
    $original->setStatus(Invoice::STATUS_UNPAID);
    setEntityId($original, 10);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('toApiArray')->andReturn(['id' => 10, 'serie_nr' => 'FOSS00001']);

    $eventDispatcher = new class {
        public array $events = [];

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('releaseReservedPromoRedemptionsForInvoice')->once();
    $productService->shouldReceive('releaseReservedStockForInvoice')->once();

    $txRepo = Mockery::mock(TransactionRepository::class);
    $txRepo->shouldReceive('detachFromInvoice')->once()->with(10);

    $invoiceRepo = invoiceLockingRepository(['status' => Invoice::STATUS_UNPAID, 'issued' => true]);
    $invoiceRepo->shouldReceive('find')->with(10)->andReturn($original);

    $em = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($txRepo);
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('persist')->atLeast()->once();
    $em->shouldReceive('flush')->atLeast()->once();

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_send_cancel_email', '0')
        ->andReturn('1');
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_email_attach_pdf')
        ->andReturn(false);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')
        ->once()
        ->withArgs(fn (array $email): bool => $email['code'] === 'mod_invoice_canceled'
            && $email['to_client'] === 5
            && ($email['reason'] ?? null) === 'Client gone');

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService([
        'product' => $productService,
        'system' => $systemService,
        'email' => $emailService,
    ]));
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    expect($serviceMock->cancelInvoice($original, ['reason' => 'Client gone']))->toBeTrue();
});

test('cancelInvoice stays silent for guest invoices even when opted in', function (): void {
    $original = createEntity(Invoice::class, ['clientId' => null, 'currency' => 'USD']);
    $original->setIssued(true);
    $original->setStatus(Invoice::STATUS_UNPAID);
    setEntityId($original, 10);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    $eventDispatcher = new class {
        public array $events = [];

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $productService = Mockery::mock(ProductService::class);
    $productService->shouldReceive('releaseReservedPromoRedemptionsForInvoice')->once();
    $productService->shouldReceive('releaseReservedStockForInvoice')->once();

    $txRepo = Mockery::mock(TransactionRepository::class);
    $txRepo->shouldReceive('detachFromInvoice')->once()->with(10);

    $invoiceRepo = invoiceLockingRepository(['status' => Invoice::STATUS_UNPAID, 'issued' => true]);
    $invoiceRepo->shouldReceive('find')->with(10)->andReturn($original);

    $em = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($txRepo);
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('persist')->atLeast()->once();
    $em->shouldReceive('flush')->atLeast()->once();

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldNotReceive('sendTemplate');

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService([
        'product' => $productService,
        'email' => $emailService,
    ]));
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    expect($serviceMock->cancelInvoice($original))->toBeTrue()
        ->and($original->getStatus())->toBe(Invoice::STATUS_CANCELED);
});

test('issuing an invoice freezes buyer details from the live client', function (): void {
    $invoiceModel = createEntity(Invoice::class, ['client_id' => 5]);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('extendInvoiceHashLifetime')->once();
    $serviceMock->shouldReceive('getNextInvoiceNumber')
        ->once()
        ->andReturn(9);

    $eventDispatcher = new class {
        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            return $event;
        }
    };

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_series')
        ->andReturn('FOSS');
    $systemService->shouldReceive('getCompany')
        ->once()
        ->andReturn([
            'name' => 'Acme',
            'vat_number' => 'VAT1',
            'number' => 'NUM1',
            'address_1' => 'Street',
            'address_2' => '',
            'address_3' => '',
            'tel' => '123',
            'email' => 'acme@example.com',
        ]);

    $clientService = Mockery::mock(ClientService::class);
    $clientService->shouldReceive('toApiArray')
        ->once()
        ->andReturn([
            'first_name' => 'Live',
            'last_name' => 'Buyer',
            'company' => 'Buyer Co',
            'company_vat' => 'BUY_VAT',
            'company_number' => 'BUY_NUM',
            'address_1' => 'Addr1',
            'address_2' => 'Addr2',
            'city' => 'Town',
            'state' => 'TS',
            'country' => 'US',
            'phone_cc' => 'CC-1',
            'phone' => '555',
            'email' => 'buyer@example.com',
            'postcode' => '12345',
        ]);

    $di = container();
    $di['em']->shouldReceive('persist')->atLeast()->once();
    $di['em']->shouldReceive('flush')->atLeast()->once();
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod_service'] = $di->protect(fn ($serviceName) => match (strtolower((string) $serviceName)) {
        'system' => $systemService,
        'client' => $clientService,
        default => Mockery::mock()->shouldIgnoreMissing(),
    });
    $serviceMock->setDi($di);

    expect($serviceMock->issueInvoice($invoiceModel, []))->toBeTrue()
        ->and($invoiceModel->getNr())->toBe('9')
        ->and($invoiceModel->getBuyerFirstName())->toBe('Live')
        ->and($invoiceModel->getBuyerCompanyVat())->toBe('BUY_VAT')
        ->and($invoiceModel->getBuyerAddress())->toBe('Addr1 Addr2')
        ->and($invoiceModel->getBuyerPhone())->toBe('CC-1 555')
        ->and($invoiceModel->getBuyerZip())->toBe('12345');
});

test('issuing a legacy numbered draft keeps its number', function (): void {
    $invoiceModel = createEntity(Invoice::class);
    $invoiceModel->setSerie('FOSS');
    $invoiceModel->setNr('5');

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('extendInvoiceHashLifetime')->once();
    // A draft that already holds a number must not touch the counter.
    $serviceMock->shouldReceive('getNextInvoiceNumber')->never();

    $eventDispatcher = new class {
        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            return $event;
        }
    };

    $di = container();
    $di['em']->shouldReceive('persist')->atLeast()->once();
    $di['em']->shouldReceive('flush')->atLeast()->once();
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getCompany')
        ->once()
        ->andReturn([
            'name' => 'Acme',
            'vat_number' => 'VAT1',
            'number' => 'NUM1',
            'address_1' => 'Street',
            'address_2' => '',
            'address_3' => '',
            'tel' => '123',
            'email' => 'acme@example.com',
        ]);
    $di['mod_service'] = $di->protect(fn (): object => $systemService);
    $serviceMock->setDi($di);

    expect($serviceMock->issueInvoice($invoiceModel, []))->toBeTrue()
        ->and($invoiceModel->isIssued())->toBeTrue()
        ->and($invoiceModel->getNr())->toBe('5')
        ->and($invoiceModel->getSerie())->toBe('FOSS')
        ->and($invoiceModel->getSellerCompany())->toBe('Acme');
});

test('cancelInvoice refuses drafts, paid invoices, notes, and reissued invoices', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    $eventDispatcher = new class {
        public array $events = [];

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldNotReceive('wrapInTransaction', 'persist', 'flush');

    $di = container();
    $di['em'] = $em;
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    $draft = createEntity(Invoice::class, ['clientId' => 5]);
    $draft->setIssued(false);
    $draft->setStatus(Invoice::STATUS_UNPAID);
    setEntityId($draft, 10);
    expect(fn () => $serviceMock->cancelInvoice($draft))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Only issued unpaid invoices can be canceled');

    $paid = createEntity(Invoice::class, ['clientId' => 5]);
    $paid->setIssued(true);
    $paid->setStatus(Invoice::STATUS_PAID);
    setEntityId($paid, 10);
    expect(fn () => $serviceMock->cancelInvoice($paid))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Only issued unpaid invoices can be canceled');

    $note = createEntity(Invoice::class, ['clientId' => 5]);
    $note->setIssued(true);
    $note->setStatus(Invoice::STATUS_UNPAID);
    $note->setCreditNoteForInvoiceId(7);
    setEntityId($note, 10);
    expect(fn () => $serviceMock->cancelInvoice($note))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Only issued unpaid invoices can be canceled');

    $already = createEntity(Invoice::class, ['clientId' => 5]);
    $already->setIssued(true);
    $already->setStatus(Invoice::STATUS_UNPAID);
    $already->setReplacedByInvoiceId(11);
    setEntityId($already, 10);
    expect(fn () => $serviceMock->cancelInvoice($already))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Only issued unpaid invoices can be canceled');

    expect($eventDispatcher->events)->toHaveCount(4);
    foreach ($eventDispatcher->events as $event) {
        expect($event)->toBeInstanceOf(BeforeAdminInvoiceCancelEvent::class)
            ->and($event->invoiceId)->toBe(10);
    }
});

test('isInvoiceCancellable and isDeletableByAdmin gate cancel and delete', function (): void {
    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_immutability', null)->andReturn('strict');

    $service = new Service();
    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['system' => $systemService]));
    $service->setDi($di);

    $draft = createEntity(Invoice::class, ['clientId' => 5]);
    $draft->setIssued(false);
    $draft->setStatus(Invoice::STATUS_UNPAID);
    expect($service->isInvoiceCancellable($draft))->toBeFalse();
    expect($service->isDeletableByAdmin($draft))->toBeTrue();

    $issued = createEntity(Invoice::class, ['clientId' => 5]);
    $issued->setIssued(true);
    $issued->setStatus(Invoice::STATUS_UNPAID);
    expect($service->isInvoiceCancellable($issued))->toBeTrue();
    expect($service->isDeletableByAdmin($issued))->toBeFalse();

    $paid = createEntity(Invoice::class, ['clientId' => 5]);
    $paid->setIssued(true);
    $paid->setStatus(Invoice::STATUS_PAID);
    expect($service->isInvoiceCancellable($paid))->toBeFalse();
    expect($service->isDeletableByAdmin($paid))->toBeFalse();

    $canceled = createEntity(Invoice::class, ['clientId' => 5]);
    $canceled->setIssued(true);
    $canceled->setStatus(Invoice::STATUS_CANCELED);
    expect($service->isInvoiceCancellable($canceled))->toBeFalse();
    expect($service->isDeletableByAdmin($canceled))->toBeFalse();

    $note = createEntity(Invoice::class, ['clientId' => 5]);
    $note->setIssued(true);
    $note->setStatus(Invoice::STATUS_UNPAID);
    $note->setCreditNoteForInvoiceId(7);
    expect($service->isInvoiceCancellable($note))->toBeFalse();
    expect($service->isDeletableByAdmin($note))->toBeFalse();
});

test('deleteInvoiceByAdmin honors invoice immutability', function (): void {
    $makeService = function (string $mode): array {
        $serviceMock = Mockery::mock(Service::class)->makePartial();

        $eventDispatcher = new class {
            public array $events = [];

            public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
            {
                $this->events[] = $event;

                return $event;
            }
        };

        $systemService = Mockery::mock(SystemService::class);
        $systemService->shouldReceive('getParamValue')->with('invoice_immutability', null)->andReturn($mode);

        $di = container();
        $di['mod_service'] = $di->protect(moduleService(['system' => $systemService]));
        $di['event_dispatcher'] = $eventDispatcher;
        $di['logger'] = new Tests\Helpers\TestLogger();
        $serviceMock->setDi($di);

        return [$serviceMock, $eventDispatcher];
    };

    // Issued unpaid invoice: refused when strict …
    [$offService, $offEvents] = $makeService('strict');
    $issued = createEntity(Invoice::class, ['clientId' => 5]);
    $issued->setIssued(true);
    $issued->setStatus(Invoice::STATUS_UNPAID);
    setEntityId($issued, 10);
    expect(fn () => $offService->deleteInvoiceByAdmin($issued))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Only unissued, unpaid invoices (drafts) can be deleted');
    expect($offEvents->events)->toHaveCount(0);

    // … but deleted when relaxed.
    [$onService, $onEvents] = $makeService('relaxed');
    $issuedOn = createEntity(Invoice::class, ['clientId' => 5]);
    $issuedOn->setIssued(true);
    $issuedOn->setStatus(Invoice::STATUS_UNPAID);
    setEntityId($issuedOn, 10);
    $onService->shouldReceive('rmInvoice')->once()->with($issuedOn, true, false, false, null, null)->andReturn(true);
    expect($onService->deleteInvoiceByAdmin($issuedOn))->toBeTrue()
        ->and($onEvents->events)->toHaveCount(2)
        ->and($onEvents->events[0])->toBeInstanceOf(BeforeAdminInvoiceDeleteEvent::class)
        ->and($onEvents->events[1])->toBeInstanceOf(AfterAdminInvoiceDeleteEvent::class);

    // Canceled invoices need relaxed mode too.
    [$canceledService, $canceledEvents] = $makeService('relaxed');
    $canceled = createEntity(Invoice::class, ['clientId' => 5]);
    $canceled->setIssued(true);
    $canceled->setStatus(Invoice::STATUS_CANCELED);
    setEntityId($canceled, 11);
    $canceledService->shouldReceive('rmInvoice')->once()->with($canceled, true, false, false, null, null)->andReturn(true);
    expect($canceledService->deleteInvoiceByAdmin($canceled))->toBeTrue()
        ->and($canceledEvents->events)->toHaveCount(2);

    // Paid invoices are never deletable, even when relaxed.
    [$paidService, $paidEvents] = $makeService('relaxed');
    $paid = createEntity(Invoice::class, ['clientId' => 5]);
    $paid->setIssued(true);
    $paid->setStatus(Invoice::STATUS_PAID);
    setEntityId($paid, 12);
    expect(fn () => $paidService->deleteInvoiceByAdmin($paid))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Only unissued, unpaid invoices (drafts) can be deleted');
    expect($paidEvents->events)->toHaveCount(0);
});

test('updateInvoice refuses identity changes on issued invoices even when relaxed', function (): void {
    $service = new Service();
    $invoice = createEntity(Invoice::class, ['id' => 10, 'serie' => 'FB-', 'nr' => '42']);
    $invoice->setIssued(true);
    $invoice->setStatus(Invoice::STATUS_UNPAID);

    $systemMock = Mockery::mock(SystemService::class);
    $systemMock->shouldReceive('getParamValue')->with('invoice_immutability', null)->andReturn('relaxed');

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldNotReceive('wrapInTransaction', 'persist', 'flush');

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['system' => $systemMock]));
    $di['event_dispatcher'] = Mockery::mock(EventDispatcher::class)->shouldIgnoreMissing();
    $service->setDi($di);

    // Rewriting the number, series, status, or issue state of an issued invoice
    // is refused even though relaxed content edits are allowed.
    expect(fn () => $service->updateInvoice($invoice, ['nr' => '43']))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'locked once issued');
    expect(fn () => $service->updateInvoice($invoice, ['serie' => 'XX-']))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'locked once issued');
    expect(fn () => $service->updateInvoice($invoice, ['status' => Invoice::STATUS_PAID]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'locked once issued');
    expect(fn () => $service->updateInvoice($invoice, ['issued' => false]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'locked once issued');
});

test('updateInvoice ignores snapshot params since parties freeze at issuance', function (): void {
    $service = new Service();
    $invoice = createEntity(Invoice::class, ['id' => 10, 'serie' => 'FB-', 'nr' => '42']);
    $invoice->setIssued(true);
    $invoice->setStatus(Invoice::STATUS_UNPAID);

    $systemMock = Mockery::mock(SystemService::class);
    $systemMock->shouldReceive('getParamValue')->with('invoice_immutability', null)->andReturn('strict');

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldNotReceive('wrapInTransaction', 'persist', 'flush');

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['system' => $systemMock]));
    $di['event_dispatcher'] = Mockery::mock(EventDispatcher::class)->shouldIgnoreMissing();
    $service->setDi($di);

    // Issued invoices reject all edits in strict mode, snapshot fields included.
    expect(fn () => $service->updateInvoice($invoice, ['buyer_first_name' => 'Grace']))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'can no longer be edited');
});

test('updateInvoice changing the tax rate moves the computed total', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 13]);
    $invoice->setIssued(false);
    $invoice->setStatus(Invoice::STATUS_UNPAID);
    $invoice->setTaxrate('20');
    $invoice->setTaxname('VAT');

    $item = createEntity(InvoiceItem::class, ['price' => '100.00', 'quantity' => 1, 'taxed' => true]);

    $itemServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $itemServiceMock->shouldReceive('getTotal')->atLeast()->once()->andReturn(100.0);

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->atLeast()->once()->andReturn([$item]);
    $em->shouldReceive('persist')->atLeast()->once();
    $em->shouldReceive('flush')->atLeast()->once();

    $systemMock = Mockery::mock(SystemService::class);
    $systemMock->shouldReceive('getParamValue')->with('invoice_immutability', null)->andReturn('strict');

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(function ($serviceName, $sub = '') use ($itemServiceMock, $systemMock) {
        if ($serviceName == 'system') {
            return $systemMock;
        }
        if (strtolower((string) $sub) === 'gatewayfees') {
            return Mockery::mock(ServiceGatewayFees::class)->shouldIgnoreMissing();
        }

        return $itemServiceMock;
    });
    $di['event_dispatcher'] = Mockery::mock(EventDispatcher::class)->shouldIgnoreMissing();
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('recordJournalEvent')->once();
    $serviceMock->setDi($di);

    expect($serviceMock->getTotalWithTax($invoice))->toBe(120.0);

    expect($serviceMock->updateInvoice($invoice, ['taxrate' => '10']))->toBeTrue()
        ->and($serviceMock->getTotalWithTax($invoice))->toBe(110.0);
});

test('updateInvoice refuses non-lifecycle statuses on drafts', function (): void {
    $service = new Service();
    $invoice = createEntity(Invoice::class, ['id' => 11]);
    $invoice->setIssued(false);
    $invoice->setStatus(Invoice::STATUS_UNPAID);

    $systemMock = Mockery::mock(SystemService::class);
    $systemMock->shouldReceive('getParamValue')->with('invoice_immutability', null)->andReturn('strict');

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldNotReceive('wrapInTransaction', 'persist', 'flush');

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['system' => $systemMock]));
    $di['event_dispatcher'] = Mockery::mock(EventDispatcher::class)->shouldIgnoreMissing();
    $service->setDi($di);

    // paid, refunded, and free-form strings would put the draft in a state
    // the payment, refund, and issuance paths never expect a draft to be in.
    foreach ([Invoice::STATUS_PAID, Invoice::STATUS_REFUNDED, 'approved', 'whatever'] as $status) {
        expect(fn () => $service->updateInvoice($invoice, ['status' => $status]))
            ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Draft invoices can only be unpaid or canceled');
    }
});

test('updateInvoice refuses to flip the issued flag', function (): void {
    $service = new Service();
    $invoice = createEntity(Invoice::class, ['id' => 10]);
    $invoice->setIssued(false);
    $invoice->setStatus(Invoice::STATUS_UNPAID);

    $systemMock = Mockery::mock(SystemService::class);
    $systemMock->shouldReceive('getParamValue')->with('invoice_immutability', null)->andReturn('strict');

    [, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository(['status' => Invoice::STATUS_UNPAID, 'issued' => false]));
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($invoiceItemRepo);
    $em->shouldReceive('refresh')->byDefault();

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['system' => $systemMock]));
    $di['event_dispatcher'] = Mockery::mock(EventDispatcher::class)->shouldIgnoreMissing();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    // Issuance runs through issueInvoice(): flipping the flag here would
    // mint a numberless, snapshot-less, journal-less "issued" invoice.
    expect(fn () => $service->updateInvoice($invoice, ['issued' => 1]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'issue action');
    expect($invoice->isIssued())->toBeFalse();
});

test('updateInvoice accepts an unchanged issued flag', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('recordJournalEvent')->once();

    $invoice = createEntity(Invoice::class, ['id' => 10]);
    $invoice->setIssued(false);
    $invoice->setStatus(Invoice::STATUS_UNPAID);

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->andReturn([]);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository(['status' => Invoice::STATUS_UNPAID, 'issued' => false]));
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('persist')->atLeast()->once();
    $em->shouldReceive('flush')->atLeast()->once();

    $systemMock = Mockery::mock(SystemService::class);
    $systemMock->shouldReceive('getParamValue')->with('invoice_immutability', null)->andReturn('strict');

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['system' => $systemMock]));
    $di['event_dispatcher'] = Mockery::mock(EventDispatcher::class)->shouldIgnoreMissing();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    expect($serviceMock->updateInvoice($invoice, ['issued' => 0, 'notes' => 'kept']))->toBeTrue()
        ->and($invoice->isIssued())->toBeFalse()
        ->and($invoice->getNotes())->toBe('kept');
});

test('issueInvoice refuses drafts that are not unpaid', function (): void {
    $invoice = createEntity(Invoice::class, ['clientId' => 5]);
    $invoice->setIssued(false);
    $invoice->setStatus(Invoice::STATUS_CANCELED);
    setEntityId($invoice, 12);

    $em = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository(['status' => Invoice::STATUS_CANCELED, 'issued' => false]));
    $em->shouldReceive('refresh')->byDefault();

    $di = container();
    $em->shouldReceive('getConnection')->andReturn($di['em']->getConnection());
    unset($di['em']);
    $di['em'] = $em;
    $di['event_dispatcher'] = Mockery::mock(EventDispatcher::class)->shouldIgnoreMissing();

    $service = new Service();
    $service->setDi($di);

    expect(fn () => $service->issueInvoice($invoice, []))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Only unpaid draft invoices can be issued');
    expect($invoice->isIssued())->toBeFalse();
});

test('promoAddToInvoice and promoRemoveFromInvoice refuse locked issued invoices', function (): void {
    $service = new Service();

    $systemMock = Mockery::mock(SystemService::class);
    $systemMock->shouldReceive('getParamValue')->with('invoice_immutability', null)->andReturn('strict');

    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['system' => $systemMock]));
    $service->setDi($di);

    $invoice = createEntity(Invoice::class, ['id' => 10]);
    $invoice->setIssued(true);
    $invoice->setStatus(Invoice::STATUS_UNPAID);
    $promo = new Box\Mod\Product\Entity\Promo();

    expect(fn () => $service->promoAddToInvoice($invoice, $promo))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'can no longer be edited');
    expect(fn () => $service->promoRemoveFromInvoice($invoice, $promo))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'can no longer be edited');
});

test('expired cleanup isolates a concurrently-changed invoice and keeps going', function (): void {
    $systemServiceMock = Mockery::mock(SystemService::class);
    $systemServiceMock->shouldReceive('getParamValue')
        ->with('remove_after_days')
        ->andReturn(30);

    $draft = createEntity(Invoice::class, ['id' => 11]);
    $draft->setIssued(false);
    $draft->setStatus(Invoice::STATUS_UNPAID);

    $changed = createEntity(Invoice::class, ['id' => 12]);
    $changed->setIssued(false);
    $changed->setStatus(Invoice::STATUS_UNPAID);

    $invoiceServiceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    // The first invoice changed concurrently (issued after the listing
    // read); the lock recheck refuses the delete but the batch continues.
    $invoiceServiceMock->shouldReceive('isInvoiceCancellable')->andReturn(false);
    $invoiceServiceMock->shouldReceive('rmInvoice')
        ->once()
        ->with($changed, true)
        ->andThrow(new FOSSBilling\Core\Exception\InformationException('Only unissued, unpaid invoices (drafts) can be deleted'));
    $invoiceServiceMock->shouldReceive('rmInvoice')
        ->once()
        ->with($draft, true)
        ->andReturn(true);

    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('findUnpaidOlderThan')
        ->with(30)
        ->once()
        ->andReturn([$changed, $draft]);
    $di['mod_service'] = $di->protect(fn (string $name = ''): object => match (strtolower($name)) {
        'system' => $systemServiceMock,
        'invoice' => $invoiceServiceMock,
        default => Mockery::mock()->shouldIgnoreMissing(),
    });
    $logger = new Tests\Helpers\TestLogger();
    $di['logger'] = $logger;

    $invoiceServiceMock->setDi($di);
    $invoiceServiceMock->removeExpiredUnpaidInvoices(new AfterAdminCronRunEvent());

    expect($logger->calls)->toContain([
        'method' => 'warning',
        'params' => ['Could not expire unpaid invoice #{id}: {message}', ['id' => 12, 'message' => 'Only unissued, unpaid invoices (drafts) can be deleted']],
    ]);
});

test('removeExpiredUnpaidInvoices does nothing when retention is not configured', function (): void {
    $systemServiceMock = Mockery::mock(SystemService::class);
    $systemServiceMock->shouldReceive('getParamValue')
        ->with('remove_after_days')
        ->andReturn(null);

    $invoiceServiceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $invoiceServiceMock->shouldNotReceive('cancelInvoice', 'rmInvoice');

    $di = container();
    $di['mod_service'] = $di->protect(fn (string $name = ''): object => match (strtolower($name)) {
        'system' => $systemServiceMock,
        'invoice' => $invoiceServiceMock,
        default => Mockery::mock()->shouldIgnoreMissing(),
    });

    $invoiceServiceMock->setDi($di);
    $invoiceServiceMock->removeExpiredUnpaidInvoices(new AfterAdminCronRunEvent());
});

test('healMissingJournalEntries is a no-op without a database connection', function (): void {
    $service = new Service();
    $logger = new Tests\Helpers\TestLogger();

    $di = container();
    unset($di['em']);
    $di['logger'] = $logger;
    $service->setDi($di);

    $service->healMissingJournalEntries(new AfterAdminCronRunEvent());

    expect($logger->calls)->toBe([]);
});

test('healMissingJournalEntries keeps cron failures local', function (): void {
    $service = new Service();

    $dbal = Mockery::mock(Connection::class);
    $dbal->shouldReceive('createSchemaManager')->andThrow(new RuntimeException('dbal unavailable'));

    $logger = new Tests\Helpers\TestLogger();

    $di = container();
    $di['em']->shouldReceive('getConnection')->andReturn($dbal);
    $di['logger'] = $logger;
    $service->setDi($di);

    $service->healMissingJournalEntries(new AfterAdminCronRunEvent());

    expect($logger->calls)->toContain([
        'method' => 'warning',
        'params' => ['Invoice journal healing failed: {message}', ['message' => 'dbal unavailable']],
    ]);
});

test('removeExpiredUnpaidInvoices voids issued invoices, deletes drafts, and skips notes', function (): void {
    $systemServiceMock = Mockery::mock(SystemService::class);
    $systemServiceMock->shouldReceive('getParamValue')
        ->with('remove_after_days')
        ->atLeast()->once()
        ->andReturn(30);

    $issued = createEntity(Invoice::class, ['id' => 10]);
    $issued->setIssued(true);
    $issued->setStatus(Invoice::STATUS_UNPAID);

    $draft = createEntity(Invoice::class, ['id' => 11]);
    $draft->setIssued(false);
    $draft->setStatus(Invoice::STATUS_UNPAID);

    $note = createEntity(Invoice::class, ['id' => 12]);
    $note->setIssued(true);
    $note->setStatus(Invoice::STATUS_UNPAID);
    $note->setDebitNoteForInvoiceId(7);

    $invoiceServiceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $invoiceServiceMock->shouldReceive('cancelInvoice')
        ->once()
        ->with($issued, Mockery::type('array'))
        ->andReturn(true);
    $invoiceServiceMock->shouldReceive('rmInvoice')
        ->once()
        ->with($draft, true)
        ->andReturn(true);
    $invoiceServiceMock->shouldNotReceive('cancelInvoice')->with($note, Mockery::any());
    $invoiceServiceMock->shouldNotReceive('rmInvoice')->with($note);

    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('findUnpaidOlderThan')
        ->with(30)
        ->once()
        ->andReturn([$issued, $draft, $note]);
    $di['mod_service'] = $di->protect(fn (string $name = ''): object => match (strtolower($name)) {
        'system' => $systemServiceMock,
        'invoice' => $invoiceServiceMock,
        default => Mockery::mock()->shouldIgnoreMissing(),
    });
    $di['logger'] = new Tests\Helpers\TestLogger();

    $invoiceServiceMock->setDi($di);
    $invoiceServiceMock->removeExpiredUnpaidInvoices(new AfterAdminCronRunEvent());
});

test('recordJournalEvent stores a trimmed snapshot of the invoice', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 10, 'client_id' => 5]);
    $invoice->setGateway(createEntity(PayGateway::class, ['id' => 3, 'name' => 'Manual payment']));

    $apiArray = [
        'serie_nr' => 'FOSS00010',
        'status' => Invoice::STATUS_UNPAID,
        'issued' => true,
        'subtotal' => 20.0,
        'tax' => 5.0,
        'total' => 25.0,
        'buyer' => ['first_name' => 'Ada'],
        'seller' => ['company' => 'Acme'],
        'paid_at' => null,
        'due_at' => '2026-09-01 00:00:00',
        'created_at' => '2026-08-01 00:00:00',
        'hash' => 'secret-hash',
        'gateway_id' => 3,
        'lines' => [['title' => 'Widget']],
    ];

    $statements = [];
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('transactional')
        ->once()
        ->andReturnUsing(function (callable $callback) use ($connection, &$statements): void {
            $connection->shouldReceive('executeStatement')
                ->once()
                ->andReturnUsing(function (string $sql, array $params) use (&$statements): void {
                    $statements[] = [$sql, $params];
                });
            $callback($connection);
        });

    $em = Mockery::mock(EntityManagerInterface::class);
    // The journal bypasses the UnitOfWork entirely: a failed insert rolls
    // back only its savepoint instead of poisoning the EntityManager.
    $em->shouldReceive('getConnection')->once()->andReturn($connection);
    $em->shouldNotReceive('persist');
    $em->shouldNotReceive('flush');

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('toApiArray')->once()->with($invoice)->andReturn($apiArray);

    $di = container();
    $di['em'] = $em;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    $serviceMock->recordJournalEvent($invoice, InvoiceEvent::TYPE_ISSUED, ['reason' => 'Manual']);

    expect($statements)->toHaveCount(1)
        ->and($statements[0][0])->toContain('INSERT INTO invoice_event')
        ->and($statements[0][1]['invoice_id'])->toBe(10)
        ->and($statements[0][1]['type'])->toBe(InvoiceEvent::TYPE_ISSUED)
        ->and($statements[0][1]['admin_id'])->toBeNull()
        ->and($statements[0][1]['client_id'])->toBe(5)
        ->and(json_decode($statements[0][1]['snapshot'], true))->toEqual([
            'serie_nr' => 'FOSS00010',
            'status' => Invoice::STATUS_UNPAID,
            'issued' => true,
            'subtotal' => 20.0,
            'tax' => 5.0,
            'total' => 25.0,
            'buyer' => ['first_name' => 'Ada'],
            'seller' => ['company' => 'Acme'],
            'paid_at' => null,
            'due_at' => '2026-09-01 00:00:00',
            'created_at' => '2026-08-01 00:00:00',
            'gateway_id' => 3,
            'gateway' => 'Manual payment',
            'reason' => 'Manual',
        ])
        ->and($statements[0][1]['created_at'])->not->toBeEmpty();
});

test('recordJournalEvent failure does not break the business operation', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 10]);

    $connection = Mockery::mock(Connection::class);
    // The savepoint-nested insert blows up; the failure is swallowed so the
    // surrounding mutation (and its EntityManager) survives untouched.
    $connection->shouldReceive('transactional')->andThrow(new RuntimeException('DB down'));

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->once()->andReturn($connection);
    $em->shouldNotReceive('persist');
    $em->shouldNotReceive('flush');

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('toApiArray')->andReturn([]);

    $logger = new Tests\Helpers\TestLogger();
    $di = container();
    $di['em'] = $em;
    $di['logger'] = $logger;
    $serviceMock->setDi($di);

    $serviceMock->recordJournalEvent($invoice, InvoiceEvent::TYPE_PAID);

    expect($logger->calls)->toHaveCount(1)
        ->and($logger->calls[0]['method'])->toBe('error');
});

test('getJournalForInvoice returns mapped entries oldest first', function (): void {
    $first = (new InvoiceEvent())->setInvoiceId(10)->setType(InvoiceEvent::TYPE_CREATED);
    $second = (new InvoiceEvent())->setInvoiceId(10)->setType(InvoiceEvent::TYPE_ISSUED)
        ->setAdminId(2)->setSnapshot(['total' => 25.0]);

    $repo = Mockery::mock(InvoiceEventRepository::class);
    $repo->shouldReceive('findByInvoiceId')->once()->with(10)->andReturn([$first, $second]);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->once()->with(InvoiceEvent::class)->andReturn($repo);

    $service = new Service();
    $di = container();
    $di['em'] = $em;
    $service->setDi($di);

    $result = $service->getJournalForInvoice(10);

    expect($result)->toHaveCount(2)
        ->and($result[0]['type'])->toBe(InvoiceEvent::TYPE_CREATED)
        ->and($result[0]['snapshot'])->toBeNull()
        ->and($result[1]['type'])->toBe(InvoiceEvent::TYPE_ISSUED)
        ->and($result[1]['admin_id'])->toBe(2)
        ->and($result[1]['snapshot'])->toBe(['total' => 25.0]);
});

test('reminder and renewal send times are reached for empty, missing, and invalid values', function (mixed $configured): void {
    foreach ([
        ['invoice_reminder_send_time', 'isReminderSendTimeReached'],
        ['invoice_renewal_send_time', 'isRenewalInvoiceSendTimeReached'],
    ] as [$param, $method]) {
        $service = new Service();

        $systemService = Mockery::mock(SystemService::class);
        $systemService->shouldReceive('getParamValue')
            ->once()
            ->with($param, '')
            ->andReturn($configured);

        $di = container();
        $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $systemService);
        $service->setDi($di);

        expect($service->{$method}(new DateTimeImmutable('2026-01-01 00:01:00')))->toBeTrue();
    }
})->with([
    'empty string' => [''],
    'whitespace' => ['   '],
    'null' => [null],
    'invalid text' => ['morning'],
    'invalid hour' => ['24:00'],
    'invalid minute' => ['09:60'],
]);

test('reminder and renewal send times gate on the first cron at or after the configured time', function (): void {
    foreach ([
        ['invoice_reminder_send_time', 'isReminderSendTimeReached'],
        ['invoice_renewal_send_time', 'isRenewalInvoiceSendTimeReached'],
    ] as [$param, $method]) {
        $service = new Service();

        $systemService = Mockery::mock(SystemService::class);
        $systemService->shouldReceive('getParamValue')
            ->with($param, '')
            ->andReturn('09:00');

        $di = container();
        $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $systemService);
        $service->setDi($di);

        expect($service->{$method}(new DateTimeImmutable('2026-01-01 08:59:00')))->toBeFalse()
            ->and($service->{$method}(new DateTimeImmutable('2026-01-01 09:00:00')))->toBeTrue()
            ->and($service->{$method}(new DateTimeImmutable('2026-01-01 09:05:00')))->toBeTrue();
    }
});

test('send time lookup failure fails closed for renewal while reminders stay fail-open', function (): void {
    foreach ([
        ['invoice_reminder_send_time', 'isReminderSendTimeReached', true],
        ['invoice_renewal_send_time', 'isRenewalInvoiceSendTimeReached', false],
    ] as [$param, $method, $expected]) {
        $service = new Service();

        $systemService = Mockery::mock(SystemService::class);
        $systemService->shouldReceive('getParamValue')
            ->once()
            ->with($param, '')
            ->andThrow(new RuntimeException('settings unavailable'));

        $di = container();
        $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $systemService);
        $service->setDi($di);

        expect($service->{$method}(new DateTimeImmutable('2026-01-01 09:05:00')))->toBe($expected);
    }
});

test('renewal notification due time reads the setting fresh from the database', function (string $setting, string $now, ?string $expected): void {
    $service = new Service();

    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getDatabasePlatform')->andReturn(new Doctrine\DBAL\Platforms\MySQLPlatform());
    $connection->shouldReceive('fetchOne')
        ->once()
        ->with('SELECT value FROM setting WHERE param = ? FOR UPDATE', ['invoice_renewal_send_time'])
        ->andReturn($setting);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->once()->andReturn($connection);
    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldNotReceive('getParamValue');

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $systemService);
    $service->setDi($di);

    $actual = $service->getRenewalInvoiceNotificationNotBefore(new DateTimeImmutable($now));
    if ($expected === null) {
        expect($actual)->toBeNull();
    } else {
        expect($actual)->toEqual(new DateTimeImmutable($expected));
    }
})->with([
    'before today\'s time' => ['09:00', '2026-01-01 08:55:00', '2026-01-01 09:00:00'],
    'at send time' => ['09:00', '2026-01-01 09:00:00', null],
    'after send time' => ['09:00', '2026-01-01 09:05:00', null],
    'after midnight waits for today' => ['23:59', '2026-01-02 00:00:00', '2026-01-02 23:59:00'],
    'empty disables' => ['', '2026-01-02 00:00:00', null],
    'invalid disables' => ['morning', '2026-01-02 00:00:00', null],
]);

test('before-due reminder is deferred without claiming when send time is not reached', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('isReminderSendTimeReached')->once()->andReturnFalse();
    $serviceMock->shouldReceive('sendInvoiceReminder')->never();

    $di = container();
    $di['em']->shouldReceive('getConnection')->never();
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    $serviceMock->onEventBeforeInvoiceIsDue(new BeforeInvoiceIsDueEvent(1, 7, [7]));
});

test('after-due reminder is deferred without claiming when send time is not reached', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('isReminderSendTimeReached')->once()->andReturnFalse();
    $serviceMock->shouldReceive('toApiArray')->never();

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')->never();

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailService, $serviceMock) {
        if ($serviceName == 'invoice') {
            return $serviceMock;
        }
        if ($serviceName == 'email') {
            return $emailService;
        }
    });
    $di['em']->shouldReceive('getConnection')->never();
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    $serviceMock->onEventAfterInvoiceIsDue(new AfterInvoiceIsDueEvent(1, 5, [5]));
});

test('refundInvoice skips the gateway when gateway_refund is disabled', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotal')->andReturn(20.0);
    $serviceMock->shouldReceive('getTax')->andReturn(0.0);
    $serviceMock->shouldReceive('countIncome')->once();
    $serviceMock->shouldReceive('addNote')->times(2);
    $serviceMock->shouldReceive('toApiArray')->andReturn(['id' => 2, 'total' => -20.0]);
    $serviceMock->shouldReceive('extendInvoiceHashLifetime')->once();

    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5]);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);
    setEntityId($invoiceModel, 11);

    $payGateway = createEntity(PayGateway::class, []);
    $invoiceModel->setGateway($payGateway);

    $events = [];
    $eventDispatcher = new class($events) {
        public function __construct(private array &$events)
        {
        }

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_refund_logic', 'manual')->andReturn('credit_note');
    $systemService->shouldReceive('getParamValue')->with('invoice_number_padding')->andReturn(5);
    $systemService->shouldReceive('getCompany')->andReturn([]);
    $systemService->shouldReceive('getParamValue')->with('invoice_hash_lifetime_days', '90')->andReturn(90);
    $systemService->shouldReceive('reserveNextNumericParamValue')->once()->with('invoice_cn_starting_number', 1)->andReturn(7);
    $systemService->shouldReceive('getParamValue')->with('invoice_cn_series', 'CN-')->andReturn('CN-');
    $systemService->shouldReceive('getParamValue')->with('invoice_email_attach_pdf')->andReturn(false);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')->once();

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->andReturn([createEntity(InvoiceItem::class, [])]);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('lockAndGetStatus')->once()->with(11)->andReturn(Invoice::STATUS_PAID);
    $invoiceRepo->shouldReceive('findBy')->andReturn([]);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $em->shouldReceive('persist')->atLeast()->once()->andReturnUsing(function (object $entity): void {
        if ($entity instanceof Invoice && $entity->getId() === null) {
            setEntityId($entity, 2);
        }
    });
    $em->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['system' => $systemService, 'email' => $emailService]));
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    expect($serviceMock->refundInvoice($invoiceModel, null, null, ['gateway_refund' => false]))->toBe(2);
});

test('refundInvoice issues a Stripe refund and records an audit transaction', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotal')->andReturn(20.0);
    $serviceMock->shouldReceive('getTax')->andReturn(0.0);
    $serviceMock->shouldReceive('countIncome')->once();
    $serviceMock->shouldReceive('addNote')->atLeast()->times(4);
    $serviceMock->shouldReceive('toApiArray')->andReturn(['id' => 3, 'total' => -20.0]);
    $serviceMock->shouldReceive('extendInvoiceHashLifetime')->once();

    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5]);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);
    $invoiceModel->setCurrency('USD');
    $invoiceModel->setTaxrate('0');
    setEntityId($invoiceModel, 12);

    $payGateway = createEntity(PayGateway::class, []);
    setEntityId($payGateway, 7);
    $invoiceModel->setGateway($payGateway);

    $stripeTx = createEntity(Transaction::class, []);
    $stripeTx->setGateway($payGateway);
    $stripeTx->setTxnId('pi_123');
    $stripeTx->setStatus(Transaction::STATUS_PROCESSED);

    $adapter = Mockery::mock('Payment_Adapter_Stripe');
    $adapter->shouldReceive('supportsRefunds')->andReturn(true);
    $adapter->shouldReceive('listRefundsForTransaction')->once()->andReturn([]);
    $adapter->shouldReceive('refundPayment')->once()->with('pi_123', 20.0, Mockery::any(), Mockery::on(fn (array $metadata): bool => ($metadata['lines'] ?? null) === 'full'))->andReturn('re_123');

    $payGatewayService = Mockery::mock(ServicePayGateway::class);
    $payGatewayService->shouldReceive('getPaymentAdapter')->once()->with($payGateway)->andReturn($adapter);

    $events = [];
    $eventDispatcher = new class($events) {
        public function __construct(private array &$events)
        {
        }

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_refund_logic', 'manual')->andReturn('credit_note');
    $systemService->shouldReceive('getParamValue')->with('invoice_number_padding')->andReturn(5);
    $systemService->shouldReceive('getCompany')->andReturn([]);
    $systemService->shouldReceive('getParamValue')->with('invoice_hash_lifetime_days', '90')->andReturn(90);
    $systemService->shouldReceive('reserveNextNumericParamValue')->once()->with('invoice_cn_starting_number', 1)->andReturn(8);
    $systemService->shouldReceive('getParamValue')->with('invoice_cn_series', 'CN-')->andReturn('CN-');
    $systemService->shouldReceive('getParamValue')->with('invoice_email_attach_pdf')->andReturn(false);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')->once();

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->andReturn([createEntity(InvoiceItem::class, ['price' => 20.0, 'quantity' => 1, 'taxed' => false])]);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('lockAndGetStatus')->once()->with(12)->andReturn(Invoice::STATUS_PAID);
    $invoiceRepo->shouldReceive('findBy')->andReturn([]);
    $txRepo = Mockery::mock(TransactionRepository::class);
    $txRepo->shouldReceive('findBy')->twice()->andReturnUsing(fn (array $criteria): array => ($criteria['type'] ?? null) === Payment_Transaction::TXTYPE_REFUND ? [] : [$stripeTx]);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($txRepo);

    $persisted = [];
    $em->shouldReceive('persist')->atLeast()->once()->andReturnUsing(function (object $entity) use (&$persisted): void {
        if ($entity instanceof Invoice && $entity->getId() === null) {
            setEntityId($entity, 3);
        }
        $persisted[] = $entity;
    });
    $em->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(function ($name, $sub = '') use ($systemService, $emailService, $payGatewayService) {
        if ($name === 'Invoice' && $sub === 'PayGateway') {
            return $payGatewayService;
        }

        return moduleService(['system' => $systemService, 'email' => $emailService])($name, (string) $sub);
    });
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    expect($serviceMock->refundInvoice($invoiceModel))->toBe(3);

    $refundRows = array_values(array_filter($persisted, fn ($e): bool => $e instanceof Transaction && $e->getType() === Payment_Transaction::TXTYPE_REFUND));
    expect($refundRows)->toHaveCount(1)
        ->and($refundRows[0]->getTxnId())->toBe('re_123')
        ->and($refundRows[0]->getStatus())->toBe(Transaction::STATUS_PROCESSED);
});

test('refundInvoice aborts the credit note when the Stripe refund fails', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotal')->andReturn(20.0);
    $serviceMock->shouldReceive('getTax')->andReturn(0.0);
    $serviceMock->shouldReceive('countIncome')->never();

    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5]);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);
    $invoiceModel->setCurrency('USD');
    $invoiceModel->setTaxrate('0');
    setEntityId($invoiceModel, 13);

    $payGateway = createEntity(PayGateway::class, []);
    setEntityId($payGateway, 7);
    $invoiceModel->setGateway($payGateway);

    $stripeTx = createEntity(Transaction::class, []);
    $stripeTx->setGateway($payGateway);
    $stripeTx->setTxnId('pi_123');
    $stripeTx->setStatus(Transaction::STATUS_PROCESSED);

    $adapter = Mockery::mock('Payment_Adapter_Stripe');
    $adapter->shouldReceive('supportsRefunds')->andReturn(true);
    $adapter->shouldReceive('listRefundsForTransaction')->once()->andReturn([]);
    $adapter->shouldReceive('refundPayment')->once()->andThrow(new Payment_Exception('Stripe refund failed: Already refunded'));

    $payGatewayService = Mockery::mock(ServicePayGateway::class);
    $payGatewayService->shouldReceive('getPaymentAdapter')->once()->andReturn($adapter);

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->andReturn([createEntity(InvoiceItem::class, ['price' => 20.0, 'quantity' => 1, 'taxed' => false])]);
    $txRepo = Mockery::mock(TransactionRepository::class);
    $txRepo->shouldReceive('findBy')->twice()->andReturnUsing(fn (array $criteria): array => ($criteria['type'] ?? null) === Payment_Transaction::TXTYPE_REFUND ? [] : [$stripeTx]);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($txRepo);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('lockAndGetStatus')->andReturn(Invoice::STATUS_PAID);
    $invoiceRepo->shouldReceive('findBy')->andReturn([]);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_refund_logic', 'manual')->andReturn('credit_note');
    $systemService->shouldReceive('getParamValue')->with('invoice_number_padding')->andReturn(5);
    $systemService->shouldReceive('getCompany')->andReturn([]);
    $systemService->shouldReceive('getParamValue')->with('invoice_hash_lifetime_days', '90')->andReturn(90);
    $systemService->shouldReceive('reserveNextNumericParamValue')->andReturn(13);
    $systemService->shouldReceive('getParamValue')->with('invoice_cn_series', 'CN-')->andReturn('CN-');
    $systemService->shouldReceive('getParamValue')->with('invoice_email_attach_pdf')->andReturn(false);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(function ($name, $sub = '') use ($payGatewayService, $systemService) {
        if ($name === 'Invoice' && $sub === 'PayGateway') {
            return $payGatewayService;
        }
        if ($name === 'system') {
            return $systemService;
        }

        return Mockery::mock()->shouldIgnoreMissing();
    });
    $di['event_dispatcher'] = Mockery::mock()->shouldIgnoreMissing();
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    expect(fn () => $serviceMock->refundInvoice($invoiceModel))->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Gateway refund failed');
});

test('refundInvoice reuses an unrecorded Stripe refund instead of refunding twice', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotal')->andReturn(20.0);
    $serviceMock->shouldReceive('getTax')->andReturn(0.0);
    $serviceMock->shouldReceive('countIncome')->once();
    $serviceMock->shouldReceive('addNote')->atLeast()->times(4);
    $serviceMock->shouldReceive('toApiArray')->andReturn(['id' => 4, 'total' => -20.0]);
    $serviceMock->shouldReceive('extendInvoiceHashLifetime')->once();

    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5]);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);
    $invoiceModel->setCurrency('USD');
    $invoiceModel->setTaxrate('0');
    setEntityId($invoiceModel, 14);

    $payGateway = createEntity(PayGateway::class, []);
    setEntityId($payGateway, 7);
    $invoiceModel->setGateway($payGateway);

    $stripeTx = createEntity(Transaction::class, []);
    $stripeTx->setGateway($payGateway);
    $stripeTx->setTxnId('pi_123');
    $stripeTx->setStatus(Transaction::STATUS_PROCESSED);

    $adapter = Mockery::mock('Payment_Adapter_Stripe');
    $adapter->shouldReceive('supportsRefunds')->andReturn(true);
    $adapter->shouldReceive('listRefundsForTransaction')->once()->with('pi_123', 'USD')->andReturn([
        ['id' => 're_old', 'amount' => 20.0, 'invoice_id' => '14', 'lines' => 'full'],
    ]);
    $adapter->shouldNotReceive('refundPayment');

    $payGatewayService = Mockery::mock(ServicePayGateway::class);
    $payGatewayService->shouldReceive('getPaymentAdapter')->once()->with($payGateway)->andReturn($adapter);

    $events = [];
    $eventDispatcher = new class($events) {
        public function __construct(private array &$events)
        {
        }

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_refund_logic', 'manual')->andReturn('credit_note');
    $systemService->shouldReceive('getParamValue')->with('invoice_number_padding')->andReturn(5);
    $systemService->shouldReceive('getCompany')->andReturn([]);
    $systemService->shouldReceive('getParamValue')->with('invoice_hash_lifetime_days', '90')->andReturn(90);
    $systemService->shouldReceive('reserveNextNumericParamValue')->once()->with('invoice_cn_starting_number', 1)->andReturn(9);
    $systemService->shouldReceive('getParamValue')->with('invoice_cn_series', 'CN-')->andReturn('CN-');
    $systemService->shouldReceive('getParamValue')->with('invoice_email_attach_pdf')->andReturn(false);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')->once();

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->andReturn([createEntity(InvoiceItem::class, ['price' => 20.0, 'quantity' => 1, 'taxed' => false])]);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('lockAndGetStatus')->once()->with(14)->andReturn(Invoice::STATUS_PAID);
    $invoiceRepo->shouldReceive('findBy')->andReturn([]);
    $txRepo = Mockery::mock(TransactionRepository::class);
    $txRepo->shouldReceive('findBy')->twice()->andReturnUsing(fn (array $criteria): array => ($criteria['type'] ?? null) === Payment_Transaction::TXTYPE_REFUND ? [] : [$stripeTx]);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($txRepo);

    $persisted = [];
    $em->shouldReceive('persist')->atLeast()->once()->andReturnUsing(function (object $entity) use (&$persisted): void {
        if ($entity instanceof Invoice && $entity->getId() === null) {
            setEntityId($entity, 4);
        }
        $persisted[] = $entity;
    });
    $em->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(function ($name, $sub = '') use ($systemService, $emailService, $payGatewayService) {
        if ($name === 'Invoice' && $sub === 'PayGateway') {
            return $payGatewayService;
        }

        return moduleService(['system' => $systemService, 'email' => $emailService])($name, (string) $sub);
    });
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    expect($serviceMock->refundInvoice($invoiceModel))->toBe(4);

    $refundRows = array_values(array_filter($persisted, fn ($e): bool => $e instanceof Transaction && $e->getType() === Payment_Transaction::TXTYPE_REFUND));
    expect($refundRows)->toHaveCount(1)->and($refundRows[0]->getTxnId())->toBe('re_old');
});

test('refundInvoice aborts when an unrecorded Stripe refund covers a different amount', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotal')->never();
    $serviceMock->shouldReceive('countIncome')->never();

    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5]);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);
    $invoiceModel->setCurrency('USD');
    $invoiceModel->setTaxrate('0');
    setEntityId($invoiceModel, 15);

    $payGateway = createEntity(PayGateway::class, []);
    setEntityId($payGateway, 7);
    $invoiceModel->setGateway($payGateway);

    $stripeTx = createEntity(Transaction::class, []);
    $stripeTx->setGateway($payGateway);
    $stripeTx->setTxnId('pi_123');
    $stripeTx->setStatus(Transaction::STATUS_PROCESSED);

    $adapter = Mockery::mock('Payment_Adapter_Stripe');
    $adapter->shouldReceive('supportsRefunds')->andReturn(true);
    $adapter->shouldReceive('listRefundsForTransaction')->once()->andReturn([
        ['id' => 're_old', 'amount' => 5.0, 'invoice_id' => '15'],
    ]);
    $adapter->shouldNotReceive('refundPayment');

    $payGatewayService = Mockery::mock(ServicePayGateway::class);
    $payGatewayService->shouldReceive('getPaymentAdapter')->once()->andReturn($adapter);

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->andReturn([createEntity(InvoiceItem::class, ['price' => 20.0, 'quantity' => 1, 'taxed' => false])]);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('findBy')->andReturn([]);
    $txRepo = Mockery::mock(TransactionRepository::class);
    $txRepo->shouldReceive('findBy')->twice()->andReturnUsing(fn (array $criteria): array => ($criteria['type'] ?? null) === Payment_Transaction::TXTYPE_REFUND ? [] : [$stripeTx]);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($txRepo);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(function ($name, $sub = '') use ($payGatewayService) {
        if ($name === 'Invoice' && $sub === 'PayGateway') {
            return $payGatewayService;
        }

        return Mockery::mock()->shouldIgnoreMissing();
    });
    $di['event_dispatcher'] = Mockery::mock()->shouldIgnoreMissing();
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    expect(fn () => $serviceMock->refundInvoice($invoiceModel))->toThrow(FOSSBilling\Core\Exception\InformationException::class, 're_old');
});

test('refundInvoice reverses the deposit credit when refunding through the gateway', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getReservedCredit')->byDefault()->andReturn(0.0);
    $serviceMock->shouldReceive('getTotal')->andReturn(20.0);
    $serviceMock->shouldReceive('getTax')->andReturn(0.0);
    $serviceMock->shouldReceive('countIncome')->once();
    $serviceMock->shouldReceive('addNote')->atLeast()->times(4);
    $serviceMock->shouldReceive('toApiArray')->andReturn(['id' => 5, 'total' => -20.0]);
    $serviceMock->shouldReceive('extendInvoiceHashLifetime')->once();

    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5]);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);
    $invoiceModel->setCurrency('USD');
    $invoiceModel->setTaxrate('0');
    setEntityId($invoiceModel, 16);

    $payGateway = createEntity(PayGateway::class, []);
    setEntityId($payGateway, 7);
    $invoiceModel->setGateway($payGateway);

    $stripeTx = createEntity(Transaction::class, []);
    $stripeTx->setGateway($payGateway);
    $stripeTx->setTxnId('pi_123');
    $stripeTx->setStatus(Transaction::STATUS_PROCESSED);

    $adapter = Mockery::mock('Payment_Adapter_Stripe');
    $adapter->shouldReceive('supportsRefunds')->andReturn(true);
    $adapter->shouldReceive('listRefundsForTransaction')->once()->andReturn([]);
    $adapter->shouldReceive('refundPayment')->once()->with('pi_123', 20.0, Mockery::any(), Mockery::on(fn (array $metadata): bool => ($metadata['lines'] ?? null) === 'full'))->andReturn('re_123');

    $payGatewayService = Mockery::mock(ServicePayGateway::class);
    $payGatewayService->shouldReceive('getPaymentAdapter')->once()->with($payGateway)->andReturn($adapter);

    $clientModel = createEntity(Client::class, []);
    setEntityId($clientModel, 5);

    $balanceService = Mockery::mock(Box\Mod\Client\ServiceBalance::class);
    $balanceService->shouldReceive('getClientBalance')->once()->with($clientModel)->andReturn(50.0);
    $balanceService->shouldReceive('getClientBalanceForUpdate')->once()->with(5)->andReturn(50.0);

    $events = [];
    $eventDispatcher = new class($events) {
        public function __construct(private array &$events)
        {
        }

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_refund_logic', 'manual')->andReturn('credit_note');
    $systemService->shouldReceive('getParamValue')->with('invoice_number_padding')->andReturn(5);
    $systemService->shouldReceive('getCompany')->andReturn([]);
    $systemService->shouldReceive('getParamValue')->with('invoice_hash_lifetime_days', '90')->andReturn(90);
    $systemService->shouldReceive('reserveNextNumericParamValue')->once()->with('invoice_cn_starting_number', 1)->andReturn(10);
    $systemService->shouldReceive('getParamValue')->with('invoice_cn_series', 'CN-')->andReturn('CN-');
    $systemService->shouldReceive('getParamValue')->with('invoice_email_attach_pdf')->andReturn(false);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')->once();

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->andReturn([createEntity(InvoiceItem::class, ['price' => 20.0, 'quantity' => 1, 'taxed' => false, 'type' => 'deposit'])]);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('lockAndGetStatus')->once()->with(16)->andReturn(Invoice::STATUS_PAID);
    $invoiceRepo->shouldReceive('findBy')->andReturn([]);
    $txRepo = Mockery::mock(TransactionRepository::class);
    $txRepo->shouldReceive('findBy')->twice()->andReturnUsing(fn (array $criteria): array => ($criteria['type'] ?? null) === Payment_Transaction::TXTYPE_REFUND ? [] : [$stripeTx]);
    $clientRepo = Mockery::mock(ClientRepository::class);
    $clientRepo->shouldReceive('find')->with(5)->andReturn($clientModel);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($txRepo);
    $em->shouldReceive('getRepository')->with(Client::class)->andReturn($clientRepo);
    $em->shouldReceive('getReference')->with(Client::class, 5)->andReturn($clientModel);

    $persisted = [];
    $em->shouldReceive('persist')->atLeast()->once()->andReturnUsing(function (object $entity) use (&$persisted): void {
        if ($entity instanceof Invoice && $entity->getId() === null) {
            setEntityId($entity, 5);
        }
        $persisted[] = $entity;
    });
    $em->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(function ($name, $sub = '') use ($systemService, $emailService, $payGatewayService, $balanceService) {
        if ($name === 'Invoice' && $sub === 'PayGateway') {
            return $payGatewayService;
        }
        if ($name === 'Client' && $sub === 'Balance') {
            return $balanceService;
        }

        return moduleService(['system' => $systemService, 'email' => $emailService])($name, (string) $sub);
    });
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    expect($serviceMock->refundInvoice($invoiceModel))->toBe(5);

    $debits = array_values(array_filter($persisted, fn ($e): bool => $e instanceof ClientBalance && (float) $e->getAmount() < 0));
    expect($debits)->toHaveCount(1)
        ->and($debits[0]->getAmount())->toBe('-20')
        ->and($debits[0]->getType())->toBe('invoice');
});

test('refundInvoice aborts before Stripe when the deposit credit is reserved elsewhere', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getReservedCredit')->byDefault()->andReturn(40.0);
    $serviceMock->shouldReceive('getTotal')->never();
    $serviceMock->shouldReceive('countIncome')->never();

    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5]);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);
    $invoiceModel->setCurrency('USD');
    $invoiceModel->setTaxrate('0');
    setEntityId($invoiceModel, 17);

    $payGateway = createEntity(PayGateway::class, []);
    setEntityId($payGateway, 7);
    $invoiceModel->setGateway($payGateway);

    $stripeTx = createEntity(Transaction::class, []);
    $stripeTx->setGateway($payGateway);
    $stripeTx->setTxnId('pi_123');
    $stripeTx->setStatus(Transaction::STATUS_PROCESSED);

    $adapter = Mockery::mock('Payment_Adapter_Stripe');
    $adapter->shouldReceive('supportsRefunds')->andReturn(true);
    $adapter->shouldReceive('listRefundsForTransaction')->never();
    $adapter->shouldNotReceive('refundPayment');

    $payGatewayService = Mockery::mock(ServicePayGateway::class);
    $payGatewayService->shouldReceive('getPaymentAdapter')->once()->andReturn($adapter);

    $clientModel = createEntity(Client::class, []);
    setEntityId($clientModel, 5);

    $balanceService = Mockery::mock(Box\Mod\Client\ServiceBalance::class);
    $balanceService->shouldReceive('getClientBalance')->once()->andReturn(50.0);
    $balanceService->shouldNotReceive('getClientBalanceForUpdate');

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->andReturn([createEntity(InvoiceItem::class, ['price' => 20.0, 'quantity' => 1, 'taxed' => false, 'type' => 'deposit'])]);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('findBy')->andReturn([]);
    $txRepo = Mockery::mock(TransactionRepository::class);
    $txRepo->shouldReceive('findBy')->once()->andReturn([$stripeTx]);
    $clientRepo = Mockery::mock(ClientRepository::class);
    $clientRepo->shouldReceive('find')->with(5)->andReturn($clientModel);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($txRepo);
    $em->shouldReceive('getRepository')->with(Client::class)->andReturn($clientRepo);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(function ($name, $sub = '') use ($payGatewayService, $balanceService) {
        if ($name === 'Invoice' && $sub === 'PayGateway') {
            return $payGatewayService;
        }
        if ($name === 'Client' && $sub === 'Balance') {
            return $balanceService;
        }

        return Mockery::mock()->shouldIgnoreMissing();
    });
    $di['event_dispatcher'] = Mockery::mock()->shouldIgnoreMissing();
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    expect(fn () => $serviceMock->refundInvoice($invoiceModel))->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'insufficient');
});

test('refundInvoice reverses the deposit credit for recorded dashboard refunds without calling Stripe', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getReservedCredit')->byDefault()->andReturn(0.0);
    $serviceMock->shouldReceive('getTotal')->andReturn(20.0);
    $serviceMock->shouldReceive('getTax')->andReturn(0.0);
    $serviceMock->shouldReceive('countIncome')->once();
    $serviceMock->shouldReceive('addNote')->atLeast()->times(2);
    $serviceMock->shouldReceive('toApiArray')->andReturn(['id' => 6, 'total' => -20.0]);
    $serviceMock->shouldReceive('extendInvoiceHashLifetime')->once();

    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5]);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);
    $invoiceModel->setCurrency('USD');
    $invoiceModel->setTaxrate('0');
    setEntityId($invoiceModel, 18);

    $payGatewayService = Mockery::mock(ServicePayGateway::class);
    $payGatewayService->shouldReceive('getPaymentAdapter')->never();

    $clientModel = createEntity(Client::class, []);
    setEntityId($clientModel, 5);

    $balanceService = Mockery::mock(Box\Mod\Client\ServiceBalance::class);
    $balanceService->shouldReceive('getClientBalance')->once()->andReturn(50.0);
    $balanceService->shouldReceive('getClientBalanceForUpdate')->once()->with(5)->andReturn(50.0);

    $events = [];
    $eventDispatcher = new class($events) {
        public function __construct(private array &$events)
        {
        }

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_refund_logic', 'manual')->andReturn('credit_note');
    $systemService->shouldReceive('getParamValue')->with('invoice_number_padding')->andReturn(5);
    $systemService->shouldReceive('getCompany')->andReturn([]);
    $systemService->shouldReceive('getParamValue')->with('invoice_hash_lifetime_days', '90')->andReturn(90);
    $systemService->shouldReceive('reserveNextNumericParamValue')->once()->with('invoice_cn_starting_number', 1)->andReturn(11);
    $systemService->shouldReceive('getParamValue')->with('invoice_cn_series', 'CN-')->andReturn('CN-');
    $systemService->shouldReceive('getParamValue')->with('invoice_email_attach_pdf')->andReturn(false);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')->once();

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->andReturn([createEntity(InvoiceItem::class, ['price' => 20.0, 'quantity' => 1, 'taxed' => false, 'type' => 'deposit'])]);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('lockAndGetStatus')->once()->with(18)->andReturn(Invoice::STATUS_PAID);
    $invoiceRepo->shouldReceive('findBy')->andReturn([]);
    $clientRepo = Mockery::mock(ClientRepository::class);
    $clientRepo->shouldReceive('find')->with(5)->andReturn($clientModel);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $em->shouldReceive('getRepository')->with(Client::class)->andReturn($clientRepo);
    $em->shouldReceive('getReference')->with(Client::class, 5)->andReturn($clientModel);

    $persisted = [];
    $em->shouldReceive('persist')->atLeast()->once()->andReturnUsing(function (object $entity) use (&$persisted): void {
        if ($entity instanceof Invoice && $entity->getId() === null) {
            setEntityId($entity, 6);
        }
        $persisted[] = $entity;
    });
    $em->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(function ($name, $sub = '') use ($systemService, $emailService, $payGatewayService, $balanceService) {
        if ($name === 'Invoice' && $sub === 'PayGateway') {
            return $payGatewayService;
        }
        if ($name === 'Client' && $sub === 'Balance') {
            return $balanceService;
        }

        return moduleService(['system' => $systemService, 'email' => $emailService])($name, (string) $sub);
    });
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    expect($serviceMock->refundInvoice($invoiceModel, null, null, ['gateway_refund' => false, 'gateway_returned' => true]))->toBe(6);

    $debits = array_values(array_filter($persisted, fn ($e): bool => $e instanceof ClientBalance));
    expect($debits)->toHaveCount(1)->and($debits[0]->getAmount())->toBe('-20');
});

test('refundInvoice stamps the refunded lines into the gateway refund metadata', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotal')->andReturn(40.0);
    $serviceMock->shouldReceive('getTax')->andReturn(0.0);
    $serviceMock->shouldReceive('countIncome')->once();
    $serviceMock->shouldReceive('addNote')->atLeast()->times(4);
    $serviceMock->shouldReceive('toApiArray')->andReturn(['id' => 7, 'total' => -20.0]);
    $serviceMock->shouldReceive('extendInvoiceHashLifetime')->once();

    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5]);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);
    $invoiceModel->setCurrency('USD');
    $invoiceModel->setTaxrate('0');
    setEntityId($invoiceModel, 19);

    $payGateway = createEntity(PayGateway::class, []);
    setEntityId($payGateway, 7);
    $invoiceModel->setGateway($payGateway);

    $line = createEntity(InvoiceItem::class, ['price' => 20.0, 'quantity' => 2, 'taxed' => false]);
    setEntityId($line, 12);

    $stripeTx = createEntity(Transaction::class, []);
    $stripeTx->setGateway($payGateway);
    $stripeTx->setTxnId('pi_123');
    $stripeTx->setStatus(Transaction::STATUS_PROCESSED);

    $adapter = Mockery::mock('Payment_Adapter_Stripe');
    $adapter->shouldReceive('supportsRefunds')->andReturn(true);
    $adapter->shouldReceive('listRefundsForTransaction')->once()->andReturn([]);
    $adapter->shouldReceive('refundPayment')->once()->with('pi_123', 20.0, Mockery::any(), Mockery::on(fn (array $metadata): bool => ($metadata['lines'] ?? null) === '12:1'))->andReturn('re_123');

    $payGatewayService = Mockery::mock(ServicePayGateway::class);
    $payGatewayService->shouldReceive('getPaymentAdapter')->once()->with($payGateway)->andReturn($adapter);

    $events = [];
    $eventDispatcher = new class($events) {
        public function __construct(private array &$events)
        {
        }

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_refund_logic', 'manual')->andReturn('credit_note');
    $systemService->shouldReceive('getParamValue')->with('invoice_number_padding')->andReturn(5);
    $systemService->shouldReceive('getCompany')->andReturn([]);
    $systemService->shouldReceive('getParamValue')->with('invoice_hash_lifetime_days', '90')->andReturn(90);
    $systemService->shouldReceive('reserveNextNumericParamValue')->once()->with('invoice_cn_starting_number', 1)->andReturn(13);
    $systemService->shouldReceive('getParamValue')->with('invoice_cn_series', 'CN-')->andReturn('CN-');
    $systemService->shouldReceive('getParamValue')->with('invoice_email_attach_pdf')->andReturn(false);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')->once();

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->andReturn([$line]);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('lockAndGetStatus')->once()->with(19)->andReturn(Invoice::STATUS_PAID);
    $invoiceRepo->shouldReceive('findBy')->andReturn([]);
    $txRepo = Mockery::mock(TransactionRepository::class);
    $txRepo->shouldReceive('findBy')->twice()->andReturnUsing(fn (array $criteria): array => ($criteria['type'] ?? null) === Payment_Transaction::TXTYPE_REFUND ? [] : [$stripeTx]);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($txRepo);

    $persisted = [];
    $em->shouldReceive('persist')->atLeast()->once()->andReturnUsing(function (object $entity) use (&$persisted): void {
        if ($entity instanceof Invoice && $entity->getId() === null) {
            setEntityId($entity, 7);
        }
        $persisted[] = $entity;
    });
    $em->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(function ($name, $sub = '') use ($systemService, $emailService, $payGatewayService) {
        if ($name === 'Invoice' && $sub === 'PayGateway') {
            return $payGatewayService;
        }

        return moduleService(['system' => $systemService, 'email' => $emailService])($name, (string) $sub);
    });
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    expect($serviceMock->refundInvoice($invoiceModel, null, [12 => 1]))->toBe(7);
});

test('refundInvoice fails closed when another refund holds the invoice lock', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('withInvoiceRefundLock')->once()->andThrow(new FOSSBilling\Core\Exception\InformationException('Another refund for this invoice is already in progress. Please retry.'));

    $invoiceModel = createEntity(Invoice::class);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);
    setEntityId($invoiceModel, 19);

    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    expect(fn (): mixed => $serviceMock->refundInvoice($invoiceModel))->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'already in progress');
});

test('refundInvoice reverses the deposit credit before calling the gateway', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getReservedCredit')->byDefault()->andReturn(0.0);
    $serviceMock->shouldReceive('getTotal')->andReturn(100.0);
    $serviceMock->shouldReceive('getTax')->andReturn(0.0);
    $serviceMock->shouldReceive('countIncome')->once();
    $serviceMock->shouldReceive('addNote')->atLeast()->times(4);
    $serviceMock->shouldReceive('toApiArray')->andReturn(['id' => 7, 'total' => -100.0]);
    $serviceMock->shouldReceive('extendInvoiceHashLifetime')->once();

    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5]);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);
    $invoiceModel->setCurrency('USD');
    $invoiceModel->setTaxrate('0');
    setEntityId($invoiceModel, 19);

    $payGateway = createEntity(PayGateway::class, []);
    setEntityId($payGateway, 7);
    $invoiceModel->setGateway($payGateway);

    $line = createEntity(InvoiceItem::class, ['price' => 50.0, 'quantity' => 2, 'taxed' => false, 'type' => InvoiceItem::TYPE_DEPOSIT]);
    setEntityId($line, 12);

    $stripeTx = createEntity(Transaction::class, []);
    $stripeTx->setGateway($payGateway);
    $stripeTx->setTxnId('pi_123');
    $stripeTx->setStatus(Transaction::STATUS_PROCESSED);

    $persisted = [];
    $adapter = Mockery::mock('Payment_Adapter_Stripe');
    $adapter->shouldReceive('supportsRefunds')->andReturn(true);
    $adapter->shouldReceive('listRefundsForTransaction')->once()->andReturn([]);
    // A concurrent spend between preparation and commit must fail the locked
    // reversal before Stripe is touched: the debit below has to exist by the
    // time the gateway moves money.
    $adapter->shouldReceive('refundPayment')->once()->with('pi_123', 100.0, Mockery::any(), Mockery::on(fn (array $metadata): bool => ($metadata['lines'] ?? null) === 'full'))->andReturnUsing(function () use (&$persisted): string {
        foreach ($persisted as $entity) {
            if ($entity instanceof ClientBalance && (float) $entity->getAmount() < 0) {
                return 're_123';
            }
        }

        throw new RuntimeException('Gateway refund executed before the deposit credit was reversed');
    });

    $payGatewayService = Mockery::mock(ServicePayGateway::class);
    $payGatewayService->shouldReceive('getPaymentAdapter')->once()->with($payGateway)->andReturn($adapter);

    $balanceService = Mockery::mock(Box\Mod\Client\ServiceBalance::class);
    $balanceService->shouldReceive('getClientBalance')->andReturn(150.0);
    $balanceService->shouldReceive('getClientBalanceForUpdate')->once()->with(5)->andReturn(150.0);

    $events = [];
    $eventDispatcher = new class($events) {
        public function __construct(private array &$events)
        {
        }

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_refund_logic', 'manual')->andReturn('credit_note');
    $systemService->shouldReceive('getParamValue')->with('invoice_number_padding')->andReturn(5);
    $systemService->shouldReceive('getCompany')->andReturn([]);
    $systemService->shouldReceive('getParamValue')->with('invoice_hash_lifetime_days', '90')->andReturn(90);
    $systemService->shouldReceive('reserveNextNumericParamValue')->once()->with('invoice_cn_starting_number', 1)->andReturn(13);
    $systemService->shouldReceive('getParamValue')->with('invoice_cn_series', 'CN-')->andReturn('CN-');
    $systemService->shouldReceive('getParamValue')->with('invoice_email_attach_pdf')->andReturn(false);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')->once();

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->andReturn([$line]);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('lockAndGetStatus')->once()->with(19)->andReturn(Invoice::STATUS_PAID);
    $invoiceRepo->shouldReceive('findBy')->andReturn([]);
    $txRepo = Mockery::mock(TransactionRepository::class);
    $txRepo->shouldReceive('findBy')->twice()->andReturnUsing(fn (array $criteria): array => ($criteria['type'] ?? null) === Payment_Transaction::TXTYPE_REFUND ? [] : [$stripeTx]);
    $client = createEntity(Client::class, ['id' => 5]);
    $clientRepo = Mockery::mock(ClientRepository::class);
    $clientRepo->shouldReceive('find')->with(5)->andReturn($client);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($txRepo);
    $em->shouldReceive('getRepository')->with(Client::class)->andReturn($clientRepo);
    $em->shouldReceive('getReference')->with(Client::class, 5)->andReturn($client);

    $em->shouldReceive('persist')->atLeast()->once()->andReturnUsing(function (object $entity) use (&$persisted): void {
        if ($entity instanceof Invoice && $entity->getId() === null) {
            setEntityId($entity, 7);
        }
        $persisted[] = $entity;
    });
    $em->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(function ($name, $sub = '') use ($systemService, $emailService, $payGatewayService, $balanceService) {
        if ($name === 'Invoice' && $sub === 'PayGateway') {
            return $payGatewayService;
        }
        if ($name === 'Client' && $sub === 'Balance') {
            return $balanceService;
        }

        return moduleService(['system' => $systemService, 'email' => $emailService])($name, (string) $sub);
    });
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    expect($serviceMock->refundInvoice($invoiceModel))->toBe(7);

    $debits = array_values(array_filter($persisted, fn (object $entity): bool => $entity instanceof ClientBalance && (float) $entity->getAmount() < 0));
    expect($debits)->toHaveCount(1)
        ->and($debits[0]->getRelId())->toBe('19')
        ->and((float) $debits[0]->getAmount())->toBe(-100.0);
});

test('refundInvoice issues distinct Stripe refunds for repeated identical partials', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    // Real pricing: the invoice holds two 20.00 units; each partial refunds one.
    $serviceMock->shouldReceive('getTotalWithTax')->andReturnUsing(fn (Invoice $inv): float => (int) $inv->getId() === 19 ? 40.0 : 20.0);
    $serviceMock->shouldReceive('countIncome')->twice();
    $serviceMock->shouldReceive('addNote')->atLeast()->times(8);
    $serviceMock->shouldReceive('toApiArray')->andReturn(['id' => 7, 'total' => -20.0]);
    $serviceMock->shouldReceive('extendInvoiceHashLifetime')->twice();

    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5]);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);
    $invoiceModel->setCurrency('USD');
    $invoiceModel->setTaxrate('0');
    setEntityId($invoiceModel, 19);

    $payGateway = createEntity(PayGateway::class, []);
    setEntityId($payGateway, 7);
    $invoiceModel->setGateway($payGateway);

    $line = createEntity(InvoiceItem::class, ['price' => 20.0, 'quantity' => 2, 'taxed' => false]);
    setEntityId($line, 12);
    $creditedItem = createEntity(InvoiceItem::class, ['price' => -20.0, 'quantity' => 1, 'taxed' => false, 'refundedItemId' => 12]);

    $stripeTx = createEntity(Transaction::class, []);
    $stripeTx->setGateway($payGateway);
    $stripeTx->setTxnId('pi_123');
    $stripeTx->setStatus(Transaction::STATUS_PROCESSED);

    $persisted = [];
    $capturedMetadata = [];
    $adapter = Mockery::mock('Payment_Adapter_Stripe');
    $adapter->shouldReceive('supportsRefunds')->andReturn(true);
    $adapter->shouldReceive('listRefundsForTransaction')->twice()->andReturn([]);
    $adapter->shouldReceive('refundPayment')->twice()->andReturnUsing(function (string $txnId, float $amount, string $currency, array $metadata) use (&$persisted, &$capturedMetadata): string {
        $capturedMetadata[] = $metadata;

        return 're_' . count($capturedMetadata);
    });

    $payGatewayService = Mockery::mock(ServicePayGateway::class);
    $payGatewayService->shouldReceive('getPaymentAdapter')->twice()->with($payGateway)->andReturn($adapter);

    $events = [];
    $eventDispatcher = new class($events) {
        public function __construct(private array &$events)
        {
        }

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_refund_logic', 'manual')->andReturn('credit_note');
    $systemService->shouldReceive('getParamValue')->with('invoice_number_padding')->andReturn(5);
    $systemService->shouldReceive('getCompany')->andReturn([]);
    $systemService->shouldReceive('getParamValue')->with('invoice_hash_lifetime_days', '90')->andReturn(90);
    $systemService->shouldReceive('reserveNextNumericParamValue')->twice()->with('invoice_cn_starting_number', 1)->andReturn(13, 14);
    $systemService->shouldReceive('getParamValue')->with('invoice_cn_series', 'CN-')->andReturn('CN-');
    $systemService->shouldReceive('getParamValue')->with('invoice_email_attach_pdf')->andReturn(false);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')->twice();

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->andReturnUsing(fn (int $id): array => $id === 7 ? [$creditedItem] : [$line]);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('lockAndGetStatus')->twice()->with(19)->andReturn(Invoice::STATUS_PAID, Invoice::STATUS_PAID);
    $creditNoteCalls = 0;
    $invoiceRepo->shouldReceive('findBy')->times(4)->andReturnUsing(function () use (&$persisted, &$creditNoteCalls): array {
        // The second refund sees the first refund's committed credit note.
        if (++$creditNoteCalls === 1) {
            return [];
        }
        $notes = array_values(array_filter($persisted, fn (object $e): bool => $e instanceof Invoice && (int) $e->getId() === 7));

        return $notes === [] ? [] : [$notes[0]];
    });
    $txRepo = Mockery::mock(TransactionRepository::class);
    $txRepo->shouldReceive('findBy')->times(4)->andReturnUsing(fn (array $criteria): array => ($criteria['type'] ?? null) === Payment_Transaction::TXTYPE_REFUND ? [] : [$stripeTx]);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($txRepo);

    $em->shouldReceive('persist')->atLeast()->once()->andReturnUsing(function (object $entity) use (&$persisted): void {
        if ($entity instanceof Invoice && $entity->getId() === null) {
            setEntityId($entity, 7);
        }
        $persisted[] = $entity;
    });
    $em->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(function ($name, $sub = '') use ($systemService, $emailService, $payGatewayService) {
        if ($name === 'Invoice' && $sub === 'PayGateway') {
            return $payGatewayService;
        }

        return moduleService(['system' => $systemService, 'email' => $emailService])($name, (string) $sub);
    });
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    expect($serviceMock->refundInvoice($invoiceModel, null, [12 => 1]))->toBe(7);
    expect($serviceMock->refundInvoice($invoiceModel, null, [12 => 1]))->toBe(7);

    // The same selection refunded twice must move money twice: distinct
    // idempotency scopes produce distinct Stripe refunds, each recorded once.
    expect($capturedMetadata)->toHaveCount(2)
        ->and($capturedMetadata[0]['lines'])->toBe('12:1')
        ->and($capturedMetadata[1]['lines'])->toBe('12:1')
        ->and($capturedMetadata[0]['attempt'] ?? null)->not->toBeNull()
        ->and($capturedMetadata[0]['attempt'] ?? null)->not->toBe($capturedMetadata[1]['attempt'] ?? null);

    $refundRows = array_values(array_filter($persisted, fn ($e): bool => $e instanceof Transaction && $e->getType() === Payment_Transaction::TXTYPE_REFUND));
    expect(array_map(fn ($tx): ?string => $tx->getTxnId(), $refundRows))->toBe(['re_1', 're_2']);
    expect((float) $invoiceModel->getRefund())->toBe(40.0);
});

test('refundInvoice reuses an unrecorded Stripe refund with matching lines', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotal')->andReturn(20.0);
    $serviceMock->shouldReceive('getTax')->andReturn(0.0);
    $serviceMock->shouldReceive('countIncome')->once();
    $serviceMock->shouldReceive('addNote')->atLeast()->times(4);
    $serviceMock->shouldReceive('toApiArray')->andReturn(['id' => 4, 'total' => -20.0]);
    $serviceMock->shouldReceive('extendInvoiceHashLifetime')->once();

    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5]);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);
    $invoiceModel->setCurrency('USD');
    $invoiceModel->setTaxrate('0');
    setEntityId($invoiceModel, 14);

    $payGateway = createEntity(PayGateway::class, []);
    setEntityId($payGateway, 7);
    $invoiceModel->setGateway($payGateway);

    $stripeTx = createEntity(Transaction::class, []);
    $stripeTx->setGateway($payGateway);
    $stripeTx->setTxnId('pi_123');
    $stripeTx->setStatus(Transaction::STATUS_PROCESSED);

    $adapter = Mockery::mock('Payment_Adapter_Stripe');
    $adapter->shouldReceive('supportsRefunds')->andReturn(true);
    $adapter->shouldReceive('listRefundsForTransaction')->once()->with('pi_123', 'USD')->andReturn([
        ['id' => 're_old', 'amount' => 20.0, 'invoice_id' => '14', 'lines' => 'full'],
    ]);
    $adapter->shouldNotReceive('refundPayment');

    $payGatewayService = Mockery::mock(ServicePayGateway::class);
    $payGatewayService->shouldReceive('getPaymentAdapter')->once()->with($payGateway)->andReturn($adapter);

    $events = [];
    $eventDispatcher = new class($events) {
        public function __construct(private array &$events)
        {
        }

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_refund_logic', 'manual')->andReturn('credit_note');
    $systemService->shouldReceive('getParamValue')->with('invoice_number_padding')->andReturn(5);
    $systemService->shouldReceive('getCompany')->andReturn([]);
    $systemService->shouldReceive('getParamValue')->with('invoice_hash_lifetime_days', '90')->andReturn(90);
    $systemService->shouldReceive('reserveNextNumericParamValue')->once()->with('invoice_cn_starting_number', 1)->andReturn(9);
    $systemService->shouldReceive('getParamValue')->with('invoice_cn_series', 'CN-')->andReturn('CN-');
    $systemService->shouldReceive('getParamValue')->with('invoice_email_attach_pdf')->andReturn(false);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')->once();

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->andReturn([createEntity(InvoiceItem::class, ['price' => 20.0, 'quantity' => 1, 'taxed' => false])]);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('lockAndGetStatus')->once()->with(14)->andReturn(Invoice::STATUS_PAID);
    $invoiceRepo->shouldReceive('findBy')->andReturn([]);
    $txRepo = Mockery::mock(TransactionRepository::class);
    $txRepo->shouldReceive('findBy')->twice()->andReturnUsing(fn (array $criteria): array => ($criteria['type'] ?? null) === Payment_Transaction::TXTYPE_REFUND ? [] : [$stripeTx]);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($txRepo);

    $persisted = [];
    $em->shouldReceive('persist')->atLeast()->once()->andReturnUsing(function (object $entity) use (&$persisted): void {
        if ($entity instanceof Invoice && $entity->getId() === null) {
            setEntityId($entity, 4);
        }
        $persisted[] = $entity;
    });
    $em->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(function ($name, $sub = '') use ($systemService, $emailService, $payGatewayService) {
        if ($name === 'Invoice' && $sub === 'PayGateway') {
            return $payGatewayService;
        }

        return moduleService(['system' => $systemService, 'email' => $emailService])($name, (string) $sub);
    });
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    expect($serviceMock->refundInvoice($invoiceModel))->toBe(4);

    $refundRows = array_values(array_filter($persisted, fn ($e): bool => $e instanceof Transaction && $e->getType() === Payment_Transaction::TXTYPE_REFUND));
    expect($refundRows)->toHaveCount(1)->and($refundRows[0]->getTxnId())->toBe('re_old');
});

test('refundInvoice aborts when an unrecorded Stripe refund covers the same amount with different lines', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotal')->andReturn(20.0);
    $serviceMock->shouldReceive('getTax')->andReturn(0.0);
    $serviceMock->shouldReceive('countIncome')->never();

    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5]);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);
    $invoiceModel->setCurrency('USD');
    $invoiceModel->setTaxrate('0');
    setEntityId($invoiceModel, 15);

    $payGateway = createEntity(PayGateway::class, []);
    setEntityId($payGateway, 7);
    $invoiceModel->setGateway($payGateway);

    $stripeTx = createEntity(Transaction::class, []);
    $stripeTx->setGateway($payGateway);
    $stripeTx->setTxnId('pi_123');
    $stripeTx->setStatus(Transaction::STATUS_PROCESSED);

    $adapter = Mockery::mock('Payment_Adapter_Stripe');
    $adapter->shouldReceive('supportsRefunds')->andReturn(true);
    $adapter->shouldReceive('listRefundsForTransaction')->once()->andReturn([
        ['id' => 're_9', 'amount' => 20.0, 'invoice_id' => '15', 'lines' => '13:1'],
    ]);
    $adapter->shouldNotReceive('refundPayment');

    $payGatewayService = Mockery::mock(ServicePayGateway::class);
    $payGatewayService->shouldReceive('getPaymentAdapter')->once()->andReturn($adapter);

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->andReturn([createEntity(InvoiceItem::class, ['price' => 20.0, 'quantity' => 1, 'taxed' => false])]);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('findBy')->andReturn([]);
    $txRepo = Mockery::mock(TransactionRepository::class);
    $txRepo->shouldReceive('findBy')->twice()->andReturnUsing(fn (array $criteria): array => ($criteria['type'] ?? null) === Payment_Transaction::TXTYPE_REFUND ? [] : [$stripeTx]);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($txRepo);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(function ($name, $sub = '') use ($payGatewayService) {
        if ($name === 'Invoice' && $sub === 'PayGateway') {
            return $payGatewayService;
        }

        return Mockery::mock()->shouldIgnoreMissing();
    });
    $di['event_dispatcher'] = Mockery::mock()->shouldIgnoreMissing();
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    expect(fn () => $serviceMock->refundInvoice($invoiceModel))->toThrow(FOSSBilling\Core\Exception\InformationException::class, 're_9');
});

test('refundInvoice rejects a Stripe refund ID that is already recorded', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotal')->andReturn(20.0);
    $serviceMock->shouldReceive('getTax')->andReturn(0.0);
    $serviceMock->shouldReceive('countIncome')->never();
    $serviceMock->shouldReceive('addNote')->never();

    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5]);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);
    $invoiceModel->setCurrency('USD');
    $invoiceModel->setTaxrate('0');
    setEntityId($invoiceModel, 24);

    $payGateway = createEntity(PayGateway::class, []);
    setEntityId($payGateway, 7);
    $invoiceModel->setGateway($payGateway);

    $stripeTx = createEntity(Transaction::class, []);
    $stripeTx->setGateway($payGateway);
    $stripeTx->setTxnId('pi_123');
    $stripeTx->setStatus(Transaction::STATUS_PROCESSED);

    $recordedRefund = createEntity(Transaction::class, []);
    $recordedRefund->setTxnId('re_dup');
    $recordedRefund->setType(Payment_Transaction::TXTYPE_REFUND);

    $adapter = Mockery::mock('Payment_Adapter_Stripe');
    $adapter->shouldReceive('supportsRefunds')->andReturn(true);
    $adapter->shouldReceive('listRefundsForTransaction')->once()->andReturn([]);
    // A replayed idempotency response must never back a second credit note.
    $adapter->shouldReceive('refundPayment')->once()->andReturn('re_dup');

    $payGatewayService = Mockery::mock(ServicePayGateway::class);
    $payGatewayService->shouldReceive('getPaymentAdapter')->once()->with($payGateway)->andReturn($adapter);

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_refund_logic', 'manual')->andReturn('credit_note');
    $systemService->shouldReceive('getParamValue')->with('invoice_number_padding')->andReturn(5);
    $systemService->shouldReceive('getCompany')->andReturn([]);
    $systemService->shouldReceive('getParamValue')->with('invoice_hash_lifetime_days', '90')->andReturn(90);
    $systemService->shouldReceive('reserveNextNumericParamValue')->andReturn(13);
    $systemService->shouldReceive('getParamValue')->with('invoice_cn_series', 'CN-')->andReturn('CN-');
    $systemService->shouldReceive('getParamValue')->with('invoice_email_attach_pdf')->andReturn(false);

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->andReturn([createEntity(InvoiceItem::class, ['price' => 20.0, 'quantity' => 1, 'taxed' => false])]);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('lockAndGetStatus')->andReturn(Invoice::STATUS_PAID);
    $invoiceRepo->shouldReceive('findBy')->andReturn([]);
    $txRepo = Mockery::mock(TransactionRepository::class);
    $txRepo->shouldReceive('findBy')->twice()->andReturnUsing(fn (array $criteria): array => ($criteria['type'] ?? null) === Payment_Transaction::TXTYPE_REFUND ? [$recordedRefund] : [$stripeTx]);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($txRepo);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(function ($name, $sub = '') use ($payGatewayService, $systemService) {
        if ($name === 'Invoice' && $sub === 'PayGateway') {
            return $payGatewayService;
        }
        if ($name === 'system') {
            return $systemService;
        }

        return Mockery::mock()->shouldIgnoreMissing();
    });
    $di['event_dispatcher'] = Mockery::mock()->shouldIgnoreMissing();
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    expect(fn () => $serviceMock->refundInvoice($invoiceModel))->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'already recorded');
});

test('refundInvoice fails when a requested gateway refund has no refundable payment', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldNotReceive('countIncome');

    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5]);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);
    $invoiceModel->setCurrency('USD');
    $invoiceModel->setTaxrate('0');
    setEntityId($invoiceModel, 26);

    $payGateway = createEntity(PayGateway::class, []);
    setEntityId($payGateway, 7);
    $invoiceModel->setGateway($payGateway);

    $adapter = Mockery::mock('Payment_Adapter_Stripe');
    $adapter->shouldReceive('supportsRefunds')->andReturn(true);
    $adapter->shouldNotReceive('listRefundsForTransaction');
    $adapter->shouldNotReceive('refundPayment');

    $payGatewayService = Mockery::mock(ServicePayGateway::class);
    $payGatewayService->shouldReceive('getPaymentAdapter')->once()->with($payGateway)->andReturn($adapter);

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $txRepo = Mockery::mock(TransactionRepository::class);
    $txRepo->shouldReceive('findBy')->once()->andReturn([]);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($txRepo);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(function ($name, $sub = '') use ($payGatewayService) {
        if ($name === 'Invoice' && $sub === 'PayGateway') {
            return $payGatewayService;
        }

        return Mockery::mock()->shouldIgnoreMissing();
    });
    $di['event_dispatcher'] = Mockery::mock()->shouldIgnoreMissing();
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    expect(fn () => $serviceMock->refundInvoice($invoiceModel))->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'No refundable gateway payment');
});

test('refundInvoice fails when the payment adapter cannot load', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldNotReceive('countIncome');

    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5]);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);
    $invoiceModel->setCurrency('USD');
    $invoiceModel->setTaxrate('0');
    setEntityId($invoiceModel, 27);

    $payGateway = createEntity(PayGateway::class, []);
    setEntityId($payGateway, 7);
    $invoiceModel->setGateway($payGateway);

    $payGatewayService = Mockery::mock(ServicePayGateway::class);
    $payGatewayService->shouldReceive('getPaymentAdapter')->once()->with($payGateway)->andThrow(new Exception('Stripe API key is not configured'));

    [$em] = invoiceItemEmAndRepo();

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(function ($name, $sub = '') use ($payGatewayService) {
        if ($name === 'Invoice' && $sub === 'PayGateway') {
            return $payGatewayService;
        }

        return Mockery::mock()->shouldIgnoreMissing();
    });
    $di['event_dispatcher'] = Mockery::mock()->shouldIgnoreMissing();
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    expect(fn () => $serviceMock->refundInvoice($invoiceModel))->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Could not load the payment gateway');
});

test('refundInvoice reuses an unrecorded Stripe refund with matching partial lines', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotal')->andReturnUsing(fn (Invoice $invoice): float => (int) $invoice->getId() === 28 ? 40.0 : -20.0);
    $serviceMock->shouldReceive('getTax')->andReturn(0.0);
    $serviceMock->shouldReceive('countIncome')->once();
    $serviceMock->shouldReceive('addNote')->atLeast()->times(4);
    $serviceMock->shouldReceive('toApiArray')->andReturn(['id' => 8, 'total' => -20.0]);
    $serviceMock->shouldReceive('extendInvoiceHashLifetime')->once();

    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5]);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);
    $invoiceModel->setCurrency('USD');
    $invoiceModel->setTaxrate('0');
    setEntityId($invoiceModel, 28);

    $payGateway = createEntity(PayGateway::class, []);
    setEntityId($payGateway, 7);
    $invoiceModel->setGateway($payGateway);

    $line = createEntity(InvoiceItem::class, ['price' => 20.0, 'quantity' => 2, 'taxed' => false]);
    setEntityId($line, 12);

    $stripeTx = createEntity(Transaction::class, []);
    $stripeTx->setGateway($payGateway);
    $stripeTx->setTxnId('pi_123');
    $stripeTx->setStatus(Transaction::STATUS_PROCESSED);

    $adapter = Mockery::mock('Payment_Adapter_Stripe');
    $adapter->shouldReceive('supportsRefunds')->andReturn(true);
    $adapter->shouldReceive('listRefundsForTransaction')->once()->andReturn([
        ['id' => 're_part', 'amount' => 20.0, 'invoice_id' => '28', 'lines' => '12:1'],
    ]);
    $adapter->shouldNotReceive('refundPayment');

    $payGatewayService = Mockery::mock(ServicePayGateway::class);
    $payGatewayService->shouldReceive('getPaymentAdapter')->once()->with($payGateway)->andReturn($adapter);

    $events = [];
    $eventDispatcher = new class($events) {
        public function __construct(private array &$events)
        {
        }

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_refund_logic', 'manual')->andReturn('credit_note');
    $systemService->shouldReceive('getParamValue')->with('invoice_number_padding')->andReturn(5);
    $systemService->shouldReceive('getCompany')->andReturn([]);
    $systemService->shouldReceive('getParamValue')->with('invoice_hash_lifetime_days', '90')->andReturn(90);
    $systemService->shouldReceive('reserveNextNumericParamValue')->once()->with('invoice_cn_starting_number', 1)->andReturn(9);
    $systemService->shouldReceive('getParamValue')->with('invoice_cn_series', 'CN-')->andReturn('CN-');
    $systemService->shouldReceive('getParamValue')->with('invoice_email_attach_pdf')->andReturn(false);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')->once();

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->andReturn([$line]);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('lockAndGetStatus')->once()->with(28)->andReturn(Invoice::STATUS_PAID);
    $invoiceRepo->shouldReceive('findBy')->andReturn([]);
    $txRepo = Mockery::mock(TransactionRepository::class);
    $txRepo->shouldReceive('findBy')->twice()->andReturnUsing(fn (array $criteria): array => ($criteria['type'] ?? null) === Payment_Transaction::TXTYPE_REFUND ? [] : [$stripeTx]);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($txRepo);

    $persisted = [];
    $em->shouldReceive('persist')->atLeast()->once()->andReturnUsing(function (object $entity) use (&$persisted): void {
        if ($entity instanceof Invoice && $entity->getId() === null) {
            setEntityId($entity, 8);
        }
        $persisted[] = $entity;
    });
    $em->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(function ($name, $sub = '') use ($systemService, $emailService, $payGatewayService) {
        if ($name === 'Invoice' && $sub === 'PayGateway') {
            return $payGatewayService;
        }

        return moduleService(['system' => $systemService, 'email' => $emailService])($name, (string) $sub);
    });
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    expect($serviceMock->refundInvoice($invoiceModel, null, [12 => 1]))->toBe(8);

    $refundRows = array_values(array_filter($persisted, fn ($e): bool => $e instanceof Transaction && $e->getType() === Payment_Transaction::TXTYPE_REFUND));
    expect($refundRows)->toHaveCount(1)
        ->and($refundRows[0]->getTxnId())->toBe('re_part')
        ->and((float) $refundRows[0]->getAmount())->toBe(20.0);
    expect((float) $invoiceModel->getRefund())->toBe(20.0)
        ->and($invoiceModel->getStatus())->toBe(Invoice::STATUS_PAID);
});

test('refundInvoice aborts when an unrecorded Stripe refund has no line selection', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotal')->never();
    $serviceMock->shouldReceive('countIncome')->never();

    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5]);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);
    $invoiceModel->setCurrency('USD');
    $invoiceModel->setTaxrate('0');
    setEntityId($invoiceModel, 29);

    $payGateway = createEntity(PayGateway::class, []);
    setEntityId($payGateway, 7);
    $invoiceModel->setGateway($payGateway);

    $stripeTx = createEntity(Transaction::class, []);
    $stripeTx->setGateway($payGateway);
    $stripeTx->setTxnId('pi_123');
    $stripeTx->setStatus(Transaction::STATUS_PROCESSED);

    $adapter = Mockery::mock('Payment_Adapter_Stripe');
    $adapter->shouldReceive('supportsRefunds')->andReturn(true);
    $adapter->shouldReceive('listRefundsForTransaction')->once()->andReturn([
        ['id' => 're_legacy', 'amount' => 20.0, 'invoice_id' => '29', 'lines' => null],
    ]);
    $adapter->shouldNotReceive('refundPayment');

    $payGatewayService = Mockery::mock(ServicePayGateway::class);
    $payGatewayService->shouldReceive('getPaymentAdapter')->once()->andReturn($adapter);

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $line = createEntity(InvoiceItem::class, ['price' => 20.0, 'quantity' => 2, 'taxed' => false]);
    setEntityId($line, 12);
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->andReturn([$line]);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('findBy')->andReturn([]);
    $txRepo = Mockery::mock(TransactionRepository::class);
    $txRepo->shouldReceive('findBy')->twice()->andReturnUsing(fn (array $criteria): array => ($criteria['type'] ?? null) === Payment_Transaction::TXTYPE_REFUND ? [] : [$stripeTx]);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($txRepo);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(function ($name, $sub = '') use ($payGatewayService) {
        if ($name === 'Invoice' && $sub === 'PayGateway') {
            return $payGatewayService;
        }

        return Mockery::mock()->shouldIgnoreMissing();
    });
    $di['event_dispatcher'] = Mockery::mock()->shouldIgnoreMissing();
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    expect(fn () => $serviceMock->refundInvoice($invoiceModel, null, [12 => 1]))->toThrow(FOSSBilling\Core\Exception\InformationException::class, 're_legacy');
});

test('getAmountPaid sums processed transactions and applied credit', function (): void {
    $service = new Service();
    $invoice = createEntity(Invoice::class, ['id' => 10]);

    [$em] = invoiceItemEmAndRepo();
    $txRepo = Mockery::mock(TransactionRepository::class);
    $txRepo->shouldReceive('getPaymentSumForInvoice')->once()->with(10)->andReturn(25.50);
    $creditRepo = Mockery::mock(InvoiceCreditRepository::class);
    $creditRepo->shouldReceive('getSumsByInvoiceIds')->once()->with([10])->andReturn([10 => 10.00]);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($txRepo);
    $em->shouldReceive('getRepository')->with(InvoiceCredit::class)->andReturn($creditRepo);

    $di = container();
    $di['em'] = $em;
    $service->setDi($di);

    expect($service->getAmountPaid($invoice))->toBe(35.50);
});

test('getBalanceDue subtracts received money from the total', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getTotalWithTax')->once()->andReturn(50.00);
    $service->shouldReceive('getAmountPaid')->once()->andReturn(20.00);

    expect($service->getBalanceDue(createEntity(Invoice::class)))->toBe(30.00);
});

test('getReservedCredit sets aside received money on unpaid invoices', function (): void {
    $service = new Service();

    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $rows = [
        ['id' => 10, 'client_id' => 7, 'taxrate' => 20.0],
        ['id' => 11, 'client_id' => 7, 'taxrate' => 0.0],
    ];
    $invoiceRepo->shouldReceive('findUnpaidNonDepositRowsByClientIds')->once()->with([7], 0)->andReturn($rows);
    $invoiceRepo->shouldReceive('findUnpaidNonDepositRowsByClientIds')->once()->with([7, 9])->andReturn($rows);
    $invoiceRepo->shouldReceive('getInvoiceTotals')->twice()->with([10, 11])->andReturn([
        10 => ['subtotal' => 100.0, 'taxable_subtotal' => 100.0],
        11 => ['subtotal' => 30.0, 'taxable_subtotal' => 0.0],
    ]);
    $txRepo = Mockery::mock(TransactionRepository::class);
    $txRepo->shouldReceive('getProcessedSumsByInvoiceIds')->twice()->with([10, 11])->andReturn([10 => 50.0]);
    $creditRepo = Mockery::mock(InvoiceCreditRepository::class);
    $creditRepo->shouldReceive('getSumsByInvoiceIds')->twice()->with([10, 11])->andReturn([10 => 10.0, 11 => 40.0]);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($txRepo);
    $em->shouldReceive('getRepository')->with(InvoiceCredit::class)->andReturn($creditRepo);
    $gatewayBalanceRepo = Mockery::mock(Box\Mod\Client\Repository\ClientBalanceRepository::class)->shouldIgnoreMissing();
    $gatewayBalanceRepo->shouldReceive('getGatewayReceiptReservationForInvoice')->with(10)->andReturn(0.0);
    $gatewayBalanceRepo->shouldReceive('getGatewayReceiptReservationForInvoice')->with(11)->andReturn(0.0);
    $em->shouldReceive('getRepository')->with(ClientBalance::class)->byDefault()->andReturn($gatewayBalanceRepo);

    $di = container();
    $di['em'] = $em;
    $service->setDi($di);

    // Invoice 10: the manual payment is off-wallet, so only its 10 credit is
    // reserved. Invoice 11's 40 credit is capped at its 30 total.
    expect($service->getReservedCredit(7))->toBe(40.00);
    expect($service->getReservedCreditForClients([7, 9]))->toBe([7 => 40.00]);
});

test('getReservedCredit skips the invoice being paid from credit', function (): void {
    $service = new Service();

    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('findUnpaidNonDepositRowsByClientIds')->once()->with([7], 10)->andReturn([]);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $balanceRepo = Mockery::mock(Box\Mod\Client\Repository\ClientBalanceRepository::class);
    $balanceRepo->shouldReceive('getUnpaidDepositReceiptReservations')->with([7], 10)->andReturn([]);
    $em->shouldReceive('getRepository')->with(ClientBalance::class)->andReturn($balanceRepo);

    $di = container();
    $di['em'] = $em;
    $service->setDi($di);

    expect($service->getReservedCredit(7, 10))->toBe(0.0);
});

test('getFreeCredit is the balance less what is reserved', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getReservedCredit')->once()->with(7)->andReturn(30.00);

    $balanceService = Mockery::mock(Box\Mod\Client\ServiceBalance::class);
    $balanceService->shouldReceive('getBalanceSumByClientId')->once()->with(7)->andReturn(100.00);

    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['client:balance' => $balanceService]));
    $service->setDi($di);

    expect($service->getFreeCredit(7))->toBe(70.00);
});

test('applyCredit applies part of the credit and leaves the invoice unpaid', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 10, 'client_id' => 7, 'currency' => 'USD', 'status' => Invoice::STATUS_UNPAID]);
    $client = createEntity(Client::class, ['id' => 7, 'currency' => 'USD']);

    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('isInvoiceTypeDeposit')->once()->with($invoice)->andReturn(false);
    $service->shouldReceive('getBalanceDue')->once()->with($invoice)->andReturn(50.00);
    $service->shouldReceive('getFreeCredit')->once()->with(7)->andReturn(100.00);
    $service->shouldNotReceive('tryPayWithCredits');

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository(['status' => Invoice::STATUS_UNPAID, 'issued' => true]));
    $em->shouldReceive('getRepository')->with(Client::class)->andReturn($clientRepo = Mockery::mock(ClientRepository::class));
    $clientRepo->shouldReceive('find')->once()->with(7)->andReturn($client);
    $em->shouldReceive('persist')->once()->with(Mockery::on(fn ($credit): bool => $credit instanceof InvoiceCredit
        && (int) $credit->getInvoice()?->getId() === 10
        && (int) $credit->getClient()?->getId() === 7
        && (float) $credit->getAmount() === 30.00));
    $em->shouldReceive('flush')->once();
    $conn = Mockery::mock(Connection::class)->shouldIgnoreMissing();
    $conn->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT amount, currency, created_at/'), Mockery::any())->byDefault()->andReturn(false);
    $em->shouldReceive('getConnection')->andReturn($conn);

    $di = container();
    $di['em'] = $em;
    $service->setDi($di);

    expect($service->applyCredit($invoice, 30.00))->toBeTrue();
});

test('applyCredit pays the invoice once fully covered', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 10, 'client_id' => 7, 'currency' => 'USD', 'status' => Invoice::STATUS_UNPAID]);
    $client = createEntity(Client::class, ['id' => 7, 'currency' => 'USD']);

    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('isInvoiceTypeDeposit')->once()->with($invoice)->andReturn(false);
    $service->shouldReceive('getBalanceDue')->once()->with($invoice)->andReturn(50.00);
    $service->shouldReceive('getFreeCredit')->once()->with(7)->andReturn(100.00);
    $service->shouldReceive('tryPayWithCredits')->once()->with($invoice)->andReturn(true);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository(['status' => Invoice::STATUS_UNPAID, 'issued' => true]));
    $em->shouldReceive('getRepository')->with(Client::class)->andReturn($clientRepo = Mockery::mock(ClientRepository::class));
    $clientRepo->shouldReceive('find')->once()->with(7)->andReturn($client);
    $em->shouldReceive('persist')->once();
    $em->shouldReceive('flush')->once();
    $conn = Mockery::mock(Connection::class)->shouldIgnoreMissing();
    $conn->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT amount, currency, created_at/'), Mockery::any())->byDefault()->andReturn(false);
    $em->shouldReceive('getConnection')->andReturn($conn);

    $di = container();
    $di['em'] = $em;
    $service->setDi($di);

    expect($service->applyCredit($invoice, 50.00))->toBeTrue();
});

test('applyCredit refuses a non-positive amount', function (): void {
    $service = new Service();
    $service->setDi(container());

    expect(fn () => $service->applyCredit(createEntity(Invoice::class), 0))->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'greater than zero');
});

test('applyCredit refuses invoices that are not unpaid', function (): void {
    $service = new Service();
    $invoice = createEntity(Invoice::class, ['id' => 10, 'client_id' => 7, 'status' => Invoice::STATUS_PAID]);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository(['status' => Invoice::STATUS_PAID, 'issued' => true]));
    $conn = Mockery::mock(Connection::class)->shouldIgnoreMissing();
    $conn->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT amount, currency, created_at/'), Mockery::any())->byDefault()->andReturn(false);
    $em->shouldReceive('getConnection')->andReturn($conn);

    $di = container();
    $di['em'] = $em;
    $service->setDi($di);

    expect(fn () => $service->applyCredit($invoice, 10.00))->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'unpaid invoice');
});

test('applyCredit refuses deposit invoices', function (): void {
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('isInvoiceTypeDeposit')->once()->andReturn(true);
    $invoice = createEntity(Invoice::class, ['id' => 10, 'client_id' => 7, 'status' => Invoice::STATUS_UNPAID]);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository(['status' => Invoice::STATUS_UNPAID, 'issued' => true]));
    $conn = Mockery::mock(Connection::class)->shouldIgnoreMissing();
    $conn->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT amount, currency, created_at/'), Mockery::any())->byDefault()->andReturn(false);
    $em->shouldReceive('getConnection')->andReturn($conn);

    $di = container();
    $di['em'] = $em;
    $service->setDi($di);

    expect(fn () => $service->applyCredit($invoice, 10.00))->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'deposit');
});

test('applyCredit refuses a credit in another currency', function (): void {
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('isInvoiceTypeDeposit')->once()->andReturn(false);
    $invoice = createEntity(Invoice::class, ['id' => 10, 'client_id' => 7, 'currency' => 'USD', 'status' => Invoice::STATUS_UNPAID]);
    $client = createEntity(Client::class, ['id' => 7, 'currency' => 'EUR']);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository(['status' => Invoice::STATUS_UNPAID, 'issued' => true]));
    $em->shouldReceive('getRepository')->with(Client::class)->andReturn($clientRepo = Mockery::mock(ClientRepository::class));
    $clientRepo->shouldReceive('find')->once()->with(7)->andReturn($client);
    $conn = Mockery::mock(Connection::class)->shouldIgnoreMissing();
    $conn->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT amount, currency, created_at/'), Mockery::any())->byDefault()->andReturn(false);
    $em->shouldReceive('getConnection')->andReturn($conn);

    $di = container();
    $di['em'] = $em;
    $service->setDi($di);

    expect(fn () => $service->applyCredit($invoice, 10.00))->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'another currency');
});

test('applyCredit refuses more than the balance due', function (): void {
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('isInvoiceTypeDeposit')->once()->andReturn(false);
    $service->shouldReceive('getBalanceDue')->once()->andReturn(50.00);
    $service->shouldReceive('getFreeCredit')->once()->with(7)->andReturn(100.00);
    $invoice = createEntity(Invoice::class, ['id' => 10, 'client_id' => 7, 'currency' => 'USD', 'status' => Invoice::STATUS_UNPAID]);
    $client = createEntity(Client::class, ['id' => 7, 'currency' => 'USD']);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository(['status' => Invoice::STATUS_UNPAID, 'issued' => true]));
    $em->shouldReceive('getRepository')->with(Client::class)->andReturn($clientRepo = Mockery::mock(ClientRepository::class));
    $clientRepo->shouldReceive('find')->once()->with(7)->andReturn($client);
    $em->shouldNotReceive('persist');
    $conn = Mockery::mock(Connection::class)->shouldIgnoreMissing();
    $conn->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT amount, currency, created_at/'), Mockery::any())->byDefault()->andReturn(false);
    $em->shouldReceive('getConnection')->andReturn($conn);

    $di = container();
    $di['em'] = $em;
    $service->setDi($di);

    expect(fn () => $service->applyCredit($invoice, 60.00))->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'at most');
});

test('removeCredit returns applied credit to the client', function (): void {
    $service = new Service();
    $invoice = createEntity(Invoice::class, ['id' => 10, 'client_id' => 7, 'status' => Invoice::STATUS_UNPAID]);

    $creditRepo = Mockery::mock(InvoiceCreditRepository::class);
    $creditRepo->shouldReceive('deleteByInvoiceId')->once()->with(10)->andReturn(1);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository(['status' => Invoice::STATUS_UNPAID, 'issued' => true]));
    $em->shouldReceive('getRepository')->with(InvoiceCredit::class)->andReturn($creditRepo);
    $gatewayBalanceRepo = Mockery::mock(Box\Mod\Client\Repository\ClientBalanceRepository::class)->shouldIgnoreMissing();
    $em->shouldReceive('getRepository')->with(ClientBalance::class)->byDefault()->andReturn($gatewayBalanceRepo);
    $conn = Mockery::mock(Connection::class)->shouldIgnoreMissing();
    $conn->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT amount, currency, created_at/'), Mockery::any())->byDefault()->andReturn(false);
    $em->shouldReceive('getConnection')->andReturn($conn);

    $di = container();
    $di['em'] = $em;
    $service->setDi($di);

    expect($service->removeCredit($invoice))->toBeTrue();
});

test('removeCredit refuses invoices that are not unpaid', function (): void {
    $service = new Service();
    $invoice = createEntity(Invoice::class, ['id' => 10, 'client_id' => 7, 'status' => Invoice::STATUS_PAID]);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository(['status' => Invoice::STATUS_PAID, 'issued' => true]));
    $conn = Mockery::mock(Connection::class)->shouldIgnoreMissing();
    $conn->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT amount, currency, created_at/'), Mockery::any())->byDefault()->andReturn(false);
    $em->shouldReceive('getConnection')->andReturn($conn);

    $di = container();
    $di['em'] = $em;
    $service->setDi($di);

    expect(fn () => $service->removeCredit($invoice))->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'unpaid invoice');
});

test('tryPayWithCredits leaves reserved credit for other invoices alone', function (): void {
    $invoice = createEntity(Invoice::class);
    $invoice->id = 10;
    $invoice->client_id = 20;
    $invoice->issued = 1;
    $invoice->status = Invoice::STATUS_UNPAID;

    $balanceService = Mockery::mock(Box\Mod\Client\ServiceBalance::class);
    $balanceService->shouldReceive('getClientBalanceForUpdate')->once()->with(20)->andReturn(100.00);

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getTotalWithTax')->once()->with($invoice)->andReturn(50.00);
    $service->shouldReceive('isInvoiceTypeDeposit')->once()->with($invoice)->andReturn(false);
    $service->shouldReceive('getReservedCredit')->once()->with(20, 10)->andReturn(60.00);
    $transactions = Mockery::mock(TransactionRepository::class);
    $transactions->shouldReceive('getProcessedSumsByInvoiceIds')->with([10])->andReturn([]);
    $service->shouldReceive('getTransactionRepository')->andReturn($transactions);
    $service->shouldNotReceive('markAsPaid');

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn(Mockery::mock(Connection::class)->shouldIgnoreMissing());
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository(['status' => Invoice::STATUS_UNPAID, 'issued' => true]));
    $receiptRepository = Mockery::mock(Box\Mod\Client\Repository\ClientBalanceRepository::class);
    $receiptRepository->shouldReceive('reconcileHistoricalGatewayReceiptsForInvoice')->with(10);
    $receiptRepository->shouldReceive('getGatewayReceiptSumForInvoice')->once()->with(10)->andReturn(0.0);
    $em->shouldReceive('getRepository')->with(Client::class)->andReturn(Mockery::mock(ClientRepository::class)->shouldReceive('find')->with(20)->andReturn(createEntity(Client::class))->getMock());
    $em->shouldReceive('getRepository')->with(ClientBalance::class)->andReturn($receiptRepository);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (string $name = '', string $sub = ''): object => strtolower($name) === 'invoice' && strtolower($sub) === 'gatewayfees' ? Mockery::mock(ServiceGatewayFees::class)->shouldIgnoreMissing() : $balanceService);
    $service->setDi($di);

    expect($service->tryPayWithCredits($invoice))->toBeFalse();
});

test('admin mark as paid with custom gateway records only the balance due', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('markAsPaid')
        ->once()
        ->with(Mockery::type(Invoice::class), false, false, true, null, Mockery::any())
        ->andReturn(true);
    $serviceMock->shouldReceive('getTotalWithTax')
        ->twice()
        ->with(Mockery::type(Invoice::class))
        ->andReturn(42.50);
    $serviceMock->shouldReceive('isInvoiceTypeDeposit')
        ->atLeast()->once()
        ->with(Mockery::type(Invoice::class))
        ->andReturn(false);
    $serviceMock->shouldReceive('getAmountPaid')
        ->once()
        ->with(Mockery::type(Invoice::class))
        ->andReturn(12.50);

    $gatewayModel = createEntity(PayGateway::class, [
        'id' => 5,
        'gateway' => 'Custom',
        'enabled' => true,
        'name' => 'Manual payment',
    ]);

    $invoiceModel = createEntity(Invoice::class);
    $invoiceModel->id = 10;
    $invoiceModel->gateway = $gatewayModel;
    $invoiceModel->currency = 'USD';
    $invoiceModel->status = Invoice::STATUS_UNPAID;

    $transactionModel = createEntity(Transaction::class, ['id' => 20, 'invoice' => $invoiceModel]);

    $transactionServiceMock = Mockery::mock(Box\Mod\Invoice\ServiceTransaction::class);
    $transactionServiceMock->shouldReceive('create')
        ->once()
        ->andReturn(20);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->byDefault()->andReturn(Mockery::mock(Connection::class)->shouldIgnoreMissing());
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository(['status' => Invoice::STATUS_UNPAID, 'issued' => true]));
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('getRepository')->with(PayGateway::class)->andReturn($gatewayRepo = Mockery::mock(PayGatewayRepository::class));
    $gatewayRepo->shouldReceive('find')->once()->with(5)->andReturn($gatewayModel);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($transactionRepo = Mockery::mock(TransactionRepository::class));

    $em->shouldReceive('getRepository')->with(InvoiceCredit::class)->andReturn($creditRepo = Mockery::mock(InvoiceCreditRepository::class));
    $gatewayBalanceRepo = Mockery::mock(Box\Mod\Client\Repository\ClientBalanceRepository::class)->shouldIgnoreMissing();
    $em->shouldReceive('getRepository')->with(ClientBalance::class)->byDefault()->andReturn($gatewayBalanceRepo);
    $creditRepo->shouldReceive('getSumByInvoiceId')->once()->with(10)->andReturn(12.50);
    $em->shouldReceive('getReference')->with(Client::class, 0)->andReturn(createEntity(Client::class, ['id' => 3]));
    $em->shouldReceive('persist')->once()->with(Mockery::on(fn (ClientBalance $balance): bool => $balance->getAmount() === '-12.5'
        && $balance->getType() === 'invoice'
        && $balance->getRelId() === '10'
        && $balance->getClient()?->getId() === 3));
    $transactionRepo->shouldReceive('find')->once()->with(20)->andReturn($transactionModel);
    $transactionRepo->shouldReceive('getProcessedSumsByInvoiceIds')->once()->with([10])->andReturn([]);
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($invoiceItemRepo = Mockery::mock(InvoiceItemRepository::class));
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->once()->with(10)->andReturn([$invoiceItemModel = createEntity(InvoiceItem::class)]);
    $em->shouldReceive('flush')->twice();

    $eventDispatcher = new class {
        public array $events = [];

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $invoiceItemServiceMock = Mockery::mock(ServiceInvoiceItem::class);
    $invoiceItemServiceMock->shouldReceive('executeTask')->once()->with($invoiceItemModel);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService([
        'invoice:transaction' => $transactionServiceMock,
        'invoice:invoiceitem' => $invoiceItemServiceMock,
    ]));
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);

    $result = $serviceMock->markAsPaidByAdmin($invoiceModel, [
        'execute' => true,
        'transactionId' => 'manual-reference-1',
    ]);

    expect($result)->toBeTrue()
        ->and($transactionModel->getAmount())->toBe('30');
});

test('refundInvoice adds the refund to account credit when asked', function (): void {
    $newId = 2;
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotal')->andReturn(20.0);
    $serviceMock->shouldReceive('getTax')->andReturn(0.0);
    $serviceMock->shouldReceive('countIncome')->once();
    $serviceMock->shouldReceive('toApiArray')->andReturn(['id' => $newId, 'total' => -20.0]);
    $serviceMock->shouldReceive('extendInvoiceHashLifetime')->once();

    $notes = [];
    $balances = [];
    $serviceMock->shouldReceive('addNote')
        ->atLeast()->twice()
        ->andReturnUsing(function (Invoice $model, string $note) use (&$notes): bool {
            $notes[] = $note;

            return true;
        });

    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5, 'currency' => 'USD']);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);
    setEntityId($invoiceModel, 9);

    $invoiceItemModel = createEntity(InvoiceItem::class, []);

    $events = [];
    $eventDispatcher = new class($events) {
        public function __construct(private array &$events)
        {
        }

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_refund_logic', 'manual')
        ->andReturn('manual');
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_number_padding')
        ->andReturn(5);
    $systemService->shouldReceive('getCompany')
        ->andReturn([]);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_hash_lifetime_days', '90')
        ->andReturn(90);
    $systemService->shouldReceive('reserveNextNumericParamValue')
        ->once()
        ->with('invoice_cn_starting_number', 1)
        ->andReturn(7);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_cn_series', 'CN-')
        ->andReturn('CN-');
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_email_attach_pdf')
        ->andReturn(false);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')->once();

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->andReturn([$invoiceItemModel]);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('lockAndGetStatus')
        ->once()
        ->with(9)
        ->andReturn(Invoice::STATUS_PAID);
    $invoiceRepo->shouldReceive('findBy')->andReturn([]);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $creditNote = null;
    $journalStatements = [];
    $journalConnection = Mockery::mock(Connection::class);
    $journalConnection->shouldReceive('fetchAssociative')->byDefault()->andReturn(false);
    $journalConnection->shouldReceive('isTransactionActive')->byDefault()->andReturn(false);
    $journalConnection->shouldReceive('getDatabasePlatform')
        ->andReturn(Mockery::mock(Doctrine\DBAL\Platforms\MySQLPlatform::class));
    $journalConnection->shouldReceive('fetchOne')
        ->andReturn(1);
    $journalConnection->shouldReceive('executeStatement')
        ->with('SELECT RELEASE_LOCK(:name)', Mockery::any())
        ->andReturn(1);
    $journalConnection->shouldReceive('transactional')
        ->atLeast()->once()
        ->andReturnUsing(function (callable $callback) use ($journalConnection, &$journalStatements): void {
            $journalConnection->shouldReceive('executeStatement')
                ->atLeast()->once()
                ->andReturnUsing(function (string $sql, array $params) use (&$journalStatements): void {
                    $journalStatements[] = [$sql, $params];
                });
            $callback($journalConnection);
        });
    $em->shouldReceive('getConnection')->andReturn($journalConnection);
    $em->shouldReceive('find')->with(Client::class, 5)->andReturn(createEntity(Client::class, ['id' => 5, 'currency' => 'USD']));
    $em->shouldReceive('persist')
        ->atLeast()->once()
        ->andReturnUsing(function (object $entity) use ($newId, &$creditNote, &$balances): void {
            if ($entity instanceof Invoice && $entity->getId() === null) {
                setEntityId($entity, $newId);
            }
            if ($entity instanceof Invoice && $entity->getStatus() === Invoice::STATUS_REFUNDED && $entity->getId() === $newId) {
                $creditNote = $entity;
            }
            if ($entity instanceof ClientBalance) {
                $balances[] = $entity;
            }
        });
    $em->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService([
        'system' => $systemService,
        'email' => $emailService,
    ]));
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    expect($serviceMock->refundInvoice($invoiceModel, null, null, ['gateway_refund' => false, 'to_credit' => true]))->toBe($newId);
    expect($balances)->toHaveCount(1)
        ->and($balances[0]->getAmount())->toBe('20')
        ->and($balances[0]->getType())->toBe('invoice')
        ->and($balances[0]->getRelId())->toBe('2');
    expect($notes)->toContain('Refund of 20 USD added to account credit.');
    $journalParams = $journalStatements[0][1];
    $journalSnapshot = json_decode($journalParams['snapshot'], true);
    expect($journalSnapshot['to_credit'] ?? null)->toBeTrue()
        ->and($journalSnapshot['offline'] ?? null)->toBeNull();
});

test('refundInvoice refuses a credit destination together with a gateway refund', function (): void {
    $service = new Service();
    $invoice = createEntity(Invoice::class, ['id' => 10]);
    $invoice->setStatus(Invoice::STATUS_PAID);

    $di = container();
    $service->setDi($di);

    expect(fn () => $service->refundInvoice($invoice, null, null, ['gateway_refund' => true, 'to_credit' => true]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'not both');
});

test('refundInvoice refuses account credit for a deposit invoice', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('isInvoiceTypeDeposit')->once()->andReturn(true);

    $invoice = createEntity(Invoice::class, ['id' => 10]);
    $invoice->setStatus(Invoice::STATUS_PAID);

    $di = container();
    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->refundInvoice($invoice, null, null, ['gateway_refund' => false, 'to_credit' => true]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'account credit');
});

test('resolveRenewalLine bills a free domain renewal at zero while its hosting lasts', function (bool $free, float $price, bool $liveSubscription = false): void {
    $service = new Service();

    $order = createEntity(Order::class, ['id' => 20, 'clientId' => 7, 'productId' => 2, 'currency' => 'EUR', 'price' => '8.00', 'quantity' => 1, 'status' => Order::STATUS_ACTIVE]);

    $product = createEntity(Product::class, ['id' => 2, 'type' => ProductService::DOMAIN]);

    $productService = Mockery::mock(ProductService::class)->makePartial();
    $productService->shouldReceive('findProductById')->once()->with(2)->andReturn($product);
    $productService->shouldReceive('getProductRenewalLineConfig')->once()->andReturn(['price' => 12.0, 'quantity' => 1]);
    $productService->shouldReceive('hasFreeDomainRenewal')->once()->with(20)->andReturn($free);
    $productService->shouldReceive('isFreeDomainRenewalOffered')->zeroOrMoreTimes()->andReturn(false);
    $productService->shouldReceive('getProductModuleService')->andReturn(Mockery::mock()->shouldIgnoreMissing());

    $currencyRepository = Mockery::mock(CurrencyRepository::class);
    $currencyRepository->shouldReceive('getRateByCode')->once()->with('EUR')->andReturn(2.0);
    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->shouldReceive('getCurrencyRepository')->once()->andReturn($currencyRepository);

    $di = container();
    $subscription = Mockery::mock(ServiceSubscription::class);
    $subscription->shouldReceive('hasUncanceledSubscriptionForOrder')->andReturn($liveSubscription);
    $di['mod_service'] = $di->protect(moduleService([
        'invoice:subscription' => $subscription,
        'product' => $productService,
        'currency' => $currencyService,
    ]));
    $service->setDi($di);

    $resolved = $service->resolveRenewalLine($order);

    expect($resolved['price'])->toBe($price)
        ->and($resolved['line']['price'])->toBe($price)
        ->and($resolved['line']['free_domain_renewal'])->toBe($free && !$liveSubscription)
        ->and($resolved['line']['free_domain_waiting_hosting'])->toBeFalse()
        ->and($resolved['line']['quantity'])->toBe(1);
})->with([
    'billed' => [false, 24.0],
    'free' => [true, 0.0],
    'live subscription retains TLD pricing' => [true, 24.0, true],
]);

test('tryPayWithCredits refuses deposit invoices', function (): void {
    $invoice = createEntity(Invoice::class);
    $invoice->id = 10;
    $invoice->client_id = 20;
    $invoice->issued = 1;
    $invoice->status = Invoice::STATUS_UNPAID;

    $balanceService = Mockery::mock(Box\Mod\Client\ServiceBalance::class);
    $balanceService->shouldNotReceive('getClientBalanceForUpdate');

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('isInvoiceTypeDeposit')->once()->with($invoice)->andReturn(true);
    $service->shouldNotReceive('getTotalWithTax');
    $service->shouldNotReceive('markAsPaid');

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn(Mockery::mock(Connection::class)->shouldIgnoreMissing());
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository(['status' => Invoice::STATUS_UNPAID, 'issued' => true]));

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (): object => $balanceService);
    $service->setDi($di);

    expect($service->tryPayWithCredits($invoice))->toBeFalse();
});

test('offline approval consumes applied credit and records only the outstanding payment', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 10, 'client_id' => 7, 'currency' => 'USD', 'status' => Invoice::STATUS_UNPAID]);
    $gateway = createEntity(PayGateway::class, ['id' => 2, 'gateway' => 'Custom', 'name' => 'Offline']);
    $transaction = createEntity(Transaction::class, ['id' => 4, 'invoice' => $invoice, 'gateway' => $gateway, 'txnId' => 'offline-1']);
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('isInvoiceTypeDeposit')->andReturn(false);
    $service->shouldReceive('getBalanceDue')->once()->with($invoice)->andReturn(60.0);
    $service->shouldReceive('getTotalWithTax')->andReturn(100.0);
    $service->shouldReceive('markAsPaid')->once()->andReturnUsing(function ($invoice, $charge, $execute, $defer, $date, &$actuallyPaid): bool {
        $actuallyPaid = true;

        return true;
    });
    $creditRepo = Mockery::mock(InvoiceCreditRepository::class);
    $creditRepo->shouldReceive('getSumByInvoiceId')->with(10)->andReturn(40.0);
    $items = Mockery::mock(InvoiceItemRepository::class);
    $items->shouldReceive('findByInvoiceId')->with(10)->andReturn([]);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn(Mockery::mock(Connection::class)->shouldIgnoreMissing());
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository(['status' => Invoice::STATUS_UNPAID, 'issued' => true]));
    $em->shouldReceive('getRepository')->with(InvoiceCredit::class)->andReturn($creditRepo);
    $transactions = Mockery::mock(TransactionRepository::class);
    $transactions->shouldReceive('getProcessedSumsByInvoiceIds')->with([10])->andReturn([]);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($transactions);
    $gatewayBalanceRepo = Mockery::mock(Box\Mod\Client\Repository\ClientBalanceRepository::class)->shouldIgnoreMissing();
    $em->shouldReceive('getRepository')->with(ClientBalance::class)->byDefault()->andReturn($gatewayBalanceRepo);
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($items);
    $em->shouldReceive('getReference')->with(Client::class, 7)->andReturn(createEntity(Client::class, ['id' => 7]));
    $em->shouldReceive('persist')->once()->with(Mockery::on(fn ($balance): bool => $balance instanceof ClientBalance && (float) $balance->getAmount() === -40.0));
    $em->shouldReceive('flush')->twice();
    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (): object => Mockery::mock(ServiceInvoiceItem::class)->shouldIgnoreMissing());
    $service->setDi($di);

    expect($service->approveOfflineTransaction($transaction))->toBeTrue()
        ->and((float) $transaction->getAmount())->toBe(60.0)
        ->and($transaction->getStatus())->toBe(Transaction::STATUS_PROCESSED);
});

test('offline approval consumes verified deferred receipt funds', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 10, 'client_id' => 7, 'currency' => 'USD', 'status' => Invoice::STATUS_UNPAID]);
    $gateway = createEntity(PayGateway::class, ['id' => 2, 'gateway' => 'Custom', 'name' => 'Offline']);
    $transaction = createEntity(Transaction::class, ['id' => 4, 'invoice' => $invoice, 'gateway' => $gateway, 'txnId' => 'offline-2']);
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('isInvoiceTypeDeposit')->andReturn(false);
    $service->shouldReceive('getBalanceDue')->once()->with($invoice)->andReturn(60.0);
    $service->shouldReceive('getTotalWithTax')->andReturn(100.0);
    $service->shouldReceive('markAsPaid')->once()->andReturnUsing(function ($invoice, $charge, $execute, $defer, $date, &$actuallyPaid): bool {
        $actuallyPaid = true;

        return true;
    });
    $creditRepo = Mockery::mock(InvoiceCreditRepository::class);
    $creditRepo->shouldReceive('getSumByInvoiceId')->with(10)->andReturn(0.0);
    $items = Mockery::mock(InvoiceItemRepository::class);
    $items->shouldReceive('findByInvoiceId')->with(10)->andReturn([]);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn(Mockery::mock(Connection::class)->shouldIgnoreMissing());
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository(['status' => Invoice::STATUS_UNPAID, 'issued' => true]));
    $em->shouldReceive('getRepository')->with(InvoiceCredit::class)->andReturn($creditRepo);
    $transactions = Mockery::mock(TransactionRepository::class);
    $transactions->shouldReceive('getProcessedSumsByInvoiceIds')->with([10])->andReturn([]);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($transactions);
    $gatewayBalanceRepo = Mockery::mock(Box\Mod\Client\Repository\ClientBalanceRepository::class)->shouldIgnoreMissing();
    $gatewayBalanceRepo->shouldReceive('getGatewayReceiptSumForInvoice')->with(10)->andReturn(0.0);
    $gatewayBalanceRepo->shouldReceive('getDeferredGatewayReceiptSumForInvoice')->with(10)->andReturn(40.0);
    $em->shouldReceive('getRepository')->with(ClientBalance::class)->byDefault()->andReturn($gatewayBalanceRepo);
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($items);
    $em->shouldReceive('getReference')->with(Client::class, 7)->andReturn(createEntity(Client::class, ['id' => 7]));
    $em->shouldReceive('persist')->once()->with(Mockery::on(fn ($balance): bool => $balance instanceof ClientBalance && (float) $balance->getAmount() === -40.0));
    $em->shouldReceive('flush')->twice();
    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (): object => Mockery::mock(ServiceInvoiceItem::class)->shouldIgnoreMissing());
    $service->setDi($di);

    expect($service->approveOfflineTransaction($transaction))->toBeTrue()
        ->and((float) $transaction->getAmount())->toBe(60.0)
        ->and($transaction->getStatus())->toBe(Transaction::STATUS_PROCESSED);
});

test('external settlement keeps the gateway fee in the invoice and debit', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 10, 'client_id' => 20, 'issued' => true, 'status' => Invoice::STATUS_UNPAID]);
    $balanceService = Mockery::mock(Box\Mod\Client\ServiceBalance::class);
    $balanceService->shouldReceive('getClientBalanceForUpdate')->once()->with(20)->andReturn(103.0);
    $fees = Mockery::mock(ServiceGatewayFees::class);
    $fees->shouldNotReceive('remove');
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getTotalWithTax')->once()->with($invoice)->andReturn(103.0);
    $service->shouldReceive('markAsPaid')->once()->with($invoice, false, false, true)->andReturn(true);
    $di = container();
    $di['em']->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository());
    $receiptRepository = Mockery::mock(Box\Mod\Client\Repository\ClientBalanceRepository::class)->shouldIgnoreMissing();
    $receiptRepository->shouldReceive('reconcileHistoricalGatewayReceiptsForInvoice')->with(10);
    $receiptRepository->shouldReceive('getGatewayReceiptSumForInvoice')->once()->with(10)->andReturn(0.0);
    $di['em']->shouldReceive('getRepository')->with(ClientBalance::class)->andReturn($receiptRepository);
    $di['em']->shouldReceive('getReference')->with(Client::class, 20)->andReturn(createEntity(Client::class, ['id' => 20]));
    $di['em']->shouldReceive('persist')->once()->with(Mockery::on(fn ($balance): bool => $balance instanceof ClientBalance && (float) $balance->getAmount() === -103.0));
    $di['em']->shouldReceive('flush')->once();
    $di['mod_service'] = $di->protect(fn (string $name = '', string $sub = ''): object => strtolower($sub) === 'gatewayfees' ? $fees : $balanceService);
    $service->setDi($di);

    expect($service->tryPayWithCredits($invoice, true))->toBeTrue();
});

test('credit application and payment use the same client lock', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 10, 'client_id' => 7]);
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('isTransactionActive')->twice()->andReturn(false);
    $connection->shouldReceive('getDatabasePlatform')->twice()->andReturn(new Doctrine\DBAL\Platforms\MySQLPlatform());
    $connection->shouldReceive('fetchOne')->twice()->with('SELECT GET_LOCK(:name, :timeout)', ['name' => 'fb:credit_payment:client:7', 'timeout' => 30])->andReturn(0);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->times(3)->andReturn($connection);
    $em->shouldNotReceive('wrapInTransaction');
    $di = container();
    $di['em'] = $em;
    $service = new Service();
    $service->setDi($di);

    expect(fn () => $service->applyCredit($invoice, 10.0))->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'already in progress');
    expect(fn () => $service->tryPayWithCredits($invoice))->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'already in progress');
});

test('a partly paid invoice uses a single payment rather than a full-price subscription', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 10, 'status' => Invoice::STATUS_UNPAID]);
    $gateway = createEntity(PayGateway::class, ['id' => 2, 'enabled' => true]);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('findByHash')->with('hash')->andReturn($invoice);
    $gatewayRepo = Mockery::mock(PayGatewayRepository::class);
    $gatewayRepo->shouldReceive('find')->with(2)->andReturn($gateway);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn(container()['em']->getConnection());
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $em->shouldReceive('getRepository')->with(PayGateway::class)->andReturn($gatewayRepo);
    $subscriptions = Mockery::mock(ServiceSubscription::class);
    $subscriptions->shouldNotReceive('isSubscribable');
    $adapter = new class {
        public function getConfig(): array
        {
            return [];
        }

        public function getHtml($api, int $invoiceId, bool $subscribe): string
        {
            expect($invoiceId)->toBe(10)->and($subscribe)->toBeFalse();

            return 'payment';
        }
    };
    $gateways = Mockery::mock(ServicePayGateway::class);
    $gateways->shouldReceive('canPerformSinglePayment')->with($gateway)->andReturn(true);
    $gateways->shouldReceive('getPaymentAdapter')->andReturn($adapter);
    $fees = Mockery::mock(ServiceGatewayFees::class);
    $fees->shouldReceive('apply')->once()->with($invoice, $gateway);
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('checkInvoiceAuth')->once();
    $service->shouldReceive('getAmountPaid')->once()->with($invoice)->andReturn(20.0);
    $di = container();
    $di['em'] = $em;
    $di['api_system'] = new stdClass();
    $di['mod_service'] = $di->protect(fn (string $name, string $sub = ''): object => match ($sub) {
        'Subscription' => $subscriptions,
        'PayGateway' => $gateways,
        'GatewayFees' => $fees,
    });
    $service->setDi($di);

    expect($service->processInvoice(['hash' => 'hash', 'gateway_id' => 2])['subscription'])->toBeFalse();
});

test('credit settlement retains the fee after an earlier gateway payment', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 10, 'client_id' => 20, 'issued' => true, 'status' => Invoice::STATUS_UNPAID]);
    $transactions = Mockery::mock(TransactionRepository::class);
    $transactions->shouldReceive('getProcessedSumsByInvoiceIds')->with([10])->andReturn([10 => 20.0]);
    $balance = Mockery::mock(Box\Mod\Client\ServiceBalance::class);
    $balance->shouldReceive('getClientBalanceForUpdate')->with(20)->andReturn(103.0);
    $fees = Mockery::mock(ServiceGatewayFees::class);
    $fees->shouldNotReceive('remove');
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getTransactionRepository')->andReturn($transactions);
    $service->shouldReceive('getTotalWithTax')->with($invoice)->andReturn(103.0);
    $service->shouldReceive('markAsPaid')->once()->with($invoice, false, false, true)->andReturn(true);
    $di = container();
    $di['em']->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository());
    $receiptRepository = Mockery::mock(Box\Mod\Client\Repository\ClientBalanceRepository::class)->shouldIgnoreMissing();
    $receiptRepository->shouldReceive('reconcileHistoricalGatewayReceiptsForInvoice')->with(10);
    $receiptRepository->shouldReceive('getGatewayReceiptSumForInvoice')->once()->with(10)->andReturn(20.0);
    $di['em']->shouldReceive('getRepository')->with(ClientBalance::class)->andReturn($receiptRepository);
    $di['em']->shouldReceive('getReference')->with(Client::class, 20)->andReturn(createEntity(Client::class, ['id' => 20]));
    $di['em']->shouldReceive('persist')->once()->with(Mockery::on(fn ($entry): bool => $entry instanceof ClientBalance && (float) $entry->getAmount() === -103.0));
    $di['em']->shouldReceive('flush')->once();
    $di['mod_service'] = $di->protect(fn (string $name = '', string $sub = ''): object => strtolower($sub) === 'gatewayfees' ? $fees : $balance);
    $service->setDi($di);

    expect($service->tryPayWithCredits($invoice))->toBeTrue();
});

test('credit payment refuses an enclosing transaction before taking the client lock', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 10, 'client_id' => 7]);
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('isTransactionActive')->once()->andReturn(true);
    $connection->shouldNotReceive('fetchOne');
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->once()->andReturn($connection);
    $di = container();
    $di['em'] = $em;
    $service = new Service();
    $service->setDi($di);

    expect(fn () => $service->tryPayWithCredits($invoice))->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'outside an existing transaction');
});

test('partly paid recurring invoices are not offered as subscribable', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getAmountPaid')->andReturn(20.0);
    $invoiceModel = createEntity(Invoice::class, ['status' => Invoice::STATUS_UNPAID]);

    $invoiceModel->hash = 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4';

    $invoiceItemModel = createEntity(InvoiceItem::class, ['price' => '100.00', 'quantity' => 1]);

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getCompany')
        ->atLeast()->once();
    $systemService->shouldReceive('getParamValue')
        ->atLeast()->once()
        ->andReturn(5);

    $subscriptionServiceMock = Mockery::mock(ServiceSubscription::class);
    $subscriptionServiceMock->shouldReceive('getSubscriptionPeriod')
        ->byDefault()
        ->andReturn('1W');
    $invoiceItemServiceMock = Mockery::mock(ServiceInvoiceItem::class);

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')
        ->atLeast()->once()
        ->andReturn([$invoiceItemModel]);

    $periodMock = Mockery::mock(FOSSBilling\Core\Period::class);
    $periodMock->shouldReceive('getUnit');
    $periodMock->shouldReceive('getQty');

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(function ($serviceName, $sub = '') use ($systemService, $subscriptionServiceMock, $invoiceItemServiceMock) {
        $service = null;
        if ($sub == 'InvoiceItem') {
            $service = $invoiceItemServiceMock;
        }
        if (is_string($serviceName) && strtolower($serviceName) === 'system') {
            $service = $systemService;
        }
        if ($sub === 'Subscription') {
            $service = $subscriptionServiceMock;
        }

        return $service;
    });
    $di['period'] = $di->protect(fn (): Mockery\MockInterface => $periodMock);

    $service->setDi($di);

    $result = $service->toApiArray($invoiceModel);
    expect($result)->toBeArray();
    expect($result['currency_rate'])->toBe(1);
    expect($result['paid_at'])->toBeNull();
    expect($result['amount_paid'])->toBe(20.0);
    expect($result['subscribable'])->toBeFalse();
    expect($result['balance_due'])->toBe(80.0);
    expect($result['credit_applied'])->toBe(0.0);
});

test('a linked domain is quoted free while its hosting payment is pending', function (): void {
    $service = new Service();

    $order = createEntity(Order::class, ['id' => 20, 'clientId' => 7, 'productId' => 2, 'currency' => 'EUR', 'price' => '8.00', 'quantity' => 1, 'status' => Order::STATUS_ACTIVE]);

    $product = createEntity(Product::class, ['id' => 2, 'type' => ProductService::DOMAIN]);

    $productService = Mockery::mock(ProductService::class)->makePartial();
    $productService->shouldReceive('findProductById')->once()->with(2)->andReturn($product);
    $productService->shouldReceive('getProductRenewalLineConfig')->once()->andReturn(['price' => 12.0, 'quantity' => 1]);
    $productService->shouldReceive('hasFreeDomainRenewal')->once()->with(20)->andReturn(false);
    $productService->shouldReceive('isFreeDomainRenewalOffered')->once()->andReturn(true);
    $productService->shouldReceive('getProductModuleService')->andReturn(Mockery::mock()->shouldIgnoreMissing());

    $currencyRepository = Mockery::mock(CurrencyRepository::class);
    $currencyRepository->shouldReceive('getRateByCode')->once()->with('EUR')->andReturn(2.0);
    $currencyService = Mockery::mock(CurrencyService::class);
    $currencyService->shouldReceive('getCurrencyRepository')->once()->andReturn($currencyRepository);

    $di = container();
    $subscription = Mockery::mock(ServiceSubscription::class);
    $subscription->shouldReceive('hasUncanceledSubscriptionForOrder')->andReturn(false);
    $di['mod_service'] = $di->protect(moduleService([
        'invoice:subscription' => $subscription,
        'product' => $productService,
        'currency' => $currencyService,
    ]));
    $service->setDi($di);

    $resolved = $service->resolveRenewalLine($order);

    expect($resolved['price'])->toBe(0.0)
        ->and($resolved['line']['price'])->toBe(0.0)
        ->and($resolved['line']['free_domain_renewal'])->toBeTrue()
        ->and($resolved['line']['free_domain_waiting_hosting'])->toBeTrue()
        ->and($resolved['line']['quantity'])->toBe(1);
});

test('a paid pending free renewal invoice is reused after hosting payment', function (): void {
    $order = createEntity(Order::class, ['id' => 20]);
    $invoice = createEntity(Invoice::class, ['id' => 10, 'status' => Invoice::STATUS_PAID]);
    $item = createEntity(InvoiceItem::class, ['invoice' => $invoice]);
    $items = Mockery::mock(InvoiceItemRepository::class);
    $items->shouldReceive('findPaidPendingRenewal')->once()->with(20)->andReturn($item);
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('resolveRenewalLine')->once()->with($order)->andReturn(['price' => 0.0, 'line' => ['free_domain_renewal' => true, 'free_domain_waiting_hosting' => false]]);
    $service->shouldReceive('getInvoiceItemRepository')->once()->andReturn($items);
    $di = container();
    $di['em']->shouldReceive('contains')->with($order)->andReturn(true);
    $service->setDi($di);

    expect($service->generateForOrder($order))->toBe($invoice);
});

test('failed renewal generation replaces a closed manager before allowing callback retry', function (): void {
    $old = Mockery::mock(EntityManagerInterface::class);
    $new = Mockery::mock(EntityManagerInterface::class);
    $connection = Mockery::mock(Connection::class);
    $subscriptions = Mockery::mock(SubscriptionRepository::class);
    $subscriptions->shouldReceive('findOneBy')->once()->andThrow(new RuntimeException('invoice issuance failed'));
    $old->shouldReceive('getRepository')->with(Subscription::class)->andReturn($subscriptions);
    $old->shouldReceive('isOpen')->once()->andReturn(false);
    $old->shouldReceive('getConnection')->once()->andReturn($connection);
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('createEntityManager')->once()->with($connection)->andReturn($new);
    $di = container();
    $di['em'] = $old;
    $service->setDi($di);
    expect(fn () => $service->generateRenewalInvoiceForSubscriptionPayment('sub_failed', 1, 2, 82))
        ->toThrow(Box\Mod\Invoice\Exception\RetryableCallbackException::class, 'temporarily unavailable');
    expect($di['em'])->toBe($new);
});

test('refundInvoice books a custom line at the exact amount, tax-exempt', function (): void {
    $line = createEntity(InvoiceItem::class, ['type' => InvoiceItem::TYPE_ORDER, 'price' => 100.0, 'quantity' => 1, 'taxed' => true]);
    setEntityId($line, 11);

    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5, 'currency' => 'USD', 'taxrate' => '20']);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);
    setEntityId($invoiceModel, 10);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    // The taxed original totals 120; the note holds only the untaxed custom line.
    $serviceMock->shouldReceive('getTotalWithTax')->andReturnUsing(
        static fn (Invoice $inv): float => $inv->getCreditNoteForInvoiceId() === null ? 120.0 : -25.0
    );
    $serviceMock->shouldReceive('countIncome')->once();
    $serviceMock->shouldReceive('toApiArray')->andReturn(['id' => 11, 'total' => -25.0]);
    $serviceMock->shouldReceive('extendInvoiceHashLifetime')->once();

    $notes = [];
    $serviceMock->shouldReceive('addNote')
        ->times(3)
        ->andReturnUsing(function (Invoice $model, string $note) use (&$notes): bool {
            $notes[] = $note;

            return true;
        });

    $events = [];
    $eventDispatcher = new class($events) {
        public function __construct(private array &$events)
        {
        }

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_refund_logic', 'manual')
        ->andReturn('credit_note');
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_number_padding')
        ->andReturn(5);
    $systemService->shouldReceive('getCompany')
        ->andReturn([]);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_hash_lifetime_days', '90')
        ->andReturn(90);
    $systemService->shouldReceive('reserveNextNumericParamValue')
        ->once()
        ->with('invoice_cn_starting_number', 1)
        ->andReturn(7);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_cn_series', 'CN-')
        ->andReturn('CN-');
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_email_attach_pdf')
        ->andReturn(false);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')->once();

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->andReturn([$line]);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('lockAndGetStatus')->once()->with(10)->andReturn(Invoice::STATUS_PAID);
    $invoiceRepo->shouldReceive('findBy')->andReturn([]);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);

    $creditNote = null;
    $synthetic = null;
    $em->shouldReceive('persist')->atLeast()->once()->andReturnUsing(
        function (object $entity) use ($invoiceModel, &$creditNote, &$synthetic): void {
            if ($entity instanceof Invoice && $entity !== $invoiceModel) {
                $creditNote = $entity;
                setEntityId($entity, 101);
            }
            if ($entity instanceof InvoiceItem) {
                $synthetic = $entity;
            }
        }
    );
    $em->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService([
        'system' => $systemService,
        'email' => $emailService,
    ]));
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    $title = 'Partial chargeback R-1 of payment P-9.';
    $options = ['gateway_refund' => false, 'custom_line' => ['title' => $title, 'amount' => 25.0]];
    expect($serviceMock->refundInvoice($invoiceModel, 'PayPal chargeback R-1 of payment P-9.', null, $options))->toBe(101);

    expect($creditNote)->not->toBeNull();
    expect($creditNote->getCreditNoteForInvoiceId())->toBe(10);
    expect($creditNote->getSerie())->toBe('CN-');
    expect($creditNote->getStatus())->toBe(Invoice::STATUS_REFUNDED);

    expect($synthetic)->not->toBeNull();
    expect($synthetic->getType())->toBe(InvoiceItem::TYPE_CUSTOM);
    expect($synthetic->getTask())->toBe(InvoiceItem::TASK_VOID);
    expect($synthetic->getStatus())->toBe(InvoiceItem::STATUS_EXECUTED);
    expect($synthetic->getTitle())->toBe($title);
    expect($synthetic->getQuantity())->toBe(1);
    expect((float) $synthetic->getPrice())->toEqual(-25.0);
    expect($synthetic->getTaxed())->toBeFalse();
    expect($synthetic->getRefundedItemId())->toBeNull();
    expect($synthetic->getRelId())->toBeNull();
    expect($synthetic->getInvoice())->toBe($creditNote);

    expect((float) $invoiceModel->getRefund())->toEqual(25.0);
    expect($invoiceModel->getStatus())->toBe(Invoice::STATUS_PAID);
    expect($notes)->toContain('PayPal chargeback R-1 of payment P-9.')
        ->and($notes)->not->toContain('Offline refund: the amount was returned outside FOSSBilling; this credit note records it.');
    expect($events)->toHaveCount(2);
});

test('refundInvoice validates custom lines', function (): void {
    $line = createEntity(InvoiceItem::class, ['price' => 100.0, 'quantity' => 1, 'taxed' => false]);
    setEntityId($line, 11);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotalWithTax')->andReturn(100.0);
    $serviceMock->shouldReceive('countIncome')->never();

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_refund_logic', 'manual')
        ->andReturn('credit_note');
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_number_padding')
        ->andReturn(5);
    $systemService->shouldReceive('getCompany')
        ->andReturn([]);
    $systemService->shouldReceive('reserveNextNumericParamValue')
        ->andReturn(7);
    $systemService->shouldReceive('getParamValue')
        ->with('invoice_cn_series', 'CN-')
        ->andReturn('CN-');

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->andReturn([$line]);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('lockAndGetStatus')->andReturn(Invoice::STATUS_PAID);
    $invoiceRepo->shouldReceive('findBy')->andReturn([]);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $em->shouldNotReceive('persist');

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['system' => $systemService]));
    $di['event_dispatcher'] = new class {
        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            return $event;
        }
    };
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5]);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);
    setEntityId($invoiceModel, 10);

    $valid = ['title' => 'Partial chargeback R-1 of payment P-9.', 'amount' => 25.0];
    expect(fn () => $serviceMock->refundInvoice($invoiceModel, null, null, ['gateway_refund' => false, 'custom_line' => 'nope']))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Custom refund line is invalid');
    expect(fn () => $serviceMock->refundInvoice($invoiceModel, null, null, ['gateway_refund' => false, 'custom_line' => ['title' => '  ', 'amount' => 25.0]]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'needs a title');
    expect(fn () => $serviceMock->refundInvoice($invoiceModel, null, null, ['gateway_refund' => false, 'custom_line' => ['title' => 'X', 'amount' => 0]]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'greater than zero');
    expect(fn () => $serviceMock->refundInvoice($invoiceModel, null, null, ['gateway_refund' => false, 'custom_line' => ['title' => 'X', 'amount' => -5]]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'cannot be negative');
    expect(fn () => $serviceMock->refundInvoice($invoiceModel, null, [11 => 1], ['gateway_refund' => false, 'custom_line' => $valid]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'cannot be combined');

    $invoiceModel->setRefund(90.0);
    expect(fn () => $serviceMock->refundInvoice($invoiceModel, null, null, ['gateway_refund' => false, 'custom_line' => $valid]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'exceeds the remaining refundable amount');

    $invoiceModel->setRefund(100.0);
    expect(fn () => $serviceMock->refundInvoice($invoiceModel, null, null, ['gateway_refund' => false, 'custom_line' => $valid]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'No remaining refundable amount');
});

test('refundInvoice stamps a custom line into the gateway refund metadata', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotalWithTax')->andReturnUsing(
        static fn (Invoice $inv): float => $inv->getCreditNoteForInvoiceId() === null ? 100.0 : -25.0
    );
    $serviceMock->shouldReceive('countIncome')->once();
    $serviceMock->shouldReceive('addNote')->atLeast()->times(4);
    $serviceMock->shouldReceive('toApiArray')->andReturn(['id' => 7, 'total' => -25.0]);
    $serviceMock->shouldReceive('extendInvoiceHashLifetime')->once();

    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5]);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);
    $invoiceModel->setCurrency('USD');
    $invoiceModel->setTaxrate('0');
    setEntityId($invoiceModel, 19);

    $payGateway = createEntity(PayGateway::class, []);
    setEntityId($payGateway, 7);
    $invoiceModel->setGateway($payGateway);

    $line = createEntity(InvoiceItem::class, ['type' => InvoiceItem::TYPE_ORDER, 'price' => 100.0, 'quantity' => 1, 'taxed' => false]);
    setEntityId($line, 12);

    $stripeTx = createEntity(Transaction::class, []);
    $stripeTx->setGateway($payGateway);
    $stripeTx->setTxnId('pi_123');
    $stripeTx->setStatus(Transaction::STATUS_PROCESSED);

    $title = 'Partial chargeback R-1 of payment P-9.';
    $adapter = Mockery::mock('Payment_Adapter_Stripe');
    $adapter->shouldReceive('supportsRefunds')->andReturn(true);
    $adapter->shouldReceive('listRefundsForTransaction')->once()->andReturn([]);
    $adapter->shouldReceive('refundPayment')->once()
        ->with('pi_123', 25.0, Mockery::any(), Mockery::on(static fn (array $metadata): bool => ($metadata['lines'] ?? null) === 'custom:25.00:' . $title))
        ->andReturn('re_123');

    $payGatewayService = Mockery::mock(ServicePayGateway::class);
    $payGatewayService->shouldReceive('getPaymentAdapter')->once()->with($payGateway)->andReturn($adapter);

    $events = [];
    $eventDispatcher = new class($events) {
        public function __construct(private array &$events)
        {
        }

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_refund_logic', 'manual')->andReturn('credit_note');
    $systemService->shouldReceive('getParamValue')->with('invoice_number_padding')->andReturn(5);
    $systemService->shouldReceive('getCompany')->andReturn([]);
    $systemService->shouldReceive('getParamValue')->with('invoice_hash_lifetime_days', '90')->andReturn(90);
    $systemService->shouldReceive('reserveNextNumericParamValue')->once()->with('invoice_cn_starting_number', 1)->andReturn(13);
    $systemService->shouldReceive('getParamValue')->with('invoice_cn_series', 'CN-')->andReturn('CN-');
    $systemService->shouldReceive('getParamValue')->with('invoice_email_attach_pdf')->andReturn(false);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')->once();

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->andReturn([$line]);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('lockAndGetStatus')->once()->with(19)->andReturn(Invoice::STATUS_PAID);
    $invoiceRepo->shouldReceive('findBy')->andReturn([]);
    $txRepo = Mockery::mock(TransactionRepository::class);
    $txRepo->shouldReceive('findBy')->andReturnUsing(fn (array $criteria): array => ($criteria['type'] ?? null) === Payment_Transaction::TXTYPE_REFUND ? [] : [$stripeTx]);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($txRepo);

    $persisted = [];
    $em->shouldReceive('persist')->atLeast()->once()->andReturnUsing(function (object $entity) use (&$persisted): void {
        if ($entity instanceof Invoice && $entity->getId() === null) {
            setEntityId($entity, 7);
        }
        $persisted[] = $entity;
    });
    $em->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(function ($name, $sub = '') use ($systemService, $emailService, $payGatewayService) {
        if ($name === 'Invoice' && $sub === 'PayGateway') {
            return $payGatewayService;
        }

        return moduleService(['system' => $systemService, 'email' => $emailService])($name, (string) $sub);
    });
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    expect($serviceMock->refundInvoice($invoiceModel, null, null, ['custom_line' => ['title' => $title, 'amount' => 25.0]]))->toBe(7);
});

test('refundInvoice aborts before Stripe when the deposit credit cannot be reversed', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getReservedCredit')->byDefault()->andReturn(0.0);
    $serviceMock->shouldReceive('getTotal')->never();
    $serviceMock->shouldReceive('countIncome')->never();

    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5]);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);
    $invoiceModel->setCurrency('USD');
    $invoiceModel->setTaxrate('0');
    setEntityId($invoiceModel, 17);

    $payGateway = createEntity(PayGateway::class, []);
    setEntityId($payGateway, 7);
    $invoiceModel->setGateway($payGateway);

    $stripeTx = createEntity(Transaction::class, []);
    $stripeTx->setGateway($payGateway);
    $stripeTx->setTxnId('pi_123');
    $stripeTx->setStatus(Transaction::STATUS_PROCESSED);

    $adapter = Mockery::mock('Payment_Adapter_Stripe');
    $adapter->shouldReceive('supportsRefunds')->andReturn(true);
    $adapter->shouldReceive('listRefundsForTransaction')->never();
    $adapter->shouldNotReceive('refundPayment');

    $payGatewayService = Mockery::mock(ServicePayGateway::class);
    $payGatewayService->shouldReceive('getPaymentAdapter')->once()->andReturn($adapter);

    $clientModel = createEntity(Client::class, []);
    setEntityId($clientModel, 5);

    $balanceService = Mockery::mock(Box\Mod\Client\ServiceBalance::class);
    $balanceService->shouldReceive('getClientBalance')->once()->andReturn(5.0);
    $balanceService->shouldNotReceive('getClientBalanceForUpdate');

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->andReturn([createEntity(InvoiceItem::class, ['price' => 20.0, 'quantity' => 1, 'taxed' => false, 'type' => 'deposit'])]);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('findBy')->andReturn([]);
    $txRepo = Mockery::mock(TransactionRepository::class);
    $txRepo->shouldReceive('findBy')->once()->andReturn([$stripeTx]);
    $clientRepo = Mockery::mock(ClientRepository::class);
    $clientRepo->shouldReceive('find')->with(5)->andReturn($clientModel);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($txRepo);
    $em->shouldReceive('getRepository')->with(Client::class)->andReturn($clientRepo);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(function ($name, $sub = '') use ($payGatewayService, $balanceService) {
        if ($name === 'Invoice' && $sub === 'PayGateway') {
            return $payGatewayService;
        }
        if ($name === 'Client' && $sub === 'Balance') {
            return $balanceService;
        }

        return Mockery::mock()->shouldIgnoreMissing();
    });
    $di['event_dispatcher'] = Mockery::mock()->shouldIgnoreMissing();
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    expect(fn () => $serviceMock->refundInvoice($invoiceModel))->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'insufficient');
});

test('tryPayWithCredits refuses an invoice whose bank debit is clearing', function (): void {
    $invoice = createEntity(Invoice::class);
    $invoice->id = 10;
    $invoice->client_id = 20;
    $invoice->issued = 1;
    $invoice->status = Invoice::STATUS_UNPAID;

    $balanceService = Mockery::mock(Box\Mod\Client\ServiceBalance::class);
    $balanceService->shouldNotReceive('getClientBalanceForUpdate');

    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('fetchAllAssociative')->once()->andReturn([]);
    $connection->shouldReceive('isTransactionActive')->andReturnFalse();
    $connection->shouldReceive('getDatabasePlatform')->andReturn(new Doctrine\DBAL\Platforms\SQLitePlatform());
    $connection->shouldReceive('quoteSingleIdentifier')->with('transaction')->andReturn('"transaction"');
    $connection->shouldReceive('fetchAssociative')->once()->andReturn(['amount' => '10.00', 'currency' => 'USD', 'created_at' => '2026-01-01 10:00:00']);

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('isInvoiceTypeDeposit')->once()->with($invoice)->andReturn(false);
    $service->shouldNotReceive('getTotalWithTax');
    $service->shouldNotReceive('markAsPaid');

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository(['status' => Invoice::STATUS_UNPAID, 'issued' => true]));
    $em->shouldReceive('getConnection')->andReturn($connection);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (): object => $balanceService);
    $service->setDi($di);

    expect($service->tryPayWithCredits($invoice))->toBeFalse();
});

test('skips before due invoice reminder while a bank debit is clearing', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('isInvoiceReminderIntervalEnabled')->once()->andReturn(true);
    $serviceMock->shouldNotReceive('sendInvoiceReminder');

    $eventMock = new BeforeInvoiceIsDueEvent(1, 7, [7]);

    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('quoteSingleIdentifier')->with('transaction')->andReturn('"transaction"');
    $connection->shouldReceive('fetchAssociative')->once()->andReturn(['amount' => '10.00', 'currency' => 'USD', 'created_at' => '2026-01-01 10:00:00']);
    $connection->shouldNotReceive('executeStatement');

    $di = container();
    $di['em']->shouldReceive('getConnection')->andReturn($connection);

    $serviceMock->setDi($di);

    $serviceMock->onEventBeforeInvoiceIsDue($eventMock);
    expect(true)->toBeTrue();
});

test('unpaid invoices expose a payment still clearing', function (): void {
    $service = new Service();
    $invoiceModel = createEntity(Invoice::class);
    $invoiceModel->hash = 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4';
    $invoiceModel->status = Invoice::STATUS_UNPAID;

    $invoiceItemModel = createEntity(InvoiceItem::class, []);

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getCompany')->atLeast()->once();
    $systemService->shouldReceive('getParamValue')->atLeast()->once()->andReturn(5);

    $subscriptionServiceMock = Mockery::mock(ServiceSubscription::class);
    $subscriptionServiceMock->shouldReceive('getSubscriptionPeriod')->byDefault()->andReturn('1W');
    $invoiceItemServiceMock = Mockery::mock(ServiceInvoiceItem::class);

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->atLeast()->once()->andReturn([$invoiceItemModel]);

    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('quoteSingleIdentifier')->with('transaction')->andReturn('"transaction"');
    $connection->shouldReceive('fetchAssociative')->andReturn(['amount' => '25.00', 'currency' => 'EUR', 'created_at' => '2026-01-05 10:00:00']);
    $em->shouldReceive('getConnection')->andReturn($connection);

    $periodMock = Mockery::mock(FOSSBilling\Core\Period::class);
    $periodMock->shouldReceive('getUnit');
    $periodMock->shouldReceive('getQty');

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(function ($serviceName, $sub = '') use ($systemService, $subscriptionServiceMock, $invoiceItemServiceMock) {
        $service = null;
        if ($sub == 'InvoiceItem') {
            $service = $invoiceItemServiceMock;
        }
        if (is_string($serviceName) && strtolower($serviceName) === 'system') {
            $service = $systemService;
        }
        if ($sub === 'Subscription') {
            $service = $subscriptionServiceMock;
        }

        return $service;
    });
    $di['period'] = $di->protect(fn (): Mockery\MockInterface => $periodMock);

    $service->setDi($di);

    $result = $service->toApiArray($invoiceModel);
    expect($result['pending_payment'])->toBe(['amount' => '25.00', 'currency' => 'EUR', 'created_at' => '2026-01-05 10:00:00']);
});

test('processInvoice refuses a new payment while one is still clearing', function (): void {
    $service = new Service();
    $invoice = createEntity(Invoice::class, ['id' => 70, 'status' => Invoice::STATUS_UNPAID, 'client_id' => 20]);

    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('findByHash')->once()->with('abc123')->andReturn($invoice);

    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('quoteSingleIdentifier')->with('transaction')->andReturn('"transaction"');
    $connection->shouldReceive('fetchAssociative')->once()->andReturn(['amount' => '10.00', 'currency' => 'USD', 'created_at' => '2026-01-01 10:00:00']);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $em->shouldReceive('getConnection')->andReturn($connection);

    $di = container();
    $di['em'] = $em;
    $service->setDi($di);

    expect(fn () => $service->processInvoice(['hash' => 'abc123', 'gateway_id' => 5]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'still clearing');
});

test('dismissing a PayPal refund attempt and writing its audit note commit together', function (bool $failNote): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE invoice_gateway_refund_attempt (id VARCHAR(32) PRIMARY KEY, invoice_id INTEGER, state TEXT)');
    $id = str_repeat('a', 32);
    $db->insert('invoice_gateway_refund_attempt', ['id' => $id, 'invoice_id' => 15, 'state' => 'pending']);
    $invoice = createEntity(Invoice::class, ['id' => 15, 'status' => Invoice::STATUS_PAID]);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('wrapInTransaction')->once()->andReturnUsing(fn (callable $fn): mixed => $db->transactional(fn (): mixed => $fn()));
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn(invoiceLockingRepository(['status' => Invoice::STATUS_PAID]));
    $em->shouldReceive('refresh')->with($invoice);
    $em->shouldReceive('getConnection')->andReturn($db);
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('withInvoiceRefundLock')->once()->andReturnUsing(fn (Invoice $inv, callable $fn): Invoice => $fn());
    $note = $service->shouldReceive('addNote')->once()->with($invoice, Mockery::on(fn (string $note): bool => str_contains($note, 'Staff #7') && str_contains($note, $id)));
    if ($failNote) {
        $note->andThrow(new RuntimeException('audit failed'));
    } else {
        $note->andReturnTrue();
    }
    $di = container();
    $di['em'] = $em;
    $service->setDi($di);

    if ($failNote) {
        expect(fn () => $service->dismissGatewayRefundAttempt($invoice, $id, 7))->toThrow(RuntimeException::class, 'audit failed');
    } else {
        expect($service->dismissGatewayRefundAttempt($invoice, $id, 7))->toBeTrue();
    }
    expect($db->fetchOne('SELECT state FROM invoice_gateway_refund_attempt WHERE id = ?', [$id]))->toBe($failNote ? 'pending' : 'not_refunded');
})->with([false, true]);

test('reconciliation records the already returned refund and completes the attempt', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotal')->andReturn(20.0);
    $serviceMock->shouldReceive('getTax')->andReturn(0.0);
    $serviceMock->shouldReceive('countIncome')->once();
    $serviceMock->shouldReceive('addNote')->atLeast()->times(4);
    $serviceMock->shouldReceive('toApiArray')->andReturn(['id' => 3, 'total' => -20.0]);
    $serviceMock->shouldReceive('extendInvoiceHashLifetime')->once();

    $invoiceModel = createEntity(Invoice::class, ['clientId' => 5]);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);
    $invoiceModel->setCurrency('USD');
    $invoiceModel->setTaxrate('0');
    setEntityId($invoiceModel, 12);

    $payGateway = createEntity(PayGateway::class, []);
    setEntityId($payGateway, 7);
    $payGateway->setGateway('PayPalEmail');
    $invoiceModel->setGateway($payGateway);

    $stripeTx = createEntity(Transaction::class, []);
    $stripeTx->setGateway($payGateway);
    $stripeTx->setTxnId('CAPTURE-123');
    $stripeTx->setType('paypal_rest')->setTxnStatus('Completed')->setAmount('20.00');
    $stripeTx->setStatus(Transaction::STATUS_PROCESSED);

    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE invoice_gateway_refund_attempt (id VARCHAR(32) PRIMARY KEY, invoice_id INTEGER, fingerprint VARCHAR(64), state TEXT, created_at TEXT)');
    $attemptId = Box\Mod\Invoice\GatewayRefundAttempt::prepare($db, 12, hash('sha256', json_encode([7, 'CAPTURE-123', 20.0, 'USD', 'full'], JSON_THROW_ON_ERROR)), true);
    $serviceMock->shouldReceive('withInvoiceRefundLock')->once()->andReturnUsing(fn (Invoice $invoice, callable $callback): Invoice => $callback());

    $events = [];
    $eventDispatcher = new class($events) {
        public function __construct(private array &$events)
        {
        }

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_refund_logic', 'manual')->andReturn('credit_note');
    $systemService->shouldReceive('getParamValue')->with('invoice_number_padding')->andReturn(5);
    $systemService->shouldReceive('getCompany')->andReturn([]);
    $systemService->shouldReceive('getParamValue')->with('invoice_hash_lifetime_days', '90')->andReturn(90);
    $systemService->shouldReceive('reserveNextNumericParamValue')->once()->with('invoice_cn_starting_number', 1)->andReturn(8);
    $systemService->shouldReceive('getParamValue')->with('invoice_cn_series', 'CN-')->andReturn('CN-');
    $systemService->shouldReceive('getParamValue')->with('invoice_email_attach_pdf')->andReturn(false);

    $emailService = Mockery::mock(EmailService::class);
    $emailService->shouldReceive('sendTemplate')->once();

    [$em, $invoiceItemRepo] = invoiceItemEmAndRepo();
    $invoiceItemRepo->shouldReceive('findByInvoiceId')->andReturn([createEntity(InvoiceItem::class, ['price' => 20.0, 'quantity' => 1, 'taxed' => false])]);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('lockAndGetStatus')->once()->with(12)->andReturn(Invoice::STATUS_PAID);
    $invoiceRepo->shouldReceive('findBy')->andReturn([]);
    $txRepo = Mockery::mock(TransactionRepository::class);
    $txRepo->shouldReceive('findBy')->once()->andReturnUsing(fn (array $criteria): array => ($criteria['type'] ?? null) === Payment_Transaction::TXTYPE_REFUND ? [] : [$stripeTx]);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $txRepo->shouldReceive('findOneBy')->once()->andReturn(null);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($txRepo);
    $em->shouldReceive('getConnection')->andReturn($db);

    $persisted = [];
    $em->shouldReceive('persist')->atLeast()->once()->andReturnUsing(function (object $entity) use (&$persisted): void {
        if ($entity instanceof Invoice && $entity->getId() === null) {
            setEntityId($entity, 3);
        }
        $persisted[] = $entity;
    });
    $em->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn ($name, $sub = '') => moduleService(['system' => $systemService, 'email' => $emailService])($name, (string) $sub));
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $serviceMock->setDi($di);
    expect($serviceMock->reconcileGatewayRefund($invoiceModel, $attemptId, 're_123', null, 7))->toBe(3);
    expect($db->fetchOne('SELECT state FROM invoice_gateway_refund_attempt WHERE id = ?', [$attemptId]))->toBe('completed');

    $refundRows = array_values(array_filter($persisted, fn ($e): bool => $e instanceof Transaction && $e->getType() === Payment_Transaction::TXTYPE_REFUND));
    expect($refundRows)->toHaveCount(1)
        ->and($refundRows[0]->getTxnId())->toBe('re_123')
        ->and($refundRows[0]->getStatus())->toBe(Transaction::STATUS_PROCESSED);
});

test('reconciliation rejects different refund lines before recording money', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE invoice_gateway_refund_attempt (id VARCHAR(32) PRIMARY KEY, invoice_id INTEGER, fingerprint VARCHAR(64), state TEXT, created_at TEXT)');
    $attempt = Box\Mod\Invoice\GatewayRefundAttempt::prepare($db, 12, hash('sha256', 'different selection'), true);
    $invoice = createEntity(Invoice::class, ['id' => 12, 'client_id' => 5, 'status' => Invoice::STATUS_PAID, 'currency' => 'USD', 'taxrate' => '0']);
    $gateway = createEntity(PayGateway::class, ['id' => 7]);
    $invoice->setGateway($gateway);
    $payment = createEntity(Transaction::class, ['id' => 5]);
    $gateway->setGateway('PayPalEmail');
    $payment->setGateway($gateway)->setTxnId('PAY-1')->setStatus(Transaction::STATUS_PROCESSED)->setTxnStatus('Completed')->setType('paypal_rest')->setAmount('20.00');
    [$em, $itemRepo] = invoiceItemEmAndRepo();
    $em->shouldReceive('getConnection')->andReturn($db);
    $itemRepo->shouldReceive('findByInvoiceId')->with(12)->andReturn([createEntity(InvoiceItem::class, ['id' => 4, 'price' => 20, 'quantity' => 1, 'taxed' => false])]);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('findBy')->andReturn([]);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $txRepo = Mockery::mock(TransactionRepository::class);
    $txRepo->shouldReceive('findBy')->once()->andReturn([$payment]);
    $txRepo->shouldNotReceive('findOneBy');
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($txRepo);
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('withInvoiceRefundLock')->once()->andReturnUsing(fn (Invoice $inv, callable $fn): Invoice => $fn());
    $service->shouldNotReceive('countIncome');
    $di = container();
    $di['em'] = $em;
    $service->setDi($di);

    expect(fn () => $service->reconcileGatewayRefund($invoice, $attempt, 'REF-1', null, 7))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'do not match');
    expect($db->fetchOne('SELECT state FROM invoice_gateway_refund_attempt WHERE id = ?', [$attempt]))->toBe('pending');
});

test('refund lookup finds completed PayPal payments but skips notifications and other gateways', function (string $gatewayCode, string $paymentType): void {
    $invoice = createEntity(Invoice::class, ['id' => 12]);
    $gateway = createEntity(PayGateway::class, ['id' => 7]);
    $gateway->setGateway($gatewayCode);
    $invoice->setGateway($gateway);
    $otherGateway = createEntity(PayGateway::class, ['id' => 8]);
    $otherGateway->setGateway('Stripe');
    $other = createEntity(Transaction::class);
    $other->setGateway($otherGateway)->setTxnId('pi_other')->setStatus(Transaction::STATUS_PROCESSED);
    $notification = createEntity(Transaction::class);
    $notification->setGateway($gateway)->setTxnId('NOTIFY-1')->setType('paypal_ipn')->setTxnStatus('Completed')->setAmount('20')->setStatus(Transaction::STATUS_PROCESSED);
    $payment = createEntity(Transaction::class);
    $payment->setGateway($gateway)->setTxnId('PAY-1')->setType($paymentType)->setTxnStatus('Completed')->setAmount('20')->setStatus(Transaction::STATUS_PROCESSED);
    $repo = Mockery::mock(TransactionRepository::class);
    $repo->shouldReceive('findBy')->once()->andReturn([$other, $notification, $payment]);
    $di = container();
    $di['em']->shouldReceive('getRepository')->with(Transaction::class)->andReturn($repo);
    $service = new Service();
    $service->setDi($di);

    expect((new ReflectionMethod(Service::class, 'findRefundablePaymentTransaction'))->invoke($service, $invoice))->toBe($payment);
})->with([
    ['PayPalEmail', 'paypal_rest'],
    ['PayPalEmail', 'web_accept'],
    ['PayPalAutoPay', 'paypal_nvp'],
]);

test('ordinary checkout respects durable charge attempts until reconciliation', function (string $state, ?string $paymentId, int $attemptInvoice): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $schema = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($db);
    (new Doctrine\ORM\Tools\SchemaTool($schema))->createSchema([$schema->getClassMetadata(Box\Mod\Invoice\Entity\GatewayChargeAttempt::class)]);
    $db->executeStatement('CREATE TABLE "transaction" (id INTEGER PRIMARY KEY, invoice_id INTEGER, status TEXT, txn_status TEXT, amount TEXT, currency TEXT, created_at TEXT)');
    $db->executeStatement('CREATE TABLE invoice_item (invoice_id INTEGER, type TEXT, rel_id INTEGER, order_id INTEGER)');
    $attempt = Box\Mod\Invoice\GatewayChargeAttempts::begin($db, $attemptInvoice, 7);
    if ($paymentId !== null) {
        Box\Mod\Invoice\GatewayChargeAttempts::recordPayment($db, $attempt, $paymentId);
    }
    if ($state !== 'pending') {
        Box\Mod\Invoice\GatewayChargeAttempts::resolve($db, $attempt, $state);
    }
    $before = $db->fetchAssociative('SELECT * FROM invoice_gateway_charge_attempt WHERE id = ?', [$attempt]);
    $invoice = createEntity(Invoice::class, ['id' => 70, 'status' => Invoice::STATUS_UNPAID, 'client_id' => 20]);
    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('findByHash')->with('checkout-hash')->andReturn($invoice);
    $gateway = createEntity(PayGateway::class, ['id' => 5, 'enabled' => true]);
    $gatewayRepo = Mockery::mock(PayGatewayRepository::class);
    $gatewayRepo->shouldReceive('find')->once()->with(5)->andReturn($gateway);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($db);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
    $em->shouldReceive('getRepository')->with(PayGateway::class)->andReturn($gatewayRepo);
    $adapter = new class {
        public int $calls = 0;

        public function getConfig(): array
        {
            return [];
        }

        public function getHtml(mixed $api, int $invoiceId, bool $subscribe): string
        {
            ++$this->calls;

            return 'checkout generated';
        }
    };
    $subscription = Mockery::mock(ServiceSubscription::class);
    $subscription->shouldReceive('isSubscribable')->once()->with(70)->andReturnFalse();
    $gatewayService = Mockery::mock(ServicePayGateway::class);
    $gatewayService->shouldReceive('canPerformSinglePayment')->once()->with($gateway)->andReturnTrue();
    $gatewayService->shouldReceive('getPaymentAdapter')->once()->andReturn($adapter);
    $fees = Mockery::mock(Box\Mod\Invoice\ServiceGatewayFees::class);
    $fees->shouldReceive('apply')->once()->with($invoice, $gateway);
    $requested = [];
    $di = container();
    $di['em'] = $em;
    $di['api_system'] = new stdClass();
    $di['mod_service'] = $di->protect(function (string $module, string $sub) use ($subscription, $gatewayService, $fees, &$requested): object {
        $requested[] = $sub;

        return match ($sub) {
            'Subscription' => $subscription,
            'PayGateway' => $gatewayService,
            'GatewayFees' => $fees,
        };
    });
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getAmountPaid')->once()->with($invoice)->andReturn(0.0);
    $service->setDi($di);
    $data = ['hash' => 'checkout-hash', 'gateway_id' => 5];

    try {
        if ($state === 'pending' && $attemptInvoice === 70) {
            expect(fn () => $service->processInvoice($data))
                ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'needs reconciliation');
            expect($requested)->toBeEmpty()->and($adapter->calls)->toBe(0)
                ->and((int) $db->fetchOne('SELECT COUNT(*) FROM "transaction"'))->toBe(0)
                ->and($db->fetchAssociative('SELECT * FROM invoice_gateway_charge_attempt WHERE id = ?', [$attempt]))->toBe($before);
            Box\Mod\Invoice\GatewayChargeAttempts::resolve($db, $attempt, 'failed');
        }
        expect($service->processInvoice($data)['result'])->toBe('checkout generated')
            ->and($adapter->calls)->toBe(1)
            ->and((int) $db->fetchOne('SELECT COUNT(*) FROM invoice_gateway_charge_attempt'))->toBe(1);
    } finally {
        $db->close();
    }
})->with([
    'unknown provider outcome without a transaction' => ['pending', null, 70],
    'known provider reference awaiting settlement' => ['pending', 'provider-reference', 70],
    'definitively failed attempt' => ['failed', null, 70],
    'reconciled settled attempt' => ['settled', 'provider-reference', 70],
    'another invoice awaiting reconciliation' => ['pending', null, 71],
]);

test('guarded draft cleanup keeps a payment arriving before the invoice lock is acquired', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 55, 'status' => Invoice::STATUS_UNPAID]);
    $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $connection->executeStatement('CREATE TABLE client_order (id INTEGER PRIMARY KEY, unpaid_invoice_id INTEGER)');
    $connection->executeStatement('CREATE TABLE "transaction" (id INTEGER PRIMARY KEY, invoice_id INTEGER, status TEXT, txn_status TEXT, amount TEXT, currency TEXT, created_at TEXT)');
    $connection->insert('client_order', ['id' => 7, 'unpaid_invoice_id' => 55]);

    [$em] = invoiceItemEmAndRepo();
    $em->shouldReceive('getConnection')->andReturn($connection);
    $em->shouldReceive('refresh')->once()->with($invoice, Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE)->andReturnUsing(static function () use ($connection): void {
        $connection->executeStatement("INSERT INTO \"transaction\" VALUES (1, 55, 'processing', 'processing', '10.00', 'USD', '2026-01-01')");
    });
    $em->shouldNotReceive('remove', 'flush');
    $di = container();
    $di['em'] = $em;
    $service = new Service();
    $service->setDi($di);

    expect($service->rmInvoice($invoice, false, false, true))->toBeFalse()
        ->and($connection->fetchOne('SELECT unpaid_invoice_id FROM client_order WHERE id = 7'))->toBe(55)
        ->and(Box\Mod\Invoice\PendingPayments::forInvoice($connection, 55))->not->toBeNull();
});
