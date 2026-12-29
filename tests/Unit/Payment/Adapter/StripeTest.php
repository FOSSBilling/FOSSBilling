<?php

declare(strict_types=1);

use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Invoice\Entity\PayGateway;
use Box\Mod\Invoice\Entity\PayGatewayCustomer;
use Box\Mod\Invoice\Entity\PayGatewayProduct;
use Box\Mod\Invoice\Entity\Transaction;
use Box\Mod\Invoice\Repository\PayGatewayCustomerRepository;
use Box\Mod\Invoice\Repository\PayGatewayProductRepository;
use Box\Mod\Invoice\Repository\TransactionRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Stripe\StripeClient;

use function Tests\Helpers\container;
use function Tests\Helpers\createEntity;
use function Tests\Helpers\moduleService;
use function Tests\Helpers\setEntityId;

const TEST_WEBHOOK_SECRET = 'whsec_test_dummy';

beforeEach(function (): void {
    $this->adapter = new Payment_Adapter_Stripe([
        'test_mode' => true,
        'test_api_key' => 'sk_test_dummy',
        'test_pub_key' => 'pk_test_dummy',
        'test_webhook_secret' => TEST_WEBHOOK_SECRET,
        'gateway_id' => 1,
        'notify_url' => 'https://billing.example/ipn.php?gateway_id=1',
    ]);

    // cacheGatewayCustomer()/cacheGatewayProduct() open their own isolated
    // EntityManager rather than using $di['em'] - default that to a no-op
    // stub so tests don't hit a real database; tests that care about the
    // cache write override this.
    setPrivateProperty($this->adapter, 'entityManagerFactory', fn (): object => noOpEntityManagerMock());
});

function noOpEntityManagerMock(): Mockery\MockInterface
{
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getReference')->byDefault()->andReturnUsing(
        static fn (string $class, mixed $id): object => createEntity($class, ['id' => $id])
    );
    $em->shouldReceive('persist')->byDefault();
    $em->shouldReceive('flush')->byDefault();
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('isOpen')->byDefault()->andReturn(true);

    return $em;
}

/**
 * A Doctrine\DBAL\Exception\UniqueConstraintViolationException wrapping a minimal fake driver
 * exception - enough to construct without a real database error.
 */
function uniqueConstraintViolationException(): UniqueConstraintViolationException
{
    $driverException = new class extends Exception implements Doctrine\DBAL\Driver\Exception {
        public function getSQLState(): ?string
        {
            return '23000';
        }
    };

    return new UniqueConstraintViolationException($driverException, null);
}

test('cancels a Stripe subscription', function (): void {
    $subscriptionsMock = Mockery::mock();
    $subscriptionsMock->shouldReceive('retrieve')
        ->once()
        ->with('sub_123', [])
        ->andReturn((object) ['status' => 'active']);
    $subscriptionsMock->shouldReceive('cancel')
        ->once()
        ->with('sub_123', []);

    $stripeMock = Mockery::mock(StripeClient::class);
    $stripeMockV1 = Mockery::mock();
    $stripeMock->v1 = $stripeMockV1;
    $stripeMockV1->subscriptions = $subscriptionsMock;
    setPrivateProperty($this->adapter, 'stripe', $stripeMock);

    $this->adapter->cancelSubscription('sub_123');
});

test('does not cancel an already canceled Stripe subscription again', function (): void {
    $subscriptionsMock = Mockery::mock();
    $subscriptionsMock->shouldReceive('retrieve')
        ->once()
        ->with('sub_123', [])
        ->andReturn((object) ['status' => Stripe\Subscription::STATUS_CANCELED]);
    $subscriptionsMock->shouldReceive('cancel')->never();

    $stripeMock = Mockery::mock(StripeClient::class);
    $stripeMockV1 = Mockery::mock();
    $stripeMock->v1 = $stripeMockV1;
    $stripeMockV1->subscriptions = $subscriptionsMock;
    setPrivateProperty($this->adapter, 'stripe', $stripeMock);

    $this->adapter->cancelSubscription('sub_123');
});

test('schedules a Stripe subscription cancellation at period end', function (): void {
    $subscriptionsMock = Mockery::mock();
    $subscriptionsMock->shouldReceive('retrieve')
        ->once()
        ->with('sub_123', [])
        ->andReturn((object) ['status' => 'active', 'cancel_at_period_end' => false]);
    $subscriptionsMock->shouldReceive('update')
        ->once()
        ->with('sub_123', ['cancel_at_period_end' => true]);

    $stripeMock = Mockery::mock(StripeClient::class);
    $stripeMockV1 = Mockery::mock();
    $stripeMock->v1 = $stripeMockV1;
    $stripeMockV1->subscriptions = $subscriptionsMock;
    setPrivateProperty($this->adapter, 'stripe', $stripeMock);

    $this->adapter->cancelSubscriptionAtPeriodEnd('sub_123');
});

test('does not reschedule a Stripe subscription already ending at period end', function (): void {
    $subscriptionsMock = Mockery::mock();
    $subscriptionsMock->shouldReceive('retrieve')
        ->once()
        ->with('sub_123', [])
        ->andReturn((object) ['status' => 'active', 'cancel_at_period_end' => true]);
    $subscriptionsMock->shouldReceive('update')->never();

    $stripeMock = Mockery::mock(StripeClient::class);
    $stripeMockV1 = Mockery::mock();
    $stripeMock->v1 = $stripeMockV1;
    $stripeMockV1->subscriptions = $subscriptionsMock;
    setPrivateProperty($this->adapter, 'stripe', $stripeMock);

    $this->adapter->cancelSubscriptionAtPeriodEnd('sub_123');
});

function setPrivateProperty(object $obj, string $property, mixed $value): void
{
    $reflection = new ReflectionClass($obj);
    $prop = $reflection->getProperty($property);
    $prop->setValue($obj, $value);
}

function expectStripeObjectLock(Mockery\MockInterface $dbalMock, string $objectId, int $gatewayId): void
{
    $lockName = 'fb:stripe:' . substr(hash('sha256', $gatewayId . ':' . $objectId), 0, 54);
    $dbalMock->shouldReceive('getDatabasePlatform')
        ->andReturn(Mockery::mock(Doctrine\DBAL\Platforms\MySQLPlatform::class));
    $dbalMock->shouldReceive('fetchOne')
        ->once()
        ->with('SELECT GET_LOCK(:name, :timeout)', ['name' => $lockName, 'timeout' => 10])
        ->andReturn(1);
    $dbalMock->shouldReceive('executeStatement')
        ->once()
        ->with('SELECT RELEASE_LOCK(:name)', ['name' => $lockName])
        ->andReturn(1);
}

function signStripeWebhookPayload(string $payload, string $secret = TEST_WEBHOOK_SECRET): string
{
    $timestamp = time();
    $signature = hash_hmac('sha256', "{$timestamp}.{$payload}", $secret);

    return "t={$timestamp},v1={$signature}";
}

function invokePrivateMethod(object $obj, string $method, array $args = []): mixed
{
    $reflection = new ReflectionClass($obj);
    $methodObj = $reflection->getMethod($method);

    return $methodObj->invokeArgs($obj, $args);
}

function buildTransaction(): Transaction
{
    return createEntity(Transaction::class);
}

/**
 * @return array{em: Mockery\MockInterface, txRepo: Mockery\MockInterface, subRepo: Mockery\MockInterface, invoiceRepo: Mockery\MockInterface}
 */
function buildEntityManagerMocks(): array
{
    $txRepo = Mockery::mock(TransactionRepository::class);
    $subRepo = Mockery::mock(Box\Mod\Invoice\Repository\SubscriptionRepository::class);
    $invoiceRepo = Mockery::mock(Box\Mod\Invoice\Repository\InvoiceRepository::class);

    $txRepo->shouldReceive('find')->byDefault()->andReturn(null);
    $txRepo->shouldReceive('findOneBy')->byDefault()->andReturn(null);
    $txRepo->shouldReceive('findActiveByTxnIdAndGatewayId')->byDefault()->andReturn(null);
    $txRepo->shouldReceive('findClearingByTxnId')->byDefault()->andReturn(null);
    $txRepo->shouldReceive('findProcessingOrProcessedByTxnId')->byDefault()->andReturn(null);

    $subRepo->shouldReceive('find')->byDefault()->andReturn(null);
    $subRepo->shouldReceive('findOneBy')->byDefault()->andReturn(null);
    $subRepo->shouldReceive('findOneBySid')->byDefault()->andReturn(null);

    $invoiceRepo->shouldReceive('find')->byDefault()->andReturn(null);
    $invoiceRepo->shouldReceive('findByHash')->byDefault()->andReturn(null);
    $invoiceRepo->shouldReceive('lockAndGetStatus')->byDefault()->andReturn(Invoice::STATUS_UNPAID);

    $clientRepo = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
    $clientRepo->shouldReceive('find')->byDefault()->andReturnUsing(fn (int $id) => createEntity(Box\Mod\Client\Entity\Client::class, ['id' => $id, 'currency' => 'USD']));
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT client_id, gateway_transaction_id/'), Mockery::any())->byDefault()->andReturn(false);
    $connection->shouldReceive('fetchAllAssociative')->byDefault()->andReturn([]);
    $connection->shouldReceive('fetchAssociative')->byDefault()->andReturn(false);
    $connection->shouldReceive('fetchOne')->byDefault()->andReturn(null);
    $connection->shouldReceive('executeStatement')->byDefault()->andReturn(1);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->byDefault()->andReturnUsing(static fn (string $class): object => match ($class) {
        Transaction::class => $txRepo,
        Box\Mod\Invoice\Entity\Subscription::class => $subRepo,
        Invoice::class => $invoiceRepo,
        Box\Mod\Client\Entity\Client::class => $clientRepo,
        default => Mockery::mock(Doctrine\ORM\EntityRepository::class)->shouldIgnoreMissing(),
    });
    $em->shouldReceive('getConnection')->byDefault()->andReturn($connection);
    $em->shouldReceive('flush')->byDefault();
    $em->shouldReceive('refresh')->byDefault();
    $em->shouldReceive('persist')->byDefault();
    $em->shouldReceive('remove')->byDefault();
    $em->shouldReceive('wrapInTransaction')->byDefault()->andReturnUsing(static fn (callable $callback) => $callback());

    return ['em' => $em, 'txRepo' => $txRepo, 'subRepo' => $subRepo, 'invoiceRepo' => $invoiceRepo, 'connection' => $connection];
}

describe('getStripeRecurringParams', function (): void {
    test('carries the period quantity through as interval_count', function (): void {
        $result = invokePrivateMethod($this->adapter, 'getStripeRecurringParams', ['3M']);

        expect($result)->toBe(['interval' => 'month', 'interval_count' => 3]);
    });

    test('maps a yearly period to interval_count 1', function (): void {
        $result = invokePrivateMethod($this->adapter, 'getStripeRecurringParams', ['1Y']);

        expect($result)->toBe(['interval' => 'year', 'interval_count' => 1]);
    });

    test('maps a biennial period to a 2-year interval_count', function (): void {
        $result = invokePrivateMethod($this->adapter, 'getStripeRecurringParams', ['2Y']);

        expect($result)->toBe(['interval' => 'year', 'interval_count' => 2]);
    });

    test('maps a custom day-based period', function (): void {
        $result = invokePrivateMethod($this->adapter, 'getStripeRecurringParams', ['45D']);

        expect($result)->toBe(['interval' => 'day', 'interval_count' => 45]);
    });

    test('rejects a period whose interval_count exceeds Stripe\'s 3-year cap', function (): void {
        // Billing periods allow up to 5Y, but Stripe's own recurring interval_count cap for
        // "year" is 3, so this must fail loudly instead of silently mis-billing.
        expect(fn (): mixed => invokePrivateMethod($this->adapter, 'getStripeRecurringParams', ['5Y']))
            ->toThrow(Payment_Exception::class);
    });
});

describe('isStripeWebhook', function (): void {
    test('identifies customer.subscription.created webhook', function (): void {
        $data = ['http_raw_post_data' => json_encode(['type' => 'customer.subscription.created'])];

        $result = invokePrivateMethod($this->adapter, 'isStripeWebhook', [$data]);

        expect($result)->toBeTrue();
    });

    test('identifies invoice.paid webhook', function (): void {
        $data = ['http_raw_post_data' => json_encode(['type' => 'invoice.paid'])];

        $result = invokePrivateMethod($this->adapter, 'isStripeWebhook', [$data]);

        expect($result)->toBeTrue();
    });

    test('identifies invoice.payment_succeeded webhook', function (): void {
        $data = ['http_raw_post_data' => json_encode(['type' => 'invoice.payment_succeeded'])];

        $result = invokePrivateMethod($this->adapter, 'isStripeWebhook', [$data]);

        expect($result)->toBeTrue();
    });

    test('identifies invoice_payment.paid webhook (API 2026-06-24+)', function (): void {
        $data = ['http_raw_post_data' => json_encode(['type' => 'invoice_payment.paid'])];

        $result = invokePrivateMethod($this->adapter, 'isStripeWebhook', [$data]);

        expect($result)->toBeTrue();
    });

    test('identifies invoice_payment.failed webhook (API 2026-06-24+)', function (): void {
        $data = ['http_raw_post_data' => json_encode(['type' => 'invoice_payment.failed'])];

        $result = invokePrivateMethod($this->adapter, 'isStripeWebhook', [$data]);

        expect($result)->toBeTrue();
    });

    test('identifies all Stripe webhook events for dispatch', function (): void {
        $data = ['http_raw_post_data' => json_encode(['type' => 'payment_intent.created'])];

        $result = invokePrivateMethod($this->adapter, 'isStripeWebhook', [$data]);

        // All JSON payloads with a type field are recognized as webhooks.
        // Unhandled types are deleted in processWebhookEvent to prevent noise.
        expect($result)->toBeTrue();
    });

    test('identifies payment_intent.succeeded webhook', function (): void {
        $data = ['http_raw_post_data' => json_encode(['type' => 'payment_intent.succeeded'])];

        $result = invokePrivateMethod($this->adapter, 'isStripeWebhook', [$data]);

        expect($result)->toBeTrue();
    });

    test('identifies setup_intent.succeeded webhook', function (): void {
        $data = ['http_raw_post_data' => json_encode(['type' => 'setup_intent.succeeded'])];

        $result = invokePrivateMethod($this->adapter, 'isStripeWebhook', [$data]);

        expect($result)->toBeTrue();
    });

    test('returns false for empty raw post data', function (): void {
        $result = invokePrivateMethod($this->adapter, 'isStripeWebhook', [['http_raw_post_data' => null]]);

        expect($result)->toBeFalse();
    });
});

describe('handleSubscriptionCreated', function (): void {
    test('creates subscription via createOrUpdateSubscription helper', function (): void {
        $tx = buildTransaction();
        $gatewayId = 1;

        $stripeSubscription = new stdClass();
        $stripeSubscription->id = 'sub_123';
        $stripeSubscription->currency = 'usd';
        $stripeSubscription->metadata = (object) [
            'invoice_id' => '5',
            'client_id' => '10',
        ];

        $event = new stdClass();
        $event->data = (object) ['object' => $stripeSubscription];

        $invoiceModel = createEntity(Invoice::class);

        $invoiceModel->id = 5;
        $invoiceModel->client_id = 10;
        $invoiceModel->currency = 'USD';

        $capturedSubscriptionData = null;

        $apiAdmin = Mockery::mock();
        $apiAdmin->shouldReceive('invoice_subscription_create')
            ->once()
            ->withArgs(function ($data) use (&$capturedSubscriptionData): bool {
                $capturedSubscriptionData = $data;

                return true;
            })
            ->andReturn(1);

        $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
        $connection->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT client_id, gateway_transaction_id/'), Mockery::any())->byDefault()->andReturn(false);
        $connection->shouldReceive('fetchAllAssociative')->andReturn([['title' => 'Test Product']]);

        $invoiceService = Mockery::mock();
        $invoiceService->shouldReceive('getTotalWithTax')->andReturn(10.00);

        $subscriptionService = Mockery::mock();
        $subscriptionService->shouldReceive('getSubscriptionPeriod')->andReturn('1M');

        ['em' => $em, 'subRepo' => $subRepo, 'invoiceRepo' => $invoiceRepo] = buildEntityManagerMocks();
        $em->shouldReceive('getConnection')->andReturn($connection);
        $invoiceRepo->shouldReceive('find')->with(5)->andReturn($invoiceModel);
        $subRepo->shouldReceive('findOneBy')
            ->once()
            ->with(['sid' => 'sub_123'])
            ->andReturn(null);

        $di = container();
        $di['em'] = $em;
        $di['mod_service'] = $di->protect(function ($name, $sub = '') use ($invoiceService, $subscriptionService) {
            if ($name === 'Invoice' && $sub === 'Subscription') {
                return $subscriptionService;
            }
            if ($name === 'Invoice') {
                return $invoiceService;
            }

            return Mockery::mock();
        });

        $this->adapter->setDi($di);

        $result = invokePrivateMethod($this->adapter, 'handleSubscriptionCreated', [
            $apiAdmin,
            $tx,
            $event,
            $gatewayId,
        ]);

        expect($result)->toBeFalse()
            ->and($capturedSubscriptionData)->not->toBeNull()
            ->and($capturedSubscriptionData['currency'])->toBe('USD')
            ->and($capturedSubscriptionData['sid'])->toBe('sub_123')
            ->and($tx->getInvoice()?->getId())->toBe(5);
    });

    test('returns false when metadata is missing', function (): void {
        $tx = buildTransaction();

        $stripeSubscription = new stdClass();
        $stripeSubscription->id = 'sub_no_meta';
        $stripeSubscription->metadata = new stdClass();

        $event = new stdClass();
        $event->data = (object) ['object' => $stripeSubscription];

        $di = container();
        $this->adapter->setDi($di);

        $result = invokePrivateMethod($this->adapter, 'handleSubscriptionCreated', [
            Mockery::mock(),
            $tx,
            $event,
            1,
        ]);

        expect($result)->toBeFalse();
    });

    test('skips creation when metadata is missing', function (): void {
        $tx = buildTransaction();

        $stripeSubscription = new stdClass();
        $stripeSubscription->id = 'sub_789';
        $stripeSubscription->metadata = (object) [];

        $event = new stdClass();
        $event->data = (object) ['object' => $stripeSubscription];

        $apiAdmin = Mockery::mock();
        $apiAdmin->shouldNotReceive('invoice_subscription_create');

        $this->adapter->setDi(container());

        invokePrivateMethod($this->adapter, 'handleSubscriptionCreated', [
            $apiAdmin,
            $tx,
            $event,
            1,
        ]);

        // Asserting no exception and no API call is sufficient
        expect(true)->toBeTrue();
    });
});

test('syncs subscription webhook status through the internal service path', function (): void {
    $stripeSubscription = (object) [
        'id' => 'sub_123',
        'status' => 'canceled',
    ];
    $event = (object) ['data' => (object) ['object' => $stripeSubscription]];

    $subscriptions = Mockery::mock();
    $subscriptions->shouldReceive('retrieve')->once()->with('sub_123', [])->andReturn($stripeSubscription);
    $stripe = Mockery::mock(StripeClient::class);
    $stripeV1 = Mockery::mock();
    $stripe->v1 = $stripeV1;
    $stripeV1->subscriptions = $subscriptions;
    setPrivateProperty($this->adapter, 'stripe', $stripe);

    $apiAdmin = Mockery::mock();
    $apiAdmin->shouldNotReceive('invoice_subscription_update');

    $subscriptionService = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
    $subscriptionService->shouldReceive('findIdBySid')->once()->with('sub_123', 1)->andReturn(42);
    $subscriptionService->shouldReceive('updateStatusForGatewayLink')
        ->once()
        ->with(42, 'sub_123', 1, 'canceled');

    $di = container();
    $di['mod_service'] = $di->protect(fn () => $subscriptionService);
    $this->adapter->setDi($di);

    expect(invokePrivateMethod($this->adapter, 'handleSubscriptionUpdated', [
        $apiAdmin,
        buildTransaction(),
        $event,
    ]))->toBeFalse();
});

test('syncs end-of-period cancellation state from Stripe', function (): void {
    $event = (object) ['data' => (object) ['object' => (object) [
        'id' => 'sub_123',
        'status' => 'active',
        'cancel_at_period_end' => true,
    ]]];

    $subscriptions = Mockery::mock();
    $subscriptions->shouldReceive('retrieve')->once()->with('sub_123', [])->andReturn($event->data->object);
    $stripe = Mockery::mock(StripeClient::class);
    $stripeV1 = Mockery::mock();
    $stripe->v1 = $stripeV1;
    $stripeV1->subscriptions = $subscriptions;
    setPrivateProperty($this->adapter, 'stripe', $stripe);

    $apiAdmin = Mockery::mock();

    $subscriptionService = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
    $subscriptionService->shouldReceive('findIdBySid')->once()->with('sub_123', 1)->andReturn(42);
    $subscriptionService->shouldReceive('updateStatusForGatewayLink')
        ->once()
        ->with(42, 'sub_123', 1, Box\Mod\Invoice\ServiceSubscription::STATUS_PENDING_CANCELLATION);

    $di = container();
    $di['mod_service'] = $di->protect(fn () => $subscriptionService);
    $this->adapter->setDi($di);

    expect(invokePrivateMethod($this->adapter, 'handleSubscriptionUpdated', [
        $apiAdmin,
        buildTransaction(),
        $event,
    ]))->toBeFalse();
});

test('finalizes local cancellation when Stripe deletes a subscription', function (): void {
    $event = (object) ['data' => (object) ['object' => (object) ['id' => 'sub_123']]];

    $apiAdmin = Mockery::mock();
    $apiAdmin->shouldNotReceive('invoice_subscription_get');

    $subscriptionService = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
    $subscriptionService->shouldReceive('findIdBySid')->once()->with('sub_123', 1)->andReturn(42);
    $subscriptionService->shouldReceive('finalizeCancellationFromGateway')->once()->with(42, 'sub_123', 1);

    $di = container();
    $di['mod_service'] = $di->protect(fn () => $subscriptionService);
    $this->adapter->setDi($di);

    expect(invokePrivateMethod($this->adapter, 'handleSubscriptionDeleted', [
        $apiAdmin,
        buildTransaction(),
        $event,
    ]))->toBeFalse();
});

test('propagates local cancellation failures so Stripe retries the webhook', function (): void {
    $event = (object) ['data' => (object) ['object' => (object) ['id' => 'sub_123']]];

    $apiAdmin = Mockery::mock();
    $apiAdmin->shouldNotReceive('invoice_subscription_get');

    $subscriptionService = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
    $subscriptionService->shouldReceive('findIdBySid')->once()->with('sub_123', 1)->andReturn(42);
    $subscriptionService->shouldReceive('finalizeCancellationFromGateway')
        ->once()
        ->with(42, 'sub_123', 1)
        ->andThrow(new RuntimeException('Service cancellation failed'));

    $di = container();
    $di['mod_service'] = $di->protect(fn () => $subscriptionService);
    $this->adapter->setDi($di);

    expect(fn (): mixed => invokePrivateMethod($this->adapter, 'handleSubscriptionDeleted', [
        $apiAdmin,
        buildTransaction(),
        $event,
    ]))->toThrow(RuntimeException::class, 'Service cancellation failed');
});

test('propagates subscription lookup failures so Stripe retries the webhook', function (): void {
    $event = (object) ['data' => (object) ['object' => (object) ['id' => 'sub_123']]];

    $apiAdmin = Mockery::mock();
    $apiAdmin->shouldNotReceive('invoice_subscription_get');

    $subscriptionService = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
    $subscriptionService->shouldReceive('findIdBySid')
        ->once()
        ->with('sub_123', 1)
        ->andThrow(new RuntimeException('Database unavailable'));

    $di = container();
    $di['mod_service'] = $di->protect(fn () => $subscriptionService);
    $this->adapter->setDi($di);

    expect(fn (): mixed => invokePrivateMethod($this->adapter, 'handleSubscriptionDeleted', [
        $apiAdmin,
        buildTransaction(),
        $event,
    ]))->toThrow(RuntimeException::class, 'Database unavailable');
});

test('ignores deleted Stripe subscriptions without a local record', function (): void {
    $event = (object) ['data' => (object) ['object' => (object) ['id' => 'sub_missing']]];

    $apiAdmin = Mockery::mock();
    $apiAdmin->shouldNotReceive('invoice_subscription_get');

    $subscriptionService = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
    $subscriptionService->shouldReceive('findIdBySid')->once()->with('sub_missing', 1)->andReturn(null);

    $di = container();
    $di['mod_service'] = $di->protect(fn () => $subscriptionService);
    $this->adapter->setDi($di);

    expect(invokePrivateMethod($this->adapter, 'handleSubscriptionDeleted', [
        $apiAdmin,
        buildTransaction(),
        $event,
    ]))->toBeFalse();
});

test('skips subscription update webhooks without a local subscription', function (): void {
    $event = (object) [
        'data' => (object) [
            'object' => (object) [
                'id' => 'sub_missing',
                'status' => 'active',
            ],
        ],
    ];

    $apiAdmin = Mockery::mock();
    $subscriptions = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
    $subscriptions->shouldReceive('findIdBySid')->once()->with('sub_missing', 1)->andReturnNull();
    $di = container();
    $di['mod_service'] = $di->protect(fn () => $subscriptions);
    $this->adapter->setDi($di);

    expect(invokePrivateMethod($this->adapter, 'handleSubscriptionUpdated', [
        $apiAdmin,
        buildTransaction(),
        $event,
    ]))->toBeFalse();
});

