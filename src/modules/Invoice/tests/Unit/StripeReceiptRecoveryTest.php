<?php

declare(strict_types=1);

use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Invoice\Entity\InvoiceItem;
use Box\Mod\Invoice\Entity\Subscription;
use Box\Mod\Invoice\Entity\Transaction;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Component\EventDispatcher\EventDispatcher;

require_once dirname(__DIR__) . '/Fixtures/GatewayReceiptContext.php';

test('Stripe keeps the canonical receipt through post-commit failure and competing delivery', function (string $mode, bool $crash, string $entrypoint): void {
    [, $em, $client, $gateway, $transaction] = receiptTestContext();
    (new SchemaTool($em))->createSchema([$em->getClassMetadata(Subscription::class)]);
    $invoice = (new Invoice())->setClientId($client->getId())->setGateway($gateway)->setCurrency('USD')->setStatus(Invoice::STATUS_UNPAID)->setIssued(true);
    $em->persist($invoice);
    $em->flush();
    $em->persist((new InvoiceItem())->setInvoice($invoice)->setTitle('Service')->setType(InvoiceItem::TYPE_CUSTOM)->setTask(InvoiceItem::TASK_VOID)->setPrice(15)->setQuantity(1)->setCharged(false));
    $transaction->setInvoice($invoice)->setStatus(Transaction::STATUS_RECEIVED);
    $sourceId = $invoice->getId();
    if ($mode === 'subscription') {
        $source = (new Invoice())->setClientId($client->getId())->setGateway($gateway)->setCurrency('USD')->setStatus(Invoice::STATUS_PAID)->setIssued(true);
        $em->persist($source);
        $em->flush();
        $sourceId = $source->getId();
        $transaction->setOriginalInvoiceId($sourceId);
    }
    $em->flush();
    $gatewayId = $gateway->getId();
    $clientId = $client->getId();
    $transactionId = $transaction->getId();
    $invoiceId = $invoice->getId();
    $providerId = $mode === 'payment' ? 'pi_recovery' : 'in_recovery';
    $metadata = ['invoice_id' => (string) $sourceId, 'client_id' => (string) $clientId, 'gateway_id' => (string) $gatewayId, 'price_id' => 'price_recovery'];
    $subscription = Stripe\Subscription::constructFrom([
        'id' => 'sub_recovery', 'object' => 'subscription', 'metadata' => $metadata,
        'latest_invoice' => ['id' => $providerId, 'object' => 'invoice', 'status' => 'paid', 'amount_paid' => 1500, 'currency' => 'usd'],
    ]);
    $subscriptions = Mockery::mock();
    $subscriptions->shouldReceive('retrieve')->andReturn($subscription);
    $subscriptions->shouldReceive('create')->andReturn($subscription);
    $sdk = Mockery::mock(Stripe\StripeClient::class);
    $sdk = Mockery::mock(Stripe\StripeClient::class);
    $sdkV1 = Mockery::mock();
    $sdk->v1 = $sdkV1;
    $sdkV1->subscriptions = $subscriptions;
    $adapter = new FOSSBilling\Extension\Gateway\Stripe\Stripe(['test_mode' => true, 'test_api_key' => 'sk_test_dummy', 'test_pub_key' => 'pk_test_dummy', 'test_webhook_secret' => 'whsec_recovery', 'gateway_id' => $gatewayId]);
    (new ReflectionProperty($adapter, 'stripe'))->setValue($adapter, $sdk);
    $notified = 0;
    $dispatcher = new EventDispatcher();
    $dispatcher->addListener(Box\Mod\Invoice\Event\AfterAdminInvoicePaymentReceivedEvent::class, function () use (&$notified, $crash): void {
        if (++$notified === 1) {
            throw $crash ? new Error('process stopped after receipt commit') : new RuntimeException('payment listener failed');
        }
    });
    $install = function (EntityManager $manager) use ($adapter, $dispatcher): Box\Mod\Invoice\Service {
        $billing = gatewayDepositTestService($manager);
        $di = $billing->getDi();
        $di['event_dispatcher'] = $dispatcher;
        $services = $di['mod_service'];
        unset($di['mod_service']);
        $gateways = Mockery::mock(Box\Mod\Invoice\ServicePayGateway::class);
        $gateways->shouldReceive('getPaymentAdapter')->andReturn($adapter);
        $subscriptions = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
        $subscriptions->shouldReceive('getSubscriptionPeriod')->andReturn('1M');
        $di['mod_service'] = $di->protect(fn (string $module, string $sub = ''): object => match (true) {
            $sub === 'PayGateway' => $gateways,
            $sub === 'Subscription' => $subscriptions,
            default => $services($module, $sub),
        });
        $adapter->setDi($di);

        return $billing;
    };
    $billing = $install($em);
    $gateway->setTestMode(true);
    $gateway->setConfig(['test_api_key' => 'sk_test_dummy', 'test_pub_key' => 'pk_test_dummy', 'test_webhook_secret' => 'whsec_recovery']);
    $payload = json_encode(['id' => 'evt_recovery', 'object' => 'event', 'type' => $mode === 'payment' ? 'payment_intent.succeeded' : 'invoice.paid', 'data' => ['object' => $mode === 'payment'
        ? ['id' => $providerId, 'object' => 'payment_intent', 'status' => 'succeeded', 'amount' => 1500, 'currency' => 'usd', 'metadata' => $metadata]
        : ['id' => $providerId, 'object' => 'invoice', 'status' => 'paid', 'subscription' => 'sub_recovery', 'billing_reason' => 'subscription_cycle', 'amount_paid' => 1500, 'currency' => 'usd', 'metadata' => $metadata]]], JSON_THROW_ON_ERROR);
    $timestamp = time();
    // The worker settles the stored callback payload: intake binding is
    // unaffected, processing starts from a claim like any worker would take.
    $transaction->setIpn([
        'http_raw_post_data' => $payload,
        'server' => ['HTTP_STRIPE_SIGNATURE' => 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $payload, 'whsec_recovery')],
        'get' => [],
        'post' => [],
    ]);
    $em->flush();
    $config = $em->getConfiguration();
    $connection = $em->getConnection();
    $table = $connection->quoteSingleIdentifier('transaction');
    $makeWorker = function (EntityManager $manager, Box\Mod\Invoice\Service $billing): Box\Mod\Invoice\ServiceTransaction {
        $di = $billing->getDi();
        $worker = new Box\Mod\Invoice\ServiceTransaction();
        $worker->setDi($di);

        return $worker;
    };
    if ($crash) {
        // Stop at the durable boundary, as a killed process would: claim like
        // any worker, then call the uncaught settlement directly so the worker
        // never reaches its catch block or completion acknowledgement.
        $crasher = $makeWorker($em, $billing);
        expect($crasher->claimForProcessing($transactionId))->toBeTrue();
        expect(fn () => $crasher->processTransaction($transactionId))->toThrow(Error::class, 'process stopped after receipt commit');
    } else {
        $makeWorker($em, $billing)->processAndCatchErrors($transactionId);
    }
    expect((int) $connection->fetchOne('SELECT gateway_transaction_id FROM client_balance WHERE gateway_receipt_key IS NOT NULL'))->toBe($transactionId)
        ->and($connection->fetchOne('SELECT status FROM invoice WHERE id = ?', [$invoiceId]))->toBe(Invoice::STATUS_PAID)
        ->and($connection->fetchOne("SELECT status FROM $table WHERE id = ?", [$transactionId]))->toBe(Transaction::STATUS_PROCESSED)
        ->and((int) $connection->fetchOne("SELECT gateway_completion_state FROM $table WHERE id = ?", [$transactionId]))->toBe($crash ? Transaction::GATEWAY_COMPLETION_RUNNING : Transaction::GATEWAY_COMPLETION_PENDING);
    if ($crash) {
        expect($connection->fetchOne("SELECT error FROM $table WHERE id = ?", [$transactionId]))->toBeNull();
        // Advance past the existing processing lease without changing status,
        // diagnostics or the financial checkpoint.
        $connection->update($table, ['updated_at' => date('Y-m-d H:i:s', time() - 600)], ['id' => $transactionId]);
    }
    $fresh = new EntityManager($connection, $config);
    if ($fresh->getConnection()->getDatabasePlatform() instanceof Doctrine\DBAL\Platforms\AbstractMySQLPlatform) {
        $fresh->getEventManager()->addEventListener(Doctrine\ORM\Tools\ToolEvents::postGenerateSchemaTable, new FOSSBilling\Core\Doctrine\IndexLengthsListener());
    }
    $billing = $install($fresh);
    // Recovery must resume the committed receipt without touching the
    // provider again: no renewal selection, no new SDK calls.
    $billing->shouldNotReceive('generateRenewalInvoiceForSubscriptionPayment');
    $canonical = $fresh->find(Transaction::class, $transactionId);
    $target = $fresh->find(Invoice::class, $invoiceId);
    $duplicate = (new Transaction())->setGateway($canonical->getGateway())->setInvoice($target)->setCurrency('USD')->setAmount('15')->setTxnId($providerId)->setStatus(Transaction::STATUS_PROCESSING);
    $duplicate->setIpn($fresh->find(Transaction::class, $transactionId)->getIpn());
    $fresh->persist($duplicate);
    $fresh->flush();
    $duplicateId = $duplicate->getId();
    $worker = $makeWorker($fresh, $billing);
    expect(array_column($worker->getReceived(), 'id'))->toContain($transactionId);
    if ($entrypoint === 'synchronous') {
        $syncWorker = Mockery::mock(Box\Mod\Invoice\ServiceTransaction::class)->makePartial();
        $syncWorker->setDi($billing->getDi());
        $syncWorker->shouldReceive('create')->once()->with([])->andReturn($transactionId);
        $syncWorker->createAndProcess([]);
    } else {
        $worker->processAndCatchErrors($transactionId);
    }
    expect($canonical->getGatewayCompletionState())->toBe(Transaction::GATEWAY_COMPLETION_DONE);
    expect($canonical->getStatus())->toBe(Transaction::STATUS_PROCESSED)->and($canonical->getError())->toBeNull();
    $connection->update($table, ['updated_at' => date('Y-m-d H:i:s', time() - 600)], ['id' => $duplicateId]);
    $worker->processAndCatchErrors($duplicateId);
    expect($fresh->find(Transaction::class, $duplicateId)->getStatus())->toBe(Transaction::STATUS_PROCESSING);
    // Ambiguous processing is never reclaimed just because its timestamp aged.
    $worker->releaseStaleProcessing($duplicateId, null, null);
    $worker->processAndCatchErrors($duplicateId);
    // A separate duplicate delivery is acknowledged without settling again:
    // the canonical receipt stays single and no second credit is recorded.
    expect($fresh->find(Transaction::class, $transactionId))->toBe($canonical)
        ->and($fresh->find(Transaction::class, $duplicateId)->getStatus())->toBe(Transaction::STATUS_PROCESSED)
        ->and($fresh->find(Transaction::class, $duplicateId)->getError())->not->toBeNull()
        ->and($billing->getFreeCredit($clientId))->toBe(0.0)
        ->and((int) $connection->fetchOne('SELECT COUNT(*) FROM client_balance WHERE gateway_receipt_key IS NOT NULL'))->toBe(1)
        ->and((int) $connection->fetchOne("SELECT COUNT(*) FROM client_balance WHERE type = 'invoice'"))->toBe(1)
        ->and($notified)->toBe(2);
})->with(['payment', 'subscription'])->with(['listener failure' => false, 'crash' => true])->with(['background', 'synchronous']);

