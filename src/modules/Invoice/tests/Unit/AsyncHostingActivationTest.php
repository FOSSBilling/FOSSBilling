<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 */

use Box\Mod\Cart\Entity\Cart;
use Box\Mod\Cart\Entity\CartProduct;
use Box\Mod\Client\Entity\Client;
use Box\Mod\Client\Entity\ClientBalance;
use Box\Mod\Currency\Entity\Currency;
use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Invoice\Entity\InvoiceItem;
use Box\Mod\Invoice\Entity\PayGateway;
use Box\Mod\Invoice\Entity\Transaction;
use Box\Mod\Invoice\Job\ActivatePaidHostingOrder;
use Box\Mod\Invoice\ServiceInvoiceItem;
use Box\Mod\Order\Entity\Order;
use Box\Mod\Order\Event\AfterAdminOrderActivateEvent;
use Box\Mod\Order\Event\BeforeAdminOrderActivateEvent;
use Box\Mod\Order\Job\ActivateHostingOrder;
use Box\Mod\Product\Entity\Product;
use Box\Mod\Product\Entity\ProductPayment;
use Box\Mod\Product\Service as ProductService;
use Box\Mod\Servicehosting\Entity\ServiceHosting;
use Box\Mod\Servicehosting\Entity\ServiceHostingHp;
use Box\Mod\Servicehosting\Entity\ServiceHostingServer;
use Doctrine\DBAL\Exception\DriverException;
use FOSSBilling\Core\Doctrine\EntityManagerFactory;
use FOSSBilling\Core\Doctrine\NamedLock;
use FOSSBilling\Core\Doctrine\SchemaInstaller;
use FOSSBilling\Core\Events\EventDispatcher;
use FOSSBilling\Core\Exception\InformationException;
use FOSSBilling\Core\Logging\Logger;
use FOSSBilling\Core\Security\Session;
use Symfony\Component\EventDispatcher\EventDispatcher as SymfonyEventDispatcher;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Session\Session as SymfonySession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Messenger\Exception\TransportException as MessengerTransportException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Tests\Helpers\fencedConnection;

// cspell:ignore removeacct suspendacct unsuspendacct

function paidWhmTestContainer(Doctrine\DBAL\Connection $connection, HttpClientInterface $http): Pimple\Container
{
    $di = require PATH_ROOT . '/di.php';
    $di['em'] = EntityManagerFactory::create($connection);
    $di['pdo'] = $connection->getNativeConnection();
    $di['logger'] = new Logger();
    $di['session'] = new Session(new SymfonySession(new MockArraySessionStorage()));
    $di['event_dispatcher'] = new EventDispatcher(static fn (): array => ['invoice'], $di['mod_service']);
    $serverManager = $di['server_manager'];
    $di['server_manager'] = $di->protect(static function (string $name, array $config) use ($connection, $http, $serverManager): FOSSBilling\Core\Extension\Contract\Server\Manager {
        expect($connection->isTransactionActive())->toBeFalse();
        if ($name !== 'Whm') {
            return $serverManager($name, $config);
        }

        return new class($config, $http) extends FOSSBilling\Extension\Manager\Whm\Whm {
            public function __construct(array $config, private readonly HttpClientInterface $http)
            {
                parent::__construct($config);
            }

            public function getHttpClient(): HttpClientInterface
            {
                return $this->http;
            }
        };
    });

    return $di;
}

function setHestiaActivationHttpClient(Pimple\Container $di, HttpClientInterface $http): void
{
    $di['server_manager'] = $di->protect(static fn (string $name, array $config): FOSSBilling\Core\Extension\Contract\Server\Manager => new class($config, $http) extends FOSSBilling\Extension\Manager\Hestia\Hestia {
        public function __construct(array $config, private readonly HttpClientInterface $http)
        {
            parent::__construct($config);
        }

        public function getHttpClient(): HttpClientInterface
        {
            return $this->http;
        }
    });
}

function setCwpActivationHttpClient(Pimple\Container $di, HttpClientInterface $http): void
{
    $di['server_manager'] = $di->protect(static fn (string $name, array $config): FOSSBilling\Core\Extension\Contract\Server\Manager => new class($config, $http) extends FOSSBilling\Extension\Manager\CWP\CWP {
        public function __construct(array $config, private readonly HttpClientInterface $http)
        {
            parent::__construct($config);
        }

        public function getHttpClient(): HttpClientInterface
        {
            return $this->http;
        }
    });
}

function paidWhmStripeCallback(Pimple\Container $di, Invoice $invoice): array
{
    $secret = 'whsec_whm_test';
    $gateway = $invoice->getGateway();
    $gateway->setGateway('Stripe')->setTestMode(true)->setConfig([
        'test_api_key' => 'sk_test_dummy',
        'test_pub_key' => 'pk_test_dummy',
        'test_webhook_secret' => $secret,
    ]);
    $di['em']->flush();
    $body = json_encode([
        'id' => 'evt_whm_test',
        'object' => 'event',
        'type' => 'payment_intent.succeeded',
        'data' => ['object' => [
            'id' => 'pi_whm_test',
            'object' => 'payment_intent',
            'status' => 'succeeded',
            'amount' => 1000,
            'currency' => 'usd',
            'metadata' => ['invoice_id' => (string) $invoice->getId(), 'gateway_id' => (string) $gateway->getId()],
        ]],
    ], JSON_THROW_ON_ERROR);
    $timestamp = time();

    return [
        'gateway_id' => $gateway->getId(),
        'skip_validation' => true,
        'http_raw_post_data' => $body,
        'server' => [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret),
            'REQUEST_TIME_FLOAT' => (float) $timestamp,
        ],
    ];
}

function whmCheckoutCart(Doctrine\ORM\EntityManagerInterface $em, Order $order, string $setup, int $price, ?string $addonSetup = null): Cart
{
    $currency = $em->getRepository(Currency::class)->findOneBy(['code' => 'USD']);
    $product = $em->find(Product::class, $order->getProductId());
    $pricing = (new ProductPayment())->setType(ProductPayment::ONCE)->setOncePrice($price);
    $product->setProductPayment($pricing)->setSetup($setup)->setStatus('enabled')->setTitle('WHM hosting');
    $cart = (new Cart())->setCurrencyId($currency->getId())->setSessionId('whm-checkout');
    $item = (new CartProduct())->setCart($cart)->setProductId($product->getId())->setConfig($order->getConfig());
    $em->persist($pricing);
    $em->persist($cart);
    $em->persist($item);
    $em->flush();

    if ($addonSetup !== null) {
        $addon = (new Product())->setType(ProductService::CUSTOM)->setTitle('Hosting add-on')->setIsAddon(true)
            ->setStatus('enabled')->setSetup($addonSetup)->setProductPayment($pricing);
        $em->persist($addon);
        $em->flush();
        $family = Box\Mod\Cart\Service::CART_FAMILY_KEY;
        $item->setConfig([$family => 'hosting-family'] + $item->getConfig());
        $em->persist((new CartProduct())->setCart($cart)->setProductId($addon->getId())->setConfig([
            $family => 'hosting-family', 'parent_id' => $product->getId(),
        ]));
        $em->flush();
    }

    return $cart;
}

/** @return array{Order, InvoiceItem} */
function addWhmInvoiceAddon(Doctrine\ORM\EntityManagerInterface $em, Order $parent, Invoice $invoice): array
{
    $product = (new Product())->setType(ProductService::CUSTOM)->setTitle('Hosting add-on')->setIsAddon(true);
    $em->persist($product);
    $em->flush();
    $order = (new Order())->setClientId($parent->getClientId())->setProductId($product->getId())
        ->setServiceType(ProductService::CUSTOM)->setGroupId($parent->getGroupId())->setGroupMaster(false)
        ->setStatus(Order::STATUS_PENDING_SETUP)->setConfig(['parent_id' => $parent->getProductId()]);
    $em->persist($order);
    $em->flush();
    $item = (new InvoiceItem())->setInvoice($invoice)->setType(InvoiceItem::TYPE_ORDER)->setTask(InvoiceItem::TASK_ACTIVATE)
        ->setRelId((string) $order->getId())->setPrice(5)->setQuantity(1)->setStatus(InvoiceItem::STATUS_PENDING_PAYMENT);
    $em->persist($item);
    $em->flush();

    return [$order, $item];
}

beforeEach(function (): void {
    $this->database = (new Filesystem())->tempnam(sys_get_temp_dir(), 'fossbilling-whm-');
    $this->parameters = ['driver' => 'pdo_sqlite', 'path' => $this->database];
    $this->connection = fencedConnection($this->parameters);
    $this->remoteAccount = null;
    $this->calls = [];
    $this->failure = null;
    $this->http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
        expect($this->connection->isTransactionActive())->toBeFalse();
        $action = basename((string) parse_url($url, PHP_URL_PATH));
        $this->calls[] = $action;
        if ($this->failure === 'offline') {
            throw new TransportException('WHM is offline');
        }

        if ($action === 'createacct') {
            expect($this->remoteAccount)->toBeNull();
            parse_str($options['body'], $form);
            $this->remoteAccount = ['user' => $form['username'], 'domain' => $form['domain'], 'owner' => 'admin', 'plan' => $form['plan']];
            if ($this->failure === 'lost response') {
                throw new TransportException('WHM committed the account before the response was lost');
            }
        }
        if ($action === 'removeacct') {
            $this->remoteAccount = null;
        }

        return new MockResponse(json_encode(match ($action) {
            'listaccts' => $this->remoteAccount === null
                ? ['metadata' => ['command' => 'listaccts', 'result' => 0, 'reason' => 'No accounts found.']]
                : ['metadata' => ['result' => 1], 'data' => ['acct' => [$this->remoteAccount]]],
            'listpkgs' => ['package' => [['name' => 'admin_basic']]],
            'createacct' => ['result' => [['status' => 1]]],
            'removeacct', 'suspendacct', 'unsuspendacct' => ['metadata' => ['result' => 1]],
            'accountsummary' => ['acct' => [$this->remoteAccount + ['suspended' => 0, 'ip' => '203.0.113.10']]],
            default => throw new LogicException('Unexpected WHM call: ' . $action),
        }, JSON_THROW_ON_ERROR));
    });
    $this->di = paidWhmTestContainer($this->connection, $this->http);
    $em = $this->di['em'];
    SchemaInstaller::createSchema($em);
    $client = (new Client())->setEmail('customer@example.test')->setCurrency('USD');
    $gateway = (new PayGateway())->setGateway('Custom')->setEnabled(true);
    $product = (new Product())->setType('hosting');
    $server = (new ServiceHostingServer())->setManager('Whm')->setHostname('whm.example.test')->setUsername('admin')->setPassword('test-password')->setPasswordLength(12);
    $this->server = $server;
    $plan = (new ServiceHostingHp())->setName('basic');
    foreach ([$client, $gateway, $product, $server, $plan, (new Currency('USD'))->setIsDefault(true)] as $record) {
        $em->persist($record);
    }
    $em->flush();

    $this->order = (new Order())->setClientId($client->getId())->setProductId($product->getId())->setServiceType('hosting')
        ->setGroupId('whm-family')->setGroupMaster(true)
        ->setStatus(Order::STATUS_PENDING_SETUP)->setConfig(['server_id' => $server->getId(), 'hosting_plan_id' => $plan->getId(), 'sld' => 'example', 'tld' => '.test', 'username' => 'example']);
    $this->invoice = (new Invoice())->setClientId($client->getId())->setGateway($gateway)->setCurrency('USD')->setStatus(Invoice::STATUS_UNPAID)->setIssued(true)->setNr(1);
    $em->persist($this->order);
    $em->persist($this->invoice);
    $em->flush();
    $this->item = (new InvoiceItem())->setInvoice($this->invoice)->setType(InvoiceItem::TYPE_ORDER)->setTask(InvoiceItem::TASK_ACTIVATE)
        ->setRelId((string) $this->order->getId())->setPrice(10)->setQuantity(1)->setStatus(InvoiceItem::STATUS_PENDING_PAYMENT)->setCharged(false);
    $em->persist($this->item);
    $em->flush();
    $this->payment = ['transactionId' => 'manual-whm', 'execute' => true, 'paid_at' => '2026-01-01'];
});