describe('handleInvoicePaymentSucceeded invoice linking', function (): void {
    test('links transaction to invoice and processes without re-claiming the row', function (): void {
        $tx = buildTransaction();
        $tx->id = 42;
        $tx->invoice_id = null;

        $stripeInvoice = new stdClass();
        $stripeInvoice->id = 'in_123';
        $stripeInvoice->subscription = 'sub_abc';
        $stripeInvoice->billing_reason = 'subscription_create';
        $stripeInvoice->amount_paid = 1500;

        $event = new stdClass();
        $event->data = (object) ['object' => $stripeInvoice];

        $stripeSubscription = new stdClass();
        $stripeSubscription->id = 'sub_abc';
        $stripeSubscription->metadata = (object) [
            'invoice_id' => '99',
            'client_id' => '5',
        ];

        $subscriptionsMock = Mockery::mock();
        $subscriptionsMock->shouldReceive('retrieve')
            ->with('sub_abc', [])
            ->andReturn($stripeSubscription);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->subscriptions = $subscriptionsMock;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        // The service layer holds the processing claim on entry: the adapter
        // must never re-claim, or the claim fails and the payment is skipped.
        $transactionService = Mockery::mock();
        $transactionService->shouldNotReceive('claimForProcessing');

        ['em' => $em, 'txRepo' => $txRepo, 'invoiceRepo' => $invoiceRepo] = buildEntityManagerMocks();
        $txRepo->shouldReceive('findProcessingOrProcessedByTxnId')
            ->once()
            ->with('in_123', 1, 42)
            ->andReturn(null);
        $invoiceRepo->shouldReceive('find')->atLeast()->once()->with(99)->andReturn(createEntity(Invoice::class, ['id' => 99, 'client_id' => 5]));
        // flush() happens when the invoice link is persisted.
        $em->shouldReceive('flush')->atLeast()->once();

        $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
        $dbalMock->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT client_id, gateway_transaction_id/'), Mockery::any())->byDefault()->andReturn(false);
        expectStripeObjectLock($dbalMock, 'in_123', 1);
        $invoiceService = Mockery::mock();
        $invoiceService->shouldReceive('gatewayReceiptExists')->byDefault()->andReturn(false);
        $invoiceService->shouldReceive('recordGatewayPayment')->once()->andReturnUsing(function (Transaction $tx): bool {
            $tx->setStatus(Transaction::STATUS_PROCESSED);

            return true;
        });
        $invoiceService->shouldReceive('isInvoiceTypeDeposit')->andReturn(false);
        $invoiceService->shouldReceive('issueInvoice')->andReturn(true);
        $invoiceService->shouldReceive('payInvoiceWithCredits')->andReturn(true);
        $di = container();
        $em->shouldReceive('getConnection')->andReturn($dbalMock);
        $di['em'] = $em;
        $di['mod_service'] = $di->protect(function ($module, $service = null) use ($transactionService, $invoiceService) {
            if ($service === 'Transaction') {
                return $transactionService;
            }
            if ($module === 'Invoice') {
                return $invoiceService;
            }

            return Mockery::mock();
        });

        $this->adapter->setDi($di);

        $apiAdmin = Mockery::mock();
        $apiAdmin->shouldNotReceive('client_balance_add_funds');

        invokePrivateMethod($this->adapter, 'handleInvoicePaymentSucceeded', [
            $apiAdmin,
            $tx,
            $event,
            1,
        ]);

        // Processing proceeds: the invoice link is persisted and funds move.
        expect($tx->getInvoice()?->getId())->toBe(99);
    });

    test('falls back to treating unpaid original invoice as initial payment', function (): void {
        $tx = buildTransaction();
        $tx->id = 50;

        $stripeInvoice = new stdClass();
        $stripeInvoice->id = 'in_456';
        $stripeInvoice->subscription = 'sub_def';
        // billing_reason is NOT subscription_create - tests the fallback
        $stripeInvoice->billing_reason = 'cycle';
        $stripeInvoice->amount_paid = 2500;

        $event = new stdClass();
        $event->data = (object) ['object' => $stripeInvoice];

        $stripeSubscription = new stdClass();
        $stripeSubscription->id = 'sub_def';
        $stripeSubscription->metadata = (object) [
            'invoice_id' => '77',
            'client_id' => '8',
        ];

        $subscriptionsMock = Mockery::mock();
        $subscriptionsMock->shouldReceive('retrieve')
            ->andReturn($stripeSubscription);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->subscriptions = $subscriptionsMock;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $invoiceModel = createEntity(Invoice::class);

        $invoiceModel->id = 77;
        $invoiceModel->client_id = 8;
        $invoiceModel->status = Invoice::STATUS_UNPAID;
        $invoiceModel->issued = 0;
        $invoiceModel->currency = 'EUR';

        $transactionService = Mockery::mock();
        $transactionService->shouldNotReceive('claimForProcessing');

        $invoiceService = Mockery::mock();
        $invoiceService->shouldReceive('gatewayReceiptExists')->byDefault()->andReturn(false);
        $invoiceService->shouldReceive('recordGatewayPayment')->once()->andReturnUsing(function (Transaction $tx) use ($invoiceModel): bool {
            expect($tx->getInvoice())->toBe($invoiceModel);
            $tx->setStatus(Transaction::STATUS_PROCESSED);

            return true;
        });
        $invoiceService->shouldReceive('isInvoiceTypeDeposit')
            ->with($invoiceModel)
            ->andReturn(false);
        $invoiceService->shouldReceive('issueInvoice')
            ->with($invoiceModel, ['use_credits' => false])
            ->andReturn(true);
        $invoiceService->shouldReceive('payInvoiceWithCredits')
            ->with($invoiceModel, true)
            ->andReturn(true);

        $apiAdmin = Mockery::mock();
        $apiAdmin->shouldNotReceive('client_balance_add_funds');

        ['em' => $em, 'txRepo' => $txRepo, 'invoiceRepo' => $invoiceRepo] = buildEntityManagerMocks();
        $invoiceRepo->shouldReceive('find')
            ->with(77)
            ->once()->andReturn($invoiceModel);
        // Duplicate-event check — no prior transaction processed this Stripe invoice.
        $txRepo->shouldReceive('findProcessingOrProcessedByTxnId')
            ->once()
            ->with('in_456', 1, 50)
            ->andReturn(null);

        $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
        $dbalMock->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT client_id, gateway_transaction_id/'), Mockery::any())->byDefault()->andReturn(false);
        expectStripeObjectLock($dbalMock, 'in_456', 1);
        $di = container();
        $em->shouldReceive('getConnection')->andReturn($dbalMock);
        $di['em'] = $em;
        $di['mod_service'] = $di->protect(fn ($module, $service = null) => match ($service) {
            'Transaction' => $transactionService,
            default => $invoiceService,
        });

        $this->adapter->setDi($di);

        invokePrivateMethod($this->adapter, 'handleInvoicePaymentSucceeded', [
            $apiAdmin,
            $tx,
            $event,
            1,
        ]);

        // The unpaid original invoice should be issued and paid via the fallback
        expect($tx->getInvoice()?->getId())->toBe(77);
    });
});

describe('handleInvoicePaymentSucceeded renewal after the first invoice was paid', function (): void {
    test('credits a renewal payment and settles the renewal invoice', function (): void {
        // A subscription's metadata always points at the first FOSSBilling invoice, which is paid by the time the
        // first renewal is charged. The renewal payment must still be credited and applied to the renewal invoice.
        $tx = buildTransaction();
        $tx->id = 60;

        $stripeInvoice = new stdClass();
        $stripeInvoice->id = 'in_renewal_1';
        $stripeInvoice->subscription = 'sub_renew';
        $stripeInvoice->billing_reason = 'subscription_cycle';
        $stripeInvoice->amount_paid = 2500;
        $stripeInvoice->currency = 'usd';

        $event = new stdClass();
        $event->data = (object) ['object' => $stripeInvoice];

        $stripeSubscription = new stdClass();
        $stripeSubscription->id = 'sub_renew';
        $stripeSubscription->metadata = (object) ['invoice_id' => '77', 'client_id' => '8'];

        $subscriptionsMock = Mockery::mock();
        $subscriptionsMock->shouldReceive('retrieve')->andReturn($stripeSubscription);
        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->subscriptions = $subscriptionsMock;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $originalInvoice = createEntity(Invoice::class);
        $originalInvoice->id = 77;
        $originalInvoice->status = Invoice::STATUS_PAID; // paid at signup
        $originalInvoice->currency = 'USD';

        $renewalInvoice = createEntity(Invoice::class);
        $renewalInvoice->id = 88;
        $renewalInvoice->client_id = 8;
        $renewalInvoice->issued = true;
        $renewalInvoice->status = Invoice::STATUS_UNPAID;
        $renewalInvoice->currency = 'USD';

        $invoiceService = Mockery::mock();
        $invoiceService->shouldReceive('gatewayReceiptExists')->byDefault()->andReturn(false);
        $invoiceService->shouldReceive('recordGatewayPayment')->once()->andReturnUsing(function (Transaction $tx): bool {
            $tx->setStatus(Transaction::STATUS_PROCESSED);

            return true;
        });
        $invoiceService->shouldReceive('generateRenewalInvoiceForSubscriptionPayment')
            ->with('sub_renew', 8, 0, 77, 60)
            ->andReturn($renewalInvoice);
        $invoiceService->shouldReceive('isInvoiceTypeDeposit')->andReturn(false);
        $invoiceService->shouldReceive('payInvoiceWithCredits')->andReturn(true);

        $apiAdmin = Mockery::mock();
        $apiAdmin->shouldNotReceive('client_balance_add_funds');

        ['em' => $em, 'txRepo' => $txRepo, 'invoiceRepo' => $invoiceRepo] = buildEntityManagerMocks();
        $invoiceRepo->shouldReceive('find')->with(77)->andReturn($originalInvoice);
        $txRepo->shouldReceive('findProcessingOrProcessedByTxnId')
            ->with('in_renewal_1', null, 60)
            ->andReturn(null);

        $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
        $dbalMock->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT client_id, gateway_transaction_id/'), Mockery::any())->byDefault()->andReturn(false);
        expectStripeObjectLock($dbalMock, 'in_renewal_1', 1);
        $di = container();
        $em->shouldReceive('getConnection')->andReturn($dbalMock);
        $di['em'] = $em;
        $di['mod_service'] = $di->protect(fn ($module, $service = null) => $invoiceService);
        $this->adapter->setDi($di);

        $processed = invokePrivateMethod($this->adapter, 'handleInvoicePaymentSucceeded', [$apiAdmin, $tx, $event, 1]);

        expect($processed)->toBeTrue();
        expect($tx->getInvoice()?->getId())->toBe(88);
    });

    test('skips a duplicate initial payment when the original invoice is already paid', function (): void {
        // The redirect flow pays the first invoice immediately, so when the
        // invoice.paid webhook for the initial payment arrives the original
        // invoice is already paid. It must not be credited a second time and
        // must not mint a renewal invoice.
        $tx = buildTransaction();
        $tx->id = 61;

        $stripeInvoice = new stdClass();
        $stripeInvoice->id = 'in_init_dup';
        $stripeInvoice->subscription = 'sub_dup';
        $stripeInvoice->billing_reason = 'subscription_create';
        $stripeInvoice->amount_paid = 1500;
        $stripeInvoice->currency = 'usd';

        $event = new stdClass();
        $event->data = (object) ['object' => $stripeInvoice];

        $stripeSubscription = new stdClass();
        $stripeSubscription->id = 'sub_dup';
        $stripeSubscription->metadata = (object) ['invoice_id' => '99', 'client_id' => '5'];

        $subscriptionsMock = Mockery::mock();
        $subscriptionsMock->shouldReceive('retrieve')->andReturn($stripeSubscription);
        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->subscriptions = $subscriptionsMock;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $originalInvoice = createEntity(Invoice::class);
        $originalInvoice->id = 99;
        $originalInvoice->status = Invoice::STATUS_PAID;
        $originalInvoice->client_id = 5;
        $originalInvoice->currency = 'USD';

        $invoiceService = Mockery::mock();
        $invoiceService->shouldReceive('gatewayReceiptExists')->once()->andReturn(true);
        $invoiceService->shouldReceive('recordGatewayPayment')->once()->andReturn(false);
        $invoiceService->shouldNotReceive('generateRenewalInvoiceForSubscriptionPayment', 'payInvoiceWithCredits');

        $apiAdmin = Mockery::mock();
        $apiAdmin->shouldNotReceive('client_balance_add_funds');

        ['em' => $em, 'txRepo' => $txRepo, 'invoiceRepo' => $invoiceRepo] = buildEntityManagerMocks();
        $invoiceRepo->shouldReceive('find')->with(99)->andReturn($originalInvoice);
        $txRepo->shouldReceive('findProcessingOrProcessedByTxnId')
            ->with('in_init_dup', 1, 61)
            ->andReturn(null);

        $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
        $dbalMock->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT client_id, gateway_transaction_id/'), Mockery::any())->byDefault()->andReturn(false);
        expectStripeObjectLock($dbalMock, 'in_init_dup', 1);
        $di = container();
        $em->shouldReceive('getConnection')->andReturn($dbalMock);
        $di['em'] = $em;
        $di['mod_service'] = $di->protect(fn ($module, $service = null) => $invoiceService);
        $this->adapter->setDi($di);

        $processed = invokePrivateMethod($this->adapter, 'handleInvoicePaymentSucceeded', [$apiAdmin, $tx, $event, 1]);

        expect($processed)->toBeFalse();
    });

    test('holds an unrecognized payment when the billing reason is missing', function (): void {
        // A missing billing_reason with a paid original is ambiguous: it could
        // be a duplicate initial webhook or a renewal. Skipping avoids
        // double-crediting the initial payment and minting a spurious renewal.
        $tx = buildTransaction();
        $tx->id = 62;

        $stripeInvoice = new stdClass();
        $stripeInvoice->id = 'in_missing_reason';
        $stripeInvoice->subscription = 'sub_missing_reason';
        $stripeInvoice->amount_paid = 1500;
        $stripeInvoice->currency = 'usd';

        $event = new stdClass();
        $event->data = (object) ['object' => $stripeInvoice];

        $stripeSubscription = new stdClass();
        $stripeSubscription->id = 'sub_missing_reason';
        $stripeSubscription->metadata = (object) ['invoice_id' => '99', 'client_id' => '5'];

        $subscriptionsMock = Mockery::mock();
        $subscriptionsMock->shouldReceive('retrieve')->andReturn($stripeSubscription);
        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->subscriptions = $subscriptionsMock;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $originalInvoice = createEntity(Invoice::class);
        $originalInvoice->id = 99;
        $originalInvoice->status = Invoice::STATUS_PAID;
        $originalInvoice->currency = 'USD';

        $invoiceService = Mockery::mock();
        $invoiceService->shouldReceive('gatewayReceiptExists')->once()->andReturn(false);
        $invoiceService->shouldNotReceive('generateRenewalInvoiceForSubscriptionPayment', 'payInvoiceWithCredits');

        $apiAdmin = Mockery::mock();
        $apiAdmin->shouldNotReceive('client_balance_add_funds');

        ['em' => $em, 'txRepo' => $txRepo, 'invoiceRepo' => $invoiceRepo] = buildEntityManagerMocks();
        $invoiceRepo->shouldReceive('find')->with(99)->andReturn($originalInvoice);
        $txRepo->shouldReceive('findProcessingOrProcessedByTxnId')
            ->with('in_missing_reason', null, 62)
            ->andReturn(null);

        $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
        $dbalMock->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT client_id, gateway_transaction_id/'), Mockery::any())->byDefault()->andReturn(false);
        expectStripeObjectLock($dbalMock, 'in_missing_reason', 1);
        $di = container();
        $em->shouldReceive('getConnection')->andReturn($dbalMock);
        $di['em'] = $em;
        $di['mod_service'] = $di->protect(fn ($module, $service = null) => $invoiceService);
        $this->adapter->setDi($di);

        expect(fn () => invokePrivateMethod($this->adapter, 'handleInvoicePaymentSucceeded', [$apiAdmin, $tx, $event, 1]))
            ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'staff review');
    });
});

describe('resolveStripeInvoice', function (): void {
    test('passes through legacy invoice objects unchanged', function (): void {
        $invoice = new stdClass();
        $invoice->object = 'invoice';
        $invoice->id = 'in_123';
        $invoice->subscription = 'sub_abc';

        $result = invokePrivateMethod($this->adapter, 'resolveStripeInvoice', [$invoice]);

        expect($result)->toBe($invoice);
    });

    test('retrieves full invoice for invoice_payment objects', function (): void {
        $paymentObject = new stdClass();
        $paymentObject->object = 'invoice_payment';
        $paymentObject->id = 'inpay_123';
        $paymentObject->invoice = 'in_456';

        $fullInvoice = new stdClass();
        $fullInvoice->object = 'invoice';
        $fullInvoice->id = 'in_456';
        $fullInvoice->subscription = 'sub_def';

        $invoicesMock = Mockery::mock();
        $invoicesMock->shouldReceive('retrieve')
            ->with('in_456', [])
            ->andReturn($fullInvoice);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->invoices = $invoicesMock;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $result = invokePrivateMethod($this->adapter, 'resolveStripeInvoice', [$paymentObject]);

        expect($result)->toBe($fullInvoice)
            ->and($result->subscription)->toBe('sub_def');
    });

    test('returns null when invoice_payment has no invoice reference', function (): void {
        $paymentObject = new stdClass();
        $paymentObject->object = 'invoice_payment';
        $paymentObject->id = 'inpay_789';

        $result = invokePrivateMethod($this->adapter, 'resolveStripeInvoice', [$paymentObject]);

        expect($result)->toBeNull();
    });
});

describe('extractSubscriptionId', function (): void {
    test('reads top-level subscription from legacy API invoices', function (): void {
        $invoice = new stdClass();
        $invoice->subscription = 'sub_legacy_123';

        $result = invokePrivateMethod($this->adapter, 'extractSubscriptionId', [$invoice]);

        expect($result)->toBe('sub_legacy_123');
    });

    test('reads nested subscription from new API (2026-06-24+) invoices', function (): void {
        $invoice = new stdClass();
        $invoice->parent = (object) [
            'type' => 'subscription_details',
            'subscription_details' => (object) [
                'subscription' => 'sub_new_456',
                'metadata' => ['client_id' => '1', 'invoice_id' => '95'],
            ],
        ];

        $result = invokePrivateMethod($this->adapter, 'extractSubscriptionId', [$invoice]);

        expect($result)->toBe('sub_new_456');
    });

    test('reads subscription from line items as fallback', function (): void {
        $invoice = new stdClass();
        $invoice->lines = (object) [
            'data' => [
                (object) [
                    'parent' => (object) [
                        'type' => 'subscription_item_details',
                        'subscription_item_details' => (object) [
                            'subscription' => 'sub_line_789',
                        ],
                    ],
                ],
            ],
        ];

        $result = invokePrivateMethod($this->adapter, 'extractSubscriptionId', [$invoice]);

        expect($result)->toBe('sub_line_789');
    });

    test('returns null when no subscription reference exists', function (): void {
        $invoice = new stdClass();

        $result = invokePrivateMethod($this->adapter, 'extractSubscriptionId', [$invoice]);

        expect($result)->toBeNull();
    });

    test('returns null for null input', function (): void {
        $result = invokePrivateMethod($this->adapter, 'extractSubscriptionId', [null]);

        expect($result)->toBeNull();
    });
});

describe('handleInvoicePaymentSucceeded with invoice_payment event (API 2026-06-24+)', function (): void {
    test('processes invoice_payment.paid by retrieving full invoice and subscription', function (): void {
        $tx = buildTransaction();
        $tx->id = 101;

        // This mirrors the actual webhook payload from API 2026-06-24
        $invoicePayment = new stdClass();
        $invoicePayment->object = 'invoice_payment';
        $invoicePayment->id = 'inpay_1TnBdD';
        $invoicePayment->invoice = 'in_1TnBdC';
        $invoicePayment->amount_paid = 7194;

        $event = new stdClass();
        $event->data = (object) ['object' => $invoicePayment];

        // Full invoice returned by invoices->retrieve (API 2026-06-24 format)
        $fullInvoice = new stdClass();
        $fullInvoice->object = 'invoice';
        $fullInvoice->id = 'in_1TnBdC';
        // New API: subscription is nested under parent.subscription_details
        $fullInvoice->parent = (object) [
            'type' => 'subscription_details',
            'subscription_details' => (object) [
                'subscription' => 'sub_abc',
                'metadata' => ['client_id' => '5', 'invoice_id' => '42'],
            ],
        ];
        $fullInvoice->billing_reason = 'subscription_create';
        $fullInvoice->amount_paid = 7194;

        // Subscription returned by subscriptions->retrieve
        $stripeSubscription = new stdClass();
        $stripeSubscription->id = 'sub_abc';
        $stripeSubscription->metadata = (object) [
            'invoice_id' => '42',
            'client_id' => '7',
        ];

        $invoicesMock = Mockery::mock();
        $invoicesMock->shouldReceive('retrieve')
            ->with('in_1TnBdC', [])
            ->andReturn($fullInvoice);

        $subscriptionsMock = Mockery::mock();
        $subscriptionsMock->shouldReceive('retrieve')
            ->with('sub_abc', [])
            ->andReturn($stripeSubscription);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->invoices = $invoicesMock;
        $stripeMockV1->subscriptions = $subscriptionsMock;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $invoiceModel = createEntity(Invoice::class);

        $invoiceModel->id = 42;
        $invoiceModel->client_id = 7;
        $invoiceModel->status = Invoice::STATUS_UNPAID;
        $invoiceModel->issued = 0;

        $transactionService = Mockery::mock();
        $transactionService->shouldNotReceive('claimForProcessing');

        $invoiceService = Mockery::mock();
        $invoiceService->shouldReceive('gatewayReceiptExists')->byDefault()->andReturn(false);
        $invoiceService->shouldReceive('recordGatewayPayment')->once()->andReturnUsing(function (Transaction $tx): bool {
            $tx->setStatus(Transaction::STATUS_PROCESSED);

            return true;
        });
        $invoiceService->shouldReceive('isInvoiceTypeDeposit')
            ->andReturn(false);
        $invoiceService->shouldReceive('issueInvoice')
            ->andReturn(true);
        $invoiceService->shouldReceive('payInvoiceWithCredits')
            ->andReturn(true);

        $apiAdmin = Mockery::mock();
        $apiAdmin->shouldNotReceive('client_balance_add_funds');

        ['em' => $em, 'txRepo' => $txRepo, 'invoiceRepo' => $invoiceRepo] = buildEntityManagerMocks();
        $invoiceRepo->shouldReceive('find')->with(42)->andReturn($invoiceModel);
        $txRepo->shouldReceive('findProcessingOrProcessedByTxnId')
            ->once()
            ->with('in_1TnBdC', 1, 101)
            ->andReturn(null);

        $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
        $dbalMock->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT client_id, gateway_transaction_id/'), Mockery::any())->byDefault()->andReturn(false);
        expectStripeObjectLock($dbalMock, 'in_1TnBdC', 4);
        $di = container();
        $em->shouldReceive('getConnection')->andReturn($dbalMock);
        $di['em'] = $em;
        $di['mod_service'] = $di->protect(fn ($module, $service = null) => match ($service) {
            'Transaction' => $transactionService,
            default => $invoiceService,
        });

        $this->adapter->setDi($di);

        invokePrivateMethod($this->adapter, 'handleInvoicePaymentSucceeded', [
            $apiAdmin,
            $tx,
            $event,
            4,
        ]);

        expect($tx->getInvoice()?->getId())->toBe(42);
    });
});

describe('handlePaymentIntentSucceededWebhook', function (): void {
    test('skips processing when payment already handled via redirect flow', function (): void {
        $tx = buildTransaction();
        $tx->id = 200;

        $paymentIntent = new stdClass();
        $paymentIntent->id = 'pi_existing';
        $paymentIntent->object = 'payment_intent';
        $paymentIntent->status = 'succeeded';
        $paymentIntent->amount = 1500;
        $paymentIntent->currency = 'usd';
        $paymentIntent->metadata = (object) ['invoice_id' => '10', 'client_id' => '3'];

        $event = new stdClass();
        $event->data = (object) ['object' => $paymentIntent];

        // Simulate an already-processed transaction from the redirect flow
        $existingTx = buildTransaction();
        $existingTx->id = 199;
        $existingTx->status = Transaction::STATUS_PROCESSED;
        $existingTx->invoice = createEntity(Invoice::class, ['id' => 10]);

        $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
        $dbalMock->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT client_id, gateway_transaction_id/'), Mockery::any())->byDefault()->andReturn(false);
        $dbalMock->shouldReceive('isTransactionActive')->andReturn(false);
        $dbalMock->shouldReceive('getDatabasePlatform')->andReturn(new Doctrine\DBAL\Platforms\MySQLPlatform());
        $dbalMock->shouldReceive('fetchOne')->with('SELECT GET_LOCK(:name, :timeout)', ['name' => 'fb:card-charge:10', 'timeout' => 0])->once()->andReturn(1);
        $dbalMock->shouldReceive('executeStatement')->with('SELECT RELEASE_LOCK(:name)', ['name' => 'fb:card-charge:10'])->once()->andReturn(1);
        expectStripeObjectLock($dbalMock, 'pi_existing', 1);

        ['em' => $em, 'txRepo' => $txRepo] = buildEntityManagerMocks();
        $txRepo->shouldReceive('findProcessingOrProcessedByTxnId')
            ->once()
            ->with('pi_existing', 1, 200)
            ->andReturn($existingTx);

        $di = container();
        $em->shouldReceive('getConnection')->andReturn($dbalMock);
        $di['em'] = $em;
        $this->adapter->setDi($di);

        invokePrivateMethod($this->adapter, 'handlePaymentIntentSucceededWebhook', [
            Mockery::mock(),
            $tx,
            $event,
            1,
        ]);

        expect($tx->getInvoice()?->getId())->toBe(10)
            ->and($tx->txn_id)->toBe('pi_existing');
    });

    test('processes one-time payment when not already handled', function (): void {
        $tx = buildTransaction();
        $tx->id = 201;

        $paymentIntent = new stdClass();
        $paymentIntent->id = 'pi_new';
        $paymentIntent->object = 'payment_intent';
        $paymentIntent->status = 'succeeded';
        $paymentIntent->amount = 2999;
        $paymentIntent->currency = 'usd';
        $paymentIntent->metadata = (object) ['invoice_id' => '15', 'client_id' => '7'];

        $event = new stdClass();
        $event->data = (object) ['object' => $paymentIntent];

        $invoiceModel = createEntity(Invoice::class);

        $invoiceModel->id = 15;
        $invoiceModel->issued = 1;
        $invoiceModel->client_id = 7;

        $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
        $dbalMock->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT client_id, gateway_transaction_id/'), Mockery::any())->byDefault()->andReturn(false);
        $dbalMock->shouldReceive('isTransactionActive')->andReturn(false);
        $dbalMock->shouldReceive('getDatabasePlatform')->andReturn(new Doctrine\DBAL\Platforms\MySQLPlatform());
        $dbalMock->shouldReceive('fetchOne')->with('SELECT GET_LOCK(:name, :timeout)', ['name' => 'fb:card-charge:15', 'timeout' => 0])->once()->andReturn(1);
        $dbalMock->shouldReceive('executeStatement')->with('SELECT RELEASE_LOCK(:name)', ['name' => 'fb:card-charge:15'])->once()->andReturn(1);
        expectStripeObjectLock($dbalMock, 'pi_new', 1);
        $clientModel = createEntity(Box\Mod\Client\Entity\Client::class, ['id' => 7]);

        $transactionService = Mockery::mock();
        $transactionService->shouldNotReceive('claimForProcessing');

        $invoiceService = Mockery::mock();
        $invoiceService->shouldReceive('gatewayReceiptExists')->byDefault()->andReturn(false);
        $invoiceService->shouldReceive('recordGatewayPayment')->once()->andReturnUsing(function (Transaction $tx): bool {
            $tx->setStatus(Transaction::STATUS_PROCESSED);

            return true;
        });
        $invoiceService->shouldReceive('getBalanceDue')->andReturn(29.99);
        $invoiceService->shouldReceive('isInvoiceTypeDeposit')->andReturn(false);
        $invoiceService->shouldReceive('payInvoiceWithCredits')->andReturn(true);

        $clientService = Mockery::mock();
        $clientService->shouldNotReceive('addFunds');

        ['em' => $em, 'txRepo' => $txRepo, 'invoiceRepo' => $invoiceRepo] = buildEntityManagerMocks();
        $clientRepo = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
        $clientRepo->shouldReceive('find')->with(7)->andReturn($clientModel);
        $em->shouldReceive('getRepository')->with(Box\Mod\Client\Entity\Client::class)->andReturn($clientRepo);
        $invoiceRepo->shouldReceive('find')
            ->with(15)
            ->andReturn($invoiceModel, null);
        $txRepo->shouldReceive('findProcessingOrProcessedByTxnId')
            ->once()
            ->with('pi_new', 1, 201)
            ->andReturn(null);

        $di = container();
        $em->shouldReceive('getConnection')->andReturn($dbalMock);
        $di['em'] = $em;
        $di['mod_service'] = $di->protect(fn ($module, $service = null) => match (true) {
            $service === 'Transaction' => $transactionService,
            $module === 'client' => $clientService,
            default => $invoiceService,
        });

        $this->adapter->setDi($di);

        invokePrivateMethod($this->adapter, 'handlePaymentIntentSucceededWebhook', [
            Mockery::mock(),
            $tx,
            $event,
            1,
        ]);

        expect($tx->getInvoice()?->getId())->toBe(15)
            ->and($tx->status)->toBe(Transaction::STATUS_PROCESSED);
    });

    test('does not promote a webhook row whose receipt the redirect row already owns', function (): void {
        $tx = buildTransaction();
        $tx->id = 202;
        $tx->gateway = createEntity(PayGateway::class, ['id' => 1]);

        $paymentIntent = Stripe\PaymentIntent::constructFrom([
            'id' => 'pi_held_redirect', 'status' => 'succeeded', 'amount' => 2999, 'currency' => 'usd',
            'metadata' => ['invoice_id' => '15', 'client_id' => '7'],
        ]);

        $invoiceModel = createEntity(Invoice::class, ['id' => 15, 'client_id' => 7, 'issued' => true]);
        $clientModel = createEntity(Box\Mod\Client\Entity\Client::class, ['id' => 7, 'currency' => 'USD']);

        $invoiceService = Mockery::mock();
        $invoiceService->shouldReceive('gatewayReceiptExists')->byDefault()->andReturn(false);
        // The redirect row recorded the receipt under a deletion hold, so
        // recording again reports the other row as owner.
        $invoiceService->shouldReceive('recordGatewayPayment')->once()
            ->with($tx, $clientModel, 'pi_held_redirect', 'Stripe transaction pi_held_redirect', 'transaction', '202')
            ->andReturn(false);

        ['em' => $em, 'txRepo' => $txRepo, 'invoiceRepo' => $invoiceRepo] = buildEntityManagerMocks();
        $clientRepo = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
        $clientRepo->shouldReceive('find')->with(7)->andReturn($clientModel);
        $em->shouldReceive('getRepository')->with(Box\Mod\Client\Entity\Client::class)->andReturn($clientRepo);
        $invoiceRepo->shouldReceive('find')->with(15)->andReturn($invoiceModel);
        // The held redirect receipt stays RECEIVED, invisible to the
        // processing/processed dedup lookup.
        $txRepo->shouldReceive('findProcessingOrProcessedByTxnId')
            ->once()
            ->with('pi_held_redirect', 1, 202)
            ->andReturn(null);
        $txRepo->shouldReceive('findClearingByTxnId')->once()->andReturn(null);

        $di = container();
        $di['em'] = $em;
        $di['mod_service'] = $di->protect(fn ($module, $service = null) => $invoiceService);
        $this->adapter->setDi($di);

        $result = invokePrivateMethod($this->adapter, 'handlePaymentIntentSucceededWebhookUnderLock', [$tx, $paymentIntent, 1]);

        expect($result)->toBeFalse()
            ->and($tx->getStatus())->not->toBe(Transaction::STATUS_PROCESSED);
    });
});

