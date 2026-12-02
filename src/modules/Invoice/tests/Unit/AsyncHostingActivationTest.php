<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 */

use Box\Mod\Client\Entity\Client;
use Box\Mod\Currency\Entity\Currency;
use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Invoice\Entity\InvoiceItem;
use Box\Mod\Invoice\Entity\PayGateway;
use Box\Mod\Invoice\Entity\Transaction;
use Box\Mod\Invoice\Job\ActivatePaidHostingOrder;
use Box\Mod\Order\Entity\Order;
use Box\Mod\Product\Entity\Product;
use Box\Mod\Servicehosting\Entity\ServiceHostingHp;
use Box\Mod\Servicehosting\Entity\ServiceHostingServer;
use Doctrine\DBAL\Exception\DriverException;
use FOSSBilling\Core\Doctrine\EntityManagerFactory;
use FOSSBilling\Core\Doctrine\SchemaInstaller;
use FOSSBilling\Core\Events\EventDispatcher;
use FOSSBilling\Core\Exception\InformationException;
use FOSSBilling\Core\Logging\Logger;
use FOSSBilling\Core\Security\Session;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Session\Session as SymfonySession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Messenger\Exception\TransportException as MessengerTransportException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Tests\Helpers\fencedConnection;

function paidWhmTestContainer(Doctrine\DBAL\Connection $connection, HttpClientInterface $http): Pimple\Container
{
    $di = require PATH_ROOT . '/di.php';
    $di['em'] = EntityManagerFactory::create($connection);
    $di['pdo'] = $connection->getNativeConnection();
    $di['logger'] = new Logger();
    $di['session'] = new Session(new SymfonySession(new MockArraySessionStorage()));
    $di['event_dispatcher'] = new EventDispatcher(static fn (): array => ['invoice'], $di['mod_service']);
    $serverManager = $di['server_manager'];
    $di['server_manager'] = $di->protect(static function (string $name, array $config) use ($connection, $http, $serverManager): Server_Manager {
        expect($connection->isTransactionActive())->toBeFalse();
        if ($name !== 'Whm') {
            return $serverManager($name, $config);
        }

        return new class($config, $http) extends Server_Manager_Whm {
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

        return new MockResponse(json_encode(match ($action) {
            'listaccts' => $this->remoteAccount === null
                ? ['metadata' => ['command' => 'listaccts', 'result' => 0, 'reason' => 'No accounts found.']]
                : ['metadata' => ['result' => 1], 'data' => ['acct' => [$this->remoteAccount]]],
            'listpkgs' => ['package' => [['name' => 'admin_basic']]],
            'createacct' => ['result' => [['status' => 1]]],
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
    $this->invoice = (new Invoice())->setClientId($client->getId())->setGateway($gateway)->setCurrency('USD')->setStatus(Invoice::STATUS_UNPAID)->setIssued(true);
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

test('admin payment without execution leaves the item available to legacy cron', function (): void {
    $invoiceService = $this->di['mod_service']('invoice');
    expect($invoiceService->markAsPaidByAdmin($this->invoice, ['execute' => false] + $this->payment))->toBeTrue()
        ->and($this->connection->fetchOne('SELECT status FROM invoice_item'))->toBe(InvoiceItem::STATUS_PENDING_SETUP)
        ->and((int) $this->connection->fetchOne('SELECT COUNT(*) FROM job_message'))->toBe(0)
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