afterEach(function (): void {
    $this->connection->close();
    (new Filesystem())->remove($this->database);
});

test('admin payment queues WHM activation atomically and ignores a duplicate payment', function (string $gateway): void {
    $this->invoice->getGateway()->setGateway($gateway);
    $this->di['em']->flush();
    $invoiceService = $this->di['mod_service']('invoice');
    expect($invoiceService->markAsPaidByAdmin($this->invoice, $this->payment))->toBeTrue()
        ->and($invoiceService->markAsPaidByAdmin($this->invoice, $this->payment))->toBeTrue()
        ->and($this->invoice->getStatus())->toBe(Invoice::STATUS_PAID)
        ->and($this->item->getStatus())->toBe(InvoiceItem::STATUS_QUEUED)
        ->and((int) $this->connection->fetchOne('SELECT COUNT(*) FROM job_message'))->toBe(1);

    expect($invoiceService->doBatchPaidInvoiceActivation())->toBeTrue()
        ->and($this->calls)->toBe([]);
})->with(['Custom', 'Stripe']);

test('a fresh worker resumes a paid add-on after WHM activated its parent', function (): void {
    $em = $this->di['em'];
    [$addon, $addonItem] = addWhmInvoiceAddon($em, $this->order, $this->invoice);
    $domainProduct = (new Product())->setType(ProductService::DOMAIN)->setSetup(ProductService::SETUP_MANUAL);
    $em->persist($domainProduct);
    $em->flush();
    $domain = (new Order())->setClientId($this->order->getClientId())->setProductId($domainProduct->getId())
        ->setGroupId($this->order->getGroupId())->setGroupMaster(true)->setServiceType(ProductService::DOMAIN)
        ->setStatus(Order::STATUS_PENDING_SETUP);
    $em->persist($domain);
    $em->flush();
    [$ambiguousAddon, $ambiguousItem] = addWhmInvoiceAddon($em, $this->order, $this->invoice);
    $ambiguousAddon->setConfig([]);
    $em->flush();

    $parentId = $this->order->getId();
    $events = new SymfonyEventDispatcher();
    $events->addListener(AfterAdminOrderActivateEvent::class, static function (AfterAdminOrderActivateEvent $event) use ($parentId): void {
        if ($event->orderId === $parentId) {
            throw new RuntimeException('Worker stopped after WHM activation');
        }
    });
    $this->di['event_dispatcher'] = $events;
    expect($this->di['mod_service']('invoice')->markAsPaidByAdmin($this->invoice, $this->payment))->toBeTrue()
        ->and($addonItem->getStatus())->toBe(InvoiceItem::STATUS_QUEUED)
        ->and($ambiguousItem->getStatus())->toBe(InvoiceItem::STATUS_FAILED)
        ->and($this->connection->fetchFirstColumn('SELECT queue_name FROM job_message'))->toBe(['jobs'])
        ->and($this->calls)->toBe([]);
    expect($this->di['job_queue']->run(10, 60))->toBeFalse()
        ->and($this->connection->fetchOne('SELECT status FROM client_order WHERE id = ?', [$parentId]))->toBe(Order::STATUS_ACTIVE)
        ->and($this->connection->fetchOne('SELECT status FROM client_order WHERE id = ?', [$addon->getId()]))->toBe(Order::STATUS_PENDING_SETUP);

    $worker = paidWhmTestContainer($this->connection, $this->http);
    $this->connection->executeStatement("UPDATE job_message SET available_at = '2000-01-01 00:00:00'");
    expect($worker['job_queue']->run(10, 60))->toBeTrue()
        ->and($this->connection->fetchFirstColumn('SELECT status FROM invoice_item ORDER BY id'))->toBe([InvoiceItem::STATUS_EXECUTED, InvoiceItem::STATUS_EXECUTED, InvoiceItem::STATUS_FAILED])
        ->and($this->connection->fetchOne('SELECT status FROM client_order WHERE id = ?', [$addon->getId()]))->toBe(Order::STATUS_ACTIVE)
        ->and($this->connection->fetchOne('SELECT status FROM client_order WHERE id = ?', [$domain->getId()]))->toBe(Order::STATUS_PENDING_SETUP)
        ->and($this->connection->fetchOne('SELECT status FROM client_order WHERE id = ?', [$ambiguousAddon->getId()]))->toBe(Order::STATUS_PENDING_SETUP)
        ->and(array_count_values($this->calls)['createacct'])->toBe(1);

    $this->connection->update('invoice', ['status' => Invoice::STATUS_REFUNDED], ['id' => $this->invoice->getId()]);
    $worker['job_queue']->enqueue(new ActivatePaidHostingOrder($this->item->getId(), $parentId, [$addonItem->getId()]));
    expect($worker['job_queue']->run(10, 60))->toBeTrue()
        ->and($this->connection->fetchFirstColumn('SELECT queue_name FROM job_message'))->toBe([]);
});

test('a refunded queued activation makes no provider calls', function (): void {
    [$addon] = addWhmInvoiceAddon($this->di['em'], $this->order, $this->invoice);
    $billing = $this->di['mod_service']('Invoice');
    $billing->markAsPaidByAdmin($this->invoice, $this->payment);
    expect($this->connection->fetchFirstColumn('SELECT status FROM invoice_item ORDER BY id'))
        ->toBe([InvoiceItem::STATUS_QUEUED, InvoiceItem::STATUS_QUEUED]);

    $billing->refundInvoice($this->invoice, options: ['gateway_refund' => false]);
    expect($this->invoice->getStatus())->toBe(Invoice::STATUS_REFUNDED)
        ->and($this->di['job_queue']->run(1, 60))->toBeFalse()
        ->and($this->calls)->toBe([])
        ->and($this->order->getStatus())->toBe(Order::STATUS_PENDING_SETUP)
        ->and($addon->getStatus())->toBe(Order::STATUS_PENDING_SETUP);
});

test('a line refund skips only the fully refunded add-on', function (?string $eventClass): void {
    [$refunded, $refundedItem] = addWhmInvoiceAddon($this->di['em'], $this->order, $this->invoice);
    [$sibling, $siblingItem] = addWhmInvoiceAddon($this->di['em'], $this->order, $this->invoice);
    $siblingItem->setQuantity(2);
    $this->di['em']->flush();
    $billing = $this->di['mod_service']('Invoice');
    if ($eventClass !== null) {
        // Simulate a database session that can take its own refund lock again.
        $billing = Mockery::mock(Box\Mod\Invoice\Service::class)->makePartial();
        $billing->setDi($this->di);
        $billing->shouldReceive('withInvoiceRefundLock')->twice()->andReturnUsing(static fn (Invoice $invoice, callable $callback): mixed => $callback());
        $resolveService = $this->di['mod_service'];
        $this->di['mod_service'] = $this->di->protect(static fn (string $name, string $sub = '') => $name === 'Invoice' && $sub === '' ? $billing : $resolveService($name, $sub));
    }
    $billing->markAsPaidByAdmin($this->invoice, $this->payment);
    $refund = fn () => $billing->refundInvoice($this->invoice, items: [$refundedItem->getId() => 1, $siblingItem->getId() => 1], options: ['gateway_refund' => false]);
    if ($eventClass === null) {
        $refund();
    } else {
        $orderId = $eventClass === BeforeAdminOrderActivateEvent::class ? $refunded->getId() : $this->order->getId();
        $events = new SymfonyEventDispatcher();
        $events->addListener($eventClass, static function (BeforeAdminOrderActivateEvent|AfterAdminOrderActivateEvent $event) use ($orderId, $refund): void {
            if ($event->orderId === $orderId) {
                $refund();
            }
        });
        $this->di['event_dispatcher'] = $events;
    }

    expect($this->invoice->getStatus())->toBe(Invoice::STATUS_PAID)
        ->and($this->di['job_queue']->run(1, 60))->toBeTrue()
        ->and($this->connection->fetchOne('SELECT status FROM invoice_item WHERE id = ?', [$refundedItem->getId()]))->toBe(InvoiceItem::STATUS_FAILED)
        ->and($this->connection->fetchOne('SELECT service_id FROM client_order WHERE id = ?', [$refunded->getId()]))->toBeNull()
        ->and($this->connection->fetchOne('SELECT status FROM client_order WHERE id = ?', [$sibling->getId()]))->toBe(Order::STATUS_ACTIVE)
        ->and(array_count_values($this->calls)['createacct'])->toBe(1);
})->with([
    'before the worker starts' => [null],
    'after the parent activates' => [AfterAdminOrderActivateEvent::class],
    'before the add-on provider call' => [BeforeAdminOrderActivateEvent::class],
]);