describe('processPaymentIntent', function (): void {
    test('records the verified redirect payment amount', function (): void {
        $invoice = createEntity(Invoice::class, [
            'id' => 15,
            'client_id' => 7,
            'issued' => true,
        ]);

        $tx = buildTransaction();
        $tx->id = 402;
        $tx->gateway = createEntity(PayGateway::class, ['id' => 4]);
        $tx->invoice = $invoice;

        $client = createEntity(Box\Mod\Client\Entity\Client::class, ['id' => 7]);
        $charge = (object) [
            'id' => 'pi_redirect',
            'status' => 'succeeded',
            'amount' => 2999,
            'currency' => 'usd',
        ];

        $invoiceService = Mockery::mock();
        $invoiceService->shouldReceive('gatewayReceiptExists')->byDefault()->andReturn(false);
        $invoiceService->shouldReceive('invoiceHasDeletionHold')->byDefault()->andReturn(false);
        $invoiceService->shouldReceive('recordGatewayPayment')->once()->andReturnUsing(function (Transaction $tx): bool {
            $tx->setStatus(Transaction::STATUS_PROCESSED);

            return true;
        });
        $invoiceService->shouldReceive('isInvoiceTypeDeposit')->zeroOrMoreTimes()->with($invoice)->andReturn(false);
        $invoiceService->shouldReceive('payInvoiceWithCredits')->zeroOrMoreTimes()->with($invoice, true)->andReturn(true);

        $transactionService = Mockery::mock();
        $transactionService->shouldNotReceive('claimForProcessing');

        $clientService = Mockery::mock();
        $clientService->shouldNotReceive('addFunds');

        ['em' => $em, 'invoiceRepo' => $invoiceRepo] = buildEntityManagerMocks();
        $invoiceRepo->shouldReceive('find')->with(15)->andReturn($invoice);
        $clientRepo = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
        $clientRepo->shouldReceive('find')->once()->with(7)->andReturn($client);
        $em->shouldReceive('getRepository')->with(Box\Mod\Client\Entity\Client::class)->andReturn($clientRepo);

        $di = container();
        $di['em'] = $em;
        $di['mod_service'] = $di->protect(fn ($module, $service = null) => match (true) {
            $service === 'Transaction' => $transactionService,
            $module === 'client' => $clientService,
            default => $invoiceService,
        });
        $this->adapter->setDi($di);

        invokePrivateMethod($this->adapter, 'processPaymentIntentUnderLock', [$tx, $invoice, $charge]);

        expect($tx->status)->toBe(Transaction::STATUS_PROCESSED);
    });

    test('a processing PaymentIntent during an order deletion stays retryable', function (): void {
        $invoice = createEntity(Invoice::class, [
            'id' => 15,
            'client_id' => 7,
            'issued' => true,
        ]);

        $tx = buildTransaction();
        $tx->gateway = createEntity(PayGateway::class, ['id' => 4]);
        $tx->invoice = $invoice;

        $charge = (object) [
            'id' => 'pi_hold',
            'status' => 'processing',
            'amount' => 1000,
            'currency' => 'usd',
        ];

        $invoiceService = Mockery::mock();
        $invoiceService->shouldReceive('invoiceHasDeletionHold')->once()->with($invoice)->andReturnTrue();
        $invoiceService->shouldNotReceive('recordGatewayPayment', 'gatewayReceiptExists');

        ['em' => $em] = buildEntityManagerMocks();

        $di = container();
        $di['em'] = $em;
        $di['mod_service'] = $di->protect(fn ($module, $service = null) => $invoiceService);
        $this->adapter->setDi($di);

        expect(fn () => invokePrivateMethod($this->adapter, 'processPaymentIntentUnderLock', [$tx, $invoice, $charge]))
            ->toThrow(Box\Mod\Invoice\Exception\RetryableCallbackException::class, 'order deletion is in progress');
    });

    test('deletes the redirect transaction when the webhook already recorded the PaymentIntent', function (): void {
        $tx = buildTransaction();
        $tx->id = 401;
        $tx->gateway = createEntity(PayGateway::class, ['id' => 4]);

        $existingTx = buildTransaction();

        $paymentIntent = Stripe\PaymentIntent::constructFrom([
            'id' => 'pi_webhook_first',
            'status' => 'succeeded',
            'amount' => 2500,
            'currency' => 'usd',
            'metadata' => ['gateway_id' => '4'],
        ]);

        $paymentIntentsMock = Mockery::mock();
        $paymentIntentsMock->shouldReceive('retrieve')
            ->once()
            ->with('pi_webhook_first', [])
            ->andReturn($paymentIntent);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->paymentIntents = $paymentIntentsMock;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
        $dbalMock->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT client_id, gateway_transaction_id/'), Mockery::any())->byDefault()->andReturn(false);
        expectStripeObjectLock($dbalMock, 'pi_webhook_first', 4);

        ['em' => $em, 'txRepo' => $txRepo] = buildEntityManagerMocks();
        $txRepo->shouldReceive('findActiveByTxnIdAndGatewayId')
            ->once()
            ->with('pi_webhook_first', 4, 401)
            ->andReturn($existingTx);
        $em->shouldReceive('remove')->once()->with($tx);
        $em->shouldReceive('flush')->once();

        $di = container();
        $em->shouldReceive('getConnection')->andReturn($dbalMock);
        $di['em'] = $em;
        $this->adapter->setDi($di);

        invokePrivateMethod($this->adapter, 'processPaymentIntent', [
            $tx,
            null,
            ['get' => ['payment_intent' => 'pi_webhook_first']],
        ]);

        expect($tx->txn_id)->toBe('pi_webhook_first');
    });

    test('rejects redirect PaymentIntents that are not bound to the invoice', function (array $paymentIntent): void {
        $tx = buildTransaction();
        $tx->setGateway(createEntity(PayGateway::class, ['id' => 4]));

        $invoice = createEntity(Invoice::class, [
            'id' => 15,
            'currency' => 'USD',
        ]);

        $paymentIntentsMock = Mockery::mock();
        $paymentIntentsMock->shouldReceive('retrieve')
            ->once()
            ->with('pi_unbound', [])
            ->andReturn(Stripe\PaymentIntent::constructFrom($paymentIntent));

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->paymentIntents = $paymentIntentsMock;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        expect(fn (): mixed => invokePrivateMethod($this->adapter, 'processPaymentIntent', [
            $tx,
            $invoice,
            ['get' => ['payment_intent' => 'pi_unbound']],
        ]))->toThrow(FOSSBilling\Core\Exception\BaseException::class);
    })->with([
        'wrong invoice' => [[
            'id' => 'pi_unbound',
            'currency' => 'usd',
            'metadata' => ['invoice_id' => '99', 'gateway_id' => '4'],
        ]],
        'wrong gateway' => [[
            'id' => 'pi_unbound',
            'currency' => 'usd',
            'metadata' => ['invoice_id' => '15', 'gateway_id' => '8'],
        ]],
        'wrong currency' => [[
            'id' => 'pi_unbound',
            'currency' => 'jpy',
            'metadata' => ['invoice_id' => '15', 'gateway_id' => '4'],
        ]],
    ]);
});

describe('processSetupIntent', function (): void {
    test('rejects a setup intent whose metadata invoice_id does not match the resolved invoice', function (): void {
        // Regression coverage: unlike the webhook flow (which derives the invoice from the setup
        // intent's own metadata), the redirect flow resolves $invoice and $setupIntent
        // independently, from separate query parameters on the redirect URL (see
        // resolveInvoice()). Without this check, a request naming a victim's invoice_id alongside
        // the requester's own completed setup intent would subscribe/charge the requester but
        // credit and mark paid whatever invoice_id was supplied.
        $victimInvoice = createEntity(Invoice::class, ['id' => 90, 'client_id' => 5]);

        $setupIntent = Stripe\SetupIntent::constructFrom([
            'id' => 'seti_attacker',
            'status' => 'succeeded',
            'payment_method' => 'pm_attacker',
            'customer' => 'cus_attacker',
            'metadata' => ['invoice_id' => '999', 'gateway_id' => '1', 'price_id' => 'price_attacker'],
        ]);

        $setupIntentsMock = Mockery::mock();
        $setupIntentsMock->shouldReceive('retrieve')->once()->with('seti_attacker', [])->andReturn($setupIntent);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->setupIntents = $setupIntentsMock;
        $stripeMockV1->subscriptions = Mockery::mock(); // no expectations - must not be touched
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $tx = buildTransaction();
        $tx->id = 700;
        $this->adapter->setDi(container());

        $apiAdmin = Mockery::mock();
        $apiAdmin->shouldNotReceive('invoice_subscription_create');
        $apiAdmin->shouldNotReceive('client_balance_add_funds');

        invokePrivateMethod($this->adapter, 'processSetupIntent', [
            $apiAdmin,
            $tx,
            $victimInvoice,
            ['get' => ['setup_intent' => 'seti_attacker']],
            1,
        ]);

        expect($tx->status)->toBe(Transaction::STATUS_ERROR);
    });

    test('rejects a setup intent whose metadata gateway_id does not match the current gateway', function (): void {
        $invoice = createEntity(Invoice::class, ['id' => 91, 'client_id' => 5]);

        $setupIntent = Stripe\SetupIntent::constructFrom([
            'id' => 'seti_wrong_gateway',
            'status' => 'succeeded',
            'payment_method' => 'pm_x',
            'customer' => 'cus_x',
            'metadata' => ['invoice_id' => '91', 'gateway_id' => '2', 'price_id' => 'price_x'],
        ]);

        $setupIntentsMock = Mockery::mock();
        $setupIntentsMock->shouldReceive('retrieve')->once()->with('seti_wrong_gateway', [])->andReturn($setupIntent);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->setupIntents = $setupIntentsMock;
        $stripeMockV1->subscriptions = Mockery::mock();
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $tx = buildTransaction();
        $tx->id = 701;
        $this->adapter->setDi(container());

        $apiAdmin = Mockery::mock();
        $apiAdmin->shouldNotReceive('invoice_subscription_create');

        invokePrivateMethod($this->adapter, 'processSetupIntent', [
            $apiAdmin,
            $tx,
            $invoice,
            ['get' => ['setup_intent' => 'seti_wrong_gateway']],
            1,
        ]);

        expect($tx->status)->toBe(Transaction::STATUS_ERROR);
    });

    test('proceeds when the setup intent metadata matches the resolved invoice and gateway', function (): void {
        $invoice = createEntity(Invoice::class, ['id' => 92, 'client_id' => 5, 'currency' => 'USD']);

        $setupIntent = Stripe\SetupIntent::constructFrom([
            'id' => 'seti_matching',
            'status' => 'succeeded',
            'payment_method' => 'pm_match',
            'customer' => 'cus_match',
            'metadata' => ['invoice_id' => '92', 'gateway_id' => '1', 'price_id' => 'price_match'],
        ]);

        $setupIntentsMock = Mockery::mock();
        $setupIntentsMock->shouldReceive('retrieve')->once()->with('seti_matching', [])->andReturn($setupIntent);

        $subscription = Stripe\Subscription::constructFrom(['id' => 'sub_match', 'latest_invoice' => null]);
        $subscriptionsMock = Mockery::mock();
        $subscriptionsMock->shouldReceive('create')->once()->andReturn($subscription);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->setupIntents = $setupIntentsMock;
        $stripeMockV1->subscriptions = $subscriptionsMock;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $tx = buildTransaction();
        $tx->id = 702;
        $di = container();
        $subscriptionService = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
        $subscriptionService->shouldReceive('getSubscriptionPeriod')->andReturn('1Y');
        $di['mod_service'] = $di->protect(Tests\Helpers\moduleService(['invoice:subscription' => $subscriptionService]));
        $this->adapter->setDi($di);

        $apiAdmin = Mockery::mock();
        $apiAdmin->shouldReceive('invoice_subscription_create')->once()->andReturn(1);

        invokePrivateMethod($this->adapter, 'processSetupIntent', [
            $apiAdmin,
            $tx,
            $invoice,
            ['get' => ['setup_intent' => 'seti_matching']],
            1,
        ]);

        expect($tx->status)->toBe(Transaction::STATUS_PROCESSED)
            ->and($tx->s_id)->toBe('sub_match');
    });
});

describe('createStripeSubscription', function (): void {
    test('changes the idempotency key when the resolved price differs for the same invoice', function (): void {
        // Regression coverage for https://github.com/FOSSBilling/FOSSBilling/issues/4228: the
        // same invoice can produce setup intents bound to different prices over time (e.g. a
        // stale setup intent's late webhook arriving after a reload already completed checkout
        // with a different one) - reusing a plain invoice-id idempotency key across that would
        // hit an idempotency_error instead of the expected/handled idempotency_key_in_use race.
        $invoice = createEntity(Invoice::class, ['id' => 93, 'client_id' => 5]);
        $setupIntent = Stripe\SetupIntent::constructFrom(['id' => 'seti_x', 'payment_method' => 'pm_x']);

        $capturedKeys = [];
        $subscriptionsMock = Mockery::mock();
        $subscriptionsMock->shouldReceive('create')
            ->twice()
            ->with(Mockery::any(), Mockery::on(function (array $options) use (&$capturedKeys): bool {
                $capturedKeys[] = $options['idempotency_key'] ?? null;

                return true;
            }))
            ->andReturn(Stripe\Subscription::constructFrom(['id' => 'sub_x']));

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->subscriptions = $subscriptionsMock;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);
        $this->adapter->setDi(container());

        invokePrivateMethod($this->adapter, 'createStripeSubscription', ['cus_a', 'price_a', $setupIntent, $invoice]);
        invokePrivateMethod($this->adapter, 'createStripeSubscription', ['cus_a', 'price_b', $setupIntent, $invoice]);

        expect($capturedKeys)->toHaveCount(2)
            ->and($capturedKeys[0])->not->toBe($capturedKeys[1]);
    });
});

test('releases the Stripe object lock when processing fails', function (): void {
    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbalMock->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT client_id, gateway_transaction_id/'), Mockery::any())->byDefault()->andReturn(false);
    expectStripeObjectLock($dbalMock, 'pi_failure', 2);

    $di = container();
    $di['em']->shouldReceive('getConnection')->andReturn($dbalMock);
    $this->adapter->setDi($di);

    expect(fn (): mixed => invokePrivateMethod($this->adapter, 'withStripeObjectLock', [
        'pi_failure',
        2,
        fn () => throw new RuntimeException('Processing failed'),
    ]))->toThrow(RuntimeException::class, 'Processing failed');
});

test('logs Stripe object lock timeouts with lock context', function (): void {
    $lockName = 'fb:stripe:' . substr(hash('sha256', '2:pi_timeout'), 0, 54);
    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbalMock->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT client_id, gateway_transaction_id/'), Mockery::any())->byDefault()->andReturn(false);
    $dbalMock->shouldReceive('getDatabasePlatform')
        ->andReturn(Mockery::mock(Doctrine\DBAL\Platforms\MySQLPlatform::class));
    $dbalMock->shouldReceive('fetchOne')
        ->once()
        ->with('SELECT GET_LOCK(:name, :timeout)', ['name' => $lockName, 'timeout' => 10])
        ->andReturn(0);

    $logger = new Tests\Helpers\TestLogger();
    $di = container();
    $di['em']->shouldReceive('getConnection')->andReturn($dbalMock);
    $di['logger'] = $logger;
    $this->adapter->setDi($di);

    expect(fn (): mixed => invokePrivateMethod($this->adapter, 'withStripeObjectLock', [
        'pi_timeout',
        2,
        fn (): null => null,
    ]))->toThrow(Box\Mod\Invoice\Exception\RetryableCallbackException::class, 'Timed out waiting to process this Stripe payment')
        ->and($logger->calls)->toHaveCount(1)
        ->and($logger->calls[0]['method'])->toBe('warning')
        ->and($logger->calls[0]['params'][0])->toBe('Timed out after {duration_ms} ms waiting for Stripe object lock {lock_name}')
        ->and($logger->calls[0]['params'][1]['lock_name'])->toBe($lockName);
});

describe('_generateSubscriptionForm', function (): void {
    test('serializes concurrent form generation per invoice and reuses the setup intent via idempotency key', function (): void {
        // Related hardening for https://github.com/FOSSBilling/FOSSBilling/issues/4228:
        // this is the sole place the Stripe customer/product/price are first
        // resolved, but the checkout page can be loaded more than once for
        // the same invoice (reload, duplicate tab, back/forward). Locking on
        // the invoice ID avoids repeated loads redundantly repeating the
        // same cache lookups and Stripe calls, and the idempotency key on
        // setupIntents->create() makes a repeated load reuse the very same
        // setup intent instead of creating another one.
        $invoiceModel = createEntity(Invoice::class, [
            'id' => 40,
            'currency' => 'USD',
            'buyer_email' => 'lock@example.com',
            'buyer_first_name' => 'Lock',
            'buyer_last_name' => 'Test',
        ]);

        $customer = Stripe\Customer::constructFrom(['id' => 'cus_lock']);
        $customersMock = Mockery::mock();
        $customersMock->shouldReceive('search')->once()->andReturn(
            Stripe\SearchResult::constructFrom(['data' => [$customer]])
        );

        $product = Stripe\Product::constructFrom(['id' => 'prod_lock']);
        $productsMock = Mockery::mock();
        $productsMock->shouldReceive('search')->once()->andReturn(
            Stripe\SearchResult::constructFrom(['data' => [$product]])
        );

        $price = Stripe\Price::constructFrom(['id' => 'price_lock', 'unit_amount' => null]);
        $pricesMock = Mockery::mock();
        $pricesMock->shouldReceive('all')->once()->andReturn(
            Stripe\Collection::constructFrom(['data' => []])
        );
        $pricesMock->shouldReceive('create')->once()->andReturn($price);

        $setupIntent = Stripe\SetupIntent::constructFrom(['id' => 'seti_lock', 'client_secret' => 'seti_lock_secret']);
        $setupIntentsMock = Mockery::mock();
        $capturedParams = null;
        $setupIntentsMock->shouldReceive('create')
            ->once()
            ->with(
                Mockery::on(function (array $params) use (&$capturedParams): bool {
                    $capturedParams = $params;

                    return true;
                }),
                Mockery::on(function (array $options) use (&$capturedParams): bool {
                    // The key is hashed from the actual request params (like _generateForm()
                    // does for one-time payments), not just the invoice ID, so it changes if a
                    // repeated load resolves a different customer/price for this invoice.
                    $expectedKey = sprintf(
                        'setup_invoice_40_gateway_1_%s',
                        hash('sha256', json_encode($capturedParams, JSON_THROW_ON_ERROR))
                    );

                    return ($options['idempotency_key'] ?? null) === $expectedKey;
                })
            )
            ->andReturn($setupIntent);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->customers = $customersMock;
        $stripeMockV1->products = $productsMock;
        $stripeMockV1->prices = $pricesMock;
        $stripeMockV1->setupIntents = $setupIntentsMock;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        // getOrCreateCustomer() skips its own cache lookup here since this
        // invoice has no client_id (see its docblock) - that path is
        // covered by its own dedicated tests below.
        $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
        $dbalMock->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT client_id, gateway_transaction_id/'), Mockery::any())->byDefault()->andReturn(false);
        expectStripeObjectLock($dbalMock, 'gen_subscription_form_invoice_40', 1);
        $dbalMock->shouldReceive('fetchAllAssociative')->andReturn([['title' => 'Test Product']]);

        $di = container();
        $subscriptionService = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
        $subscriptionService->shouldReceive('getSubscriptionPeriod')->andReturn('1M');
        $services = $di['mod_service'];
        unset($di['mod_service']);
        $di['mod_service'] = $di->protect(fn (string $name, string $sub = '') => $sub === 'Subscription' ? $subscriptionService : $services($name, $sub));
        $di['em']->shouldReceive('getConnection')->andReturn($dbalMock);
        $this->adapter->setDi($di);

        $html = invokePrivateMethod($this->adapter, '_generateSubscriptionForm', [$invoiceModel]);

        expect($html)->toContain('seti_lock_secret');
    });

    test('changes the idempotency key when the resolved customer/price differ for the same invoice', function (): void {
        // Regression coverage for https://github.com/FOSSBilling/FOSSBilling/issues/4228: reusing
        // a plain invoice-id idempotency key across two different resolved customer/price pairs
        // (e.g. an admin edits the invoice's items/amount between two checkout page loads) is
        // exactly the parameter-mismatch bug this file exists to avoid, so the key must be hashed
        // from the actual request params too - matching _generateForm()'s existing pattern.
        $resolveKeyFor = function (string $externalCustomerId, string $externalPriceId): ?string {
            $adapter = new Payment_Adapter_Stripe([
                'test_mode' => true,
                'test_api_key' => 'sk_test_dummy',
                'test_pub_key' => 'pk_test_dummy',
                'test_webhook_secret' => TEST_WEBHOOK_SECRET,
                'gateway_id' => 1,
                'notify_url' => 'https://billing.example/ipn.php?gateway_id=1',
            ]);

            $invoiceModel = createEntity(Invoice::class, [
                'id' => 41,
                'currency' => 'USD',
                'buyer_email' => 'reprice@example.com',
                'buyer_first_name' => 'Re',
                'buyer_last_name' => 'Price',
                'client_id' => 20,
            ]);

            $customerRepo = Mockery::mock(PayGatewayCustomerRepository::class);
            $customerRepo->shouldReceive('findOneByGatewayAndClient')->andReturn(
                createEntity(PayGatewayCustomer::class, ['external_customer_id' => $externalCustomerId])
            );
            $productRepo = Mockery::mock(PayGatewayProductRepository::class);
            $productRepo->shouldReceive('findOneByGatewayAndCacheKey')->andReturn(
                createEntity(PayGatewayProduct::class, ['external_price_id' => $externalPriceId])
            );

            $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
            $connection->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT client_id, gateway_transaction_id/'), Mockery::any())->byDefault()->andReturn(false);
            $connection->shouldReceive('fetchAllAssociative')->andReturn([['title' => 'Test Product']]);

            $di = container();
            $subscriptionService = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
            $subscriptionService->shouldReceive('getSubscriptionPeriod')->andReturn('1M');
            $services = $di['mod_service'];
            unset($di['mod_service']);
            $di['mod_service'] = $di->protect(fn (string $name, string $sub = '') => $sub === 'Subscription' ? $subscriptionService : $services($name, $sub));
            $di['em']->shouldReceive('getConnection')->andReturn($connection);
            $di['em']->shouldReceive('getRepository')->with(PayGatewayCustomer::class)->andReturn($customerRepo);
            $di['em']->shouldReceive('getRepository')->with(PayGatewayProduct::class)->andReturn($productRepo);
            $adapter->setDi($di);

            $capturedKey = null;
            $setupIntentsMock = Mockery::mock();
            $setupIntentsMock->shouldReceive('create')
                ->once()
                ->with(Mockery::any(), Mockery::on(function (array $options) use (&$capturedKey): bool {
                    $capturedKey = $options['idempotency_key'] ?? null;

                    return true;
                }))
                ->andReturn(Stripe\SetupIntent::constructFrom(['id' => 'seti_x', 'client_secret' => 'secret_x']));

            $stripeMock = Mockery::mock(StripeClient::class);
            $stripeMockV1 = Mockery::mock();
            $stripeMock->v1 = $stripeMockV1;
            $stripeMockV1->setupIntents = $setupIntentsMock;
            setPrivateProperty($adapter, 'stripe', $stripeMock);

            invokePrivateMethod($adapter, 'generateSubscriptionFormUnderLock', [$invoiceModel]);

            return $capturedKey;
        };

        $firstKey = $resolveKeyFor('cus_a', 'price_a');
        $secondKey = $resolveKeyFor('cus_a', 'price_b');

        expect($firstKey)->not->toBeNull()
            ->and($secondKey)->not->toBeNull()
            ->and($firstKey)->not->toBe($secondKey);
    });
});

