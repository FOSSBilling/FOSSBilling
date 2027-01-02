<?php

declare(strict_types=1);

use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Invoice\Entity\PayGatewayCustomer;
use Box\Mod\Invoice\Entity\PayGatewayProduct;
use Box\Mod\Invoice\Entity\Transaction;
use Box\Mod\Invoice\Repository\PayGatewayCustomerRepository;
use Box\Mod\Invoice\Repository\PayGatewayProductRepository;
use Box\Mod\Invoice\Repository\TransactionRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use FOSSBilling\Core\Extension\Contract\Payment\CheckoutUrls;
use Stripe\StripeClient;

use function Tests\Helpers\container;
use function Tests\Helpers\createEntity;
use function Tests\Helpers\moduleService;
use function Tests\Helpers\setEntityId;

const TEST_WEBHOOK_SECRET = 'whsec_test_dummy';

beforeEach(function (): void {
    $this->adapter = new FOSSBilling\Extension\Gateway\Stripe\Stripe([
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

function stripeCheckoutUrls(): CheckoutUrls
{
    return new CheckoutUrls(
        'https://billing.example/return?hash=abc',
        'https://billing.example/cancel?hash=abc',
        'https://billing.example/ipn.php?gateway_id=1',
    );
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

    $clientRepo = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
    $clientRepo->shouldReceive('find')->byDefault()->andReturnUsing(fn (int $id): object => createEntity(Box\Mod\Client\Entity\Client::class, ['id' => $id, 'currency' => 'USD']));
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
            ->toThrow(FOSSBilling\Core\Extension\Contract\Payment\Exception::class);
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
        fn (): never => throw new RuntimeException('Processing failed'),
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

        $html = invokePrivateMethod($this->adapter, '_generateSubscriptionForm', [$invoiceModel, stripeCheckoutUrls()]);

        expect($html)->toContain('seti_lock_secret');
    });

    test('changes the idempotency key when the resolved customer/price differ for the same invoice', function (): void {
        // Regression coverage for https://github.com/FOSSBilling/FOSSBilling/issues/4228: reusing
        // a plain invoice-id idempotency key across two different resolved customer/price pairs
        // (e.g. an admin edits the invoice's items/amount between two checkout page loads) is
        // exactly the parameter-mismatch bug this file exists to avoid, so the key must be hashed
        // from the actual request params too - matching _generateForm()'s existing pattern.
        $resolveKeyFor = function (string $externalCustomerId, string $externalPriceId): ?string {
            $adapter = new FOSSBilling\Extension\Gateway\Stripe\Stripe([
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

            invokePrivateMethod($adapter, 'generateSubscriptionFormUnderLock', [$invoiceModel, stripeCheckoutUrls()]);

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

    test('returns the winning price ID instead of its own resolved ID when a concurrent request caches first', function (): void {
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

test('checkout buyer details are encoded as JS string literals', function (): void {
    // HTML entities are never decoded inside <script>, so HTML-escaping would
    // corrupt the data sent to Stripe (issue #4305).
    $encoded = invokePrivateMethod($this->adapter, 'encodeJsString', ["O'Brien & <Sons>"]);

    expect($encoded)->toBe('"O\u0027Brien \u0026 \u003CSons\u003E"')
        ->and(json_decode($encoded))->toBe("O'Brien & <Sons>")
        ->and($encoded)->not->toContain('</script>');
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
        expect(FOSSBilling\Extension\Gateway\Stripe\Stripe::supportsRefunds())->toBeTrue();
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
        expect(fn () => $this->adapter->refundPayment('seti_123', 5.00, 'USD'))->toThrow(FOSSBilling\Core\Extension\Contract\Payment\Exception::class);
        expect(fn () => $this->adapter->refundPayment('pi_123', 0, 'USD'))->toThrow(FOSSBilling\Core\Extension\Contract\Payment\Exception::class);
    });

    test('wraps Stripe API failures', function (): void {
        $refunds = Mockery::mock();
        $refunds->shouldReceive('create')->once()->andThrow(new Stripe\Exception\InvalidRequestException('Already refunded', 400));

        $stripe = Mockery::mock(StripeClient::class);
        $stripeV1 = Mockery::mock();
        $stripe->v1 = $stripeV1;
        $stripeV1->refunds = $refunds;
        setPrivateProperty($this->adapter, 'stripe', $stripe);

        expect(fn () => $this->adapter->refundPayment('pi_123', 5.00, 'USD'))->toThrow(FOSSBilling\Core\Extension\Contract\Payment\Exception::class, 'Stripe refund failed');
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

        expect(fn (): string => $this->adapter->refundPayment('in_987', 20.00, 'USD'))->toThrow(FOSSBilling\Core\Extension\Contract\Payment\Exception::class, 'has no refundable payment');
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
        $this->adapter = new FOSSBilling\Extension\Gateway\Stripe\Stripe([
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
        $this->adapter = new FOSSBilling\Extension\Gateway\Stripe\Stripe([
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
        expect(fn () => $this->adapter->inspectPayment('pi_recovery', 21))->toThrow(FOSSBilling\Core\Extension\Contract\Payment\Exception::class);
    } else {
        expect($this->adapter->inspectPayment('pi_recovery', 21)['state'])->toBe($expected);
    }
})->with([
    ['succeeded', 'settled', '21', '1'], ['processing', 'pending', '21', '1'], ['canceled', 'failed', '21', '1'],
    ['requires_action', 'unknown', '21', '1'], ['succeeded', 'reject', '22', '1'], ['succeeded', 'reject', '21', '2'],
]);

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

test('Stripe refuses to create a recurring price when the invoice no longer has a valid period', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 42, 'currency' => 'USD']);
    $billing = Mockery::mock(Box\Mod\Invoice\Service::class);
    $billing->shouldReceive('getTotalWithTax')->andReturn(12.0);
    $subscriptions = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
    $subscriptions->shouldReceive('getSubscriptionPeriod')->once()->with($invoice)->andReturnNull();
    $di = container();
    $di['mod_service'] = $di->protect(fn (string $name, string $sub = '') => $sub === 'Subscription' ? $subscriptions : $billing);
    $this->adapter->setDi($di);
    expect(fn (): mixed => invokePrivateMethod($this->adapter, 'getOrCreatePriceId', [$invoice]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'no longer eligible for a subscription');
});

describe('Gateway checkout', function (): void {
    test('renders a one-time Stripe Elements form', function (): void {
        $invoice = createEntity(Invoice::class, [
            'id' => 5, 'client_id' => 7, 'currency' => 'USD', 'hash' => 'abc123',
            'buyer_email' => 'buyer@example.com', 'buyer_first_name' => 'Ada', 'buyer_last_name' => 'Lovelace',
            'serie' => 'INV-', 'nr' => 42,
        ]);

        $invoiceService = Mockery::mock(Box\Mod\Invoice\Service::class);
        $invoiceService->shouldReceive('getBalanceDue')->with($invoice)->andReturn(25.50);
        $invoiceService->shouldReceive('getTotalWithTax')->andReturn(25.50);

        $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
        $connection->shouldReceive('fetchAllAssociative')->andReturn([['title' => 'Hosting']]);

        $invoiceRepo = Mockery::mock(Box\Mod\Invoice\Repository\InvoiceRepository::class);
        $invoiceRepo->shouldReceive('find')->with(5)->andReturn($invoice);
        $di = container();
        $di['em']->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
        $di['em']->shouldReceive('getConnection')->andReturn($connection);
        $di['mod_service'] = $di->protect(fn () => $invoiceService);
        $this->adapter->setDi($di);

        $intents = Mockery::mock();
        $intents->shouldReceive('create')->once()->andReturn((object) ['id' => 'pi_checkout', 'client_secret' => 'pi_checkout_secret']);
        $stripe = Mockery::mock(StripeClient::class);
        $stripeV1 = Mockery::mock();
        $stripe->v1 = $stripeV1;
        $stripeV1->paymentIntents = $intents;
        setPrivateProperty($this->adapter, 'stripe', $stripe);

        $checkout = $this->adapter->checkout(new FOSSBilling\Core\Extension\Contract\Payment\CheckoutRequest(
            invoice: new FOSSBilling\Core\Extension\Contract\Payment\InvoiceView(
                id: 5, clientId: 7, gatewayId: 1, currency: 'USD', hash: 'abc123',
                issued: true, status: 'unpaid', serie: 'INV-', nr: 42,
                buyerEmail: 'buyer@example.com', buyerFirstName: 'Ada', buyerLastName: 'Lovelace',
                total: 25.50, subtotal: 25.50, tax: 0.0, lines: [['title' => 'Hosting']],
                balanceDue: 25.50,
            ),
            subscription: false,
            urls: stripeCheckoutUrls(),
            testMode: true,
        ));

        expect($checkout)->toBeInstanceOf(FOSSBilling\Core\Extension\Contract\Payment\Checkout\Html::class)
            ->and($checkout->html)->toContain('pi_checkout_secret', 'pk_test_dummy', 'https://billing.example/ipn.php');
    });

    test('renders a subscription setup form', function (): void {
        $invoice = createEntity(Invoice::class, [
            'id' => 6, 'client_id' => 7, 'currency' => 'USD', 'hash' => 'def456',
            'buyer_email' => 'buyer@example.com', 'buyer_first_name' => 'Ada', 'buyer_last_name' => 'Lovelace',
            'serie' => 'INV-', 'nr' => 43,
        ]);
        setEntityId($invoice, 6);

        $customerRepo = Mockery::mock(PayGatewayCustomerRepository::class);
        $customerRepo->shouldReceive('findOneByGatewayAndClient')->andReturn(
            createEntity(PayGatewayCustomer::class, ['external_customer_id' => 'cus_sub'])
        );
        $productRepo = Mockery::mock(PayGatewayProductRepository::class);
        $productRepo->shouldReceive('findOneByGatewayAndCacheKey')->andReturn(
            createEntity(PayGatewayProduct::class, ['external_price_id' => 'price_sub'])
        );

        $invoiceRepo = Mockery::mock(Box\Mod\Invoice\Repository\InvoiceRepository::class);
        $invoiceRepo->shouldReceive('find')->with(6)->andReturn($invoice);
        $di = container();
        $di['em']->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
        $di['em']->shouldReceive('getRepository')->with(PayGatewayCustomer::class)->andReturn($customerRepo);
        $di['em']->shouldReceive('getRepository')->with(PayGatewayProduct::class)->andReturn($productRepo);
        $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
        $connection->shouldReceive('fetchAllAssociative')->andReturn([['title' => 'Test Product']]);
        $connection->shouldIgnoreMissing();
        $di['em']->shouldReceive('getConnection')->andReturn($connection);
        $subscriptionService = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
        $subscriptionService->shouldReceive('getSubscriptionPeriod')->andReturn('1M');
        $services = $di['mod_service'];
        unset($di['mod_service']);
        $di['mod_service'] = $di->protect(fn (string $name, string $sub = ''): object => $sub === 'Subscription' ? $subscriptionService : (is_callable($services) ? $services($name, $sub) : Mockery::mock()));
        $this->adapter->setDi($di);

        $setupIntents = Mockery::mock();
        $setupIntents->shouldReceive('create')->once()->andReturn((object) ['id' => 'seti_sub', 'client_secret' => 'seti_sub_secret']);
        $stripe = Mockery::mock(StripeClient::class);
        $stripeV1 = Mockery::mock();
        $stripe->v1 = $stripeV1;
        $stripeV1->setupIntents = $setupIntents;
        setPrivateProperty($this->adapter, 'stripe', $stripe);

        $checkout = $this->adapter->checkout(new FOSSBilling\Core\Extension\Contract\Payment\CheckoutRequest(
            invoice: new FOSSBilling\Core\Extension\Contract\Payment\InvoiceView(
                id: 6, clientId: 7, gatewayId: 1, currency: 'USD', hash: 'def456',
                issued: true, status: 'unpaid', serie: 'INV-', nr: 43,
                buyerEmail: 'buyer@example.com', buyerFirstName: 'Ada', buyerLastName: 'Lovelace',
                total: 10.0, subtotal: 10.0, tax: 0.0, lines: [],
                balanceDue: 10.0,
            ),
            subscription: true,
            urls: stripeCheckoutUrls(),
            testMode: true,
        ));

        expect($checkout)->toBeInstanceOf(FOSSBilling\Core\Extension\Contract\Payment\Checkout\Html::class)
            ->and($checkout->html)->toContain('seti_sub_secret', 'pk_test_dummy');
    });

    test('refuses checkout for an unknown invoice', function (): void {
        $invoiceRepo = Mockery::mock(Box\Mod\Invoice\Repository\InvoiceRepository::class);
        $invoiceRepo->shouldReceive('find')->with(404)->andReturn(null);
        $di = container();
        $di['em']->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);
        $this->adapter->setDi($di);

        expect(fn () => $this->adapter->checkout(new FOSSBilling\Core\Extension\Contract\Payment\CheckoutRequest(
            invoice: new FOSSBilling\Core\Extension\Contract\Payment\InvoiceView(
                id: 404, clientId: 7, gatewayId: 1, currency: 'USD', hash: 'abc',
                issued: true,
            ),
            subscription: false,
            urls: stripeCheckoutUrls(),
            testMode: true,
        )))->toThrow(FOSSBilling\Core\Extension\Contract\Payment\Exception::class, 'Invoice not found');
    });
});

describe('Gateway webhook classification', function (): void {
    test('rejects unsigned webhook payloads', function (): void {
        $rawBody = json_encode(['type' => 'payment_intent.succeeded', 'id' => 'evt_1'], JSON_THROW_ON_ERROR);

        expect(fn () => $this->adapter->handleWebhook(new FOSSBilling\Core\Extension\Contract\Payment\WebhookRequest([], [], $rawBody, [])))
            ->toThrow(FOSSBilling\Core\Extension\Contract\Payment\Exception::class, 'signature');
    });

    test('rejects forged webhook signatures', function (): void {
        $rawBody = json_encode(['type' => 'payment_intent.succeeded', 'id' => 'evt_1'], JSON_THROW_ON_ERROR);

        expect(fn () => $this->adapter->handleWebhook(new FOSSBilling\Core\Extension\Contract\Payment\WebhookRequest([], [], $rawBody, ['Stripe-Signature' => signStripeWebhookPayload($rawBody, 'whsec_wrong')])))
            ->toThrow(FOSSBilling\Core\Extension\Contract\Payment\Exception::class, 'signature');
    });

    test('settles a one-time payment_intent.succeeded webhook', function (): void {
        $rawBody = json_encode([
            'id' => 'evt_pi', 'type' => 'payment_intent.succeeded',
            'data' => ['object' => [
                'id' => 'pi_webhook', 'object' => 'payment_intent', 'status' => 'succeeded',
                'amount' => 2550, 'currency' => 'usd',
                'metadata' => ['invoice_id' => '5', 'gateway_id' => '1'],
            ]],
        ], JSON_THROW_ON_ERROR);

        $result = $this->adapter->handleWebhook(new FOSSBilling\Core\Extension\Contract\Payment\WebhookRequest(
            [], [], $rawBody, ['Stripe-Signature' => signStripeWebhookPayload($rawBody)]
        ));

        expect($result->events)->toHaveCount(1);
        $event = $result->events[0];
        expect($event->kind)->toBe(FOSSBilling\Core\Extension\Contract\Payment\EventKind::Captured)
            ->and($event->reference)->toBe('pi_webhook')
            ->and($event->amount)->toBe(25.5)
            ->and($event->currency)->toBe('USD')
            ->and($event->invoiceId)->toBe(5);
    });

    test('ignores events for another gateway installation', function (): void {
        $rawBody = json_encode([
            'id' => 'evt_foreign', 'type' => 'payment_intent.succeeded',
            'data' => ['object' => [
                'id' => 'pi_foreign', 'object' => 'payment_intent', 'status' => 'succeeded',
                'amount' => 100, 'currency' => 'usd',
                'metadata' => ['invoice_id' => '9', 'gateway_id' => '2'],
            ]],
        ], JSON_THROW_ON_ERROR);

        $result = $this->adapter->handleWebhook(new FOSSBilling\Core\Extension\Contract\Payment\WebhookRequest(
            [], [], $rawBody, ['Stripe-Signature' => signStripeWebhookPayload($rawBody)]
        ));

        expect($result->events)->toBe([]);
    });

    test('acknowledges unlisted event types without events', function (): void {
        $rawBody = json_encode([
            'id' => 'evt_noise', 'type' => 'invoice.created',
            'data' => ['object' => ['id' => 'in_noise', 'object' => 'invoice']],
        ], JSON_THROW_ON_ERROR);

        $result = $this->adapter->handleWebhook(new FOSSBilling\Core\Extension\Contract\Payment\WebhookRequest(
            [], [], $rawBody, ['Stripe-Signature' => signStripeWebhookPayload($rawBody)]
        ));

        expect($result->events)->toBe([]);
    });

    test('ignores dashboard refunds for the admin to record', function (): void {
        $rawBody = json_encode([
            'id' => 'evt_refund', 'type' => 'refund.created',
            'data' => ['object' => ['id' => 're_dash', 'object' => 'refund', 'amount' => 500, 'currency' => 'usd']],
        ], JSON_THROW_ON_ERROR);

        $result = $this->adapter->handleWebhook(new FOSSBilling\Core\Extension\Contract\Payment\WebhookRequest(
            [], [], $rawBody, ['Stripe-Signature' => signStripeWebhookPayload($rawBody)]
        ));

        expect($result->events)->toBe([]);
    });

    test('classifies return-url payment intents', function (): void {
        $intent = (object) [
            'id' => 'pi_return', 'status' => 'succeeded', 'amount' => 2550, 'currency' => 'usd',
            'metadata' => (object) ['invoice_id' => '5', 'gateway_id' => '1'],
        ];
        $intents = Mockery::mock();
        $intents->shouldReceive('retrieve')->once()->with('pi_return', [])->andReturn($intent);
        $stripe = Mockery::mock(StripeClient::class);
        $stripeV1 = Mockery::mock();
        $stripe->v1 = $stripeV1;
        $stripeV1->paymentIntents = $intents;
        setPrivateProperty($this->adapter, 'stripe', $stripe);

        $result = $this->adapter->handleWebhook(new FOSSBilling\Core\Extension\Contract\Payment\WebhookRequest(
            ['payment_intent' => 'pi_return'], [], '', []
        ));

        expect($result->events)->toHaveCount(1)
            ->and($result->events[0]->kind)->toBe(FOSSBilling\Core\Extension\Contract\Payment\EventKind::Captured)
            ->and($result->events[0]->reference)->toBe('pi_return');
    });

    test('rejects return-url payment intents that did not succeed', function (): void {
        $intent = (object) [
            'id' => 'pi_failed', 'status' => 'requires_payment_method',
            'amount' => 2550, 'currency' => 'usd',
            'metadata' => (object) ['invoice_id' => '5', 'gateway_id' => '1'],
        ];
        $intents = Mockery::mock();
        $intents->shouldReceive('retrieve')->once()->with('pi_failed', [])->andReturn($intent);
        $stripe = Mockery::mock(StripeClient::class);
        $stripeV1 = Mockery::mock();
        $stripe->v1 = $stripeV1;
        $stripeV1->paymentIntents = $intents;
        setPrivateProperty($this->adapter, 'stripe', $stripe);

        expect(fn () => $this->adapter->handleWebhook(new FOSSBilling\Core\Extension\Contract\Payment\WebhookRequest(
            ['payment_intent' => 'pi_failed'], [], '', []
        )))->toThrow(FOSSBilling\Core\Extension\Contract\Payment\Exception::class);
    });

    test('classifies return-url setup intents into subscriptions', function (): void {
        $setupIntent = (object) [
            'id' => 'seti_return', 'status' => 'succeeded', 'customer' => 'cus_9',
            'metadata' => (object) ['invoice_id' => '9', 'price_id' => 'price_9', 'gateway_id' => '1'],
        ];
        $subscription = Stripe\Subscription::constructFrom([
            'id' => 'sub_return',
            'items' => ['data' => [['price' => ['unit_amount' => 1200, 'currency' => 'usd']]]],
        ]);
        $setupIntents = Mockery::mock();
        $setupIntents->shouldReceive('retrieve')->once()->with('seti_return', [])->andReturn($setupIntent);
        $subscriptions = Mockery::mock();
        $subscriptions->shouldReceive('create')->once()->andReturn($subscription);
        $stripe = Mockery::mock(StripeClient::class);
        $stripeV1 = Mockery::mock();
        $stripe->v1 = $stripeV1;
        $stripeV1->setupIntents = $setupIntents;
        $stripeV1->subscriptions = $subscriptions;
        setPrivateProperty($this->adapter, 'stripe', $stripe);

        $result = $this->adapter->handleWebhook(new FOSSBilling\Core\Extension\Contract\Payment\WebhookRequest(
            ['setup_intent' => 'seti_return'], [], '', []
        ));

        expect($result->events)->toHaveCount(1);
        $event = $result->events[0];
        expect($event->kind)->toBe(FOSSBilling\Core\Extension\Contract\Payment\EventKind::SubscriptionStarted)
            ->and($event->reference)->toBe('sub_return')
            ->and($event->invoiceId)->toBe(9)
            ->and($event->subscriptionReference)->toBe('sub_return');
    });

    test('classifies subscription deletions', function (): void {
        $rawBody = json_encode([
            'id' => 'evt_sub_del', 'type' => 'customer.subscription.deleted',
            'data' => ['object' => ['id' => 'sub_gone', 'object' => 'subscription', 'metadata' => ['gateway_id' => '1']]],
        ], JSON_THROW_ON_ERROR);

        $result = $this->adapter->handleWebhook(new FOSSBilling\Core\Extension\Contract\Payment\WebhookRequest(
            [], [], $rawBody, ['Stripe-Signature' => signStripeWebhookPayload($rawBody)]
        ));

        expect($result->events)->toHaveCount(1);
        $event = $result->events[0];
        expect($event->kind)->toBe(FOSSBilling\Core\Extension\Contract\Payment\EventKind::SubscriptionCancelled)
            ->and($event->reference)->toBe('sub_gone');
    });

    test('classifies paid subscription invoices', function (): void {
        $subscription = (object) ['id' => 'sub_renew', 'metadata' => (object) ['invoice_id' => '5', 'client_id' => '7', 'gateway_id' => '1']];
        $subscriptions = Mockery::mock();
        $subscriptions->shouldReceive('retrieve')->once()->with('sub_renew', [])->andReturn($subscription);
        $stripe = Mockery::mock(StripeClient::class);
        $stripeV1 = Mockery::mock();
        $stripe->v1 = $stripeV1;
        $stripeV1->subscriptions = $subscriptions;
        setPrivateProperty($this->adapter, 'stripe', $stripe);

        $rawBody = json_encode([
            'id' => 'evt_inv', 'type' => 'invoice.paid',
            'data' => ['object' => [
                'id' => 'in_renew', 'object' => 'invoice', 'subscription' => 'sub_renew',
                'amount_paid' => 1200, 'currency' => 'usd',
            ]],
        ], JSON_THROW_ON_ERROR);

        $result = $this->adapter->handleWebhook(new FOSSBilling\Core\Extension\Contract\Payment\WebhookRequest(
            [], [], $rawBody, ['Stripe-Signature' => signStripeWebhookPayload($rawBody)]
        ));

        expect($result->events)->toHaveCount(1);
        $event = $result->events[0];
        expect($event->kind)->toBe(FOSSBilling\Core\Extension\Contract\Payment\EventKind::Captured)
            ->and($event->reference)->toBe('in_renew')
            ->and($event->amount)->toBe(12.0)
            ->and($event->subscriptionReference)->toBe('sub_renew')
            ->and($event->invoiceId)->toBe(5);
    });
});

describe('Gateway settings validation', function (): void {
    test('accepts empty and complete key sets', function (): void {
        expect(fn () => $this->adapter->validateSettings([]))->not->toThrow(Exception::class);
        expect(fn () => $this->adapter->validateSettings([
            'api_key' => 'sk_live', 'pub_key' => 'pk_live', 'webhook_secret' => 'whsec_live',
        ]))->not->toThrow(Exception::class);
    });

    test('rejects partial key sets', function (): void {
        expect(fn () => $this->adapter->validateSettings(['api_key' => 'sk_live']))
            ->toThrow(FOSSBilling\Core\Extension\Contract\Payment\Exception::class);
        expect(fn () => $this->adapter->validateSettings(['test_api_key' => 'sk_test']))
            ->toThrow(FOSSBilling\Core\Extension\Contract\Payment\Exception::class);
    });
});