test('a separately billed add-on waits for its own payment and an active parent', function (): void {
    $em = $this->di['em'];
    $addonInvoice = (new Invoice())->setClientId($this->invoice->getClientId())->setGateway($this->invoice->getGateway())
        ->setCurrency('USD')->setStatus(Invoice::STATUS_UNPAID)->setIssued(true)->setNr(2);
    $em->persist($addonInvoice);
    $em->flush();
    [$addon] = addWhmInvoiceAddon($em, $this->order, $addonInvoice);
    $addonInvoiceId = $addonInvoice->getId();
    $billing = $this->di['mod_service']('invoice');
    $billing->markAsPaidByAdmin($this->invoice, $this->payment);
    expect($this->di['job_queue']->run(10, 60))->toBeTrue()
        ->and($this->connection->fetchOne('SELECT status FROM client_order WHERE id = ?', [$addon->getId()]))->toBe(Order::STATUS_PENDING_SETUP)
        ->and($this->connection->fetchOne('SELECT status FROM invoice_item WHERE invoice_id = ?', [$addonInvoiceId]))->toBe(InvoiceItem::STATUS_PENDING_PAYMENT);

    $addonInvoice = $em->find(Invoice::class, $addonInvoiceId);
    $billing->markAsPaidByAdmin($addonInvoice, ['transactionId' => 'separate-addon-payment', 'execute' => false] + $this->payment);
    expect($billing->doBatchPaidInvoiceActivation())->toBeTrue()
        ->and($this->connection->fetchOne('SELECT status FROM invoice_item WHERE invoice_id = ?', [$addonInvoiceId]))->toBe(InvoiceItem::STATUS_QUEUED);
    $orders = $this->di['mod_service']('Order');
    $parent = $em->find(Order::class, $this->order->getId());
    expect($orders->suspendFromOrder($parent))->toBeTrue()
        ->and($this->di['job_queue']->run(1, 60))->toBeTrue()
        ->and($this->connection->fetchOne('SELECT status FROM invoice_item WHERE invoice_id = ?', [$addonInvoiceId]))->toBe(InvoiceItem::STATUS_PENDING_SETUP)
        ->and($this->connection->fetchOne('SELECT status FROM client_order WHERE id = ?', [$addon->getId()]))->toBe(Order::STATUS_PENDING_SETUP);

    expect($orders->unsuspendFromOrder($em->find(Order::class, $parent->getId())))->toBeTrue()
        ->and($billing->doBatchPaidInvoiceActivation())->toBeTrue()
        ->and($this->di['job_queue']->run(1, 60))->toBeTrue()
        ->and($this->connection->fetchOne('SELECT status FROM client_order WHERE id = ?', [$addon->getId()]))->toBe(Order::STATUS_ACTIVE)
        ->and(array_count_values($this->calls)['createacct'])->toBe(1);
});

test('requeuing a failed WHM parent picks up its unattempted paid add-ons', function (): void {
    [$addon, $addonItem] = addWhmInvoiceAddon($this->di['em'], $this->order, $this->invoice);
    $this->di['mod_service']('invoice')->markAsPaidByAdmin($this->invoice, $this->payment);
    $queue = $this->di['job_queue'];
    $this->failure = 'offline';
    for ($attempt = 0; $attempt < 4; ++$attempt) {
        expect($queue->run(10, 60))->toBeFalse();
        $this->connection->executeStatement("UPDATE job_message SET available_at = '2000-01-01 00:00:00' WHERE queue_name = 'jobs'");
    }

    expect($this->connection->fetchFirstColumn('SELECT status FROM invoice_item ORDER BY id'))
        ->toBe([InvoiceItem::STATUS_FAILED, InvoiceItem::STATUS_PENDING_SETUP]);
    $this->failure = null;
    $this->di['mod_service']('Invoice', 'InvoiceItem')->requeueItem($this->item->getId());
    expect($this->connection->fetchOne('SELECT status FROM invoice_item WHERE id = ?', [$addonItem->getId()]))->toBe(InvoiceItem::STATUS_QUEUED)
        ->and($queue->run(1, 60))->toBeTrue()
        ->and($this->connection->fetchFirstColumn('SELECT status FROM invoice_item ORDER BY id'))->toBe([InvoiceItem::STATUS_EXECUTED, InvoiceItem::STATUS_EXECUTED])
        ->and($this->connection->fetchOne('SELECT status FROM client_order WHERE id = ?', [$addon->getId()]))->toBe(Order::STATUS_ACTIVE)
        ->and(array_count_values($this->calls)['createacct'])->toBe(1);
});

test('an unpaid activation item does not block staff from retrying their own hosting activation', function (): void {
    $em = $this->di['em'];
    $em->find(Product::class, $this->order->getProductId())->setSetup(ProductService::SETUP_AFTER_PAYMENT);
    $this->server->setManager('Plesk')->setSecure(true)->setConfig(['async_provisioning' => false]);
    $hosting = (new ServiceHosting())->setServiceHostingServer($this->server)->setProvisioningStep('plesk')
        ->setProvisioningContext(['pending' => 'subscription', 'retry_token' => 'review-token']);
    $em->persist($hosting);
    $em->flush();
    $this->order->setStatus(Order::STATUS_FAILED_SETUP)->setServiceId($hosting->getId());
    $em->flush();

    expect($this->di['mod_service']('Order')->activateOrder($this->order, ['provisioning_retry_token' => 'review-token']))->toBeTrue()
        ->and($hosting->getProvisioningContext())->toBe(['pending' => 'subscription', 'retry_approved' => true])
        ->and($this->item->getStatus())->toBe(InvoiceItem::STATUS_PENDING_PAYMENT)
        ->and($this->connection->fetchOne('SELECT queue_name FROM job_message'))->toBe('jobs');
});

test('a paid hosting add-on retry keeps its parent after background provisioning is disabled', function (): void {
    $em = $this->di['em'];
    [$addon, $addonItem] = addWhmInvoiceAddon($em, $this->order, $this->invoice);
    $this->server->setManager('Plesk')->setSecure(true)->setConfig(['async_provisioning' => false]);
    $this->order->setStatus(Order::STATUS_ACTIVE);
    $this->invoice->setStatus(Invoice::STATUS_PAID);
    $addonItem->setStatus(InvoiceItem::STATUS_FAILED);
    $hosting = (new ServiceHosting())->setServiceHostingServer($this->server)->setProvisioningStep('plesk')
        ->setProvisioningContext(['pending' => 'subscription', 'retry_token' => 'review-token']);
    $em->persist($hosting);
    $em->flush();
    $addon->setServiceType(ProductService::HOSTING)->setStatus(Order::STATUS_FAILED_SETUP)->setServiceId($hosting->getId());
    $em->flush();

    $orders = $this->di['mod_service']('Order');
    $approve = fn () => $orders->activateOrder($addon, ['provisioning_retry_token' => 'review-token']);
    expect($approve)->toThrow(InformationException::class, 'from the failed invoice item');
    $addonItem->setStatus(InvoiceItem::STATUS_QUEUED);
    $em->flush();
    expect($approve)->toThrow(InformationException::class, 'Wait for the invoice activation item');
    $addonItem->setStatus(InvoiceItem::STATUS_FAILED);

    $replacement = (new ServiceHostingServer())->setManager('Plesk')->setHostname('other.example.test')
        ->setSecure(true)->setUsername('admin')->setPassword('test-password')->setConfig(['async_provisioning' => false]);
    $em->persist($replacement);
    $em->flush();
    $config = $this->order->getConfig();
    $this->order->setConfig(array_replace($config, ['server_id' => $replacement->getId()]));
    $em->flush();
    expect($orders->supportsQueuedHostingAddon($this->order, $addon))->toBeFalse();
    $this->order->setConfig($config);
    $em->flush();

    $item = $this->di['mod_service']('Invoice', 'InvoiceItem')->requeueItem($addonItem->getId(), 'review-token');

    expect($item->getStatus())->toBe(InvoiceItem::STATUS_QUEUED)
        ->and($hosting->getProvisioningContext())->toBe(['pending' => 'subscription', 'retry_approved' => true])
        ->and($this->connection->fetchOne('SELECT queue_name FROM job_message'))->toBe('jobs');
    $this->order->setStatus(Order::STATUS_SUSPENDED);
    $em->flush();
    expect($this->di['job_queue']->run(1, 60))->toBeTrue()
        ->and($this->connection->fetchOne('SELECT status FROM invoice_item WHERE id = ?', [$addonItem->getId()]))->toBe(InvoiceItem::STATUS_PENDING_SETUP)
        ->and($this->calls)->toBe([]);

    $billing = $this->di['mod_service']('Invoice');
    expect($billing->doBatchPaidInvoiceActivation())->toBeTrue()
        ->and($this->connection->fetchOne('SELECT status FROM invoice_item WHERE id = ?', [$addonItem->getId()]))->toBe(InvoiceItem::STATUS_PENDING_SETUP);

    $em->find(Order::class, $this->order->getId())->setStatus(Order::STATUS_ACTIVE);
    $em->flush();
    expect($billing->doBatchPaidInvoiceActivation())->toBeTrue()
        ->and($this->connection->fetchOne('SELECT status FROM invoice_item WHERE id = ?', [$addonItem->getId()]))->toBe(InvoiceItem::STATUS_QUEUED);
});

test('queued Plesk provisioning preserves the generated password in the encrypted checkpoint', function (): void {
    $em = $this->di['em'];
    $this->server->setManager('Plesk')->setSecure(true)->setIp('192.0.2.10');
    $passwords = new ArrayObject();
    $this->di['server_manager'] = $this->di->protect(static fn (string $name, array $config): FOSSBilling\Core\Extension\Contract\Server\Manager => new class($config, $passwords) extends FOSSBilling\Extension\Manager\Plesk\Plesk {
        public function __construct(array $config, private readonly ArrayObject $passwords)
        {
            parent::__construct($config);
        }

        public function provisionWithCheckpoint(FOSSBilling\Core\Extension\Contract\Server\Account $account, ?string $step, ?string $identity, Closure $checkpoint, ?array $context = null): void
        {
            $this->passwords->append($account->getPassword());
            if ($context === null) {
                $checkpoint('plesk', 'intent', ['pending' => 'account']);

                throw new TransportException('Plesk account create response was lost');
            }
            expect($context)->toBe(['pending' => 'account']);
        }
    });
    $hosting = $this->di['mod_service']('Servicehosting');
    $model = $hosting->action_create($this->order);
    $this->order->setServiceId($model->getId());
    $em->flush();

    expect(fn () => $hosting->action_activate($this->order, true))->toThrow(TransportException::class);
    $stored = $this->connection->fetchOne('SELECT provisioning_context FROM service_hosting WHERE id = ?', [$model->getId()]);
    expect($passwords[0])->toHaveLength(12)
        ->and($stored)->not->toContain($passwords[0]);
    $context = json_decode($stored, true, flags: JSON_THROW_ON_ERROR);
    expect($this->di['crypt']->decrypt($context['encrypted_password']))->toBe($passwords[0]);

    $orderId = $this->order->getId();
    $em->clear();
    $hosting->action_activate($em->find(Order::class, $orderId), true);
    expect($passwords[1])->toBe($passwords[0]);
    expect($this->connection->fetchOne('SELECT provisioning_context FROM service_hosting WHERE id = ?', [$model->getId()]))->toBeNull();
});