describe('getOrCreateCustomer', function (): void {
    test('returns the cached customer ID without touching Stripe', function (): void {
        $invoiceModel = createEntity(Invoice::class, ['id' => 50, 'client_id' => 9]);

        $cached = createEntity(PayGatewayCustomer::class, ['external_customer_id' => 'cus_cached']);
        $customerRepo = Mockery::mock(PayGatewayCustomerRepository::class);
        $customerRepo->shouldReceive('findOneByGatewayAndClient')->once()->with(1, 9, true)->andReturn($cached);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->customers = Mockery::mock(); // no expectations - must not be called

        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $di = container();
        $di['em']->shouldReceive('getRepository')->with(PayGatewayCustomer::class)->andReturn($customerRepo);
        $this->adapter->setDi($di);

        $result = invokePrivateMethod($this->adapter, 'getOrCreateCustomer', [$invoiceModel]);

        expect($result)->toBe('cus_cached');
    });

    test('resolves and caches a new customer on a cache miss', function (): void {
        $invoiceModel = createEntity(Invoice::class, [
            'id' => 51,
            'client_id' => 10,
            'buyer_email' => 'newcustomer@example.com',
            'buyer_first_name' => 'New',
            'buyer_last_name' => 'Customer',
        ]);

        $customerRepo = Mockery::mock(PayGatewayCustomerRepository::class);
        $customerRepo->shouldReceive('findOneByGatewayAndClient')->once()->with(1, 10, true)->andReturn(null);

        $customer = Stripe\Customer::constructFrom(['id' => 'cus_fresh']);
        $customersMock = Mockery::mock();
        $customersMock->shouldReceive('search')->once()->andReturn(Stripe\SearchResult::constructFrom(['data' => []]));
        $customersMock->shouldReceive('create')->once()->andReturn($customer);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->customers = $customersMock;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $isolatedEm = noOpEntityManagerMock();
        $isolatedEm->shouldReceive('persist')->once()->with(Mockery::type(PayGatewayCustomer::class));
        $isolatedEm->shouldReceive('flush')->once();
        setPrivateProperty($this->adapter, 'entityManagerFactory', fn (): object => $isolatedEm);

        $di = container();
        $di['em']->shouldReceive('getRepository')->with(PayGatewayCustomer::class)->andReturn($customerRepo);
        $this->adapter->setDi($di);

        $result = invokePrivateMethod($this->adapter, 'getOrCreateCustomer', [$invoiceModel]);

        expect($result)->toBe('cus_fresh');
    });

    test('returns the winning row instead of its own resolved ID when a concurrent request caches first', function (): void {
        // Two requests for the same (gateway, client) can both miss the cache read in
        // getOrCreateCustomer() and each resolve their own Stripe customer before either persists.
        // The unique constraint (see PayGatewayCustomerRepositoryTest) stops both rows from
        // existing; cacheGatewayCustomer() must then re-read and return the winner's ID rather
        // than the one this request resolved, so every caller converges on one customer.
        $invoiceModel = createEntity(Invoice::class, [
            'id' => 52,
            'client_id' => 11,
            'buyer_email' => 'raced@example.com',
            'buyer_first_name' => 'Raced',
            'buyer_last_name' => 'Customer',
        ]);

        $customerRepo = Mockery::mock(PayGatewayCustomerRepository::class);
        $customerRepo->shouldReceive('findOneByGatewayAndClient')->once()->with(1, 11, true)->andReturn(null);

        $customer = Stripe\Customer::constructFrom(['id' => 'cus_this_request']);
        $customersMock = Mockery::mock();
        $customersMock->shouldReceive('search')->once()->andReturn(Stripe\SearchResult::constructFrom(['data' => []]));
        $customersMock->shouldReceive('create')->once()->andReturn($customer);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->customers = $customersMock;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $winningRow = createEntity(PayGatewayCustomer::class, ['external_customer_id' => 'cus_other_request_won']);
        $isolatedEmRepo = Mockery::mock(PayGatewayCustomerRepository::class);
        $isolatedEmRepo->shouldReceive('findOneByGatewayAndClient')->once()->with(1, 11, true)->andReturn($winningRow);
        $isolatedEm = noOpEntityManagerMock();
        $isolatedEm->shouldReceive('flush')->once()->andThrow(uniqueConstraintViolationException());
        $isolatedEm->shouldReceive('getRepository')->with(PayGatewayCustomer::class)->andReturn($isolatedEmRepo);
        setPrivateProperty($this->adapter, 'entityManagerFactory', fn (): object => $isolatedEm);

        $di = container();
        $di['em']->shouldReceive('getRepository')->with(PayGatewayCustomer::class)->andReturn($customerRepo);
        $this->adapter->setDi($di);

        $result = invokePrivateMethod($this->adapter, 'getOrCreateCustomer', [$invoiceModel]);

        expect($result)->toBe('cus_other_request_won');
    });

    test('resolves without caching when the invoice has no client', function (): void {
        $invoiceModel = createEntity(Invoice::class, [
            'id' => 53,
            'buyer_email' => 'guest@example.com',
            'buyer_first_name' => 'Guest',
            'buyer_last_name' => 'Buyer',
        ]);

        $customer = Stripe\Customer::constructFrom(['id' => 'cus_guest']);
        $customersMock = Mockery::mock();
        $customersMock->shouldReceive('search')->once()->andReturn(Stripe\SearchResult::constructFrom(['data' => []]));
        $customersMock->shouldReceive('create')->once()->andReturn($customer);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->customers = $customersMock;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $di = container();
        $this->adapter->setDi($di);

        $result = invokePrivateMethod($this->adapter, 'getOrCreateCustomer', [$invoiceModel]);

        expect($result)->toBe('cus_guest');
    });
});

describe('getOrCreatePriceId', function (): void {
    test('returns the cached price ID without touching Stripe', function (): void {
        $invoiceModel = createEntity(Invoice::class, ['id' => 60, 'currency' => 'USD']);

        $cacheKey = hash('sha256', implode('|', ['Test Product', 'usd', 0, 'month', 1]));
        $cached = createEntity(PayGatewayProduct::class, ['external_price_id' => 'price_cached']);
        $productRepo = Mockery::mock(PayGatewayProductRepository::class);
        $productRepo->shouldReceive('findOneByGatewayAndCacheKey')->once()->with(1, $cacheKey)->andReturn($cached);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->products = Mockery::mock(); // no expectations - must not be called
        $stripeMockV1->prices = Mockery::mock(); // no expectations - must not be called
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
        $connection->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT client_id, gateway_transaction_id/'), Mockery::any())->byDefault()->andReturn(false);
        $connection->shouldReceive('fetchAllAssociative')->andReturn([['title' => 'Test Product']]);

        $di = container();
        $subscriptionService = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
        $subscriptionService->shouldReceive('getSubscriptionPeriod')->andReturn('1M');
        $services = $di['mod_service'];
        unset($di['mod_service']);
        $di['mod_service'] = $di->protect(fn (string $name, string $sub = '') => $sub === 'Subscription' ? $subscriptionService : $services($name, $sub));
        $di['em']->shouldReceive('getConnection')->andReturn($connection);
        $di['em']->shouldReceive('getRepository')->with(PayGatewayProduct::class)->andReturn($productRepo);
        $this->adapter->setDi($di);

        $result = invokePrivateMethod($this->adapter, 'getOrCreatePriceId', [$invoiceModel]);

        expect($result)->toBe('price_cached');
    });

    test('resolves and caches a new product/price on a cache miss', function (): void {
        $invoiceModel = createEntity(Invoice::class, ['id' => 61, 'currency' => 'USD']);

        $cacheKey = hash('sha256', implode('|', ['Test Product', 'usd', 0, 'month', 1]));
        $productRepo = Mockery::mock(PayGatewayProductRepository::class);
        $productRepo->shouldReceive('findOneByGatewayAndCacheKey')->once()->with(1, $cacheKey)->andReturn(null);

        $product = Stripe\Product::constructFrom(['id' => 'prod_fresh']);
        $productsMock = Mockery::mock();
        $productsMock->shouldReceive('search')->once()->andReturn(Stripe\SearchResult::constructFrom(['data' => []]));
        $productsMock->shouldReceive('create')->once()->andReturn($product);

        $price = Stripe\Price::constructFrom(['id' => 'price_fresh', 'unit_amount' => null]);
        $pricesMock = Mockery::mock();
        $pricesMock->shouldReceive('all')->once()->andReturn(Stripe\Collection::constructFrom(['data' => []]));
        $pricesMock->shouldReceive('create')->once()->andReturn($price);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->products = $productsMock;
        $stripeMockV1->prices = $pricesMock;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $isolatedEm = noOpEntityManagerMock();
        $isolatedEm->shouldReceive('persist')->once()->with(Mockery::type(PayGatewayProduct::class));
        $isolatedEm->shouldReceive('flush')->once();
        setPrivateProperty($this->adapter, 'entityManagerFactory', fn (): object => $isolatedEm);

        $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
        $connection->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT client_id, gateway_transaction_id/'), Mockery::any())->byDefault()->andReturn(false);
        $connection->shouldReceive('fetchAllAssociative')->andReturn([['title' => 'Test Product']]);

        $di = container();
        $subscriptionService = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
        $subscriptionService->shouldReceive('getSubscriptionPeriod')->andReturn('1M');
        $services = $di['mod_service'];
        unset($di['mod_service']);
        $di['mod_service'] = $di->protect(fn (string $name, string $sub = '') => $sub === 'Subscription' ? $subscriptionService : $services($name, $sub));
        $di['em']->shouldReceive('getConnection')->andReturn($connection);
        $di['em']->shouldReceive('getRepository')->with(PayGatewayProduct::class)->andReturn($productRepo);
        $this->adapter->setDi($di);

        $result = invokePrivateMethod($this->adapter, 'getOrCreatePriceId', [$invoiceModel]);

        expect($result)->toBe('price_fresh');
    });

    test('returns the winning row instead of its own resolved ID when a concurrent request caches first', function (): void {
        // Mirrors getOrCreateCustomer's equivalent case: the unique constraint stops two
        // product/price rows existing for the same (gateway, cache key), so the loser here must
        // re-read and return the winner's price ID rather than the one it just resolved.
        $invoiceModel = createEntity(Invoice::class, ['id' => 62, 'currency' => 'USD']);

        $cacheKey = hash('sha256', implode('|', ['Test Product', 'usd', 0, 'month', 1]));
        $productRepo = Mockery::mock(PayGatewayProductRepository::class);
        $productRepo->shouldReceive('findOneByGatewayAndCacheKey')->once()->with(1, $cacheKey)->andReturn(null);

        $product = Stripe\Product::constructFrom(['id' => 'prod_this_request']);
        $productsMock = Mockery::mock();
        $productsMock->shouldReceive('search')->once()->andReturn(Stripe\SearchResult::constructFrom(['data' => []]));
        $productsMock->shouldReceive('create')->once()->andReturn($product);

        $price = Stripe\Price::constructFrom(['id' => 'price_this_request', 'unit_amount' => null]);
        $pricesMock = Mockery::mock();
        $pricesMock->shouldReceive('all')->once()->andReturn(Stripe\Collection::constructFrom(['data' => []]));
        $pricesMock->shouldReceive('create')->once()->andReturn($price);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->products = $productsMock;
        $stripeMockV1->prices = $pricesMock;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $winningRow = createEntity(PayGatewayProduct::class, ['external_price_id' => 'price_other_request_won']);
        $isolatedEmRepo = Mockery::mock(PayGatewayProductRepository::class);
        $isolatedEmRepo->shouldReceive('findOneByGatewayAndCacheKey')->once()->with(1, $cacheKey)->andReturn($winningRow);
        $isolatedEm = noOpEntityManagerMock();
        $isolatedEm->shouldReceive('flush')->once()->andThrow(uniqueConstraintViolationException());
        $isolatedEm->shouldReceive('getRepository')->with(PayGatewayProduct::class)->andReturn($isolatedEmRepo);
        setPrivateProperty($this->adapter, 'entityManagerFactory', fn (): object => $isolatedEm);

        $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
        $connection->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT client_id, gateway_transaction_id/'), Mockery::any())->byDefault()->andReturn(false);
        $connection->shouldReceive('fetchAllAssociative')->andReturn([['title' => 'Test Product']]);

        $di = container();
        $subscriptionService = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
        $subscriptionService->shouldReceive('getSubscriptionPeriod')->andReturn('1M');
        $services = $di['mod_service'];
        unset($di['mod_service']);
        $di['mod_service'] = $di->protect(fn (string $name, string $sub = '') => $sub === 'Subscription' ? $subscriptionService : $services($name, $sub));
        $di['em']->shouldReceive('getConnection')->andReturn($connection);
        $di['em']->shouldReceive('getRepository')->with(PayGatewayProduct::class)->andReturn($productRepo);
        $this->adapter->setDi($di);

        $result = invokePrivateMethod($this->adapter, 'getOrCreatePriceId', [$invoiceModel]);

        expect($result)->toBe('price_other_request_won');
    });
});

describe('newIsolatedEntityManager', function (): void {
    test('memoizes the isolated EntityManager while it stays open', function (): void {
        // Resolving a customer and a product/price on the same checkout - the common case for a
        // client's first invoice - must not pay for a fresh EntityManagerFactory::create() twice.
        $callCount = 0;
        $em = noOpEntityManagerMock();
        setPrivateProperty($this->adapter, 'entityManagerFactory', function () use (&$callCount, $em): object {
            ++$callCount;

            return $em;
        });

        $first = invokePrivateMethod($this->adapter, 'newIsolatedEntityManager');
        $second = invokePrivateMethod($this->adapter, 'newIsolatedEntityManager');

        expect($first)->toBe($em)
            ->and($second)->toBe($em)
            ->and($callCount)->toBe(1);
    });

    test('rebuilds once the memoized EntityManager reports itself closed', function (): void {
        // Mirrors Doctrine's own behavior: a flush() that hits a unique constraint violation
        // leaves the EntityManager closed, regardless of what the caller does (see
        // cacheGatewayCustomer()'s docblock) - so the stale instance must not be reused.
        $closedEm = noOpEntityManagerMock();
        $closedEm->shouldReceive('isOpen')->andReturn(false);

        $freshEm = noOpEntityManagerMock();

        $queue = [$closedEm, $freshEm];
        setPrivateProperty($this->adapter, 'entityManagerFactory', function () use (&$queue): object {
            return array_shift($queue);
        });

        $first = invokePrivateMethod($this->adapter, 'newIsolatedEntityManager');
        $second = invokePrivateMethod($this->adapter, 'newIsolatedEntityManager');

        expect($first)->toBe($closedEm)
            ->and($second)->toBe($freshEm);
    });
});

describe('handleSetupIntentSucceededWebhook', function (): void {
    test('skips processing when setup already handled via redirect flow', function (): void {
        $tx = buildTransaction();
        $tx->id = 300;

        $setupIntent = new stdClass();
        $setupIntent->id = 'seti_existing';
        $setupIntent->object = 'setup_intent';
        $setupIntent->status = 'succeeded';
        $setupIntent->payment_method = 'pm_123';
        $setupIntent->metadata = (object) ['invoice_id' => '20'];

        $event = new stdClass();
        $event->data = (object) ['object' => $setupIntent];

        $existingTx = buildTransaction();
        $existingTx->id = 299;
        $existingTx->status = Transaction::STATUS_PROCESSED;
        $existingTx->invoice = createEntity(Invoice::class, ['id' => 20]);

        ['em' => $em, 'txRepo' => $txRepo] = buildEntityManagerMocks();
        $txRepo->shouldReceive('findProcessingOrProcessedByTxnId')
            ->once()
            ->with('seti_existing', 1, (int) $tx->getId())
            ->andReturn($existingTx);

        $di = container();
        $di['em'] = $em;
        $this->adapter->setDi($di);

        invokePrivateMethod($this->adapter, 'handleSetupIntentSucceededWebhook', [
            Mockery::mock(),
            $tx,
            $event,
            1,
        ]);

        expect($tx->getInvoice()?->getId())->toBe(20);
    });

    test('creates subscription when not already handled', function (): void {
        $tx = buildTransaction();
        $tx->id = 301;

        // Mirrors what _generateSubscriptionForm() actually creates: a setup
        // intent with the customer already attached and the resolved price
        // ID stashed in metadata.
        $setupIntent = Stripe\SetupIntent::constructFrom([
            'id' => 'seti_new',
            'object' => 'setup_intent',
            'status' => 'succeeded',
            'payment_method' => 'pm_456',
            'customer' => 'cus_existing',
            'metadata' => ['invoice_id' => '25', 'price_id' => 'price_existing'],
        ]);

        $event = new stdClass();
        $event->data = (object) ['object' => $setupIntent];

        $invoiceModel = createEntity(Invoice::class);

        $invoiceModel->id = 25;
        $invoiceModel->currency = 'USD';
        $invoiceModel->buyer_email = 'test@example.com';
        $invoiceModel->buyer_first_name = 'Test';
        $invoiceModel->buyer_last_name = 'User';

        $subscription = Stripe\Subscription::constructFrom(['id' => 'sub_new_123']);

        $subscriptionsMock = Mockery::mock();
        $subscriptionsMock->shouldReceive('create')
            ->once()
            ->with(
                Mockery::on(fn (array $params): bool => $params['customer'] === 'cus_existing'
                    && $params['items'] === [['price' => 'price_existing']]),
                Mockery::any()
            )
            ->andReturn($subscription);

        // The customer and price are already known from the setup intent, so
        // resolving them must not fall back to Stripe's Search API - doing so
        // is what let the redirect and webhook flows resolve different
        // customers/products for the same invoice and made Stripe reject the
        // second createStripeSubscription() call as an idempotency-key
        // mismatch (the bug this test guards against).
        $customersMock = Mockery::mock();
        $customersMock->shouldReceive('search')->never();
        $customersMock->shouldReceive('create')->never();

        $productsMock = Mockery::mock();
        $productsMock->shouldReceive('search')->never();
        $productsMock->shouldReceive('create')->never();

        $pricesMock = Mockery::mock();
        $pricesMock->shouldReceive('all')->never();
        $pricesMock->shouldReceive('create')->never();

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->customers = $customersMock;
        $stripeMockV1->products = $productsMock;
        $stripeMockV1->prices = $pricesMock;
        $stripeMockV1->subscriptions = $subscriptionsMock;

        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $di = container();
        $subscriptionService = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
        $subscriptionService->shouldReceive('getSubscriptionPeriod')->andReturn('1Y');
        $di['mod_service'] = $di->protect(Tests\Helpers\moduleService(['invoice:subscription' => $subscriptionService]));
        $invoiceRepo = $di['em']->getRepository(Invoice::class);
        $invoiceRepo->shouldReceive('find')
            ->with(25)
            ->andReturn($invoiceModel);
        $this->adapter->setDi($di);

        $apiAdmin = Mockery::mock();
        $apiAdmin->shouldReceive('invoice_subscription_create')->once()->andReturn(1);

        invokePrivateMethod($this->adapter, 'handleSetupIntentSucceededWebhook', [
            $apiAdmin,
            $tx,
            $event,
            1,
        ]);

        expect($tx->getInvoice()?->getId())->toBe(25)
            ->and($tx->s_id)->toBe('sub_new_123');
    });

    test('redirect and webhook flows resolve identical customer/price for the same setup intent', function (): void {
        // Regression test for https://github.com/FOSSBilling/FOSSBilling/issues/4228:
        // both flows independently re-derived the Stripe customer (via the
        // eventually-consistent Search API) and product/price, so a race
        // between them could create duplicate Stripe customers/products and
        // then submit different parameters under the same subscription
        // idempotency key, which Stripe rejects with an idempotency_error.
        // Both flows must now resolve the customer/price straight from the
        // setup intent, so calling the resolvers twice (simulating the
        // webhook and redirect flows racing on the same setup intent) must
        // always agree, without ever touching Stripe's Search API.
        $setupIntent = Stripe\SetupIntent::constructFrom([
            'id' => 'seti_race',
            'object' => 'setup_intent',
            'status' => 'succeeded',
            'payment_method' => 'pm_789',
            'customer' => 'cus_race',
            'metadata' => ['invoice_id' => '30', 'price_id' => 'price_race'],
        ]);

        $invoiceModel = createEntity(Invoice::class);
        $invoiceModel->id = 30;

        $customersMock = Mockery::mock();
        $customersMock->shouldReceive('search')->never();
        $customersMock->shouldReceive('create')->never();

        $productsMock = Mockery::mock();
        $productsMock->shouldReceive('search')->never();
        $productsMock->shouldReceive('create')->never();

        $pricesMock = Mockery::mock();
        $pricesMock->shouldReceive('all')->never();
        $pricesMock->shouldReceive('create')->never();

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->customers = $customersMock;
        $stripeMockV1->products = $productsMock;
        $stripeMockV1->prices = $pricesMock;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $di = container();
        $subscriptionService = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
        $subscriptionService->shouldReceive('getSubscriptionPeriod')->twice()->with($invoiceModel)->andReturn('1Y');
        $di['mod_service'] = $di->protect(Tests\Helpers\moduleService(['invoice:subscription' => $subscriptionService]));
        $this->adapter->setDi($di);

        // Call each resolver twice, as the webhook and redirect flows would.
        $customerIdFromWebhook = invokePrivateMethod($this->adapter, 'resolveSubscriptionCustomerId', [$setupIntent, $invoiceModel]);
        $customerIdFromRedirect = invokePrivateMethod($this->adapter, 'resolveSubscriptionCustomerId', [$setupIntent, $invoiceModel]);
        $priceIdFromWebhook = invokePrivateMethod($this->adapter, 'resolveSubscriptionPriceId', [$setupIntent, $invoiceModel]);
        $priceIdFromRedirect = invokePrivateMethod($this->adapter, 'resolveSubscriptionPriceId', [$setupIntent, $invoiceModel]);

        expect($customerIdFromWebhook)->toBe('cus_race')
            ->and($customerIdFromWebhook)->toBe($customerIdFromRedirect)
            ->and($priceIdFromWebhook)->toBe('price_race')
            ->and($priceIdFromWebhook)->toBe($priceIdFromRedirect);
    });
});

describe('processWebhookEvent signature verification', function (): void {
    test('rejects webhook events missing the Stripe-Signature header', function (): void {
        $tx = buildTransaction();
        $tx->id = 502;

        $rawBody = json_encode(['type' => 'payment_intent.succeeded', 'id' => 'evt_unsigned']);

        $data = [
            'http_raw_post_data' => $rawBody,
            'server' => [],
            'get' => [],
            'post' => [],
        ];

        invokePrivateMethod($this->adapter, 'processWebhookEvent', [
            Mockery::mock(),
            $tx,
            $data,
            1,
        ]);
    })->throws(FOSSBilling\Core\Exception\BaseException::class, 'Missing Stripe-Signature header');

    test('rejects webhook events with an invalid signature', function (): void {
        $tx = buildTransaction();
        $tx->id = 503;

        $rawBody = json_encode(['type' => 'payment_intent.succeeded', 'id' => 'evt_bad_sig']);

        $data = [
            'http_raw_post_data' => $rawBody,
            'server' => ['HTTP_STRIPE_SIGNATURE' => signStripeWebhookPayload($rawBody, 'whsec_wrong_secret')],
            'get' => [],
            'post' => [],
        ];

        invokePrivateMethod($this->adapter, 'processWebhookEvent', [
            Mockery::mock(),
            $tx,
            $data,
            1,
        ]);
    })->throws(FOSSBilling\Core\Exception\BaseException::class, 'Invalid Stripe webhook signature');

    test('rejects webhook events when no webhook secret is configured', function (): void {
        $adapter = new Payment_Adapter_Stripe([
            'test_mode' => true,
            'test_api_key' => 'sk_test_dummy',
            'test_pub_key' => 'pk_test_dummy',
        ]);

        $tx = buildTransaction();
        $tx->id = 504;

        $rawBody = json_encode(['type' => 'payment_intent.succeeded', 'id' => 'evt_no_secret']);

        $data = [
            'http_raw_post_data' => $rawBody,
            'server' => ['HTTP_STRIPE_SIGNATURE' => signStripeWebhookPayload($rawBody)],
            'get' => [],
            'post' => [],
        ];

        invokePrivateMethod($adapter, 'processWebhookEvent', [
            Mockery::mock(),
            $tx,
            $data,
            1,
        ]);
    })->throws(FOSSBilling\Core\Exception\BaseException::class, 'Stripe webhook signing secret is not configured');
});

describe('processWebhookEvent noise filtering', function (): void {
    test('deletes transaction for unhandled event types', function (): void {
        $tx = buildTransaction();
        $tx->id = 500;

        $rawBody = json_encode(['type' => 'charge.succeeded', 'id' => 'evt_noise_1']);

        ['em' => $em] = buildEntityManagerMocks();
        $em->shouldReceive('remove')->once()->with($tx);
        $em->shouldReceive('flush')->once();

        $di = container();
        $di['em'] = $em;
        $this->adapter->setDi($di);

        $data = [
            'http_raw_post_data' => $rawBody,
            'server' => ['HTTP_STRIPE_SIGNATURE' => signStripeWebhookPayload($rawBody)],
            'get' => [],
            'post' => [],
        ];

        invokePrivateMethod($this->adapter, 'processWebhookEvent', [
            Mockery::mock(),
            $tx,
            $data,
            1,
        ]);
    });

    test('deletes transaction for subscription lifecycle events', function (): void {
        $tx = buildTransaction();
        $tx->id = 501;

        $rawBody = json_encode([
            'type' => 'customer.subscription.deleted',
            'id' => 'evt_life_1',
            'data' => ['object' => [
                'id' => 'sub_nonexistent',
                'metadata' => ['gateway_id' => '1'],
            ]],
        ]);

        $apiAdmin = Mockery::mock();
        $apiAdmin->shouldNotReceive('invoice_subscription_get');

        $subscriptionService = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
        $subscriptionService->shouldReceive('findIdBySid')->once()->with('sub_nonexistent', 1)->andReturn(null);

        ['em' => $em, 'connection' => $connection] = buildEntityManagerMocks();
        expectStripeObjectLock($connection, 'sub_nonexistent', 1);
        $em->shouldReceive('remove')->once()->with($tx);
        $em->shouldReceive('flush')->once();

        $di = container();
        $di['em'] = $em;
        $di['mod_service'] = $di->protect(Tests\Helpers\moduleService(['invoice:subscription' => $subscriptionService]));
        $this->adapter->setDi($di);

        $data = [
            'http_raw_post_data' => $rawBody,
            'server' => ['HTTP_STRIPE_SIGNATURE' => signStripeWebhookPayload($rawBody)],
            'get' => [],
            'post' => [],
        ];

        invokePrivateMethod($this->adapter, 'processWebhookEvent', [
            $apiAdmin,
            $tx,
            $data,
            1,
        ]);
    });
});