test('Stripe setup callbacks record the subscription without taking payment', function (): void {
    [, $em, $client, $gateway, $transaction] = receiptTestContext();
    (new SchemaTool($em))->createSchema([$em->getClassMetadata(Subscription::class)]);
    $invoice = (new Invoice())->setClientId($client->getId())->setGateway($gateway)->setCurrency('USD')->setStatus(Invoice::STATUS_UNPAID)->setIssued(true);
    $em->persist($invoice);
    $em->flush();
    $transaction->setInvoice($invoice)->setStatus(Transaction::STATUS_RECEIVED);
    $em->flush();
    $gatewayId = $gateway->getId();
    $metadata = ['invoice_id' => (string) $invoice->getId(), 'client_id' => (string) $client->getId(), 'gateway_id' => (string) $gatewayId, 'price_id' => 'price_recovery'];
    $subscription = Stripe\Subscription::constructFrom([
        'id' => 'sub_recovery', 'object' => 'subscription', 'metadata' => $metadata,
        'latest_invoice' => ['id' => 'in_recovery', 'object' => 'invoice', 'status' => 'paid', 'amount_paid' => 1500, 'currency' => 'usd'],
    ]);
    $subscriptions = Mockery::mock();
    $subscriptions->shouldReceive('retrieve')->andReturn($subscription);
    $subscriptions->shouldReceive('create')->andReturn($subscription);
    $setup = Stripe\SetupIntent::constructFrom(['id' => 'seti_recovery', 'object' => 'setup_intent', 'status' => 'succeeded', 'customer' => 'cus_recovery', 'payment_method' => 'pm_recovery', 'metadata' => $metadata]);
    $setups = Mockery::mock();
    $setups->shouldReceive('retrieve')->andReturn($setup);
    $sdk = Mockery::mock(Stripe\StripeClient::class);
    $sdkV1 = Mockery::mock();
    $sdk->v1 = $sdkV1;
    $sdkV1->subscriptions = $subscriptions;
    $sdkV1->setupIntents = $setups;
    $adapter = new FOSSBilling\Extension\Gateway\Stripe\Stripe(['test_mode' => true, 'test_api_key' => 'sk_test_dummy', 'test_pub_key' => 'pk_test_dummy', 'test_webhook_secret' => 'whsec_recovery', 'gateway_id' => $gatewayId]);
    (new ReflectionProperty($adapter, 'stripe'))->setValue($adapter, $sdk);
    $billing = gatewayDepositTestService($em);
    $di = $billing->getDi();
    $services = $di['mod_service'];
    unset($di['mod_service']);
    $gateways = Mockery::mock(Box\Mod\Invoice\ServicePayGateway::class);
    $gateways->shouldReceive('getPaymentAdapter')->andReturn($adapter);
    $subscriptions = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
    $subscriptions->shouldReceive('getSubscriptionPeriod')->andReturn('1M');
    $di['mod_service'] = $di->protect(fn (string $module, string $sub = ''): object => match (true) {
        $sub === 'PayGateway' => $gateways,
        $sub === 'Subscription' => $subscriptions,
        default => $services($module, $sub),
    });
    $adapter->setDi($di);
    $gateway->setTestMode(true);
    $gateway->setConfig(['test_api_key' => 'sk_test_dummy', 'test_pub_key' => 'pk_test_dummy', 'test_webhook_secret' => 'whsec_recovery']);
    // The initial charge for a new subscription arrives as its own invoice
    // webhook; the setup notification itself only records the subscription.
    $payload = json_encode(['id' => 'evt_setup', 'object' => 'event', 'type' => 'setup_intent.succeeded', 'data' => ['object' => [
        'id' => 'seti_recovery', 'object' => 'setup_intent', 'status' => 'succeeded', 'customer' => 'cus_recovery', 'payment_method' => 'pm_recovery', 'metadata' => $metadata,
    ]]], JSON_THROW_ON_ERROR);
    $timestamp = time();
    $transaction->setIpn([
        'http_raw_post_data' => $payload,
        'server' => ['HTTP_STRIPE_SIGNATURE' => 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $payload, 'whsec_recovery')],
        'get' => [],
        'post' => [],
    ]);
    $em->flush();
    $transactionId = $transaction->getId();
    $worker = new Box\Mod\Invoice\ServiceTransaction();
    $worker->setDi($di);
    $worker->processAndCatchErrors($transactionId);
    $connection = $em->getConnection();
    $table = $connection->quoteSingleIdentifier('transaction');
    expect($connection->fetchOne("SELECT status FROM $table WHERE id = ?", [$transactionId]))->toBe(Transaction::STATUS_PROCESSED)
        ->and((int) $connection->fetchOne('SELECT COUNT(*) FROM client_balance WHERE gateway_receipt_key IS NOT NULL'))->toBe(0)
        ->and($connection->fetchOne('SELECT status FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe(Invoice::STATUS_UNPAID)
        ->and($connection->fetchOne('SELECT status FROM subscription WHERE sid = ?', ['sub_recovery']))->toBe('active');
    // A replay neither duplicates the subscription nor records a payment.
    $worker->processAndCatchErrors($transactionId);
    expect((int) $connection->fetchOne('SELECT COUNT(*) FROM subscription WHERE sid = ?', ['sub_recovery']))->toBe(1)
        ->and((int) $connection->fetchOne('SELECT COUNT(*) FROM client_balance'))->toBe(0);
});

test('Stripe replay keeps a legacy invoice link when provenance was not yet recorded', function (string $state): void {
    [, $em, $client, $gateway, $transaction] = receiptTestContext();
    $source = (new Invoice())->setClientId($client->getId())->setGateway($gateway)->setCurrency('USD')->setStatus(Invoice::STATUS_PAID)->setIssued(true);
    $target = (new Invoice())->setClientId($client->getId())->setGateway($gateway)->setCurrency('USD')->setStatus(Invoice::STATUS_PAID)->setIssued(true);
    $em->persist($source);
    $em->flush();
    $em->persist($target);
    $em->flush();
    $transaction->setInvoice($target)->setTxnId('in_legacy');
    $em->flush();

    $billing = gatewayDepositTestService($em);
    $di = $billing->getDi();
    $dispatcher = new EventDispatcher();
    $notified = [];
    $dispatcher->addListener(Box\Mod\Invoice\Event\AfterAdminInvoicePaymentReceivedEvent::class, function ($event) use (&$notified): void {
        $notified[] = $event->invoiceId;
    });
    $di['event_dispatcher'] = $dispatcher;
    $billing->shouldNotReceive('generateRenewalInvoiceForSubscriptionPayment');
    if ($state !== 'no receipt') {
        $amount = (new Box\Mod\Client\Entity\ClientBalance())->setAmount('15')->setClient($client)->setType('transaction')
            ->setGatewayReceiptKey(hash('sha256', $gateway->getId() . ':in_legacy'))->setGatewayTransactionId($transaction->getId());
        $em->persist($amount);
        $transaction->setStatus(Transaction::STATUS_PROCESSED)
            ->setGatewayCompletionState($state === 'interrupted' ? Transaction::GATEWAY_COMPLETION_PENDING : Transaction::GATEWAY_COMPLETION_DONE);
        $em->flush();
    } else {
        $transaction->setStatus(Transaction::STATUS_RECEIVED);
        $em->flush();
    }

    $subscriptions = Mockery::mock();
    $subscriptions->shouldReceive('retrieve')->with('sub_legacy', [])->andReturn((object) [
        'id' => 'sub_legacy', 'metadata' => (object) ['invoice_id' => $source->getId(), 'client_id' => $client->getId(), 'gateway_id' => $gateway->getId()],
    ]);
    $sdk = Mockery::mock(Stripe\StripeClient::class);
    $sdkV1 = Mockery::mock();
    $sdk->v1 = $sdkV1;
    $sdkV1->subscriptions = $subscriptions;
    $adapter = new FOSSBilling\Extension\Gateway\Stripe\Stripe(['test_mode' => true, 'test_api_key' => 'sk_test_dummy', 'test_pub_key' => 'pk_test_dummy', 'test_webhook_secret' => 'whsec_legacy', 'gateway_id' => $gateway->getId()]);
    (new ReflectionProperty($adapter, 'stripe'))->setValue($adapter, $sdk);
    $adapter->setDi($di);
    $gateways = Mockery::mock(Box\Mod\Invoice\ServicePayGateway::class);
    $gateways->shouldReceive('getPaymentAdapter')->andReturn($adapter);
    $services = $di['mod_service'];
    unset($di['mod_service']);
    $di['mod_service'] = $di->protect(fn (string $module, string $sub = ''): object => $sub === 'PayGateway' ? $gateways : $services($module, $sub));
    $gateway->setTestMode(true);
    $gateway->setConfig(['test_api_key' => 'sk_test_dummy', 'test_pub_key' => 'pk_test_dummy', 'test_webhook_secret' => 'whsec_legacy']);
    // Drive the replay through the stored webhook payload, the way a real
    // redelivery would arrive, instead of invoking adapter internals.
    $payload = json_encode(['id' => 'evt_legacy', 'object' => 'event', 'type' => 'invoice.paid', 'data' => ['object' => [
        'id' => 'in_legacy', 'object' => 'invoice', 'status' => 'paid', 'subscription' => 'sub_legacy', 'billing_reason' => 'subscription_cycle', 'amount_paid' => 1500, 'currency' => 'usd',
    ]]], JSON_THROW_ON_ERROR);
    $timestamp = time();
    $transaction->setIpn([
        'http_raw_post_data' => $payload,
        'server' => ['HTTP_STRIPE_SIGNATURE' => 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $payload, 'whsec_legacy')],
        'get' => [],
        'post' => [],
    ]);
    $em->flush();
    $transactionId = $transaction->getId();
    $targetId = $target->getId();
    $worker = new Box\Mod\Invoice\ServiceTransaction();
    $worker->setDi($di);
    $worker->processAndCatchErrors($transactionId);
    if ($state === 'no receipt') {
        // Without a committed receipt the stored link cannot be verified,
        // so the replay is held for staff review like the legacy handler did.
        // The failure closes the worker's manager, so assert through a fresh one.
        $connection = $em->getConnection();
        $table = $connection->quoteSingleIdentifier('transaction');
        expect($connection->fetchOne("SELECT status FROM $table WHERE id = ?", [$transactionId]))->toBe(Transaction::STATUS_ERROR)
            ->and($connection->fetchOne("SELECT error FROM $table WHERE id = ?", [$transactionId]))->toContain('stored invoice could not be verified');
        $fresh = new EntityManager($connection, $em->getConfiguration());
        $transaction = $fresh->find(Transaction::class, $transactionId);
        $notified = [];
    } else {
        $em->refresh($transaction);
    }

    expect($transaction->getInvoice()?->getId())->toBe($targetId)
        ->and($transaction->getOriginalInvoiceId())->toBeNull()
        ->and($notified)->toBe($state === 'interrupted' ? [$targetId] : []);
})->with(['interrupted', 'completed', 'no receipt']);