test('an uncertain add-on attempt requires staff review and leaves its parent active', function (): void {
    [$addon, $addonItem] = addWhmInvoiceAddon($this->di['em'], $this->order, $this->invoice);
    [$sibling] = addWhmInvoiceAddon($this->di['em'], $this->order, $this->invoice);
    $custom = Mockery::mock(Box\Mod\Servicecustom\Service::class)->makePartial();
    $custom->setDi($this->di);
    $invoiceId = $this->invoice->getId();
    $custom->shouldReceive('action_activate')->with(Mockery::on(fn (Order $order): bool => $order->getId() === $addon->getId()))->twice()->andReturnUsing(function (Order $order) use ($invoiceId): never {
        expect($this->connection->isTransactionActive())->toBeFalse()
            ->and($this->connection->fetchOne('SELECT value FROM client_order_meta WHERE client_order_id = ? AND name = ?', [$order->getId(), 'addon_activation_pending']))->toMatch('/^[a-f0-9]{32}$/');
        // The background attempt holds the same lock a refund would acquire.
        if ($order->getStatus() === Order::STATUS_PENDING_SETUP) {
            $refundConnection = fencedConnection($this->parameters);
            $lock = 'fb:invoice-refund:' . $invoiceId;
            $acquired = NamedLock::acquire($refundConnection, $lock, 0);
            if ($acquired) {
                NamedLock::release($refundConnection, $lock);
            }
            $refundConnection->close();
            expect($acquired)->toBeFalse();
        }

        throw new RuntimeException('Add-on provider response was lost');
    });
    $resolveService = $this->di['mod_service'];
    $this->di['mod_service'] = $this->di->protect(static fn (string $name, string $sub = '') => $name === 'servicecustom' ? $custom : $resolveService($name, $sub));
    $this->di['mod_service']('invoice')->markAsPaidByAdmin($this->invoice, $this->payment);
    expect($this->di['job_queue']->run(10, 60))->toBeFalse()
        ->and($this->connection->fetchOne('SELECT status FROM client_order WHERE id = ?', [$sibling->getId()]))->toBe(Order::STATUS_ACTIVE);
    $this->connection->executeStatement("UPDATE job_message SET available_at = '2000-01-01 00:00:00'");
    expect($this->di['job_queue']->run(10, 60))->toBeTrue()
        ->and($this->connection->fetchFirstColumn('SELECT status FROM invoice_item ORDER BY id'))->toBe([InvoiceItem::STATUS_EXECUTED, InvoiceItem::STATUS_FAILED, InvoiceItem::STATUS_EXECUTED])
        ->and($this->connection->fetchOne('SELECT status FROM client_order WHERE id = ?', [$addon->getId()]))->toBe(Order::STATUS_FAILED_SETUP)
        ->and(array_count_values($this->calls)['createacct'])->toBe(1);
    expect(fn () => $this->di['mod_service']('Invoice', 'InvoiceItem')->requeueItem($addonItem->getId()))->toThrow(InformationException::class, 'Confirm the provider outcome');
    expect(fn () => $this->di['mod_service']('Order')->activateOrder($this->di['em']->find(Order::class, $addon->getId())))->toThrow(InformationException::class, 'Confirm the provider outcome');

    $orders = $this->di['mod_service']('Order');
    $addon = $this->di['em']->find(Order::class, $addon->getId());
    $readAttempt = fn () => $orders->getOrderMetaRepository()->getPairsForOrder($addon->getId())['addon_activation_pending'];
    $firstAttempt = $readAttempt();
    $parent = $this->di['em']->find(Order::class, $this->order->getId());
    expect($orders->suspendFromOrder($parent))->toBeTrue();
    expect(fn () => $orders->activateOrder($addon, ['addon_activation_attempt' => $firstAttempt]))->toThrow(InformationException::class, 'Activate the parent order');
    expect($readAttempt())->toBe($firstAttempt)
        ->and($orders->unsuspendFromOrder($parent))->toBeTrue();
    expect(fn () => $orders->activateOrder($addon, ['addon_activation_attempt' => $firstAttempt]))->toThrow(RuntimeException::class, 'Add-on provider response was lost');
    $retryAttempt = $readAttempt();
    expect($retryAttempt)->not->toBe($firstAttempt);
    expect(fn () => $orders->activateOrder($addon, ['addon_activation_attempt' => $firstAttempt]))->toThrow(InformationException::class, 'Reload the order');
    expect(fn () => $orders->confirmAddonActivation($addon, $firstAttempt))->toThrow(InformationException::class, 'Reload the order');
    expect($orders->confirmAddonActivation($addon, $retryAttempt))->toBeTrue()
        ->and($orders->isAddonActivationPending($addon))->toBeFalse()
        ->and($addon->getStatus())->toBe(Order::STATUS_ACTIVE)
        ->and($this->connection->fetchOne('SELECT status FROM invoice_item WHERE id = ?', [$addonItem->getId()]))->toBe(InvoiceItem::STATUS_EXECUTED)
        ->and(array_count_values($this->calls)['createacct'])->toBe(1);
});

test('a replayed Stripe payment callback leaves one receipt and one WHM activation job', function (): void {
    $callback = paidWhmStripeCallback($this->di, $this->invoice);
    $transactions = $this->di['mod_service']('Invoice', 'Transaction');
    $id = $transactions->createAndProcess($callback);
    $transaction = $this->di['em']->find(Transaction::class, $id);
    expect($transaction->getStatus())->toBe(Transaction::STATUS_PROCESSED)
        ->and($transaction->getGatewayCompletionState())->toBe(Transaction::GATEWAY_COMPLETION_DONE)
        ->and($this->invoice->getStatus())->toBe(Invoice::STATUS_PAID)
        ->and($this->item->getStatus())->toBe(InvoiceItem::STATUS_QUEUED)
        ->and($this->order->getStatus())->toBe(Order::STATUS_PENDING_SETUP)
        ->and($this->calls)->toBe([]);

    // Simulate a second HTTP delivery so the adapter sees the same PaymentIntent again.
    ++$callback['server']['REQUEST_TIME_FLOAT'];
    expect($transactions->createAndProcess($callback))->toBeInt()->not->toBe($id)
        ->and((int) $this->connection->fetchOne('SELECT COUNT(*) FROM client_balance WHERE gateway_receipt_key IS NOT NULL'))->toBe(1)
        ->and($this->connection->fetchFirstColumn('SELECT queue_name FROM job_message'))->toBe(['jobs'])
        ->and($this->calls)->toBe([]);

    $queue = $this->di['job_queue'];
    expect($queue->run(10, 60))->toBeTrue()
        ->and($queue->run(10, 60))->toBeTrue()
        ->and($this->connection->fetchOne('SELECT status FROM client_order'))->toBe(Order::STATUS_ACTIVE)
        ->and($this->connection->fetchOne('SELECT status FROM invoice_item'))->toBe(InvoiceItem::STATUS_EXECUTED)
        ->and((int) $this->connection->fetchOne('SELECT COUNT(*) FROM job_message'))->toBe(0)
        ->and(array_count_values($this->calls)['createacct'] ?? 0)->toBe(1);
});