describe('Stripe webhook gateway ownership', function (): void {
    test('tags one-time payments and uses the selected gateway callback', function (): void {
        $adapter = new Payment_Adapter_Stripe([
            'test_mode' => true,
            'test_api_key' => 'sk_test_dummy',
            'test_pub_key' => 'pk_test_dummy',
            'test_webhook_secret' => TEST_WEBHOOK_SECRET,
            'gateway_id' => 3,
            'notify_url' => 'https://billing.example/ipn.php?gateway_id=3&invoice_id=15',
        ]);

        $paymentIntentsMock = Mockery::mock();
        $paymentIntentsMock->shouldReceive('create')
            ->once()
            ->withArgs(fn (array $params, array $options): bool => $params['metadata']['gateway_id'] === '3'
                && $params['metadata']['invoice_id'] === '15'
                && $params['currency'] === 'usd'
                && $options['idempotency_key'] === sprintf(
                    'one_time_invoice_15_gateway_3_%s',
                    hash('sha256', json_encode($params, JSON_THROW_ON_ERROR))
                ))
            ->andReturn(Stripe\PaymentIntent::constructFrom([
                'id' => 'pi_gateway_3',
                'client_secret' => 'pi_gateway_3_secret',
            ]));

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->paymentIntents = $paymentIntentsMock;
        setPrivateProperty($adapter, 'stripe', $stripeMock);

        $invoice = createEntity(Invoice::class);
        $invoice->id = 15;
        $invoice->client_id = 7;
        $invoice->currency = 'USD';
        $invoice->buyer_email = 'client@example.com';
        $invoice->buyer_first_name = 'Test';
        $invoice->buyer_last_name = 'Client';
        $invoice->hash = 'invoice-hash';
        $invoice->nr = 15;
        $invoice->serie = 'INV';

        $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
        $connection->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT client_id, gateway_transaction_id/'), Mockery::any())->byDefault()->andReturn(false);
        $connection->shouldReceive('fetchAllAssociative')->once()->andReturn([['title' => 'Hosting']]);

        $invoiceService = Mockery::mock();
        $invoiceService->shouldReceive('getBalanceDue')->once()->andReturn(15.00);

        $di = container();
        $di['em']->shouldReceive('getConnection')->andReturn($connection);
        $di['mod_service'] = $di->protect(fn () => $invoiceService);
        $adapter->setDi($di);

        $form = invokePrivateMethod($adapter, '_generateForm', [$invoice]);

        expect($form)->toContain('https://billing.example/ipn.php?gateway_id=3&invoice_id=15');
    });

    test('ignores an event created by another FOSSBilling Stripe gateway', function (): void {
        $tx = buildTransaction();
        $tx->id = 550;

        $rawBody = json_encode([
            'type' => 'payment_intent.succeeded',
            'id' => 'evt_wrong_gateway',
            'data' => ['object' => [
                'id' => 'pi_gateway_3',
                'status' => 'succeeded',
                'amount' => 1500,
                'currency' => 'usd',
                'metadata' => [
                    'invoice_id' => '10',
                    'client_id' => '3',
                    'gateway_id' => '3',
                ],
            ]],
        ]);

        ['em' => $em] = buildEntityManagerMocks();
        $em->shouldReceive('remove')->once()->with($tx);
        $em->shouldReceive('flush')->once();

        $di = container();
        $di['em'] = $em;
        $this->adapter->setDi($di);

        $data = [
            'http_raw_post_data' => $rawBody,
            'server' => ['HTTP_STRIPE_SIGNATURE' => signStripeWebhookPayload($rawBody)],
            'get' => [],
            'post' => [],
        ];

        invokePrivateMethod($this->adapter, 'processWebhookEvent', [
            Mockery::mock(),
            $tx,
            $data,
            10,
        ]);
    });

    test('reads copied subscription metadata from recurring invoices', function (): void {
        $event = (object) [
            'type' => 'invoice.paid',
            'data' => (object) ['object' => (object) [
                'parent' => (object) [
                    'subscription_details' => (object) [
                        'metadata' => (object) ['gateway_id' => '3'],
                    ],
                ],
            ]],
        ];

        expect(invokePrivateMethod($this->adapter, 'eventBelongsToGateway', [$event, 3]))->toBeTrue()
            ->and(invokePrivateMethod($this->adapter, 'eventBelongsToGateway', [$event, 10]))->toBeFalse();
    });

    test('resolves gateway ownership from the invoice for legacy Stripe objects', function (): void {
        $event = (object) [
            'type' => 'payment_intent.succeeded',
            'data' => (object) ['object' => (object) [
                'metadata' => (object) ['invoice_id' => '10'],
            ]],
        ];

        $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
        $dbalMock->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT client_id, gateway_transaction_id/'), Mockery::any())->byDefault()->andReturn(false);
        $dbalMock->shouldReceive('fetchOne')
            ->twice()
            ->with('SELECT gateway_id FROM invoice WHERE id = :id', ['id' => 10])
            ->andReturn('3');

        $di = container();
        $di['em']->shouldReceive('getConnection')->andReturn($dbalMock);
        $this->adapter->setDi($di);

        expect(invokePrivateMethod($this->adapter, 'eventBelongsToGateway', [$event, 3]))->toBeTrue()
            ->and(invokePrivateMethod($this->adapter, 'eventBelongsToGateway', [$event, 10]))->toBeFalse();
    });

    test('resolves gateway ownership from a legacy local subscription', function (): void {
        $event = (object) [
            'type' => 'customer.subscription.updated',
            'data' => (object) ['object' => (object) [
                'id' => 'sub_legacy',
            ]],
        ];

        $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
        $dbalMock->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT client_id, gateway_transaction_id/'), Mockery::any())->byDefault()->andReturn(false);
        $dbalMock->shouldReceive('fetchOne')
            ->twice()
            ->with('SELECT pay_gateway_id FROM subscription WHERE sid = :sid', ['sid' => 'sub_legacy'])
            ->andReturn('3');

        $di = container();
        $di['em']->shouldReceive('getConnection')->andReturn($dbalMock);
        $this->adapter->setDi($di);

        expect(invokePrivateMethod($this->adapter, 'eventBelongsToGateway', [$event, 3]))->toBeTrue()
            ->and(invokePrivateMethod($this->adapter, 'eventBelongsToGateway', [$event, 10]))->toBeFalse();
    });
});

describe('applyOneTimePayment already-paid guard', function (): void {
    test('records a distinct charge against an already paid invoice as wallet credit', function (): void {
        $invoice = createEntity(Invoice::class, ['id' => 42, 'client_id' => 7, 'status' => Invoice::STATUS_PAID]);
        $tx = buildTransaction();
        $tx->id = 600;
        $tx->amount = '50.00';
        $client = createEntity(Box\Mod\Client\Entity\Client::class, ['id' => 7]);
        ['em' => $em] = buildEntityManagerMocks();
        $clientRepo = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
        $clientRepo->shouldReceive('find')->with(7)->andReturn($client);
        $em->shouldReceive('getRepository')->with(Box\Mod\Client\Entity\Client::class)->andReturn($clientRepo);
        $invoiceService = Mockery::mock();
        $invoiceService->shouldReceive('recordGatewayPayment')->once()->with($tx, $client, 'pi_test123', 'Stripe transaction pi_test123', 'transaction', '600')->andReturn(true);
        $di = container();
        $di['em'] = $em;
        $di['mod_service'] = $di->protect(fn () => $invoiceService);
        $this->adapter->setDi($di);

        expect(invokePrivateMethod($this->adapter, 'applyOneTimePayment', [$tx, $invoice, (object) ['id' => 'pi_test123']]))->toBeTrue();
    });
});

test('checkout buyer details are encoded as JS string literals', function (): void {
    // HTML entities are never decoded inside <script>, so HTML-escaping would
    // corrupt the data sent to Stripe (issue #4305).
    $encoded = invokePrivateMethod($this->adapter, 'encodeJsString', ["O'Brien & <Sons>"]);

    expect($encoded)->toBe('"O\u0027Brien \u0026 \u003CSons\u003E"')
        ->and(json_decode($encoded))->toBe("O'Brien & <Sons>")
        ->and($encoded)->not->toContain('</script>');
});

describe('processTransaction payload handling', function (): void {
    test('rejects an empty payload with a clear error instead of stalling', function (): void {
        $tx = createEntity(Transaction::class, ['id' => 7]);

        ['em' => $em, 'txRepo' => $txRepo] = buildEntityManagerMocks();
        $txRepo->shouldReceive('find')->with(7)->andReturn($tx);

        $di = container();
        $di['em'] = $em;
        $this->adapter->setDi($di);

        $apiAdmin = (new ReflectionClass(FOSSBilling\Core\Api\Proxy::class))->newInstanceWithoutConstructor();

        try {
            $this->adapter->processTransaction($apiAdmin, 7, [], 1);
            expect(false)->toBeTrue('empty Stripe payloads must throw');
        } catch (Payment_Exception $e) {
            expect($e->getMessage())->toBe('Stripe payment data is missing.')
                ->and($e->getCode())->toBe(7020);
        }
    });
});

describe('getAmountInMinorUnits charges the balance due in Stripe currency rules', function (): void {
    // Stripe lists "BIF CLP DJF GNF JPY KMF KRW MGA PYG RWF UGX VND VUV XAF XOF XPF" as zero-decimal, but its
    // special-cases row requires UGX charges ×100, like ISK (https://docs.stripe.com/currencies). Symfony Intl
    // reports COP, HUF, IDR, ISK, PKR, UGX and others with no decimals, but Stripe expects them ×100.
    test('sends the invoice balance due in the unit Stripe expects', function (string $currency, int $expected): void {
        $invoice = createEntity(Invoice::class);
        $invoice->id = 5;
        $invoice->currency = $currency;

        $invoiceService = Mockery::mock();
        $invoiceService->shouldReceive('getBalanceDue')->with($invoice)->andReturn(1000.0);
        $di = container();
        $di['mod_service'] = $di->protect(fn ($module) => $invoiceService);
        $this->adapter->setDi($di);

        expect($this->adapter->getAmountInMinorUnits($invoice))->toBe($expected);
    })->with([
        'USD' => ['USD', 100000],
        'JPY (zero-decimal)' => ['JPY', 1000],
        'KWD (three-decimal)' => ['KWD', 1000000],
        'BHD (three-decimal)' => ['BHD', 1000000],
        'COP' => ['COP', 100000],
        'HUF' => ['HUF', 100000],
        'IDR' => ['IDR', 100000],
        'ISK (two-decimal representation)' => ['ISK', 100000],
        'PKR' => ['PKR', 100000],
        'UGX (two-decimal representation)' => ['UGX', 100000],
        'AFN' => ['AFN', 100000],
        'YER' => ['YER', 100000],
        'TWD (two-decimal for charges)' => ['TWD', 100000],
        'unknown code falls back to two decimals' => ['XXX', 100000],
        'lowercase USD' => ['usd', 100000],
        'lowercase JPY' => ['jpy', 1000],
    ]);

    test('reads Stripe amounts back in the same unit', function (string $currency, int $minorUnits, float $expected): void {
        expect(invokePrivateMethod($this->adapter, 'getAmountFromMinorUnits', [$minorUnits, $currency]))->toBe($expected);
    })->with([
        'USD' => ['USD', 100000, 1000.0],
        'JPY (zero-decimal)' => ['JPY', 1000, 1000.0],
        'KWD (three-decimal)' => ['KWD', 1000000, 1000.0],
        'HUF' => ['HUF', 100000, 1000.0],
        'UGX (two-decimal representation)' => ['UGX', 100000, 1000.0],
        'unknown code falls back to two decimals' => ['XXX', 100000, 1000.0],
        'lowercase currency' => ['usd', 100000, 1000.0],
    ]);
});

describe('Stripe refunds', function (): void {
    test('advertises refund support', function (): void {
        expect(Payment_Adapter_Stripe::supportsRefunds())->toBeTrue();
    });

    test('refunds a PaymentIntent with converted minor units', function (): void {
        $refunds = Mockery::mock();
        $refunds->shouldReceive('create')
            ->once()
            ->with(
                Mockery::on(fn (array $p): bool => $p['payment_intent'] === 'pi_123' && $p['amount'] === 1050 && ($p['metadata']['invoice_id'] ?? null) === '5'),
                Mockery::on(fn (array $o): bool => str_starts_with((string) ($o['idempotency_key'] ?? ''), 'refund_'))
            )
            ->andReturn((object) ['id' => 're_123']);

        $stripe = Mockery::mock(StripeClient::class);
        $stripeV1 = Mockery::mock();
        $stripe->v1 = $stripeV1;
        $stripeV1->refunds = $refunds;
        setPrivateProperty($this->adapter, 'stripe', $stripe);

        expect($this->adapter->refundPayment('pi_123', 10.50, 'USD', ['invoice_id' => '5']))->toBe('re_123');
    });

    test('refunds a charge directly and respects zero-decimal currencies', function (): void {
        $refunds = Mockery::mock();
        $refunds->shouldReceive('create')
            ->once()
            ->with(
                Mockery::on(fn (array $p): bool => ($p['charge'] ?? null) === 'ch_123' && $p['amount'] === 1000),
                Mockery::any())
            ->andReturn((object) ['id' => 're_456']);

        $stripe = Mockery::mock(StripeClient::class);
        $stripeV1 = Mockery::mock();
        $stripe->v1 = $stripeV1;
        $stripeV1->refunds = $refunds;
        setPrivateProperty($this->adapter, 'stripe', $stripe);

        expect($this->adapter->refundPayment('ch_123', 1000, 'JPY'))->toBe('re_456');
    });

    test('resolves a Stripe invoice to its payment intent', function (): void {
        $invoices = Mockery::mock();
        $invoices->shouldReceive('retrieve')->once()->with('in_123', ['expand' => ['payments']])->andReturn((object) ['payment_intent' => 'pi_inv', 'charge' => null]);

        $refunds = Mockery::mock();
        $refunds->shouldReceive('create')
            ->once()
            ->with(Mockery::on(fn (array $p): bool => ($p['payment_intent'] ?? null) === 'pi_inv' && $p['amount'] === 2000), Mockery::any())
            ->andReturn((object) ['id' => 're_789']);

        $stripe = Mockery::mock(StripeClient::class);
        $stripeV1 = Mockery::mock();
        $stripe->v1 = $stripeV1;
        $stripeV1->invoices = $invoices;
        $stripeV1->refunds = $refunds;
        setPrivateProperty($this->adapter, 'stripe', $stripe);

        expect($this->adapter->refundPayment('in_123', 20.00, 'USD'))->toBe('re_789');
    });

    test('rejects transaction ids that cannot be refunded', function (): void {
        expect(fn () => $this->adapter->refundPayment('seti_123', 5.00, 'USD'))->toThrow(Payment_Exception::class);
        expect(fn () => $this->adapter->refundPayment('pi_123', 0, 'USD'))->toThrow(Payment_Exception::class);
    });

    test('wraps Stripe API failures', function (): void {
        $refunds = Mockery::mock();
        $refunds->shouldReceive('create')->once()->andThrow(new Stripe\Exception\InvalidRequestException('Already refunded', 400));

        $stripe = Mockery::mock(StripeClient::class);
        $stripeV1 = Mockery::mock();
        $stripe->v1 = $stripeV1;
        $stripeV1->refunds = $refunds;
        setPrivateProperty($this->adapter, 'stripe', $stripe);

        expect(fn () => $this->adapter->refundPayment('pi_123', 5.00, 'USD'))->toThrow(Payment_Exception::class, 'Stripe refund failed');
    });

    test('refund webhooks are acknowledged without keeping a transaction', function (): void {
        expect(Payment_Adapter_Stripe::HANDLED_EVENT_TYPES)->toContain('charge.refunded')
            ->and(Payment_Adapter_Stripe::HANDLED_EVENT_TYPES)->toContain('refund.created');

        $tx = buildTransaction();
        $event = (object) ['id' => 'evt_1', 'type' => 'refund.created', 'data' => (object) ['object' => (object) ['id' => 're_1']]];
        expect(invokePrivateMethod($this->adapter, 'handleRefundWebhook', [$tx, $event]))->toBeFalse()
            ->and($tx->getTxnId())->toBe('re_1');
    });
});

describe('listRefundsForTransaction', function (): void {
    test('maps actionable refunds and skips failed ones', function (): void {
        $refunds = Mockery::mock();
        $refunds->shouldReceive('all')
            ->once()
            ->with(['payment_intent' => 'pi_123', 'limit' => 100])
            ->andReturn((object) ['data' => [
                (object) ['id' => 're_1', 'amount' => 1050, 'currency' => 'usd', 'status' => 'succeeded', 'metadata' => (object) ['invoice_id' => '5', 'lines' => '12:1']],
                (object) ['id' => 're_2', 'amount' => 500, 'currency' => 'usd', 'status' => 'failed', 'metadata' => (object) []],
                (object) ['id' => 're_3', 'amount' => 200, 'currency' => 'usd', 'status' => 'pending', 'metadata' => (object) []],
            ]]);

        $stripe = Mockery::mock(StripeClient::class);
        $stripeV1 = Mockery::mock();
        $stripe->v1 = $stripeV1;
        $stripeV1->refunds = $refunds;
        setPrivateProperty($this->adapter, 'stripe', $stripe);

        expect($this->adapter->listRefundsForTransaction('pi_123', 'USD'))->toBe([
            ['id' => 're_1', 'amount' => 10.5, 'invoice_id' => '5', 'lines' => '12:1'],
            ['id' => 're_3', 'amount' => 2.0, 'invoice_id' => null, 'lines' => null],
        ]);
    });

    test('resolves a Stripe invoice before listing', function (): void {
        $invoices = Mockery::mock();
        $invoices->shouldReceive('retrieve')->once()->with('in_123', ['expand' => ['payments']])->andReturn((object) ['payment_intent' => 'pi_inv', 'charge' => null]);

        $refunds = Mockery::mock();
        $refunds->shouldReceive('all')->once()->with(['payment_intent' => 'pi_inv', 'limit' => 100])->andReturn((object) ['data' => []]);

        $stripe = Mockery::mock(StripeClient::class);
        $stripeV1 = Mockery::mock();
        $stripe->v1 = $stripeV1;
        $stripeV1->invoices = $invoices;
        $stripeV1->refunds = $refunds;
        setPrivateProperty($this->adapter, 'stripe', $stripe);

        expect($this->adapter->listRefundsForTransaction('in_123', 'USD'))->toBe([]);
    });
});

describe('handleRefundCreatedWebhook', function (): void {
    test('ignores refunds that originated in FOSSBilling', function (): void {
        $tx = buildTransaction();
        $refund = (object) [
            'id' => 're_1',
            'amount' => 2000,
            'currency' => 'usd',
            'charge' => 'ch_1',
            'payment_intent' => 'pi_1',
            'metadata' => (object) ['gateway_id' => '1', 'invoice_id' => '5'],
        ];
        $event = (object) ['id' => 'evt_1', 'type' => 'refund.created', 'data' => (object) ['object' => $refund]];

        $this->adapter->setDi(container());

        $result = invokePrivateMethod($this->adapter, 'handleRefundCreatedWebhook', [$tx, $event, 1]);

        expect($result)->toBeFalse();
    });

    test('records a full dashboard refund as a credit note', function (): void {
        $tx = buildTransaction();
        $refund = (object) [
            'id' => 're_9',
            'amount' => 2000,
            'currency' => 'usd',
            'charge' => 'ch_9',
            'payment_intent' => 'pi_9',
            'metadata' => (object) [],
        ];
        $event = (object) ['id' => 'evt_9', 'type' => 'refund.created', 'data' => (object) ['object' => $refund]];

        $payGateway = createEntity(PayGateway::class);
        setEntityId($payGateway, 1);

        $invoiceModel = createEntity(Invoice::class);
        $invoiceModel->id = 5;
        $invoiceModel->currency = 'USD';
        $invoiceModel->setStatus(Invoice::STATUS_PAID);
        $invoiceModel->setGateway($payGateway);

        $paymentTx = buildTransaction();
        $paymentTx->setTxnId('pi_9');
        $paymentTx->setGateway($payGateway);
        $paymentTx->setInvoice($invoiceModel);

        ['em' => $em, 'txRepo' => $txRepo, 'invoiceRepo' => $invoiceRepo] = buildEntityManagerMocks();
        $txRepo->shouldReceive('findOneByTxnIdAndGatewayId')->once()->with('pi_9', 1)->andReturn($paymentTx);
        $invoiceRepo->shouldReceive('find')->once()->with(5)->andReturn($invoiceModel);

        $invoiceService = Mockery::mock();
        $invoiceService->shouldReceive('getTotalWithTax')->once()->with($invoiceModel)->andReturn(20.0);
        $invoiceService->shouldReceive('refundInvoice')
            ->once()
            ->with($invoiceModel, 'Recorded from Stripe dashboard refund re_9', null, ['gateway_refund' => false, 'gateway_returned' => true])
            ->andReturn(7);

        $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
        $dbalMock->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT client_id, gateway_transaction_id/'), Mockery::any())->byDefault()->andReturn(false);
        expectStripeObjectLock($dbalMock, 're_9', 1);

        $di = container();
        $em->shouldReceive('getConnection')->andReturn($dbalMock);
        $di['em'] = $em;
        $di['logger'] = new Tests\Helpers\TestLogger();
        $di['mod_service'] = $di->protect(fn ($module, $service = null) => $invoiceService);
        $this->adapter->setDi($di);

        $result = invokePrivateMethod($this->adapter, 'handleRefundCreatedWebhook', [$tx, $event, 1]);

        expect($result)->toBeFalse();
    });

    test('leaves partial dashboard refunds for the admin', function (): void {
        $tx = buildTransaction();
        $refund = (object) [
            'id' => 're_9',
            'amount' => 500,
            'currency' => 'usd',
            'charge' => 'ch_9',
            'payment_intent' => 'pi_9',
            'metadata' => (object) [],
        ];
        $event = (object) ['id' => 'evt_9', 'type' => 'refund.created', 'data' => (object) ['object' => $refund]];

        $payGateway = createEntity(PayGateway::class);
        setEntityId($payGateway, 1);

        $invoiceModel = createEntity(Invoice::class);
        $invoiceModel->id = 5;
        $invoiceModel->currency = 'USD';
        $invoiceModel->setStatus(Invoice::STATUS_PAID);
        $invoiceModel->setGateway($payGateway);

        $paymentTx = buildTransaction();
        $paymentTx->setTxnId('pi_9');
        $paymentTx->setGateway($payGateway);
        $paymentTx->setInvoice($invoiceModel);

        ['em' => $em, 'txRepo' => $txRepo, 'invoiceRepo' => $invoiceRepo] = buildEntityManagerMocks();
        $txRepo->shouldReceive('findOneByTxnIdAndGatewayId')->once()->with('pi_9', 1)->andReturn($paymentTx);
        $invoiceRepo->shouldReceive('find')->once()->with(5)->andReturn($invoiceModel);

        $invoiceService = Mockery::mock();
        $invoiceService->shouldReceive('getTotalWithTax')->once()->andReturn(20.0);
        $invoiceService->shouldNotReceive('refundInvoice');

        $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
        $dbalMock->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT client_id, gateway_transaction_id/'), Mockery::any())->byDefault()->andReturn(false);
        expectStripeObjectLock($dbalMock, 're_9', 1);

        $di = container();
        $em->shouldReceive('getConnection')->andReturn($dbalMock);
        $di['em'] = $em;
        $di['logger'] = new Tests\Helpers\TestLogger();
        $di['mod_service'] = $di->protect(fn ($module, $service = null) => $invoiceService);
        $this->adapter->setDi($di);

        $result = invokePrivateMethod($this->adapter, 'handleRefundCreatedWebhook', [$tx, $event, 1]);

        expect($result)->toBeFalse();
    });
});

describe('handleRefundCreatedWebhook races', function (): void {
    test('ignores the webhook when a concurrent refund settled the invoice first', function (): void {
        $tx = buildTransaction();
        $refund = (object) [
            'id' => 're_9',
            'amount' => 2000,
            'currency' => 'usd',
            'charge' => 'ch_9',
            'payment_intent' => 'pi_9',
            'metadata' => (object) [],
        ];
        $event = (object) ['id' => 'evt_9', 'type' => 'refund.created', 'data' => (object) ['object' => $refund]];

        $payGateway = createEntity(PayGateway::class);
        setEntityId($payGateway, 1);

        $invoiceModel = createEntity(Invoice::class);
        $invoiceModel->id = 5;
        $invoiceModel->currency = 'USD';
        $invoiceModel->setStatus(Invoice::STATUS_PAID);
        $invoiceModel->setGateway($payGateway);

        $settledInvoice = createEntity(Invoice::class);
        $settledInvoice->id = 5;
        $settledInvoice->currency = 'USD';
        $settledInvoice->setStatus(Invoice::STATUS_REFUNDED);
        $settledInvoice->setGateway($payGateway);

        $paymentTx = buildTransaction();
        $paymentTx->setTxnId('pi_9');
        $paymentTx->setGateway($payGateway);
        $paymentTx->setInvoice($invoiceModel);

        ['em' => $em, 'txRepo' => $txRepo, 'invoiceRepo' => $invoiceRepo] = buildEntityManagerMocks();
        $txRepo->shouldReceive('findOneByTxnIdAndGatewayId')->once()->with('pi_9', 1)->andReturn($paymentTx);
        $invoiceRepo->shouldReceive('find')->twice()->with(5)->andReturn($invoiceModel, $settledInvoice);

        $invoiceService = Mockery::mock();
        $invoiceService->shouldReceive('getTotalWithTax')->once()->andReturn(20.0);
        $invoiceService->shouldReceive('refundInvoice')
            ->once()
            ->andThrow(new FOSSBilling\Core\Exception\InformationException('Only paid invoices can be refunded'));

        $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
        $dbalMock->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT client_id, gateway_transaction_id/'), Mockery::any())->byDefault()->andReturn(false);
        expectStripeObjectLock($dbalMock, 're_9', 1);

        $di = container();
        $em->shouldReceive('getConnection')->andReturn($dbalMock);
        $di['em'] = $em;
        $di['logger'] = new Tests\Helpers\TestLogger();
        $di['mod_service'] = $di->protect(fn ($module, $service = null) => $invoiceService);
        $this->adapter->setDi($di);

        $result = invokePrivateMethod($this->adapter, 'handleRefundCreatedWebhook', [$tx, $event, 1]);

        expect($result)->toBeFalse()->and($tx->getStatus())->toBe(Transaction::STATUS_RECEIVED);
    });
});