test('an interrupted Stripe settlement rolls back the invoice, receipt and WHM job', function (): void {
    $callback = paidWhmStripeCallback($this->di, $this->invoice);
    $this->connection->executeStatement("CREATE TRIGGER reject_queue_handoff BEFORE UPDATE OF status ON invoice_item
        WHEN NEW.status = 'queued' AND EXISTS (SELECT 1 FROM job_message WHERE queue_name = 'jobs')
        AND EXISTS (SELECT 1 FROM client_balance WHERE gateway_receipt_key IS NOT NULL)
        BEGIN SELECT RAISE(ABORT, 'interrupted handoff'); END");

    expect(fn () => $this->di['mod_service']('Invoice', 'Transaction')->createAndProcess($callback))
        ->toThrow(DriverException::class, 'interrupted handoff');
    expect($this->connection->fetchOne('SELECT status FROM invoice'))->toBe(Invoice::STATUS_UNPAID)
        ->and($this->connection->fetchOne('SELECT status FROM invoice_item'))->toBe(InvoiceItem::STATUS_PENDING_PAYMENT)
        ->and((int) $this->connection->fetchOne('SELECT COUNT(*) FROM client_balance'))->toBe(0)
        ->and((int) $this->connection->fetchOne('SELECT COUNT(*) FROM job_message'))->toBe(0)
        ->and($this->calls)->toBe([]);
});

test('an adapter without resumable account creation still activates inline', function (): void {
    $this->server->setManager('Custom');
    $this->di['em']->flush();

    expect($this->di['mod_service']('invoice')->markAsPaidByAdmin($this->invoice, $this->payment))->toBeTrue()
        ->and($this->invoice->getStatus())->toBe(Invoice::STATUS_PAID)
        ->and($this->order->getStatus())->toBe(Order::STATUS_ACTIVE)
        ->and($this->item->getStatus())->toBe(InvoiceItem::STATUS_EXECUTED)
        ->and((int) $this->connection->fetchOne('SELECT COUNT(*) FROM job_message'))->toBe(0);
});

test('wallet settlement queues WHM activation with the invoice payment', function (): void {
    $em = $this->di['em'];
    $client = $em->find(Client::class, $this->invoice->getClientId());
    $credit = (new ClientBalance())->setClient($client)->setType('deposit')->setAmount('10');
    $em->persist($credit);
    $em->flush();

    $billing = $this->di['mod_service']('invoice');
    expect($billing->tryPayWithCredits($this->invoice))->toBeTrue()
        ->and($billing->tryPayWithCredits($this->invoice))->toBeFalse()
        ->and($this->invoice->getStatus())->toBe(Invoice::STATUS_PAID)
        ->and($billing->getFreeCredit((int) $client->getId()))->toBe(0.0)
        ->and($this->item->getStatus())->toBe(InvoiceItem::STATUS_QUEUED)
        ->and($this->connection->fetchFirstColumn('SELECT queue_name FROM job_message'))->toBe(['jobs'])
        ->and($this->calls)->toBe([]);
});

test('approving an offline payment queues WHM activation once', function (): void {
    $em = $this->di['em'];
    $transaction = (new Transaction())->setInvoice($this->invoice)->setGateway($this->invoice->getGateway())
        ->setTxnId('offline-whm')->setStatus(Transaction::STATUS_RECEIVED);
    $em->persist($transaction);
    $em->flush();

    $transactions = $this->di['mod_service']('Invoice', 'Transaction');
    expect($transactions->approveTransaction($transaction))->toBeTrue()
        ->and($transactions->approveTransaction($transaction))->toBeTrue()
        ->and($this->invoice->getStatus())->toBe(Invoice::STATUS_PAID)
        ->and($transaction->getGatewayCompletionState())->toBe(Transaction::GATEWAY_COMPLETION_DONE)
        ->and($this->item->getStatus())->toBe(InvoiceItem::STATUS_QUEUED)
        ->and($this->connection->fetchFirstColumn('SELECT queue_name FROM job_message'))->toBe(['jobs'])
        ->and($this->calls)->toBe([]);
});

test('marking an invoice paid through the service queues WHM when execution is requested', function (): void {
    expect($this->di['mod_service']('invoice')->markAsPaid($this->invoice, false, true))->toBeTrue()
        ->and($this->item->getStatus())->toBe(InvoiceItem::STATUS_QUEUED)
        ->and($this->connection->fetchFirstColumn('SELECT queue_name FROM job_message'))->toBe(['jobs'])
        ->and($this->calls)->toBe([]);
});

test('automatic checkout queues WHM account creation with the new order', function (string $setup, int $price, ?string $invoiceStatus): void {
    $em = $this->di['em'];
    $client = $em->find(Client::class, $this->order->getClientId());
    $cart = whmCheckoutCart($em, $this->order, $setup, $price);

    [$order, $invoice] = $this->di['mod_service']('Cart')->createOrdersFromCart($cart, $client);
    $id = (int) $order->getId();
    expect($invoice?->getStatus())->toBe($invoiceStatus)
        ->and($order->getStatus())->toBe(Order::STATUS_PENDING_SETUP)
        ->and($this->connection->fetchFirstColumn('SELECT queue_name FROM job_message'))->toBe(['jobs'])
        ->and($this->calls)->toBe([]);

    $queue = $this->di['job_queue'];
    $queue->enqueue(new ActivateHostingOrder($id));
    expect($queue->run(10, 60))->toBeTrue()
        ->and($this->connection->fetchOne('SELECT status FROM client_order WHERE id = ?', [$id]))->toBe(Order::STATUS_ACTIVE)
        ->and(array_count_values($this->calls)['createacct'] ?? 0)->toBe(1);
})->with([
    'provision on order before payment' => [ProductService::SETUP_AFTER_ORDER, 10, Invoice::STATUS_UNPAID],
    'provision a free order' => [ProductService::SETUP_AFTER_PAYMENT, 0, null],
]);

test('checkout retains a due add-on until its WHM parent activates', function (string $setup, int $price, string $addonSetup, bool $legacy = false): void {
    $em = $this->di['em'];
    $client = $em->find(Client::class, $this->order->getClientId());
    $cart = whmCheckoutCart($em, $this->order, $setup, $price, $addonSetup);

    [$parentOrder, $invoice, [$parentOrderId, $addonOrderId]] = $this->di['mod_service']('Cart')->createOrdersFromCart($cart, $client);
    expect($invoice?->getStatus())->toBe($price > 0 ? Invoice::STATUS_UNPAID : null)
        ->and($this->connection->fetchFirstColumn('SELECT status FROM client_order WHERE id IN (?, ?) ORDER BY id', [$parentOrderId, $addonOrderId]))->toBe([Order::STATUS_PENDING_SETUP, Order::STATUS_PENDING_SETUP])
        ->and($this->calls)->toBe([]);
    if ($setup === ProductService::SETUP_MANUAL) {
        expect($this->connection->fetchFirstColumn('SELECT queue_name FROM job_message'))->toBe([]);
        $orders = $this->di['mod_service']('Order');
        if ($legacy) {
            $orders->getOrderMetaRepository()->deleteByOrderIdAndName($parentOrderId, 'deferred_hosting_addons');
        }
        expect($orders->activateOrder($parentOrder))->toBeTrue()
            ->and($this->connection->fetchOne('SELECT status FROM client_order WHERE id = ?', [$addonOrderId]))->toBe(Order::STATUS_PENDING_SETUP);
    } elseif ($invoice instanceof Invoice) {
        $items = $em->getRepository(InvoiceItem::class);
        $unrelatedId = $addonOrderId + 100;
        $parentItem = $items->findOneBy(['invoice' => $invoice, 'orderId' => $parentOrderId, 'task' => InvoiceItem::TASK_ACTIVATE]);
        $parentItem->setRelId((string) $unrelatedId)->setOrderId($parentOrderId);
        $addonItem = $items->findOneBy(['invoice' => $invoice, 'orderId' => $addonOrderId, 'task' => InvoiceItem::TASK_ACTIVATE]);
        $addonItem->setRelId('000' . $addonOrderId)->setOrderId(null);
        $em->flush();
        $payment = ['gateway_id' => $this->invoice->getGateway()->getId()] + $this->payment;
        expect($this->di['mod_service']('invoice')->markAsPaidByAdmin($invoice, $payment))->toBeTrue();
        expect($items->findQueuedActivationOrderIds([$addonOrderId, $parentOrderId, $unrelatedId]))
            ->toContain($addonOrderId, $parentOrderId)->not->toContain($unrelatedId);
    }
    expect($this->connection->fetchFirstColumn('SELECT queue_name FROM job_message'))->toBe(['jobs']);
    expect($this->di['job_queue']->run(1, 60))->toBeTrue()
        ->and($this->connection->fetchFirstColumn('SELECT queue_name FROM job_message'))->toBe([])
        ->and($this->connection->fetchFirstColumn('SELECT status FROM client_order WHERE id IN (?, ?) ORDER BY id', [$parentOrderId, $addonOrderId]))->toBe([Order::STATUS_ACTIVE, Order::STATUS_ACTIVE])
        ->and(array_count_values($this->calls)['createacct'])->toBe(1);
})->with([
    'free with automatic parent' => [ProductService::SETUP_AFTER_PAYMENT, 0, ProductService::SETUP_AFTER_PAYMENT],
    'free with manual parent' => [ProductService::SETUP_MANUAL, 0, ProductService::SETUP_AFTER_PAYMENT],
    'legacy free checkout with manual parent' => [ProductService::SETUP_MANUAL, 0, ProductService::SETUP_AFTER_PAYMENT, true],
    'provision on order with unpaid basket and manual parent' => [ProductService::SETUP_MANUAL, 10, ProductService::SETUP_AFTER_ORDER],
    'payment claims an already-due add-on with a padded legacy reference' => [ProductService::SETUP_AFTER_PAYMENT, 10, ProductService::SETUP_AFTER_ORDER],
]);

test('unfinished free checkout add-ons resume when the WHM parent is restored', function (bool $cancel): void {
    $em = $this->di['em'];
    $client = $em->find(Client::class, $this->order->getClientId());
    $cart = whmCheckoutCart($em, $this->order, ProductService::SETUP_AFTER_PAYMENT, 0, ProductService::SETUP_AFTER_PAYMENT);
    [, , [$parentId, $addonId]] = $this->di['mod_service']('Cart')->createOrdersFromCart($cart, $client);
    $events = new SymfonyEventDispatcher();
    $events->addListener(AfterAdminOrderActivateEvent::class, static function (AfterAdminOrderActivateEvent $event) use ($parentId): void {
        if ($event->orderId === $parentId) {
            throw new RuntimeException('Worker stopped after WHM activation');
        }
    });
    $this->di['event_dispatcher'] = $events;
    $orders = $this->di['mod_service']('Order');
    $queue = $this->di['job_queue'];
    expect($queue->run(1, 60))->toBeFalse()
        ->and($this->connection->fetchOne('SELECT status FROM client_order WHERE id = ?', [$parentId]))->toBe(Order::STATUS_ACTIVE);
    $parent = $em->find(Order::class, $parentId);
    expect($cancel ? $orders->cancelFromOrder($parent) : $orders->suspendFromOrder($parent))->toBeTrue();
    $this->connection->executeStatement("UPDATE job_message SET available_at = '2000-01-01 00:00:00'");

    expect($queue->run(1, 60))->toBeTrue()
        ->and($this->connection->fetchOne('SELECT status FROM client_order WHERE id = ?', [$addonId]))->toBe(Order::STATUS_PENDING_SETUP)
        ->and($orders->getOrderMetaRepository()->getPairsForOrder($parentId))->toHaveKey('deferred_hosting_addons');
    $parent = $em->find(Order::class, $parentId);
    expect($cancel ? $orders->uncancelFromOrder($parent) : $orders->unsuspendFromOrder($parent))->toBeTrue()
        ->and($queue->run(1, 60))->toBeTrue()
        ->and($this->connection->fetchOne('SELECT status FROM client_order WHERE id = ?', [$addonId]))->toBe(Order::STATUS_ACTIVE)
        ->and($orders->getOrderMetaRepository()->getPairsForOrder($parentId))->not->toHaveKey('deferred_hosting_addons')
        ->and(array_count_values($this->calls)['createacct'])->toBe($cancel ? 2 : 1);
})->with(['restore suspended parent' => [false], 'restore canceled parent' => [true]]);

test('an exhausted checkout job preserves add-on work for manual parent recovery', function (bool $parentActivated): void {
    $em = $this->di['em'];
    $client = $em->find(Client::class, $this->order->getClientId());
    $cart = whmCheckoutCart($em, $this->order, ProductService::SETUP_AFTER_PAYMENT, 0, ProductService::SETUP_AFTER_PAYMENT);
    [, , [$parentId, $addonId]] = $this->di['mod_service']('Cart')->createOrdersFromCart($cart, $client);
    $queue = $this->di['job_queue'];
    $this->failure = 'offline';
    if ($parentActivated) {
        $events = new SymfonyEventDispatcher();
        $events->addListener(AfterAdminOrderActivateEvent::class, static function (AfterAdminOrderActivateEvent $event) use ($parentId): void {
            if ($event->orderId === $parentId) {
                throw new RuntimeException('Worker stopped after WHM activation');
            }
        });
        $this->di['event_dispatcher'] = $events;
    }
    for ($attempt = 0; $attempt < 4; ++$attempt) {
        if ($parentActivated && $attempt === 3) {
            $this->failure = null;
        }
        expect($queue->run(1, 60))->toBeFalse();
        $this->connection->executeStatement("UPDATE job_message SET available_at = '2000-01-01 00:00:00' WHERE queue_name = 'jobs'");
    }

    expect($this->connection->fetchFirstColumn('SELECT queue_name FROM job_message'))->toBe(['failed'])
        ->and($this->connection->fetchOne('SELECT status FROM client_order WHERE id = ?', [$parentId]))->toBe($parentActivated ? Order::STATUS_ACTIVE : Order::STATUS_FAILED_SETUP)
        ->and($this->connection->fetchOne('SELECT status FROM client_order WHERE id = ?', [$addonId]))->toBe(Order::STATUS_PENDING_SETUP);
    $this->failure = null;
    $orders = $this->di['mod_service']('Order');
    expect($orders->activateOrder($em->find(Order::class, $parentId)))->toBeTrue()
        ->and($queue->run(1, 60))->toBeTrue()
        ->and($this->connection->fetchOne('SELECT status FROM client_order WHERE id = ?', [$addonId]))->toBe(Order::STATUS_ACTIVE)
        ->and(array_count_values($this->calls)['createacct'])->toBe(1);
})->with(['provider never reached' => [false], 'last delivery stops after parent activation' => [true]]);

test('staff create and activate queues WHM and its explicit add-ons without an invoice', function (): void {
    $em = $this->di['em'];
    $client = $em->find(Client::class, $this->order->getClientId());
    $product = $em->find(Product::class, $this->order->getProductId());
    $product->setTitle('WHM hosting');
    $orders = $this->di['mod_service']('Order');
    $orderId = $orders->createOrder($client, $product, [
        'activate' => true,
        'invoice_option' => 'no-invoice',
        'price' => 0,
        'config' => $this->order->getConfig(),
    ]);
    $addonProduct = (new Product())->setType(ProductService::CUSTOM)->setTitle('Staff add-on')->setIsAddon(true)->setSetup(ProductService::SETUP_MANUAL);
    $em->persist($addonProduct);
    $em->flush();
    $parent = $em->find(Order::class, $orderId);
    $addonOptions = ['activate' => true, 'group_id' => $parent->getGroupId(), 'price' => 0];
    $firstAddon = $orders->createOrder($client, $addonProduct, $addonOptions);
    expect($parent->getStatus())->toBe(Order::STATUS_PENDING_SETUP)
        ->and($em->find(Order::class, $firstAddon)->getStatus())->toBe(Order::STATUS_PENDING_SETUP)
        ->and($this->connection->fetchFirstColumn('SELECT queue_name FROM job_message'))->toBe(['jobs'])
        ->and($this->calls)->toBe([]);

    $secondAddon = null;
    $clientId = $client->getId();
    $addonProductId = $addonProduct->getId();
    $events = new SymfonyEventDispatcher();
    $events->addListener(AfterAdminOrderActivateEvent::class, static function (AfterAdminOrderActivateEvent $event) use ($em, $orders, $clientId, $addonProductId, $addonOptions, $firstAddon, &$secondAddon): void {
        if ($event->orderId === $firstAddon) {
            $secondAddon = $orders->createOrder($em->find(Client::class, $clientId), $em->find(Product::class, $addonProductId), $addonOptions);
        }
    });
    $this->di['event_dispatcher'] = $events;
    expect($this->di['job_queue']->run(2, 60))->toBeTrue()
        ->and($this->connection->fetchOne('SELECT status FROM client_order WHERE id = ?', [$orderId]))->toBe(Order::STATUS_ACTIVE)
        ->and($this->connection->fetchOne('SELECT status FROM client_order WHERE id = ?', [$firstAddon]))->toBe(Order::STATUS_ACTIVE)
        ->and($secondAddon)->toBeInt()
        ->and($this->connection->fetchOne('SELECT status FROM client_order WHERE id = ?', [$secondAddon]))->toBe(Order::STATUS_PENDING_SETUP)
        ->and($this->di['job_queue']->run(1, 60))->toBeTrue()
        ->and($this->connection->fetchOne('SELECT status FROM client_order WHERE id = ?', [$secondAddon]))->toBe(Order::STATUS_ACTIVE)
        ->and(array_count_values($this->calls)['createacct'])->toBe(1);
});

test('checkout rolls back before starting inline activation when a WHM job cannot be saved', function (): void {
    $em = $this->di['em'];
    $client = $em->find(Client::class, $this->order->getClientId());
    $cart = whmCheckoutCart($em, $this->order, ProductService::SETUP_AFTER_ORDER, 0);
    $firstItem = $em->getRepository(CartProduct::class)->findOneBy(['cart' => $cart]);
    $hosting = $em->find(Product::class, $firstItem->getProductId());
    $custom = (new Product())->setType(ProductService::CUSTOM)->setSetup(ProductService::SETUP_AFTER_ORDER)
        ->setStatus('enabled')->setTitle('Custom service')->setProductPayment($hosting->getProductPayment());
    $em->persist($custom);
    $em->flush();
    $em->persist((new CartProduct())->setCart($cart)->setProductId($hosting->getId())->setConfig($firstItem->getConfig()));
    $firstItem->setProductId($custom->getId())->setConfig([]);
    $em->flush();

    $activated = false;
    $events = new SymfonyEventDispatcher();
    $events->addListener(BeforeAdminOrderActivateEvent::class, static function () use (&$activated): void {
        $activated = true;
    });
    $this->di['event_dispatcher'] = $events;
    $this->connection->executeStatement("CREATE TRIGGER reject_checkout_handoff BEFORE INSERT ON job_message
        BEGIN SELECT RAISE(ABORT, 'interrupted checkout handoff'); END");

    expect(fn () => $this->di['mod_service']('Cart')->createOrdersFromCart($cart, $client))
        ->toThrow(MessengerTransportException::class, 'interrupted checkout handoff');
    expect((int) $this->connection->fetchOne('SELECT COUNT(*) FROM client_order'))->toBe(1)
        ->and((int) $this->connection->fetchOne('SELECT COUNT(*) FROM job_message'))->toBe(0)
        ->and($activated)->toBeFalse()
        ->and($this->calls)->toBe([]);
});

test('an exhausted checkout job leaves the order available for staff recovery', function (): void {
    $em = $this->di['em'];
    $client = $em->find(Client::class, $this->order->getClientId());
    $cart = whmCheckoutCart($em, $this->order, ProductService::SETUP_AFTER_ORDER, 0);
    [$order] = $this->di['mod_service']('Cart')->createOrdersFromCart($cart, $client);
    $id = $order->getId();
    $config = $order->getConfig();
    unset($config['hosting_plan_id']);
    $order->setConfig($config);
    $em->flush();

    $queue = $this->di['job_queue'];
    for ($attempt = 0; $attempt < 3; ++$attempt) {
        $queue->run(10, 60);
        $this->connection->executeStatement("UPDATE job_message SET available_at = '2000-01-01 00:00:00' WHERE queue_name = 'jobs'");
    }
    expect($this->connection->fetchOne('SELECT status FROM client_order WHERE id = ?', [$id]))->toBe(Order::STATUS_PENDING_SETUP)
        ->and($queue->run(10, 60))->toBeFalse()
        ->and($this->connection->fetchFirstColumn('SELECT queue_name FROM job_message'))->toBe(['failed'])
        ->and($this->connection->fetchOne('SELECT status FROM client_order WHERE id = ?', [$id]))->toBe(Order::STATUS_FAILED_SETUP)
        ->and($this->calls)->toBe([]);
});

test('cron queues a deferred WHM activation when it becomes eligible for recovery', function (): void {
    $invoiceService = $this->di['mod_service']('invoice');
    $payment = ['execute' => false, 'paid_at' => date('Y-m-d H:i:s')] + $this->payment;
    expect($invoiceService->markAsPaidByAdmin($this->invoice, $payment))->toBeTrue()
        ->and($invoiceService->doBatchPaidInvoiceActivation())->toBeTrue()
        ->and($this->connection->fetchOne('SELECT status FROM invoice_item'))->toBe(InvoiceItem::STATUS_PENDING_SETUP)
        ->and((int) $this->connection->fetchOne('SELECT COUNT(*) FROM job_message'))->toBe(0)
        ->and($this->calls)->toBe([]);

    $this->invoice->setPaidAt(new DateTimeImmutable('-11 minutes'));
    $this->order->setStatus(Order::STATUS_FAILED_SETUP);
    $this->item->setStatus(InvoiceItem::STATUS_PENDING_PAYMENT);
    $this->di['em']->flush();
    expect($invoiceService->doBatchPaidInvoiceActivation())->toBeTrue()
        ->and($invoiceService->doBatchPaidInvoiceActivation())->toBeTrue()
        ->and($this->connection->fetchOne('SELECT status FROM invoice_item'))->toBe(InvoiceItem::STATUS_QUEUED)
        ->and($this->connection->fetchFirstColumn('SELECT queue_name FROM job_message'))->toBe(['jobs'])
        ->and($this->calls)->toBe([]);

    expect($this->di['job_queue']->run(10, 60))->toBeTrue()
        ->and($this->connection->fetchOne('SELECT status FROM invoice_item'))->toBe(InvoiceItem::STATUS_EXECUTED)
        ->and(array_count_values($this->calls)['createacct'] ?? 0)->toBe(1);
});

test('cron skips activation when payment is reversed after selecting the item', function (): void {
    $billing = $this->di['mod_service']('invoice');
    $billing->markAsPaidByAdmin($this->invoice, ['execute' => false] + $this->payment);
    $this->invoice->setPaidAt(new DateTimeImmutable('-11 minutes'));
    $this->di['em']->flush();

    $resolveService = $this->di['mod_service'];
    $items = Mockery::mock(ServiceInvoiceItem::class)->makePartial();
    $items->setDi($this->di);
    $items->shouldReceive('getAllNotExecutePaidItems')->once()->andReturnUsing(function () use ($resolveService): array {
        $selected = $resolveService('Invoice', 'InvoiceItem')->getAllNotExecutePaidItems();
        $this->connection->update('invoice', ['status' => Invoice::STATUS_REFUNDED], ['id' => $this->invoice->getId()]);

        return $selected;
    });
    $this->di['mod_service'] = $this->di->protect(static fn (string $name, string $sub = '') => $name === 'Invoice' && $sub === 'InvoiceItem' ? $items : $resolveService($name, $sub));

    expect($billing->doBatchPaidInvoiceActivation())->toBeTrue()
        ->and($this->connection->fetchOne('SELECT status FROM invoice_item'))->toBe(InvoiceItem::STATUS_PENDING_SETUP)
        ->and($this->connection->fetchFirstColumn('SELECT queue_name FROM job_message'))->toBe([])
        ->and($this->calls)->toBe([]);
});

test('rolling back the queued item also rolls back the payment and job', function (): void {
    $this->connection->executeStatement("CREATE TRIGGER reject_queue_handoff BEFORE UPDATE OF status ON invoice_item
        WHEN NEW.status = 'queued' AND EXISTS (SELECT 1 FROM job_message WHERE queue_name = 'jobs')
        BEGIN SELECT RAISE(ABORT, 'interrupted handoff'); END");

    expect(fn () => $this->di['mod_service']('invoice')->markAsPaidByAdmin($this->invoice, $this->payment))
        ->toThrow(DriverException::class, 'interrupted handoff');
    expect($this->connection->fetchOne('SELECT status FROM invoice'))->toBe(Invoice::STATUS_UNPAID)
        ->and($this->connection->fetchOne('SELECT status FROM invoice_item'))->toBe(InvoiceItem::STATUS_PENDING_PAYMENT)
        ->and((int) $this->connection->fetchOne('SELECT COUNT(*) FROM job_message'))->toBe(0)
        ->and($this->calls)->toBe([]);
});

test('a fresh worker recovers a lost WHM response without creating the account again', function (): void {
    $this->di['mod_service']('invoice')->markAsPaidByAdmin($this->invoice, $this->payment);
    $this->failure = 'lost response';
    expect($this->di['job_queue']->run(10, 60))->toBeFalse()
        ->and($this->connection->fetchOne('SELECT provisioning_step FROM service_hosting'))->toBe('create')
        ->and($this->connection->fetchOne('SELECT status FROM invoice_item'))->toBe(InvoiceItem::STATUS_QUEUED);

    $this->connection->close();
    $this->connection = fencedConnection($this->parameters);
    $worker = paidWhmTestContainer($this->connection, $this->http);
    $worker['session'] = static function (): never {
        throw new LogicException('A provisioning worker must be able to run without a browser session.');
    };
    $this->connection->executeStatement("UPDATE job_message SET available_at = '2000-01-01 00:00:00' WHERE queue_name = 'jobs'");
    expect($worker['job_queue']->run(10, 60))->toBeTrue()
        ->and(array_count_values($this->calls)['createacct'])->toBe(1)
        ->and($this->connection->fetchOne('SELECT provisioning_step FROM service_hosting'))->toBeNull()
        ->and($this->connection->fetchOne('SELECT status FROM client_order'))->toBe(Order::STATUS_ACTIVE)
        ->and($this->connection->fetchOne('SELECT status FROM invoice_item'))->toBe(InvoiceItem::STATUS_EXECUTED);
});

test('manual activation and duplicate deliveries share one WHM account', function (): void {
    $this->di['mod_service']('invoice')->markAsPaidByAdmin($this->invoice, $this->payment);
    expect($this->di['mod_service']('order')->activateOrder($this->order))->toBeTrue();
    $queue = $this->di['job_queue'];
    $queue->enqueue(new ActivatePaidHostingOrder((int) $this->item->getId(), (int) $this->order->getId()));
    expect($queue->run(10, 60))->toBeTrue()
        ->and(array_count_values($this->calls)['createacct'])->toBe(1)
        ->and($this->connection->fetchOne('SELECT status FROM invoice_item'))->toBe(InvoiceItem::STATUS_EXECUTED)
        ->and((int) $this->connection->fetchOne('SELECT COUNT(*) FROM job_message'))->toBe(0);
});

test('CWP replays a create with the original idempotency key and password in a fresh process', function (bool $queued): void {
    $this->server->setManager('CWP')->setIp('203.0.113.10')->setAccesshash('cwp2_test')->setConfig(['async_provisioning' => $queued]);
    $this->di['em']->flush();

    $key = $payload = $account = null;
    $replayed = false;
    $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$key, &$payload, &$account, &$replayed): MockResponse {
        $path = parse_url($url, PHP_URL_PATH);
        if ($method === 'POST' && $path === '/v2/accounts') {
            $header = array_values(array_filter($options['headers'], static fn (string $header): bool => str_starts_with($header, 'Idempotency-Key: ')))[0];
            $body = json_decode($options['body'], true, 512, JSON_THROW_ON_ERROR);
            if ($account === null) {
                $key = $header;
                $payload = $body;
                $account = array_diff_key($body, ['password' => true]);
                $account['package'] = ['name' => $account['package']];
                $account += ['status' => 'active', 'reseller' => null, 'created' => '2026-12-04T15:00:00+00:00'];

                throw new TransportException('CWP accepted the job before the response was lost');
            }
            expect($replayed)->toBeFalse()->and($header)->toBe($key)->and($body)->toBe($payload);
            $replayed = true;

            return new MockResponse('{"data":{"id":"job_create"}}', ['http_code' => 202]);
        }

        return match ($path) {
            '/v2/accounts/example' => $account === null
                ? new MockResponse('{"code":"account_not_found"}', ['http_code' => 404])
                : new MockResponse(json_encode(['data' => $account], JSON_THROW_ON_ERROR)),
            '/v2/jobs/job_create' => new MockResponse(json_encode(['data' => ['status' => 'succeeded', 'result' => ['account' => $account]]], JSON_THROW_ON_ERROR)),
            default => throw new LogicException('Unexpected CWP request: ' . $path),
        };
    });
    setCwpActivationHttpClient($this->di, $http);
    if ($queued) {
        expect($this->di['mod_service']('invoice')->markAsPaidByAdmin($this->invoice, $this->payment))->toBeTrue()
            ->and($this->item->getStatus())->toBe(InvoiceItem::STATUS_QUEUED)
            ->and($this->di['job_queue']->run(1, 60))->toBeFalse();
    } else {
        expect(fn () => $this->di['mod_service']('Order')->activateOrder($this->order))
            ->toThrow(FOSSBilling\Core\Extension\Contract\Server\Exception::class, 'The CWP server did not finish responding');
    }
    expect($this->connection->fetchOne('SELECT provisioning_step FROM service_hosting'))->toBe('cwp-create');

    $worker = paidWhmTestContainer($this->connection, $this->http);
    setCwpActivationHttpClient($worker, $http);
    if ($queued) {
        $this->connection->executeStatement("UPDATE job_message SET available_at = '2000-01-01 00:00:00'");
        expect($worker['job_queue']->run(1, 60))->toBeTrue()
            ->and($this->connection->fetchOne('SELECT status FROM invoice_item'))->toBe(InvoiceItem::STATUS_EXECUTED);
    } else {
        $order = $worker['em']->find(Order::class, $this->order->getId());
        expect($worker['mod_service']('Order')->activateOrder($order))->toBeTrue();
    }
    expect($replayed)->toBeTrue()
        ->and($this->connection->fetchOne('SELECT status FROM client_order'))->toBe(Order::STATUS_ACTIVE)
        ->and($this->connection->fetchOne('SELECT provisioning_step FROM service_hosting'))->toBeNull();
})->with(['queued' => [true], 'inline' => [false]]);

test('a queued hosting add-on on CWP v1 uses the guarded inline create', function (): void {
    $em = $this->di['em'];
    $this->order->setStatus(Order::STATUS_ACTIVE);
    $server = (new ServiceHostingServer())->setManager('CWP')->setHostname('cwp.example.test')
        ->setIp('203.0.113.10')->setAccesshash('legacy-key');
    $em->persist($server);
    $em->flush();
    [$addon] = addWhmInvoiceAddon($em, $this->order, $this->invoice);
    $em->find(Product::class, $addon->getProductId())->setType(ProductService::HOSTING)->setSetup(ProductService::SETUP_AFTER_PAYMENT);
    $addon->setServiceType(ProductService::HOSTING)->setConfig([
        'server_id' => $server->getId(), 'sld' => 'addon', 'username' => 'addon',
    ] + $addon->getConfig() + $this->order->getConfig());
    $em->flush();

    $requests = 0;
    setCwpActivationHttpClient($this->di, new MockHttpClient(function (string $method, string $url) use (&$requests): never {
        expect(parse_url($url, PHP_URL_PATH))->toBe('/v1/account');
        ++$requests;

        throw new TransportException('Lost the response to the v1 create');
    }));
    $orders = $this->di['mod_service']('Order');
    expect(fn () => $orders->activateQueuedHostingAddon($this->order, $addon->getId()))
        ->toThrow(FOSSBilling\Core\Extension\Contract\Server\Exception::class, 'The CWP server could not be reached');
    expect($orders->activateQueuedHostingAddon($this->order, $addon->getId()))->toBeFalse()
        ->and($orders->isAddonActivationPending($addon))->toBeTrue()
        ->and($requests)->toBe(1);
});

test('queued Hestia orders and their hosting add-ons finish after background provisioning is disabled', function (bool $interruptParent): void {
    $em = $this->di['em'];
    $this->server->setManager('Hestia')->setUsername('access-id')->setAccesshash('access-secret')->setConfig(['async_provisioning' => true]);
    [$addon, $addonItem] = addWhmInvoiceAddon($em, $this->order, $this->invoice);
    $em->find(Product::class, $addon->getProductId())->setType(ProductService::HOSTING);
    $addon->setServiceType(ProductService::HOSTING)->setConfig(array_replace($this->order->getConfig(), $addon->getConfig(), [
        'sld' => 'addon', 'username' => 'addon',
    ]));
    $em->flush();

    $users = [];
    $writes = [];
    $interruptUser = $interruptParent ? 'example' : 'addon';
    $http = new MockHttpClient(function (string $method, string $url, array $options) use ($interruptUser, &$users, &$writes): MockResponse {
        parse_str($options['body'], $params);
        $command = $params['cmd'];
        $user = $params['arg1'] ?? '';
        if (str_starts_with($command, 'v-add-')) {
            $writes[] = [$command, $user];
        }
        if ($command === 'v-add-user') {
            expect($this->connection->fetchOne('SELECT provisioning_step FROM service_hosting WHERE username = ?', [$user]))->toBe('create');
            $users[$user] = '0';
        }
        if ($command === 'v-add-domain') {
            $users[$user] = '1';
            if ($user === $interruptUser) {
                throw new TransportException('Hestia set up the domain before the response was lost');
            }
        }

        $body = match ($command) {
            'v-list-user' => isset($users[$user]) ? [$user => [
                'ROLE' => 'user', 'SUSPENDED' => 'no', 'PACKAGE' => 'basic', 'CONTACT' => 'customer@example.test',
                'DATE' => '2026-01-01', 'TIME' => '12:00:00', 'U_WEB_DOMAINS' => $users[$user],
            ]] : null,
            'v-add-user', 'v-add-domain' => '0',
            default => throw new LogicException('Unexpected Hestia command: ' . $command),
        };

        return $body === null
            ? new MockResponse('Does not exist', ['http_code' => 400, 'response_headers' => ['Hestia-Exit-Code: 3']])
            : new MockResponse(is_array($body) ? json_encode($body, JSON_THROW_ON_ERROR) : $body, ['response_headers' => ['Hestia-Exit-Code: 0']]);
    });
    setHestiaActivationHttpClient($this->di, $http);
    $queue = $this->di['job_queue'];
    expect($this->di['mod_service']('invoice')->markAsPaidByAdmin($this->invoice, $this->payment))->toBeTrue()
        ->and($this->item->getStatus())->toBe(InvoiceItem::STATUS_QUEUED)
        ->and($addonItem->getStatus())->toBe(InvoiceItem::STATUS_QUEUED);

    if ($interruptParent) {
        expect($queue->run(10, 60))->toBeFalse();
        $this->connection->executeStatement("UPDATE job_message SET available_at = '2000-01-01 00:00:00' WHERE queue_name = 'jobs'");
        $hosting = $this->di['mod_service']('Order')->getOrderService($this->order);
        $target = $hosting->getProvisioningTarget();
        $hosting->setProvisioningTarget(hash('sha256', json_encode(['Hestia', $this->server->getHostname(), null, $this->server->isSecure() ?? false, 'access-id'], JSON_THROW_ON_ERROR)));
        $em->flush();
        $this->di['mod_service']('Servicehosting')->updateServer($this->server, ['username' => 'rotated-id', 'accesshash' => 'rotated-secret', 'port' => '8083']);
        expect($hosting->getProvisioningTarget())->toBe($target);
    }
    $em->find(ServiceHostingServer::class, $this->server->getId())->setConfig(['async_provisioning' => false]);
    $em->flush();

    for ($attempt = $interruptParent ? 1 : 0; $attempt < 4; ++$attempt) {
        expect($queue->run(10, 60))->toBeFalse();
        $this->connection->executeStatement("UPDATE job_message SET available_at = '2000-01-01 00:00:00' WHERE queue_name = 'jobs'");
    }

    $failedOrder = $em->find(Order::class, $interruptParent ? $this->order->getId() : $addon->getId());
    $failedItemId = $interruptParent ? $this->item->getId() : $addonItem->getId();
    expect($this->connection->fetchOne('SELECT status FROM invoice_item WHERE id = ?', [$failedItemId]))->toBe(InvoiceItem::STATUS_FAILED)
        ->and($this->connection->fetchOne('SELECT provisioning_step FROM service_hosting WHERE username = ?', [$interruptUser]))->toBe('hestia-review');
    $service = $this->di['mod_service']('Order')->getOrderService($failedOrder);
    expect($service->getProvisioningContext())->not->toHaveKey('encrypted_password');
    $review = $this->di['mod_service']('Servicehosting')->getProvisioningReview($failedOrder);
    expect($review['action'])->toBe('confirm');
    $this->di['mod_service']('Invoice', 'InvoiceItem')->requeueItem($failedItemId, $review['token']);

    expect($queue->run(10, 60))->toBeTrue()
        ->and($this->connection->fetchFirstColumn('SELECT status FROM client_order ORDER BY id'))->toBe([Order::STATUS_ACTIVE, Order::STATUS_ACTIVE])
        ->and($this->connection->fetchFirstColumn('SELECT status FROM invoice_item ORDER BY id'))->toBe([InvoiceItem::STATUS_EXECUTED, InvoiceItem::STATUS_EXECUTED])
        ->and($this->connection->fetchFirstColumn('SELECT provisioning_step FROM service_hosting ORDER BY id'))->toBe([null, null])
        ->and($writes)->toBe([
            ['v-add-user', 'example'], ['v-add-domain', 'example'],
            ['v-add-user', 'addon'], ['v-add-domain', 'addon'],
        ]);
})->with(['before the first attempt, then add-on response lost' => [false], 'after rotating credentials on a legacy parent checkpoint' => [true]]);

test('staff can confirm an interrupted Hestia uncancel and complete the original order', function (): void {
    $em = $this->di['em'];
    $order = $this->order;
    $this->server->setManager('Hestia')->setUsername('access-id')->setAccesshash('access-secret')->setConfig(['async_provisioning' => true]);
    $user = ['ROLE' => 'user', 'SUSPENDED' => 'no', 'PACKAGE' => 'basic', 'CONTACT' => 'customer@example.test',
        'DATE' => '2026-01-01', 'TIME' => '12:00:00'];
    $identity = hash('sha256', json_encode(['example', $user['DATE'], $user['TIME'], 'example.test'], JSON_THROW_ON_ERROR));
    $hosting = (new ServiceHosting())->setServiceHostingServer($this->server)
        ->setServiceHostingHp($em->find(ServiceHostingHp::class, $order->getConfig()['hosting_plan_id']))
        ->setClientId($order->getClientId())->setUsername('example')->setSld('example')->setTld('.test')
        ->setProvisioningStep('hestia-review')->setProvisioningIdentity($identity)
        ->setProvisioningContext(['retry_token' => 'review-token', 'retry_action' => 'confirm']);
    $em->persist($hosting);
    $em->flush();
    $order->setServiceId($hosting->getId())->setStatus(Order::STATUS_CANCELED)->setCanceledAt(new DateTimeImmutable());
    $em->flush();

    setHestiaActivationHttpClient($this->di, new MockHttpClient(function (string $method, string $url, array $options) use ($user): MockResponse {
        expect($this->connection->isTransactionActive())->toBeFalse();
        parse_str($options['body'], $params);
        expect($params['cmd'])->toBe('v-list-user');

        return new MockResponse(json_encode(['example' => $user], JSON_THROW_ON_ERROR), ['response_headers' => ['Hestia-Exit-Code: 0']]);
    }));
    $orders = $this->di['mod_service']('Order');
    $services = $this->di['mod_service']('Servicehosting');
    $review = $services->getProvisioningReview($order);
    expect($review)->toBe(['token' => 'review-token', 'action' => 'confirm'])
        ->and(fn () => $services->approveProvisioningRetry($order, $review['token']))->toThrow(InformationException::class, 'no longer awaiting review')
        ->and(fn () => $orders->uncancelFromOrder($order, 'stale-token'))->toThrow(InformationException::class, 'The hosting setup attempt changed')
        ->and($orders->uncancelFromOrder($order, $review['token']))->toBeTrue()
        ->and($order->getStatus())->toBe(Order::STATUS_ACTIVE)
        ->and($order->getCanceledAt())->toBeNull()
        ->and($hosting->getProvisioningStep())->toBeNull();
});

test('direct Hestia creation respects queued username reservations after opt-out', function (): void {
    $em = $this->di['em'];
    $this->server->setManager('Hestia')->setConfig(['async_provisioning' => false]);
    $reservation = (new ServiceHosting())->setServiceHostingServer($this->server)->setUsername('Example')->setProvisioningStep('create');
    $em->persist($reservation);
    $em->flush();

    $commands = [];
    $lock = 'fb:hosting-account:' . hash('sha1', $this->server->getId() . ':example');
    setHestiaActivationHttpClient($this->di, new MockHttpClient(function (string $method, string $url, array $options) use (&$commands, $lock): MockResponse {
        parse_str($options['body'], $params);
        $commands[] = $params['cmd'];
        if ($params['cmd'] === 'v-add-user') {
            $acquired = NamedLock::acquire($this->connection, $lock, 0);
            if ($acquired) {
                NamedLock::release($this->connection, $lock);
            }
            expect($acquired)->toBeFalse('The username lock must cover the direct create');
        }

        return new MockResponse('0');
    }));

    $activate = fn () => $this->di['mod_service']('Order')->activateOrder($this->order);
    expect($activate)->toThrow(InformationException::class, 'already reserved by an unfinished setup')
        ->and($commands)->toBe([]);

    $em->remove($reservation);
    $em->flush();
    expect($activate())->toBeTrue()
        ->and($commands)->toBe(['v-add-user', 'v-add-domain']);
});

test('staff can requeue an exhausted WHM activation without running it inline', function (): void {
    $this->di['mod_service']('invoice')->markAsPaidByAdmin($this->invoice, $this->payment);
    $this->failure = 'offline';
    for ($attempt = 0; $attempt < 3; ++$attempt) {
        expect($this->di['job_queue']->run(10, 60))->toBeFalse()
            ->and($this->connection->fetchOne('SELECT status FROM invoice_item'))->toBe(InvoiceItem::STATUS_QUEUED);
        $this->connection->executeStatement("UPDATE job_message SET available_at = '2000-01-01 00:00:00' WHERE queue_name = 'jobs'");
    }

    $items = $this->di['mod_service']('invoice', 'InvoiceItem');
    $this->connection->executeStatement("CREATE TRIGGER reject_terminal_handoff BEFORE DELETE ON job_message
        WHEN OLD.queue_name = 'jobs' AND EXISTS (SELECT 1 FROM job_message WHERE queue_name = 'failed')
        BEGIN SELECT RAISE(ABORT, 'interrupted failure handoff'); END");
    expect(fn () => $this->di['job_queue']->run(10, 60))->toThrow(MessengerTransportException::class, 'interrupted failure handoff');
    expect($this->connection->fetchFirstColumn('SELECT queue_name FROM job_message'))->toBe(['jobs'])
        ->and($items->getFailedItems())->toBe([]);
    $this->connection->executeStatement('DROP TRIGGER reject_terminal_handoff');
    $this->connection->executeStatement("UPDATE job_message SET delivered_at = '2000-01-01 00:00:00' WHERE queue_name = 'jobs'");

    expect($this->di['job_queue']->run(10, 60))->toBeFalse();
    $failedItems = $items->getFailedItems();
    expect($this->connection->fetchFirstColumn('SELECT queue_name FROM job_message'))->toBe(['failed'])
        ->and($failedItems)->toHaveCount(1)
        ->and($failedItems[0]->getAttempts())->toBe(4)
        ->and($this->connection->fetchOne('SELECT status FROM client_order'))->toBe(Order::STATUS_FAILED_SETUP)
        ->and($this->calls)->toBe(array_fill(0, 5, 'listaccts'));

    $this->failure = null;
    $failedItem = $failedItems[0];
    expect($items->executeTask($failedItem))->toBeFalse();
    $requeued = $items->requeueItem((int) $failedItem->getId());
    expect($requeued->getStatus())->toBe(InvoiceItem::STATUS_QUEUED)
        ->and($requeued->getAttempts())->toBe(0);
    expect(fn () => $items->requeueItem((int) $failedItem->getId()))->toThrow(InformationException::class);
    expect($this->connection->fetchFirstColumn('SELECT queue_name FROM job_message ORDER BY id'))->toBe(['failed', 'jobs'])
        ->and($this->di['mod_service']('invoice')->doBatchPaidInvoiceActivation())->toBeTrue()
        ->and($this->calls)->toBe(array_fill(0, 5, 'listaccts'));

    expect($this->di['job_queue']->run(10, 60))->toBeTrue()
        ->and(array_count_values($this->calls)['createacct'])->toBe(1)
        ->and($items->getFailedItems())->toBe([])
        ->and($this->connection->fetchOne('SELECT status FROM client_order'))->toBe(Order::STATUS_ACTIVE)
        ->and($this->connection->fetchOne('SELECT status FROM invoice_item'))->toBe(InvoiceItem::STATUS_EXECUTED);
});