describe('resolveRefundTargetForStripeInvoice', function (): void {
    test('resolves through the payments list when legacy fields are absent', function (): void {
        $invoices = Mockery::mock();
        $invoices->shouldReceive('retrieve')->once()->with('in_456', ['expand' => ['payments']])->andReturn((object) [
            'payment_intent' => null,
            'charge' => null,
            'payments' => (object) ['data' => [(object) ['status' => 'paid', 'payment' => (object) ['type' => 'payment_intent', 'payment_intent' => 'pi_from_list']]]],
        ]);

        $refunds = Mockery::mock();
        $refunds->shouldReceive('create')
            ->once()
            ->with(
                Mockery::on(fn (array $p): bool => ($p['payment_intent'] ?? null) === 'pi_from_list'),
                Mockery::any())
            ->andReturn((object) ['id' => 're_1']);

        $stripe = Mockery::mock(StripeClient::class);
        $stripeV1 = Mockery::mock();
        $stripe->v1 = $stripeV1;
        $stripeV1->invoices = $invoices;
        $stripeV1->refunds = $refunds;
        setPrivateProperty($this->adapter, 'stripe', $stripe);

        expect($this->adapter->refundPayment('in_456', 20.00, 'USD'))->toBe('re_1');
    });

    test('resolves an expanded payment object through its id', function (): void {
        $invoices = Mockery::mock();
        $invoices->shouldReceive('retrieve')->once()->with('in_789', ['expand' => ['payments']])->andReturn((object) [
            'payments' => (object) ['data' => [(object) ['payment' => (object) ['id' => 'ch_expanded', 'object' => 'charge']]]],
        ]);

        $refunds = Mockery::mock();
        $refunds->shouldReceive('create')
            ->once()
            ->with(
                Mockery::on(fn (array $p): bool => ($p['charge'] ?? null) === 'ch_expanded'),
                Mockery::any())
            ->andReturn((object) ['id' => 're_2']);

        $stripe = Mockery::mock(StripeClient::class);
        $stripeV1 = Mockery::mock();
        $stripe->v1 = $stripeV1;
        $stripeV1->invoices = $invoices;
        $stripeV1->refunds = $refunds;
        setPrivateProperty($this->adapter, 'stripe', $stripe);

        expect($this->adapter->refundPayment('in_789', 20.00, 'USD'))->toBe('re_2');
    });

    test('resolves the wrapped payment reference and skips unpaid entries', function (): void {
        $invoices = Mockery::mock();
        $invoices->shouldReceive('retrieve')->once()->with('in_321', ['expand' => ['payments']])->andReturn((object) [
            'payment_intent' => null,
            'charge' => null,
            'payments' => (object) ['data' => [
                (object) ['status' => 'open', 'payment' => (object) ['type' => 'payment_intent', 'payment_intent' => 'pi_open']],
                (object) ['status' => 'canceled', 'payment' => (object) ['type' => 'charge', 'charge' => 'ch_dead']],
                (object) ['status' => 'paid', 'payment' => (object) ['type' => 'payment_intent', 'payment_intent' => 'pi_wrap']],
            ]],
        ]);

        $refunds = Mockery::mock();
        $refunds->shouldReceive('create')
            ->once()
            ->with(
                Mockery::on(fn (array $p): bool => ($p['payment_intent'] ?? null) === 'pi_wrap'),
                Mockery::any())
            ->andReturn((object) ['id' => 're_3']);

        $stripe = Mockery::mock(StripeClient::class);
        $stripeV1 = Mockery::mock();
        $stripe->v1 = $stripeV1;
        $stripeV1->invoices = $invoices;
        $stripeV1->refunds = $refunds;
        setPrivateProperty($this->adapter, 'stripe', $stripe);

        expect($this->adapter->refundPayment('in_321', 20.00, 'USD'))->toBe('re_3');
    });

    test('resolves an expanded object nested in the payment wrapper', function (): void {
        $invoices = Mockery::mock();
        $invoices->shouldReceive('retrieve')->once()->with('in_654', ['expand' => ['payments']])->andReturn((object) [
            'payment_intent' => null,
            'charge' => null,
            'payments' => (object) ['data' => [
                (object) ['status' => 'paid', 'payment' => (object) ['type' => 'payment_intent', 'payment_intent' => (object) ['id' => 'pi_nested', 'object' => 'payment_intent']]],
            ]],
        ]);

        $refunds = Mockery::mock();
        $refunds->shouldReceive('create')
            ->once()
            ->with(
                Mockery::on(fn (array $p): bool => ($p['payment_intent'] ?? null) === 'pi_nested'),
                Mockery::any())
            ->andReturn((object) ['id' => 're_4']);

        $stripe = Mockery::mock(StripeClient::class);
        $stripeV1 = Mockery::mock();
        $stripe->v1 = $stripeV1;
        $stripeV1->invoices = $invoices;
        $stripeV1->refunds = $refunds;
        setPrivateProperty($this->adapter, 'stripe', $stripe);

        expect($this->adapter->refundPayment('in_654', 20.00, 'USD'))->toBe('re_4');
    });

    test('throws when only unpaid invoice payments exist', function (): void {
        $invoices = Mockery::mock();
        $invoices->shouldReceive('retrieve')->once()->with('in_987', ['expand' => ['payments']])->andReturn((object) [
            'payment_intent' => null,
            'charge' => null,
            'payments' => (object) ['data' => [
                (object) ['status' => 'open', 'payment' => (object) ['type' => 'payment_intent', 'payment_intent' => 'pi_open']],
            ]],
        ]);

        $stripe = Mockery::mock(StripeClient::class);
        $stripeV1 = Mockery::mock();
        $stripe->v1 = $stripeV1;
        $stripeV1->invoices = $invoices;
        setPrivateProperty($this->adapter, 'stripe', $stripe);

        expect(fn (): string => $this->adapter->refundPayment('in_987', 20.00, 'USD'))->toThrow(Payment_Exception::class, 'has no refundable payment');
    });
});

describe('refund idempotency keys', function (): void {
    test('issues distinct keys per refunded line selection', function (): void {
        $capturedKeys = [];
        $refunds = Mockery::mock();
        $refunds->shouldReceive('create')->times(3)->andReturnUsing(function (array $params, array $opts) use (&$capturedKeys): object {
            $capturedKeys[] = $opts['idempotency_key'] ?? null;

            return (object) ['id' => 're_x'];
        });

        $stripe = Mockery::mock(StripeClient::class);
        $stripeV1 = Mockery::mock();
        $stripe->v1 = $stripeV1;
        $stripeV1->refunds = $refunds;
        setPrivateProperty($this->adapter, 'stripe', $stripe);

        $base = ['invoice_id' => '5', 'gateway_id' => '1'];
        $this->adapter->refundPayment('pi_1', 10.00, 'USD', $base + ['lines' => '12:1']);
        $this->adapter->refundPayment('pi_1', 10.00, 'USD', $base + ['lines' => '13:1']);
        $this->adapter->refundPayment('pi_1', 10.00, 'USD', $base + ['lines' => '12:1']);

        expect($capturedKeys)->toHaveCount(3)
            ->and($capturedKeys[0])->not->toBe($capturedKeys[1])
            ->and($capturedKeys[0])->toBe($capturedKeys[2]);
    });
});

describe('handleRefundCreatedWebhook invoice payment fallback', function (): void {
    test('records a subscription dashboard refund resolved through the invoice payment list', function (): void {
        $tx = buildTransaction();
        $refund = (object) [
            'id' => 're_9',
            'amount' => 2000,
            'currency' => 'usd',
            'charge' => 'ch_sub',
            'payment_intent' => 'pi_sub',
            'metadata' => (object) [],
        ];
        $event = (object) ['id' => 'evt_9', 'type' => 'refund.created', 'data' => (object) ['object' => $refund]];

        $payGateway = createEntity(PayGateway::class);
        setEntityId($payGateway, 1);

        $invoiceModel = createEntity(Invoice::class);
        $invoiceModel->id = 5;
        $invoiceModel->currency = 'USD';
        $invoiceModel->setStatus(Invoice::STATUS_PAID);
        $invoiceModel->setGateway($payGateway);

        $paymentTx = buildTransaction();
        $paymentTx->setTxnId('in_9');
        $paymentTx->setGateway($payGateway);
        $paymentTx->setInvoice($invoiceModel);

        ['em' => $em, 'txRepo' => $txRepo, 'invoiceRepo' => $invoiceRepo] = buildEntityManagerMocks();
        $txRepo->shouldReceive('findOneByTxnIdAndGatewayId')->times(3)->andReturnUsing(
            fn (string $txnId, int $gatewayId): ?object => $txnId === 'in_9' ? $paymentTx : null
        );
        $invoiceRepo->shouldReceive('find')->once()->with(5)->andReturn($invoiceModel);

        $charges = Mockery::mock();
        $charges->shouldReceive('retrieve')->once()->with('ch_sub', [])->andReturn((object) ['payment_intent' => 'pi_sub']);

        $invoicePayments = Mockery::mock();
        $invoicePayments->shouldReceive('all')
            ->once()
            ->with(['payment' => ['type' => 'payment_intent', 'payment_intent' => 'pi_sub'], 'limit' => 1])
            ->andReturn((object) ['data' => [(object) ['invoice' => 'in_9']]]);

        $invoiceService = Mockery::mock();
        $invoiceService->shouldReceive('getTotalWithTax')->once()->with($invoiceModel)->andReturn(20.0);
        $invoiceService->shouldReceive('refundInvoice')
            ->once()
            ->with($invoiceModel, 'Recorded from Stripe dashboard refund re_9', null, ['gateway_refund' => false, 'gateway_returned' => true])
            ->andReturn(7);

        $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
        $dbalMock->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT client_id, gateway_transaction_id/'), Mockery::any())->byDefault()->andReturn(false);
        expectStripeObjectLock($dbalMock, 're_9', 1);

        $stripe = Mockery::mock(StripeClient::class);
        $stripeV1 = Mockery::mock();
        $stripe->v1 = $stripeV1;
        $stripeV1->charges = $charges;
        $stripeV1->invoicePayments = $invoicePayments;
        setPrivateProperty($this->adapter, 'stripe', $stripe);

        $di = container();
        $em->shouldReceive('getConnection')->andReturn($dbalMock);
        $di['em'] = $em;
        $di['logger'] = new Tests\Helpers\TestLogger();
        $di['mod_service'] = $di->protect(fn ($module, $service = null) => $invoiceService);
        $this->adapter->setDi($di);

        expect(invokePrivateMethod($this->adapter, 'handleRefundCreatedWebhook', [$tx, $event, 1]))->toBeFalse();
    });

    test('ignores the refund when the invoice payment list is empty', function (): void {
        $tx = buildTransaction();
        $refund = (object) [
            'id' => 're_9',
            'amount' => 2000,
            'currency' => 'usd',
            'charge' => 'ch_sub',
            'payment_intent' => 'pi_unknown',
            'metadata' => (object) [],
        ];
        $event = (object) ['id' => 'evt_9', 'type' => 'refund.created', 'data' => (object) ['object' => $refund]];

        ['em' => $em, 'txRepo' => $txRepo] = buildEntityManagerMocks();
        $txRepo->shouldReceive('findOneByTxnIdAndGatewayId')->twice()->andReturn(null);

        $charges = Mockery::mock();
        $charges->shouldReceive('retrieve')->once()->with('ch_sub', [])->andReturn((object) ['payment_intent' => 'pi_unknown']);

        $invoicePayments = Mockery::mock();
        $invoicePayments->shouldReceive('all')->once()->andReturn((object) ['data' => []]);

        $invoiceService = Mockery::mock();
        $invoiceService->shouldNotReceive('refundInvoice');

        $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
        $dbalMock->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT client_id, gateway_transaction_id/'), Mockery::any())->byDefault()->andReturn(false);
        expectStripeObjectLock($dbalMock, 're_9', 1);

        $stripe = Mockery::mock(StripeClient::class);
        $stripeV1 = Mockery::mock();
        $stripe->v1 = $stripeV1;
        $stripeV1->charges = $charges;
        $stripeV1->invoicePayments = $invoicePayments;
        setPrivateProperty($this->adapter, 'stripe', $stripe);

        $di = container();
        $em->shouldReceive('getConnection')->andReturn($dbalMock);
        $di['em'] = $em;
        $di['logger'] = new Tests\Helpers\TestLogger();
        $di['mod_service'] = $di->protect(fn ($module, $service = null) => $invoiceService);
        $this->adapter->setDi($di);

        expect(invokePrivateMethod($this->adapter, 'handleRefundCreatedWebhook', [$tx, $event, 1]))->toBeFalse();
    });
});

test('getAmountInCents keeps the full total for subscription pricing', function (): void {
    $invoice = createEntity(Invoice::class);
    $invoice->id = 5;
    $invoice->currency = 'USD';

    $invoiceService = Mockery::mock();
    $invoiceService->shouldReceive('getTotalWithTax')->once()->with($invoice)->andReturn(100.00);
    $invoiceService->shouldNotReceive('getBalanceDue');
    $di = container();
    $di['mod_service'] = $di->protect(fn ($module) => $invoiceService);
    $this->adapter->setDi($di);

    expect($this->adapter->getAmountInCents($invoice))->toBe(10000);
});

describe('setup first charge recording', function (): void {
    test('an unpaid first charge records nothing on the setup transaction', function (): void {
        $invoice = createEntity(Invoice::class, ['id' => 94, 'client_id' => 5, 'currency' => 'USD', 'issued' => true]);

        $setupIntent = Stripe\SetupIntent::constructFrom([
            'id' => 'seti_unpaid_first',
            'status' => 'succeeded',
            'payment_method' => 'pm_unpaid',
            'customer' => 'cus_unpaid',
            'metadata' => ['invoice_id' => '94', 'gateway_id' => '1', 'price_id' => 'price_unpaid'],
        ]);

        $setupIntentsMock = Mockery::mock();
        $setupIntentsMock->shouldReceive('retrieve')->once()->with('seti_unpaid_first', [])->andReturn($setupIntent);

        // The first charge is still open at Stripe: nothing has moved.
        $latestInvoice = Stripe\Invoice::constructFrom(['id' => 'in_unpaid', 'status' => 'open', 'amount_paid' => 0, 'currency' => 'usd']);
        $subscription = Stripe\Subscription::constructFrom(['id' => 'sub_unpaid', 'latest_invoice' => $latestInvoice]);
        $subscriptionsMock = Mockery::mock();
        $subscriptionsMock->shouldReceive('create')->once()->andReturn($subscription);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->setupIntents = $setupIntentsMock;
        $stripeMockV1->subscriptions = $subscriptionsMock;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $tx = buildTransaction();
        $tx->id = 703;

        ['em' => $em] = buildEntityManagerMocks();
        $di = container();
        $di['em'] = $em;
        $subscriptionService = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
        $subscriptionService->shouldReceive('getSubscriptionPeriod')->andReturn('1Y');
        $di['mod_service'] = $di->protect(Tests\Helpers\moduleService(['invoice:subscription' => $subscriptionService]));
        $this->adapter->setDi($di);

        $apiAdmin = Mockery::mock();
        $apiAdmin->shouldReceive('invoice_subscription_create')->once()->andReturn(1);
        $apiAdmin->shouldNotReceive('client_balance_add_funds');

        invokePrivateMethod($this->adapter, 'processSetupIntent', [
            $apiAdmin,
            $tx,
            $invoice,
            ['get' => ['setup_intent' => 'seti_unpaid_first']],
            1,
        ]);

        expect($tx->status)->toBe(Transaction::STATUS_PROCESSED)
            ->and($tx->amount)->toBe('0');
    });

    test('a paid first charge records what Stripe collected', function (): void {
        $invoice = createEntity(Invoice::class, ['id' => 95, 'client_id' => 5, 'currency' => 'USD', 'issued' => true]);

        $setupIntent = Stripe\SetupIntent::constructFrom([
            'id' => 'seti_paid_first',
            'status' => 'succeeded',
            'payment_method' => 'pm_paid',
            'customer' => 'cus_paid',
            'metadata' => ['invoice_id' => '95', 'gateway_id' => '1', 'price_id' => 'price_paid'],
        ]);

        $setupIntentsMock = Mockery::mock();
        $setupIntentsMock->shouldReceive('retrieve')->once()->with('seti_paid_first', [])->andReturn($setupIntent);

        $latestInvoice = Stripe\Invoice::constructFrom(['id' => 'in_paid', 'status' => 'paid', 'amount_paid' => 1500, 'currency' => 'usd']);
        $subscription = Stripe\Subscription::constructFrom(['id' => 'sub_paid', 'latest_invoice' => $latestInvoice]);
        $subscriptionsMock = Mockery::mock();
        $subscriptionsMock->shouldReceive('create')->once()->andReturn($subscription);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->setupIntents = $setupIntentsMock;
        $stripeMockV1->subscriptions = $subscriptionsMock;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $tx = buildTransaction();
        $tx->id = 704;

        ['em' => $em] = buildEntityManagerMocks();

        $invoiceService = Mockery::mock();
        $invoiceService->shouldReceive('gatewayReceiptExists')->byDefault()->andReturn(false);
        $invoiceService->shouldReceive('recordGatewayPayment')->once()->andReturnUsing(function (Transaction $tx): bool {
            $tx->setStatus(Transaction::STATUS_PROCESSED);

            return true;
        });
        $invoiceService->shouldReceive('isInvoiceTypeDeposit')->zeroOrMoreTimes()->with($invoice)->andReturn(false);
        $invoiceService->shouldReceive('getTotalWithTax')->with($invoice)->andReturn(100.00);
        $invoiceService->shouldReceive('issueInvoice')->never();
        $invoiceService->shouldReceive('payInvoiceWithCredits')->zeroOrMoreTimes()->with($invoice, true)->andReturn(true);

        $subscriptionService = Mockery::mock();
        $subscriptionService->shouldReceive('getSubscriptionPeriod')->with($invoice)->andReturn('1M');

        $di = container();
        $di['em'] = $em;
        $di['mod_service'] = $di->protect(fn ($module, $service = null) => $service === 'Subscription' ? $subscriptionService : $invoiceService);
        $this->adapter->setDi($di);

        $apiAdmin = Mockery::mock();
        $apiAdmin->shouldReceive('invoice_subscription_create')->once()->andReturn(1);
        $apiAdmin->shouldNotReceive('client_balance_add_funds');

        invokePrivateMethod($this->adapter, 'processSetupIntent', [
            $apiAdmin,
            $tx,
            $invoice,
            ['get' => ['setup_intent' => 'seti_paid_first']],
            1,
        ]);

        expect($tx->status)->toBe(Transaction::STATUS_PROCESSED)
            ->and($tx->amount)->toBe('15');
    });
});

test('a Stripe subscription retry reuses its previously selected renewal invoice', function (): void {
    $tx = buildTransaction();
    $tx->id = 987;
    $tx->gateway = createEntity(PayGateway::class, ['id' => 1]);
    $renewal = createEntity(Invoice::class, ['id' => 88, 'client_id' => 8, 'currency' => 'USD', 'status' => Invoice::STATUS_UNPAID, 'issued' => true]);
    $tx->setInvoice($renewal);
    $tx->setOriginalInvoiceId(77);
    $original = createEntity(Invoice::class, ['id' => 77, 'client_id' => 8, 'currency' => 'USD', 'status' => Invoice::STATUS_PAID, 'issued' => true]);
    $stripeInvoice = (object) ['id' => 'in_resume', 'subscription' => 'sub_resume', 'billing_reason' => 'subscription_cycle', 'amount_paid' => 1500, 'currency' => 'usd'];
    $subscription = (object) ['id' => 'sub_resume', 'metadata' => (object) ['invoice_id' => '77', 'client_id' => '8']];
    $subscriptions = Mockery::mock();
    $subscriptions->shouldReceive('retrieve')->with('sub_resume', [])->andReturn($subscription);
    $stripe = Mockery::mock(StripeClient::class);
    $stripeV1 = Mockery::mock();
    $stripe->v1 = $stripeV1;
    $stripeV1->subscriptions = $subscriptions;
    setPrivateProperty($this->adapter, 'stripe', $stripe);
    ['em' => $em, 'txRepo' => $txRepo, 'invoiceRepo' => $invoiceRepo] = buildEntityManagerMocks();
    $txRepo->shouldReceive('findProcessingOrProcessedByTxnId')->with('in_resume', null, 987)->andReturn(null);
    $invoiceRepo->shouldReceive('find')->with(77)->andReturn($original);
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT client_id, gateway_transaction_id/'), Mockery::any())->byDefault()->andReturn(false);
    expectStripeObjectLock($connection, 'in_resume', 1);
    $em->shouldReceive('getConnection')->andReturn($connection);
    $invoiceService = Mockery::mock();
    $invoiceService->shouldReceive('gatewayReceiptExists')->once()->andReturn(false);
    $invoiceService->shouldNotReceive('generateRenewalInvoiceForSubscriptionPayment');
    $invoiceService->shouldReceive('recordGatewayPayment')->once()->with($tx, Mockery::type(Box\Mod\Client\Entity\Client::class), 'in_resume', 'Stripe subscription recurring payment in_resume', 'transaction', '987')->andReturn(true);
    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (): object => $invoiceService);
    $this->adapter->setDi($di);

    expect(invokePrivateMethod($this->adapter, 'handleInvoicePaymentSucceeded', [Mockery::mock(), $tx, (object) ['data' => (object) ['object' => $stripeInvoice]], 1]))->toBeTrue()
        ->and($tx->getInvoice())->toBe($renewal);
});

test('a renewal charge without a renewable order is retained as unallocated credit', function (): void {
    $tx = buildTransaction();
    $tx->id = 987;
    $tx->gateway = createEntity(PayGateway::class, ['id' => 1]);
    $original = createEntity(Invoice::class, ['id' => 77, 'client_id' => 8, 'currency' => 'USD', 'status' => Invoice::STATUS_PAID, 'issued' => true]);
    $stripeInvoice = (object) ['id' => 'in_no_order', 'subscription' => 'sub_missing', 'billing_reason' => 'subscription_cycle', 'amount_paid' => 1500, 'currency' => 'usd'];
    $subscription = (object) ['id' => 'sub_missing', 'metadata' => (object) ['invoice_id' => '77', 'client_id' => '8']];
    $subscriptions = Mockery::mock();
    $subscriptions->shouldReceive('retrieve')->with('sub_missing', [])->andReturn($subscription);
    $stripe = Mockery::mock(StripeClient::class);
    $stripeV1 = Mockery::mock();
    $stripe->v1 = $stripeV1;
    $stripeV1->subscriptions = $subscriptions;
    setPrivateProperty($this->adapter, 'stripe', $stripe);
    ['em' => $em, 'txRepo' => $txRepo, 'invoiceRepo' => $invoiceRepo] = buildEntityManagerMocks();
    $txRepo->shouldReceive('findProcessingOrProcessedByTxnId')->with('in_no_order', null, 987)->andReturn(null);
    $invoiceRepo->shouldReceive('find')->with(77)->andReturn($original);
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT client_id, gateway_transaction_id/'), Mockery::any())->byDefault()->andReturn(false);
    expectStripeObjectLock($connection, 'in_no_order', 1);
    $em->shouldReceive('getConnection')->andReturn($connection);
    $invoiceService = Mockery::mock();
    $invoiceService->shouldReceive('gatewayReceiptExists')->once()->andReturn(false);
    $invoiceService->shouldReceive('generateRenewalInvoiceForSubscriptionPayment')->once()->with('sub_missing', 8, 1, 77, 987)->andReturn(null);
    $invoiceService->shouldReceive('recordGatewayPayment')->once()->withArgs(fn (Transaction $payment, $client, $id): bool => $payment->getInvoice() === null && (float) $payment->getAmount() === 15.0 && $id === 'in_no_order')->andReturn(true);
    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (): object => $invoiceService);
    $this->adapter->setDi($di);

    expect(invokePrivateMethod($this->adapter, 'handleInvoicePaymentSucceeded', [Mockery::mock(), $tx, (object) ['data' => (object) ['object' => $stripeInvoice]], 1]))->toBeTrue()
        ->and($tx->getInvoice())->toBeNull();
});
test('a renewal charge is recorded after a closed manager is replaced', function (): void {
    $tx = buildTransaction();
    $tx->id = 987;
    $tx->gateway = createEntity(PayGateway::class, ['id' => 1]);
    $original = createEntity(Invoice::class, ['id' => 77, 'client_id' => 8, 'currency' => 'USD', 'status' => Invoice::STATUS_PAID, 'issued' => true]);
    $stripeInvoice = (object) ['id' => 'in_no_order', 'subscription' => 'sub_missing', 'billing_reason' => 'subscription_cycle', 'amount_paid' => 1500, 'currency' => 'usd'];
    $subscription = (object) ['id' => 'sub_missing', 'metadata' => (object) ['invoice_id' => '77', 'client_id' => '8']];
    $subscriptions = Mockery::mock();
    $subscriptions->shouldReceive('retrieve')->with('sub_missing', [])->andReturn($subscription);
    $stripe = Mockery::mock(StripeClient::class);
    $stripeV1 = Mockery::mock();
    $stripe->v1 = $stripeV1;
    $stripeV1->subscriptions = $subscriptions;
    setPrivateProperty($this->adapter, 'stripe', $stripe);
    ['em' => $em, 'txRepo' => $txRepo, 'invoiceRepo' => $invoiceRepo] = buildEntityManagerMocks();
    $txRepo->shouldReceive('findProcessingOrProcessedByTxnId')->with('in_no_order', null, 987)->andReturn(null);
    $invoiceRepo->shouldReceive('find')->with(77)->andReturn($original);
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT client_id, gateway_transaction_id/'), Mockery::any())->byDefault()->andReturn(false);
    expectStripeObjectLock($connection, 'in_no_order', 1);
    $em->shouldReceive('getConnection')->andReturn($connection);
    $invoiceService = Mockery::mock();
    $invoiceService->shouldReceive('gatewayReceiptExists')->once()->andReturn(false);
    ['em' => $replacement, 'txRepo' => $replacementTxRepo] = buildEntityManagerMocks();
    $replacement->shouldReceive('getConnection')->andReturn($connection);
    $replacementTx = buildTransaction();
    $replacementTx->id = 987;
    $replacementTx->gateway = createEntity(PayGateway::class, ['id' => 1]);
    $replacementTxRepo->shouldReceive('find')->with(987)->andReturn($replacementTx);
    $invoiceService->shouldReceive('generateRenewalInvoiceForSubscriptionPayment')->once()->with('sub_missing', 8, 1, 77, 987)->andReturnUsing(function () use (&$di, $replacement): ?Invoice {
        unset($di['em']);
        $di['em'] = $replacement;

        return null;
    });
    $invoiceService->shouldReceive('recordGatewayPayment')->once()->withArgs(fn (Transaction $payment, $client, $id): bool => $payment === $replacementTx && $payment->getInvoice() === null && (float) $payment->getAmount() === 15.0 && $id === 'in_no_order')->andReturn(true);
    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (): object => $invoiceService);
    $this->adapter->setDi($di);

    expect(invokePrivateMethod($this->adapter, 'handleInvoicePaymentSucceeded', [Mockery::mock(), $tx, (object) ['data' => (object) ['object' => $stripeInvoice]], 1]))->toBeTrue()
        ->and($replacementTx->getInvoice())->toBeNull()
        ->and($replacementTx->getTxnId())->toBe('in_no_order');
});

describe('saved cards', function (): void {
    test('exposes its gateway identity from the config', function (): void {
        expect($this->adapter->gatewayId())->toBe(1)
            ->and($this->adapter->testMode())->toBeTrue();
    });

    test('reads the saved method through the saved-cards service', function (): void {
        $saved = ['payment_method' => 'pm_1', 'card' => 'Visa •••• 4242', 'auto_pay_at' => '2026-01-05 10:00:00'];
        $savedCards = Mockery::mock(Box\Mod\Invoice\ServiceSavedCards::class);
        $savedCards->shouldReceive('saved')->once()->with(1, true, 9)->andReturn($saved);

        $di = container();
        $di['mod_service'] = $di->protect(moduleService(['invoice:savedcards' => $savedCards]));
        $this->adapter->setDi($di);

        expect($this->adapter->savedCard(9))->toBe($saved);
    });

    test('charging without a saved method refuses', function (): void {
        $savedCards = Mockery::mock(Box\Mod\Invoice\ServiceSavedCards::class);
        $savedCards->shouldReceive('saved')->once()->andReturn(null);

        $customerRepo = Mockery::mock(PayGatewayCustomerRepository::class);
        $customerRepo->shouldReceive('findOneByGatewayAndClient')->once()->with(1, 9, true)->andReturn(null);

        $di = container();
        $di['mod_service'] = $di->protect(moduleService(['invoice:savedcards' => $savedCards]));
        $di['em']->shouldReceive('getRepository')->with(PayGatewayCustomer::class)->andReturn($customerRepo);
        $this->adapter->setDi($di);

        $invoice = createEntity(Invoice::class, ['id' => 60, 'client_id' => 9]);

        expect(fn () => $this->adapter->chargeSavedCard($invoice, 'attempt_1'))
            ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'The client has no saved card.');
    });

    test('charging a declined card reports the decline', function (): void {
        $savedCards = Mockery::mock(Box\Mod\Invoice\ServiceSavedCards::class);
        $savedCards->shouldReceive('saved')->once()->andReturn(['payment_method' => 'pm_1', 'card' => 'Visa •••• 4242', 'auto_pay_at' => '2026-01-05 10:00:00']);

        $row = createEntity(PayGatewayCustomer::class, ['external_customer_id' => 'cus_1']);
        $row->setSavedCards(true);
        $customerRepo = Mockery::mock(PayGatewayCustomerRepository::class);
        $customerRepo->shouldReceive('findOneByGatewayAndClient')->once()->with(1, 9, true)->andReturn($row);

        $invoiceService = Mockery::mock(Box\Mod\Invoice\Service::class);
        $invoiceService->shouldReceive('getBalanceDue')->once()->andReturn(25.00);

        $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
        $connection->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT client_id, gateway_transaction_id/'), Mockery::any())->byDefault()->andReturn(false);
        $connection->shouldReceive('fetchAllAssociative')->once()->andReturn([]);

        $decline = Mockery::mock(Stripe\Exception\CardException::class);
        $decline->shouldReceive('getMessage')->andReturn('Your card was declined.');
        $paymentIntents = Mockery::mock();
        $paymentIntents->shouldReceive('create')->once()->andThrow($decline);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->paymentIntents = $paymentIntents;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $di = container();
        $di['mod_service'] = $di->protect(moduleService(['invoice:savedcards' => $savedCards, 'invoice' => $invoiceService]));
        $di['em']->shouldReceive('getRepository')->with(PayGatewayCustomer::class)->andReturn($customerRepo);
        $di['em']->shouldReceive('getConnection')->andReturn($connection);
        $this->adapter->setDi($di);

        $invoice = createEntity(Invoice::class, ['id' => 61, 'client_id' => 9, 'currency' => 'USD']);

        expect(fn () => $this->adapter->chargeSavedCard($invoice, 'attempt_1'))
            ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'declined');
    });

    test('charging off session refuses a payment needing client confirmation', function (): void {
        $savedCards = Mockery::mock(Box\Mod\Invoice\ServiceSavedCards::class);
        $savedCards->shouldReceive('saved')->once()->andReturn(['payment_method' => 'pm_1', 'card' => 'Visa •••• 4242', 'auto_pay_at' => '2026-01-05 10:00:00']);

        $row = createEntity(PayGatewayCustomer::class, ['external_customer_id' => 'cus_1']);
        $row->setSavedCards(true);
        $customerRepo = Mockery::mock(PayGatewayCustomerRepository::class);
        $customerRepo->shouldReceive('findOneByGatewayAndClient')->once()->with(1, 9, true)->andReturn($row);

        $invoiceService = Mockery::mock(Box\Mod\Invoice\Service::class);
        $invoiceService->shouldReceive('getBalanceDue')->once()->andReturn(25.00);

        $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
        $connection->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT client_id, gateway_transaction_id/'), Mockery::any())->byDefault()->andReturn(false);
        $connection->shouldReceive('fetchAllAssociative')->once()->andReturn([]);

        $paymentIntents = Mockery::mock();
        $paymentIntents->shouldReceive('create')->once()->andReturn(Stripe\PaymentIntent::constructFrom(['id' => 'pi_action', 'status' => 'requires_action']));

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->paymentIntents = $paymentIntents;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $di = container();
        $di['mod_service'] = $di->protect(moduleService(['invoice:savedcards' => $savedCards, 'invoice' => $invoiceService]));
        $di['em']->shouldReceive('getRepository')->with(PayGatewayCustomer::class)->andReturn($customerRepo);
        $di['em']->shouldReceive('getConnection')->andReturn($connection);
        $this->adapter->setDi($di);

        $invoice = createEntity(Invoice::class, ['id' => 62, 'client_id' => 9, 'currency' => 'USD']);

        expect(fn () => $this->adapter->chargeSavedCard($invoice, 'attempt_1'))
            ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'confirm the payment');
    });

    test('charging the saved card returns the payment intent id', function (): void {
        $savedCards = Mockery::mock(Box\Mod\Invoice\ServiceSavedCards::class);
        $savedCards->shouldReceive('saved')->once()->andReturn(['payment_method' => 'pm_1', 'card' => 'Visa •••• 4242', 'auto_pay_at' => '2026-01-05 10:00:00']);

        $row = createEntity(PayGatewayCustomer::class, ['external_customer_id' => 'cus_1']);
        $row->setSavedCards(true);
        $customerRepo = Mockery::mock(PayGatewayCustomerRepository::class);
        $customerRepo->shouldReceive('findOneByGatewayAndClient')->once()->with(1, 9, true)->andReturn($row);

        $invoiceService = Mockery::mock(Box\Mod\Invoice\Service::class);
        $invoiceService->shouldReceive('getBalanceDue')->once()->andReturn(25.00);

        $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
        $connection->shouldReceive('fetchAssociative')->with(Mockery::pattern('/SELECT client_id, gateway_transaction_id/'), Mockery::any())->byDefault()->andReturn(false);
        $connection->shouldReceive('fetchAllAssociative')->once()->andReturn([]);

        $captured = null;
        $paymentIntents = Mockery::mock();
        $paymentIntents->shouldReceive('create')
            ->once()
            ->with(
                Mockery::on(fn (array $params): bool => $params['customer'] === 'cus_1'
                    && $params['payment_method'] === 'pm_1'
                    && $params['off_session'] === true
                    && $params['confirm'] === true
                    && ($params['metadata']['auto_pay'] ?? null) === '1'),
                Mockery::on(function (array $options) use (&$captured): bool {
                    $captured = $options['idempotency_key'] ?? null;

                    return str_starts_with((string) $captured, 'saved_card_invoice_63_attempt_2_');
                })
            )
            ->andReturn(Stripe\PaymentIntent::constructFrom(['id' => 'pi_ok', 'status' => 'succeeded']));

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->paymentIntents = $paymentIntents;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $di = container();
        $di['mod_service'] = $di->protect(moduleService(['invoice:savedcards' => $savedCards, 'invoice' => $invoiceService]));
        $di['em']->shouldReceive('getRepository')->with(PayGatewayCustomer::class)->andReturn($customerRepo);
        $di['em']->shouldReceive('getConnection')->andReturn($connection);
        $this->adapter->setDi($di);

        $invoice = createEntity(Invoice::class, ['id' => 63, 'client_id' => 9, 'currency' => 'USD']);

        expect($this->adapter->chargeSavedCard($invoice, 'attempt_2'))->toBe('pi_ok');
    });
});

describe('card management', function (): void {
    test('lists no cards without a saved-card customer', function (): void {
        $customerRepo = Mockery::mock(PayGatewayCustomerRepository::class);
        $customerRepo->shouldReceive('findOneByGatewayAndClient')->once()->with(1, 9, true)->andReturn(null);

        $di = container();
        $di['em']->shouldReceive('getRepository')->with(PayGatewayCustomer::class)->andReturn($customerRepo);
        $this->adapter->setDi($di);

        expect($this->adapter->cards(9))->toBe([]);
    });

    test('lists the saved cards with the default marked', function (): void {
        $row = createEntity(PayGatewayCustomer::class, ['external_customer_id' => 'cus_1']);
        $row->setSavedCards(true);
        $customerRepo = Mockery::mock(PayGatewayCustomerRepository::class);
        $customerRepo->shouldReceive('findOneByGatewayAndClient')->byDefault()->with(1, 9, true)->andReturn($row);

        $savedCards = Mockery::mock(Box\Mod\Invoice\ServiceSavedCards::class);
        $savedCards->shouldReceive('saved')->with(1, true, 9)->andReturn(['payment_method' => 'pm_default', 'card' => 'Visa •••• 4242', 'auto_pay_at' => '2026-01-05 10:00:00']);

        $methods = Mockery::mock();
        $methods->shouldReceive('allPaymentMethods')->once()->with('cus_1', ['type' => 'card', 'limit' => 20])->andReturn(Stripe\Collection::constructFrom(['data' => [
            Stripe\PaymentMethod::constructFrom(['id' => 'pm_default', 'type' => 'card', 'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2028]]),
            Stripe\PaymentMethod::constructFrom(['id' => 'pm_other', 'type' => 'card', 'card' => ['brand' => 'mastercard', 'last4' => '5555', 'exp_month' => 1, 'exp_year' => 2027]]),
        ]]));

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->customers = $methods;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $di = container();
        $di['mod_service'] = $di->protect(moduleService(['invoice:savedcards' => $savedCards]));
        $di['em']->shouldReceive('getRepository')->with(PayGatewayCustomer::class)->andReturn($customerRepo);
        $this->adapter->setDi($di);

        expect($this->adapter->cards(9))->toBe([
            ['id' => 'pm_default', 'card' => 'Visa •••• 4242 (12/2028)', 'default' => true],
            ['id' => 'pm_other', 'card' => 'Mastercard •••• 5555 (01/2027)', 'default' => false],
        ]);
    });

    test('starts a card setup for the client customer', function (): void {
        $row = createEntity(PayGatewayCustomer::class, ['external_customer_id' => 'cus_1']);
        $row->setSavedCards(true);
        $customerRepo = Mockery::mock(PayGatewayCustomerRepository::class);
        $customerRepo->shouldReceive('findOneByGatewayAndClient')->once()->with(1, 9, true)->andReturn($row);

        $setupIntents = Mockery::mock();
        $setupIntents->shouldReceive('create')->once()->with(Mockery::on(fn (array $params): bool => $params['customer'] === 'cus_1'
            && $params['usage'] === 'off_session'
            && $params['payment_method_types'] === ['card']))->andReturn(Stripe\SetupIntent::constructFrom(['client_secret' => 'secret_x']));

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->setupIntents = $setupIntents;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $di = container();
        $di['em']->shouldReceive('getRepository')->with(PayGatewayCustomer::class)->andReturn($customerRepo);
        $this->adapter->setDi($di);

        expect($this->adapter->cardSetup(9))->toBe(['client_secret' => 'secret_x', 'pub_key' => 'pk_test_dummy']);
    });

    test('keeping a confirmed setup card refuses a foreign setup', function (): void {
        $row = createEntity(PayGatewayCustomer::class, ['external_customer_id' => 'cus_1']);
        $row->setSavedCards(true);
        $customerRepo = Mockery::mock(PayGatewayCustomerRepository::class);
        $customerRepo->shouldReceive('findOneByGatewayAndClient')->once()->with(1, 9, true)->andReturn($row);

        $setupIntents = Mockery::mock();
        $setupIntents->shouldReceive('retrieve')->once()->with('seti_x', [])->andReturn(Stripe\SetupIntent::constructFrom([
            'status' => 'canceled', 'customer' => 'cus_1', 'payment_method' => 'pm_x',
        ]));

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->setupIntents = $setupIntents;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $di = container();
        $di['em']->shouldReceive('getRepository')->with(PayGatewayCustomer::class)->andReturn($customerRepo);
        $this->adapter->setDi($di);

        expect(fn () => $this->adapter->cardAdded(9, 'seti_x'))
            ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'not saved');
    });

    test('making another client card the default refuses a foreign card', function (): void {
        $row = createEntity(PayGatewayCustomer::class, ['external_customer_id' => 'cus_1']);
        $row->setSavedCards(true);
        $customerRepo = Mockery::mock(PayGatewayCustomerRepository::class);
        $customerRepo->shouldReceive('findOneByGatewayAndClient')->once()->with(1, 9, true)->andReturn($row);

        $paymentMethods = Mockery::mock();
        $paymentMethods->shouldReceive('retrieve')->once()->with('pm_evil', [])->andReturn(
            Stripe\PaymentMethod::constructFrom(['id' => 'pm_evil', 'customer' => 'cus_other'])
        );

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->paymentMethods = $paymentMethods;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $di = container();
        $di['em']->shouldReceive('getRepository')->with(PayGatewayCustomer::class)->andReturn($customerRepo);
        $this->adapter->setDi($di);

        expect(fn () => $this->adapter->cardDefault(9, 'pm_evil'))
            ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'not found');
    });

    test('removing a card detaches it and clears it as the default', function (): void {
        $row = createEntity(PayGatewayCustomer::class, ['external_customer_id' => 'cus_1']);
        $row->setSavedCards(true);
        $row->setDefaultPaymentMethod('pm_gone');
        $row->setDefaultCard('Visa •••• 4242');
        $customerRepo = Mockery::mock(PayGatewayCustomerRepository::class);
        $customerRepo->shouldReceive('findOneByGatewayAndClient')->twice()->with(1, 9, true)->andReturn($row);

        $paymentMethods = Mockery::mock();
        $paymentMethods->shouldReceive('retrieve')->once()->with('pm_gone', [])->andReturn(
            Stripe\PaymentMethod::constructFrom(['id' => 'pm_gone', 'customer' => 'cus_1'])
        );
        $paymentMethods->shouldReceive('detach')->once()->with('pm_gone', []);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->paymentMethods = $paymentMethods;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $em = Mockery::mock(EntityManagerInterface::class);
        $em->shouldReceive('getRepository')->with(PayGatewayCustomer::class)->andReturn($customerRepo);
        $em->shouldReceive('flush')->once();

        $di = container();
        $di['em'] = $em;
        $this->adapter->setDi($di);

        $this->adapter->cardRemove(9, 'pm_gone');

        expect($row->getDefaultPaymentMethod())->toBeNull()
            ->and($row->getDefaultCard())->toBeNull();
    });

    test('recording the save choice refuses a payment that cannot be changed', function (): void {
        $row = createEntity(PayGatewayCustomer::class, ['external_customer_id' => 'cus_1']);
        $row->setSavedCards(true);
        $customerRepo = Mockery::mock(PayGatewayCustomerRepository::class);
        $customerRepo->shouldReceive('findOneByGatewayAndClient')->once()->with(1, 9, true)->andReturn($row);

        $paymentIntents = Mockery::mock();
        $paymentIntents->shouldReceive('retrieve')->once()->with('pi_x', [])->andReturn(
            Stripe\PaymentIntent::constructFrom(['status' => 'succeeded', 'customer' => 'cus_1', 'metadata' => ['invoice_id' => '60', 'gateway_id' => '1']])
        );

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->paymentIntents = $paymentIntents;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $di = container();
        $di['em']->shouldReceive('getRepository')->with(PayGatewayCustomer::class)->andReturn($customerRepo);
        $this->adapter->setDi($di);

        expect(fn () => $this->adapter->cardSaveChoice(9, 60, 'pi_x', true, false))
            ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'cannot be changed');
    });

    test('a paid card without a save choice is not kept', function (): void {
        $em = Mockery::mock(EntityManagerInterface::class);
        $em->shouldNotReceive('getRepository');

        $di = container();
        $di['em'] = $em;
        $this->adapter->setDi($di);

        $intent = Stripe\PaymentIntent::constructFrom(['id' => 'pi_nosave', 'status' => 'succeeded', 'customer' => 'cus_1', 'payment_method' => 'pm_x']);

        invokePrivateMethod($this->adapter, 'rememberPaidCard', [$intent, 9]);
        expect(true)->toBeTrue();
    });

    test('a paid card with a save choice is kept as the default only once', function (): void {
        $row = createEntity(PayGatewayCustomer::class, ['external_customer_id' => 'cus_1']);
        $row->setSavedCards(true);
        $customerRepo = Mockery::mock(PayGatewayCustomerRepository::class);
        $customerRepo->shouldReceive('findOneByGatewayAndClient')->times(3)->with(1, 9, true)->andReturn($row);

        $txRepo = Mockery::mock(TransactionRepository::class);
        $txRepo->shouldReceive('findProcessingOrProcessedByTxnId')->once()->with('pi_save', 1, null)->andReturn(null);

        $paymentMethods = Mockery::mock();
        $paymentMethods->shouldReceive('retrieve')->once()->with('pm_x', [])->andReturn(
            Stripe\PaymentMethod::constructFrom(['id' => 'pm_x', 'customer' => 'cus_1', 'type' => 'card', 'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2028]])
        );

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->paymentMethods = $paymentMethods;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $em = Mockery::mock(EntityManagerInterface::class);
        $em->shouldReceive('getRepository')->with(PayGatewayCustomer::class)->andReturn($customerRepo);
        $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($txRepo);
        $receipts = Mockery::mock(Doctrine\ORM\EntityRepository::class);
        $receipts->shouldReceive('findOneBy')->once()->andReturn(null);
        $em->shouldReceive('getRepository')->with(Box\Mod\Client\Entity\ClientBalance::class)->andReturn($receipts);
        $em->shouldReceive('flush')->once();

        $di = container();
        $di['em'] = $em;
        $this->adapter->setDi($di);

        $intent = Stripe\PaymentIntent::constructFrom([
            'id' => 'pi_save', 'status' => 'succeeded', 'customer' => 'cus_1', 'payment_method' => 'pm_x',
            'setup_future_usage' => 'off_session', 'metadata' => ['make_default' => '1'],
        ]);

        invokePrivateMethod($this->adapter, 'rememberPaidCard', [$intent, 9]);

        expect($row->getDefaultPaymentMethod())->toBe('pm_x')
            ->and($row->getDefaultCard())->toBe('Visa •••• 4242 (12/2028)');
    });
});

describe('bank debits', function (): void {
    test('offers only cards when saved bank accounts are off', function (): void {
        $di = container();
        $this->adapter->setDi($di);

        expect($this->adapter->bankDebit(9))->toBeFalse();
    });

    test('offers the bank debit of the client currency when on', function (): void {
        $this->adapter = new Payment_Adapter_Stripe([
            'test_mode' => true,
            'test_api_key' => 'sk_test_dummy',
            'test_pub_key' => 'pk_test_dummy',
            'test_webhook_secret' => TEST_WEBHOOK_SECRET,
            'gateway_id' => 1,
            'bank_debits' => '1',
        ]);
        setPrivateProperty($this->adapter, 'entityManagerFactory', fn (): object => noOpEntityManagerMock());

        $client = createEntity(Box\Mod\Client\Entity\Client::class, ['id' => 9, 'currency' => 'EUR']);
        $clientRepo = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
        $clientRepo->shouldReceive('find')->with(9)->andReturn($client);

        $di = container();
        $di['em']->shouldReceive('getRepository')->with(Box\Mod\Client\Entity\Client::class)->andReturn($clientRepo);
        $this->adapter->setDi($di);

        expect($this->adapter->bankDebit(9))->toBeTrue();
    });

    test('falls back to cards when the bank debit is not turned on at Stripe', function (): void {
        $this->adapter = new Payment_Adapter_Stripe([
            'test_mode' => true,
            'test_api_key' => 'sk_test_dummy',
            'test_pub_key' => 'pk_test_dummy',
            'test_webhook_secret' => TEST_WEBHOOK_SECRET,
            'gateway_id' => 1,
            'bank_debits' => '1',
        ]);
        setPrivateProperty($this->adapter, 'entityManagerFactory', fn (): object => noOpEntityManagerMock());

        $row = createEntity(PayGatewayCustomer::class, ['external_customer_id' => 'cus_1']);
        $row->setSavedCards(true);
        $customerRepo = Mockery::mock(PayGatewayCustomerRepository::class);
        $customerRepo->shouldReceive('findOneByGatewayAndClient')->once()->with(1, 9, true)->andReturn($row);

        $client = createEntity(Box\Mod\Client\Entity\Client::class, ['id' => 9, 'currency' => 'EUR']);
        $clientRepo = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
        $clientRepo->shouldReceive('find')->with(9)->andReturn($client);

        $setupIntents = Mockery::mock();
        $setupIntents->shouldReceive('create')->once()->andThrow(
            Mockery::mock(Stripe\Exception\InvalidRequestException::class)->makePartial()
        );
        $setupIntents->shouldReceive('create')->once()->with(Mockery::on(fn (array $params): bool => $params['payment_method_types'] === ['card']))->andReturn(Stripe\SetupIntent::constructFrom(['client_secret' => 'secret_card']));

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMockV1 = Mockery::mock();
        $stripeMock->v1 = $stripeMockV1;
        $stripeMockV1->setupIntents = $setupIntents;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $di = container();
        $di['em']->shouldReceive('getRepository')->with(PayGatewayCustomer::class)->andReturn($customerRepo);
        $di['em']->shouldReceive('getRepository')->with(Box\Mod\Client\Entity\Client::class)->andReturn($clientRepo);
        $this->adapter->setDi($di);

        expect($this->adapter->cardSetup(9))->toBe(['client_secret' => 'secret_card', 'pub_key' => 'pk_test_dummy']);
    });

    test('labels bank debit methods', function (): void {
        $sepa = Stripe\PaymentMethod::constructFrom(['id' => 'pm_sepa', 'type' => 'sepa_debit', 'sepa_debit' => ['last4' => '1234', 'country' => 'DE']]);

        expect(invokePrivateMethod($this->adapter, 'cardLabel', [$sepa]))->toBe('SEPA Direct Debit •••• 1234 (DE)');
    });

    test('a failed bank debit that was clearing settles it and emails the client', function (): void {
        $tx = createEntity(Transaction::class, ['id' => 70, 'txn_id' => 'pi_debit']);
        $gateway = createEntity(PayGateway::class, ['id' => 1]);
        $tx->setGateway($gateway);

        $clearing = createEntity(Transaction::class, ['id' => 69, 'txn_id' => 'pi_debit']);
        $txRepo = Mockery::mock(TransactionRepository::class);
        $txRepo->shouldReceive('findProcessingOrProcessedByTxnId')->andReturn(null);
        $txRepo->shouldReceive('findClearingByTxnId')->once()->with('pi_debit', 1, 70)->andReturn($clearing);

        $invoice = createEntity(Invoice::class, ['id' => 71, 'client_id' => 9]);
        $invoiceRepo = Mockery::mock(Box\Mod\Invoice\Repository\InvoiceRepository::class);
        $invoiceRepo->shouldReceive('find')->once()->with(71)->andReturn($invoice);

        $savedCards = Mockery::mock(Box\Mod\Invoice\ServiceSavedCards::class);
        $savedCards->shouldReceive('emailDebitFailure')->once()->with($invoice, '', 'Stripe payment failed: card declined');

        $em = Mockery::mock(EntityManagerInterface::class);
        $em->shouldReceive('getConnection')->andReturn(stripeFailureDatabase());
        $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($txRepo);
        $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
        $em->shouldReceive('flush')->once();

        $di = container();
        $di['em'] = $em;
        $di['mod_service'] = $di->protect(moduleService(['invoice:savedcards' => $savedCards]));
        $this->adapter->setDi($di);

        $intent = Stripe\PaymentIntent::constructFrom([
            'id' => 'pi_debit', 'status' => 'requires_payment_method',
            'metadata' => ['invoice_id' => '71', 'auto_pay' => '1'],
            'last_payment_error' => ['message' => 'card declined', 'payment_method' => null],
        ]);

        expect(invokePrivateMethod($this->adapter, 'handlePaymentIntentFailedWebhook', [null, $tx, (object) ['data' => (object) ['object' => $intent]]]))->toBeTrue()
            ->and($tx->getTxnStatus())->toBe('requires_payment_method')
            ->and($tx->getStatus())->toBe(Transaction::STATUS_ERROR)
            ->and($tx->getInvoice())->toBe($invoice)
            ->and($clearing->getTxnStatus())->toBe('requires_payment_method');
    });

    test('a failed payment without a clearing twin sends no email', function (): void {
        $tx = createEntity(Transaction::class, ['id' => 70, 'txn_id' => 'pi_x']);
        $gateway = createEntity(PayGateway::class, ['id' => 1]);
        $tx->setGateway($gateway);

        $txRepo = Mockery::mock(TransactionRepository::class);
        $txRepo->shouldReceive('findProcessingOrProcessedByTxnId')->andReturn(null);
        $txRepo->shouldReceive('findClearingByTxnId')->once()->andReturn(null);

        $savedCards = Mockery::mock(Box\Mod\Invoice\ServiceSavedCards::class);
        $savedCards->shouldNotReceive('emailDebitFailure');

        $em = Mockery::mock(EntityManagerInterface::class);
        $em->shouldReceive('getConnection')->andReturn(stripeFailureDatabase());
        $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($txRepo);
        $em->shouldNotReceive('flush');

        $di = container();
        $di['em'] = $em;
        $di['mod_service'] = $di->protect(moduleService(['invoice:savedcards' => $savedCards]));
        $this->adapter->setDi($di);

        $intent = Stripe\PaymentIntent::constructFrom([
            'id' => 'pi_x', 'status' => 'requires_payment_method', 'metadata' => [],
        ]);

        expect(invokePrivateMethod($this->adapter, 'handlePaymentIntentFailedWebhook', [null, $tx, (object) ['data' => (object) ['object' => $intent]]]))->toBeTrue();
    });
});

test('Stripe recovery inspects without confirming and validates invoice and gateway ownership', function (string $status, string $expected, string $invoiceId, string $gatewayId): void {
    $intents = Mockery::mock();
    $intents->shouldReceive('retrieve')->once()->with('pi_recovery', [])->andReturn((object) [
        'id' => 'pi_recovery', 'status' => $status, 'amount' => 1250, 'currency' => 'usd',
        'metadata' => (object) ['invoice_id' => $invoiceId, 'gateway_id' => $gatewayId],
    ]);
    $stripe = Mockery::mock(StripeClient::class);
    $stripeV1 = Mockery::mock();
    $stripe->v1 = $stripeV1;
    $stripeV1->paymentIntents = $intents;
    setPrivateProperty($this->adapter, 'stripe', $stripe);
    if ($expected === 'reject') {
        expect(fn () => $this->adapter->inspectPayment('pi_recovery', 21))->toThrow(Payment_Exception::class);
    } else {
        expect($this->adapter->inspectPayment('pi_recovery', 21)['state'])->toBe($expected);
    }
})->with([
    ['succeeded', 'settled', '21', '1'], ['processing', 'pending', '21', '1'], ['canceled', 'failed', '21', '1'],
    ['requires_action', 'unknown', '21', '1'], ['succeeded', 'reject', '22', '1'], ['succeeded', 'reject', '21', '2'],
]);

test('an owned subscription receipt resumes by stored identity without re-checking eligibility', function (): void {
    ['em' => $em, 'connection' => $connection] = buildEntityManagerMocks();
    $connection->shouldReceive('fetchAssociative')->with(Mockery::pattern('/WHERE gateway_transaction_id/'), [5])->andReturn(['client_id' => 5, 'rel_id' => '5', 'amount' => '15.00']);

    $subscriptionService = Mockery::mock();
    $subscriptionService->shouldNotReceive('getSubscriptionPeriod');

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['invoice:subscription' => $subscriptionService]));
    $this->adapter->setDi($di);

    $tx = createEntity(Transaction::class, ['id' => 5, 's_id' => 'sub_recorded']);
    $setupIntent = Stripe\SetupIntent::constructFrom(['id' => 'seti_1', 'metadata' => ['price_id' => 'price_123']]);

    $priceId = invokePrivateMethod($this->adapter, 'resolveSubscriptionPriceId', [$setupIntent, createEntity(Invoice::class, ['id' => 95]), $tx]);

    expect($priceId)->toBe('price_123');
});

test('Stripe setup recovery retrieves the recorded subscription instead of creating another', function (bool $matches): void {
    $invoice = createEntity(Invoice::class, ['id' => 95, 'client_id' => 5]);
    $tx = (new Transaction())->setSId('sub_recorded');
    $subscription = Stripe\Subscription::constructFrom(['id' => 'sub_recorded', 'metadata' => ['invoice_id' => $matches ? '95' : '96', 'gateway_id' => '1']]);
    $subscriptions = Mockery::mock();
    $subscriptions->shouldReceive('retrieve')->once()->with('sub_recorded', [])->andReturn($subscription);
    $subscriptions->shouldNotReceive('create');
    $stripe = Mockery::mock(StripeClient::class);
    $stripeV1 = Mockery::mock();
    $stripe->v1 = $stripeV1;
    $stripeV1->subscriptions = $subscriptions;
    setPrivateProperty($this->adapter, 'stripe', $stripe);
    $process = fn () => invokePrivateMethod($this->adapter, 'createStripeSubscription', ['cus_1', 'price_1', Stripe\SetupIntent::constructFrom(['id' => 'seti_1']), $invoice, $tx]);
    if ($matches) {
        expect($process())->toBe($subscription);
    } else {
        expect($process)->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'does not match');
    }
})->with([true, false]);

test('Stripe setup recovery without its recorded subscription stops before creating another charge', function (): void {
    ['em' => $em, 'connection' => $connection] = buildEntityManagerMocks();
    $connection->shouldReceive('fetchAssociative')->with(Mockery::pattern('/WHERE gateway_transaction_id/'), [1])->andReturn(['client_id' => 5, 'rel_id' => '1', 'amount' => '15.00']);
    $di = container();
    $di['em'] = $em;
    $this->adapter->setDi($di);
    $subscriptions = Mockery::mock();
    $subscriptions->shouldNotReceive('create', 'retrieve');
    $stripe = Mockery::mock(StripeClient::class);
    $stripeV1 = Mockery::mock();
    $stripe->v1 = $stripeV1;
    $stripeV1->subscriptions = $subscriptions;
    setPrivateProperty($this->adapter, 'stripe', $stripe);
    $tx = createEntity(Transaction::class, ['id' => 1]);
    expect(fn () => invokePrivateMethod($this->adapter, 'createStripeSubscription', ['cus_1', 'price_1', Stripe\SetupIntent::constructFrom(['id' => 'seti_1']), createEntity(Invoice::class, ['id' => 95]), $tx]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'verified subscription ID');
});

test('webhook save choice excludes its own transaction but preserves later card choices on replay', function (string $state): void {
    $row = createEntity(PayGatewayCustomer::class, ['external_customer_id' => 'cus_1']);
    $row->setSavedCards(true)->setDefaultPaymentMethod('pm_old')->setDefaultCard('Existing card');
    $customers = Mockery::mock(PayGatewayCustomerRepository::class);
    $customers->shouldReceive('findOneByGatewayAndClient')->with(1, 9, true)->andReturn($row);
    $transactions = Mockery::mock(TransactionRepository::class);
    $transactions->shouldReceive('findProcessingOrProcessedByTxnId')->once()->with('pi_webhook', 1, 42)
        ->andReturn($state === 'other transaction' ? new Transaction() : null);
    $receipts = Mockery::mock(Doctrine\ORM\EntityRepository::class);
    if ($state !== 'other transaction') {
        $receipts->shouldReceive('findOneBy')->once()->with(['gatewayReceiptKey' => hash('sha256', '1:pi_webhook')])
            ->andReturn($state === 'own receipt' ? new Box\Mod\Client\Entity\ClientBalance() : null);
    }
    $methods = Mockery::mock();
    $methods->shouldReceive('retrieve')->with('pm_new', [])->andReturn(Stripe\PaymentMethod::constructFrom([
        'id' => 'pm_new', 'customer' => 'cus_1', 'type' => 'card',
        'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2030],
    ]));
    $stripe = Mockery::mock(StripeClient::class);
    $stripeV1 = Mockery::mock();
    $stripe->v1 = $stripeV1;
    $stripeV1->paymentMethods = $methods;
    setPrivateProperty($this->adapter, 'stripe', $stripe);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(PayGatewayCustomer::class)->andReturn($customers);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($transactions);
    $em->shouldReceive('getRepository')->with(Box\Mod\Client\Entity\ClientBalance::class)->andReturn($receipts);
    if ($state === 'first delivery') {
        $em->shouldReceive('flush')->once();
    } else {
        $em->shouldNotReceive('flush');
    }
    $di = container();
    $di['em'] = $em;
    $this->adapter->setDi($di);
    $intent = Stripe\PaymentIntent::constructFrom([
        'id' => 'pi_webhook', 'status' => 'succeeded', 'customer' => 'cus_1', 'payment_method' => 'pm_new',
        'setup_future_usage' => 'off_session', 'metadata' => ['make_default' => '1'],
    ]);
    invokePrivateMethod($this->adapter, 'rememberPaidCard', [$intent, 9, 42]);
    expect($row->getDefaultPaymentMethod())->toBe($state === 'first delivery' ? 'pm_new' : 'pm_old');
})->with(['first delivery', 'own receipt', 'other transaction']);

function stripeFailureDatabase(): Doctrine\DBAL\Connection
{
    $db = Tests\Helpers\fencedConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $em = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($db);
    (new Doctrine\ORM\Tools\SchemaTool($em))->createSchema(array_map($em->getClassMetadata(...), [Invoice::class, PayGateway::class, Transaction::class, Box\Mod\Invoice\Entity\GatewayChargeAttempt::class, Box\Mod\Client\Entity\ClientBalance::class]));

    return $db;
}

function stripeFailureContext(): array
{
    $db = stripeFailureDatabase();
    $em = FOSSBilling\Core\Doctrine\EntityManagerFactory::create($db);
    $gateway = (new PayGateway())->setGateway('Stripe')->setEnabled(true);
    $invoice = (new Invoice())->setStatus(Invoice::STATUS_UNPAID)->setClientId(9)->setCurrency('USD');
    $em->persist($gateway);
    $em->persist($invoice);
    $em->flush();
    $clearing = (new Transaction())->setInvoice($invoice)->setGateway($gateway)->setTxnId('pi_debit')->setTxnStatus('processing')->setStatus(Transaction::STATUS_RECEIVED)->setAmount('10.00')->setCurrency('USD');
    $tx = (new Transaction())->setGateway($gateway)->setStatus(Transaction::STATUS_PROCESSING)->setProcessingToken(str_repeat('b', 32));
    $em->persist($clearing);
    $em->persist($tx);
    $em->flush();
    $attempt = Box\Mod\Invoice\GatewayChargeAttempts::begin($db, (int) $invoice->getId(), (int) $gateway->getId());
    Box\Mod\Invoice\GatewayChargeAttempts::recordPayment($db, $attempt, 'pi_debit');
    $intent = Stripe\PaymentIntent::constructFrom([
        'id' => 'pi_debit', 'status' => 'requires_payment_method',
        'metadata' => ['invoice_id' => (string) $invoice->getId(), 'gateway_id' => (string) $gateway->getId(), 'auto_pay' => '1'],
        'last_payment_error' => ['message' => 'debit declined'],
    ]);
    $intents = Mockery::mock();
    $intents->shouldReceive('retrieve')->with('pi_debit', [])->andReturn($intent);
    $stripe = Mockery::mock(StripeClient::class);
    $stripeV1 = Mockery::mock();
    $stripe->v1 = $stripeV1;
    $stripeV1->paymentIntents = $intents;
    $di = container();
    $di['em'] = $em;

    return compact('db', 'em', 'invoice', 'gateway', 'clearing', 'tx', 'attempt', 'intent', 'di', 'stripe');
}

function processStripeDebitFailure(object $adapter, array $c): mixed
{
    setPrivateProperty($adapter, 'stripe', $c['stripe']);

    return FOSSBilling\Core\Payment\ProcessingFence::transaction($c['db'], (int) $c['tx']->getId(), (string) $c['tx']->getProcessingToken(),
        fn () => invokePrivateMethod($adapter, 'handlePaymentIntentFailedWebhook', [null, $c['tx'], (object) ['data' => (object) ['object' => $c['intent']]]]));
}

test('failed Stripe bank debits atomically release their journal and allow manual checkout', function (): void {
    $c = stripeFailureContext();
    $email = Mockery::mock(Box\Mod\Invoice\ServiceSavedCards::class);
    $email->shouldReceive('emailDebitFailure')->once()->andReturnUsing(function () use ($c): void {
        expect($c['db']->isTransactionActive())->toBeFalse()
            ->and($c['db']->fetchOne('SELECT state FROM invoice_gateway_charge_attempt WHERE id = ?', [$c['attempt']]))->toBe('failed')
            ->and(Box\Mod\Invoice\PendingPayments::forInvoice($c['db'], (int) $c['invoice']->getId()))->toBeNull();
    });
    $c['di']['mod_service'] = $c['di']->protect(moduleService(['invoice:savedcards' => $email]));
    $this->adapter->setDi($c['di']);

    try {
        expect(processStripeDebitFailure($this->adapter, $c))->toBeTrue()
            ->and(Box\Mod\Invoice\GatewayChargeAttempts::pending($c['db'], (int) $c['invoice']->getId()))->toBeNull()
            ->and($c['invoice']->getStatus())->toBe(Invoice::STATUS_UNPAID);
        // Replayed failure does not resolve again or notify twice.
        expect(processStripeDebitFailure($this->adapter, $c))->toBeTrue();
        $invoiceRepo = Mockery::mock(Box\Mod\Invoice\Repository\InvoiceRepository::class);
        $invoiceRepo->shouldReceive('findByHash')->with('hash')->andReturn($c['invoice']);
        $gatewayRepo = Mockery::mock(Box\Mod\Invoice\Repository\PayGatewayRepository::class);
        $gatewayRepo->shouldReceive('find')->once()->with(999)->andReturn(null);
        $em = Mockery::mock(EntityManagerInterface::class);
        $em->shouldReceive('getConnection')->andReturn($c['db']);
        $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
        $em->shouldReceive('getRepository')->with(PayGateway::class)->andReturn($gatewayRepo);
        $c['db']->executeStatement('CREATE TABLE invoice_item (invoice_id INTEGER, type TEXT, rel_id INTEGER, order_id INTEGER)');
        $c['di']['em'] = $em;
        $billing = new Box\Mod\Invoice\Service();
        $billing->setDi($c['di']);
        expect(fn () => $billing->processInvoice(['hash' => 'hash', 'gateway_id' => 999]))
            ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Payment method not found');
    } finally {
        $c['db']->close();
    }
});

test('Stripe failures preserve unrelated or already resolved charge attempts', function (string $scenario): void {
    $c = stripeFailureContext();
    $changes = match ($scenario) {
        'invoice' => ['invoice_id' => 999],
        'gateway' => ['gateway_id' => 999],
        'reference' => ['payment_id' => 'pi_other'],
        'unknown reference' => ['payment_id' => null],
        'resolved' => ['state' => 'settled'],
        default => [],
    };
    if ($changes !== []) {
        $c['db']->update('invoice_gateway_charge_attempt', $changes, ['id' => $c['attempt']]);
    }
    if ($scenario === 'not terminal') {
        $c['intent']->status = 'processing';
    } elseif ($scenario === 'already succeeded') {
        $c['clearing']->setStatus(Transaction::STATUS_PROCESSED)->setTxnStatus('succeeded');
        $c['em']->flush();
    }
    $before = $c['db']->fetchAssociative('SELECT * FROM invoice_gateway_charge_attempt WHERE id = ?', [$c['attempt']]);
    $email = Mockery::mock(Box\Mod\Invoice\ServiceSavedCards::class)->shouldIgnoreMissing();
    $c['di']['mod_service'] = $c['di']->protect(moduleService(['invoice:savedcards' => $email]));
    $this->adapter->setDi($c['di']);

    try {
        processStripeDebitFailure($this->adapter, $c);
        expect($c['db']->fetchAssociative('SELECT * FROM invoice_gateway_charge_attempt WHERE id = ?', [$c['attempt']]))->toBe($before);
    } finally {
        $c['db']->close();
    }
})->with(['invoice', 'gateway', 'reference', 'unknown reference', 'resolved', 'not terminal', 'already succeeded']);

test('Stripe failure leaves the charge worker ownership and clearing marker intact while busy', function (): void {
    $c = stripeFailureContext();
    $this->adapter->setDi($c['di']);
    $lock = 'fb:card-charge:' . $c['invoice']->getId();
    $before = $c['db']->fetchAssociative('SELECT * FROM invoice_gateway_charge_attempt WHERE id = ?', [$c['attempt']]);
    FOSSBilling\Core\Doctrine\NamedLock::acquire($c['db'], $lock, 0);

    try {
        expect(fn () => processStripeDebitFailure($this->adapter, $c))->toThrow(FOSSBilling\Core\Exception\BaseException::class, 'still active');
        expect($c['db']->fetchAssociative('SELECT * FROM invoice_gateway_charge_attempt WHERE id = ?', [$c['attempt']]))->toBe($before)
            ->and(Box\Mod\Invoice\PendingPayments::forInvoice($c['db'], (int) $c['invoice']->getId()))->not->toBeNull();
    } finally {
        FOSSBilling\Core\Doctrine\NamedLock::release($c['db'], $lock);
        $c['db']->close();
    }
});

test('Stripe failure rolls back clearing changes when journal resolution fails', function (): void {
    $c = stripeFailureContext();
    $c['db']->executeStatement("CREATE TRIGGER fail_resolution BEFORE UPDATE OF state ON invoice_gateway_charge_attempt BEGIN SELECT RAISE(ABORT, 'resolution failed'); END");
    $email = Mockery::mock(Box\Mod\Invoice\ServiceSavedCards::class);
    $email->shouldNotReceive('emailDebitFailure');
    $c['di']['mod_service'] = $c['di']->protect(moduleService(['invoice:savedcards' => $email]));
    $this->adapter->setDi($c['di']);

    try {
        expect(fn () => processStripeDebitFailure($this->adapter, $c))->toThrow(Doctrine\DBAL\Exception\DriverException::class);
        expect($c['db']->fetchOne('SELECT state FROM invoice_gateway_charge_attempt WHERE id = ?', [$c['attempt']]))->toBe('pending')
            ->and(Box\Mod\Invoice\PendingPayments::forInvoice($c['db'], (int) $c['invoice']->getId()))->not->toBeNull()
            ->and($c['em']->isOpen())->toBeFalse();
    } finally {
        $c['db']->close();
    }
});

test('an old Stripe failure cannot release an attempt when the provider is processing again', function (): void {
    $c = stripeFailureContext();
    $eventIntent = clone $c['intent'];
    $c['intent']->status = 'processing';
    $c['intent'] = $eventIntent;
    $this->adapter->setDi($c['di']);

    try {
        expect(processStripeDebitFailure($this->adapter, $c))->toBeFalse()
            ->and(Box\Mod\Invoice\GatewayChargeAttempts::pending($c['db'], (int) $c['invoice']->getId()))->not->toBeNull()
            ->and(Box\Mod\Invoice\PendingPayments::forInvoice($c['db'], (int) $c['invoice']->getId()))->not->toBeNull();
    } finally {
        $c['db']->close();
    }
});

test('Stripe failure uses the captured owner token and rolls back if ownership changes', function (): void {
    $c = stripeFailureContext();
    $before = $c['db']->fetchOne('SELECT owner_token FROM invoice_gateway_charge_attempt WHERE id = ?', [$c['attempt']]);
    $c['em']->getEventManager()->addEventListener(['onFlush'], new readonly class($c['db'], $c['attempt']) {
        public function __construct(private Doctrine\DBAL\Connection $db, private string $attempt)
        {
        }

        public function onFlush(): void
        {
            $this->db->update('invoice_gateway_charge_attempt', ['owner_token' => str_repeat('c', 32)], ['id' => $this->attempt]);
        }
    });
    $this->adapter->setDi($c['di']);

    try {
        expect(fn () => processStripeDebitFailure($this->adapter, $c))->toThrow(FOSSBilling\Core\Payment\OwnershipLost::class);
        expect($c['db']->fetchOne('SELECT owner_token FROM invoice_gateway_charge_attempt WHERE id = ?', [$c['attempt']]))->toBe($before)
            ->and(Box\Mod\Invoice\GatewayChargeAttempts::pending($c['db'], (int) $c['invoice']->getId()))->not->toBeNull()
            ->and(Box\Mod\Invoice\PendingPayments::forInvoice($c['db'], (int) $c['invoice']->getId()))->not->toBeNull()
            ->and($c['em']->isOpen())->toBeFalse();
    } finally {
        $c['db']->close();
    }
});

test('Stripe failure cannot resolve a charge scope on its own connection', function (): void {
    $c = stripeFailureContext();
    $this->adapter->setDi($c['di']);
    $owner = $c['db']->fetchOne('SELECT owner_token FROM invoice_gateway_charge_attempt WHERE id = ?', [$c['attempt']]);

    try {
        expect(fn () => FOSSBilling\Core\Payment\ProcessingFence::charge($c['db'], $c['attempt'], $owner,
            fn () => invokePrivateMethod($this->adapter, 'handlePaymentIntentFailedUnderLock', [$c['tx'], $c['intent']])))
            ->toThrow(FOSSBilling\Core\Exception\BaseException::class, 'still active');
        expect(Box\Mod\Invoice\GatewayChargeAttempts::pending($c['db'], (int) $c['invoice']->getId()))->not->toBeNull();
    } finally {
        $c['db']->close();
    }
});

test('Stripe success cannot settle while a saved-charge worker holds the invoice lock', function (): void {
    $c = stripeFailureContext();
    $c['intent']->status = 'succeeded';
    $this->adapter->setDi($c['di']);
    $lock = 'fb:card-charge:' . $c['invoice']->getId();
    FOSSBilling\Core\Doctrine\NamedLock::acquire($c['db'], $lock, 0);

    try {
        expect(fn () => invokePrivateMethod($this->adapter, 'handlePaymentIntentSucceededWebhook', [null, $c['tx'], (object) ['data' => (object) ['object' => $c['intent']]], (int) $c['gateway']->getId()]))
            ->toThrow(FOSSBilling\Core\Exception\BaseException::class, 'still active');
        expect(Box\Mod\Invoice\GatewayChargeAttempts::pending($c['db'], (int) $c['invoice']->getId()))->not->toBeNull()
            ->and(Box\Mod\Invoice\PendingPayments::forInvoice($c['db'], (int) $c['invoice']->getId()))->not->toBeNull();
    } finally {
        FOSSBilling\Core\Doctrine\NamedLock::release($c['db'], $lock);
        $c['db']->close();
    }
});

test('failed Stripe invoice events are discarded after verification without provider lookups', function (string $type): void {
    $rawBody = json_encode(['id' => 'evt_failed', 'type' => $type, 'data' => ['object' => ['id' => 'inpay_failed']]], JSON_THROW_ON_ERROR);
    $di = container();
    $tx = buildTransaction();
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('remove')->once()->with($tx);
    $em->shouldReceive('flush')->once();
    $em->shouldNotReceive('getConnection', 'getRepository');
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(function (): never { throw new LogicException('Failed invoice must not update billing'); });
    $this->adapter->setDi($di);
    $data = ['http_raw_post_data' => $rawBody, 'server' => ['HTTP_STRIPE_SIGNATURE' => signStripeWebhookPayload($rawBody)], 'get' => [], 'post' => []];
    invokePrivateMethod($this->adapter, 'processWebhookEvent', [Mockery::mock(), $tx, $data, 1]);
    expect($tx->getTxnId())->toBe('evt_failed');
})->with(['invoice.payment_failed', 'invoice_payment.failed']);

test('Stripe lifecycle updates distinguish subscriptions that have ended', function (string $providerStatus, string $localStatus, bool $cancelAtPeriodEnd = false): void {
    $api = Mockery::mock();
    $subscriptions = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
    $subscriptions->shouldReceive('findIdBySid')->once()->with('sub_retry', 1)->andReturn(42);
    $subscriptions->shouldReceive('updateStatusForGatewayLink')->once()->with(42, 'sub_retry', 1, $localStatus);
    $di = container();
    $di['mod_service'] = $di->protect(fn () => $subscriptions);
    $this->adapter->setDi($di);
    $event = (object) ['data' => (object) ['object' => (object) ['id' => 'sub_retry', 'status' => $providerStatus, 'cancel_at_period_end' => $cancelAtPeriodEnd]]];
    $provider = Mockery::mock();
    $provider->shouldReceive('retrieve')->once()->with('sub_retry', [])->andReturn($event->data->object);
    $stripe = Mockery::mock(StripeClient::class);
    $stripeV1 = Mockery::mock();
    $stripe->v1 = $stripeV1;
    $stripeV1->subscriptions = $provider;
    setPrivateProperty($this->adapter, 'stripe', $stripe);
    expect(invokePrivateMethod($this->adapter, 'handleSubscriptionUpdated', [$api, buildTransaction(), $event]))->toBeFalse();
})->with([['past_due', 'active'], ['unpaid', 'active'], ['paused', 'active'], ['incomplete', 'active'], ['trialing', 'active'], ['incomplete_expired', 'canceled'], ['canceled', 'canceled'], ['past_due', 'pending_cancellation', true], ['canceled', 'canceled', true]]);

test('delayed Stripe updates apply current provider state instead of reopening a canceled snapshot', function (string $providerStatus, string $localStatus): void {
    $api = Mockery::mock();
    $subscriptions = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
    $subscriptions->shouldReceive('findIdBySid')->once()->with('sub_delayed', 1)->andReturn(42);
    $lock = 'fb:stripe:' . substr(hash('sha256', '1:sub_delayed'), 0, 54);
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('getDatabasePlatform')->andReturn(new Doctrine\DBAL\Platforms\MySQLPlatform());
    $connection->shouldReceive('fetchOne')->once()->with('SELECT GET_LOCK(:name, :timeout)', ['name' => $lock, 'timeout' => 10])->globally()->ordered()->andReturn(1);
    $provider = Mockery::mock();
    $provider->shouldReceive('retrieve')->once()->with('sub_delayed', [])->globally()->ordered()->andReturn((object) ['id' => 'sub_delayed', 'status' => $providerStatus]);
    $subscriptions->shouldReceive('updateStatusForGatewayLink')->once()->with(42, 'sub_delayed', 1, $localStatus)->globally()->ordered();
    $connection->shouldReceive('executeStatement')->once()->with('SELECT RELEASE_LOCK(:name)', ['name' => $lock])->globally()->ordered()->andReturn(1);
    $stripe = Mockery::mock(StripeClient::class);
    $stripeV1 = Mockery::mock();
    $stripe->v1 = $stripeV1;
    $stripeV1->subscriptions = $provider;
    setPrivateProperty($this->adapter, 'stripe', $stripe);
    $di = container();
    $di['em']->shouldReceive('getConnection')->andReturn($connection);
    $di['mod_service'] = $di->protect(fn () => $subscriptions);
    $this->adapter->setDi($di);
    $event = (object) ['data' => (object) ['object' => (object) ['id' => 'sub_delayed', 'status' => 'unpaid']]];
    expect(invokePrivateMethod($this->adapter, 'handleSubscriptionUpdated', [$api, buildTransaction(), $event]))->toBeFalse();
})->with([['canceled', 'canceled'], ['past_due', 'active']]);

test('Stripe state reconciliation failures remain retryable instead of acknowledging an old update', function (): void {
    $api = Mockery::mock();
    $subscriptions = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
    $subscriptions->shouldReceive('findIdBySid')->once()->with('sub_delayed', 1)->andReturn(42);
    $subscriptions->shouldNotReceive('updateStatusForGatewayLink');
    $provider = Mockery::mock();
    $provider->shouldReceive('retrieve')->once()->andThrow(new RuntimeException('Stripe unavailable'));
    $stripe = Mockery::mock(StripeClient::class);
    $stripeV1 = Mockery::mock();
    $stripe->v1 = $stripeV1;
    $stripeV1->subscriptions = $provider;
    setPrivateProperty($this->adapter, 'stripe', $stripe);
    $di = container();
    $di['mod_service'] = $di->protect(fn () => $subscriptions);
    $this->adapter->setDi($di);
    $event = (object) ['data' => (object) ['object' => (object) ['id' => 'sub_delayed', 'status' => 'unpaid']]];
    expect(fn () => invokePrivateMethod($this->adapter, 'handleSubscriptionUpdated', [$api, buildTransaction(), $event]))->toThrow(RuntimeException::class, 'Stripe unavailable');
});

test('Stripe refuses to create a recurring price when the invoice no longer has a valid period', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 42, 'currency' => 'USD']);
    $billing = Mockery::mock(Box\Mod\Invoice\Service::class);
    $billing->shouldReceive('getTotalWithTax')->andReturn(12.0);
    $subscriptions = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
    $subscriptions->shouldReceive('getSubscriptionPeriod')->once()->with($invoice)->andReturnNull();
    $di = container();
    $di['mod_service'] = $di->protect(fn (string $name, string $sub = '') => $sub === 'Subscription' ? $subscriptions : $billing);
    $this->adapter->setDi($di);
    expect(fn () => invokePrivateMethod($this->adapter, 'getOrCreatePriceId', [$invoice]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'no longer eligible for a subscription');
});

test('a stored Stripe setup price cannot subscribe an invoice that became ineligible', function (bool $webhook): void {
    $invoice = createEntity(Invoice::class, ['id' => 92, 'currency' => 'USD']);
    $intent = Stripe\SetupIntent::constructFrom([
        'id' => 'seti_outdated',
        'status' => 'succeeded',
        'customer' => 'cus_invoice',
        'metadata' => ['invoice_id' => '92', 'gateway_id' => '1', 'price_id' => 'price_old'],
    ]);
    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('find')->with(92)->andReturn($invoice);
    $subscriptions = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
    $subscriptions->shouldReceive('getSubscriptionPeriod')->once()->with($invoice)->andReturnNull();
    $di['mod_service'] = $di->protect(fn () => $subscriptions);
    $this->adapter->setDi($di);
    $stripe = Mockery::mock(StripeClient::class);
    $stripeV1 = Mockery::mock();
    $stripe->v1 = $stripeV1;
    $stripeV1->subscriptions = Mockery::mock();
    $stripeV1->subscriptions->shouldNotReceive('create');
    $stripeV1->setupIntents = Mockery::mock();
    $stripeV1->setupIntents->shouldReceive('retrieve')->times($webhook ? 0 : 1)->with($intent->id, [])->andReturn($intent);
    setPrivateProperty($this->adapter, 'stripe', $stripe);
    $tx = buildTransaction();
    $tx->id = 702;
    $api = Mockery::mock();
    $call = $webhook
        ? fn (): mixed => invokePrivateMethod($this->adapter, 'handleSetupIntentSucceededWebhook', [$api, $tx, (object) ['data' => (object) ['object' => $intent]], 1])
        : fn (): mixed => invokePrivateMethod($this->adapter, 'processSetupIntent', [$api, $tx, $invoice, ['get' => ['setup_intent' => $intent->id]], 1]);

    expect($call)->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'no longer eligible for a subscription');
})->with(['webhook' => true, 'redirect' => false]);
