<?php

declare(strict_types=1);

putenv('APP_ENV=test');
require __DIR__ . '/../../src/load.php';
require __DIR__ . '/../../src/vendor/autoload.php';

use Box\Mod\Client\Entity\Client;
use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Invoice\Entity\Transaction;
use Box\Mod\Invoice\ServiceTransaction;
use FOSSBilling\Core\Doctrine\DriverManagerFactory;
use FOSSBilling\Core\Doctrine\EntityManagerFactory;
use FOSSBilling\Core\Payment\ProcessingFence;

function paymentWorkerWait(): void
{
    if (trim((string) fgets(STDIN)) !== 'go') {
        throw new RuntimeException('Missing worker barrier');
    }
}

$config = json_decode((string) getenv('PAYMENT_FENCE_DB'), true, flags: JSON_THROW_ON_ERROR);
$db = DriverManagerFactory::getConnection(dbConfig: $config);
$em = EntityManagerFactory::create($db);
$di = new Pimple\Container();
$di['em'] = $em;
$di['logger'] = new Psr\Log\NullLogger();
$di['event_dispatcher'] = new Symfony\Component\EventDispatcher\EventDispatcher();
$service = new ServiceTransaction();
$service->setDi($di);
$action = (string) getenv('PAYMENT_FENCE_ACTION');
$id = (int) (getenv('PAYMENT_FENCE_TX') ?: 1);
$ipn = null;
if (in_array($action, ['stripe_initial', 'stripe_initial_unpaid', 'stripe_invoice'], true)) {
    // Settlement now runs through core: the worker stores a signed webhook
    // payload on the transaction and lets processTransaction() classify and
    // settle it, instead of invoking adapter internals that no longer exist.
    require_once __DIR__ . '/../Helpers/Container.php';
    require_once __DIR__ . '/../../src/modules/Invoice/tests/Fixtures/GatewayReceiptContext.php';
    $billing = gatewayDepositTestService($em);
    $workerDi = $billing->getDi();
    $services = $workerDi['mod_service'];
    unset($workerDi['mod_service']);
    $secret = 'whsec_fence';
    $isInvoice = $action === 'stripe_invoice';
    // Both workers settle the same logical payment: the second delivery is a
    // competing duplicate the core must acknowledge without settling again.
    $providerId = 'pi_fence';
    // Instantiate the bundle first: loading it registers the extension's own
    // vendor directory, which is where the Stripe SDK the mocks below need
    // lives.
    $bundle = new FOSSBilling\Extension\Gateway\Stripe\Stripe(['test_mode' => true, 'test_api_key' => 'sk_test_dummy', 'test_pub_key' => 'pk_test_dummy', 'test_webhook_secret' => $secret, 'gateway_id' => 1]);
    if ($isInvoice) {
        $remoteSubscription = Stripe\Subscription::constructFrom(['id' => 'sub_fence', 'metadata' => ['invoice_id' => '1', 'client_id' => '1', 'gateway_id' => '1']]);
        $subscriptions = Mockery::mock();
        $subscriptions->shouldReceive('retrieve')->andReturn($remoteSubscription);
        $sdk = Mockery::mock(Stripe\StripeClient::class);
        $sdk->subscriptions = $subscriptions;
    } else {
        $sdk = Mockery::mock(Stripe\StripeClient::class);
    }
    (new ReflectionProperty($bundle, 'stripe'))->setValue($bundle, $sdk);
    $bundle->setDi($workerDi);
    $gateways = Mockery::mock(Box\Mod\Invoice\ServicePayGateway::class);
    $gateways->shouldReceive('getPaymentAdapter')->andReturn($bundle);
    $workerDi['mod_service'] = $workerDi->protect(fn (string $module, string $sub = ''): object => $sub === 'PayGateway' ? $gateways : $services($module, $sub));
    $payload = json_encode(['id' => 'evt_fence', 'object' => 'event', 'type' => $isInvoice ? 'invoice.paid' : 'payment_intent.succeeded', 'data' => ['object' => $isInvoice
        ? ['id' => $providerId, 'object' => 'invoice', 'status' => 'paid', 'subscription' => 'sub_fence', 'billing_reason' => 'subscription_cycle', 'amount_paid' => 1000, 'currency' => 'usd']
        : ['id' => $providerId, 'object' => 'payment_intent', 'status' => 'succeeded', 'amount' => 1000, 'currency' => 'usd', 'metadata' => ['invoice_id' => '1', 'client_id' => '1', 'gateway_id' => '1']]]], JSON_THROW_ON_ERROR);
    $timestamp = time();
    $ipn = [
        'http_raw_post_data' => $payload,
        'server' => ['HTTP_STRIPE_SIGNATURE' => 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $payload, $secret)],
        'get' => [],
        'post' => [],
    ];
    $service->setDi($workerDi);
}
if ($action === 'release') {
    fwrite(STDOUT, "ready\n");

    try {
        $expected = $db->fetchOne('SELECT processing_token FROM ' . $db->quoteSingleIdentifier('transaction') . ' WHERE id = 1');
        $service->releaseStaleProcessing(1, 9, $expected);
        echo json_encode(['released' => true]) . "\n";
    } catch (FOSSBilling\Core\Exception\InformationException) {
        echo json_encode(['released' => false]) . "\n";
    }
    exit;
}
if (!$service->claimForProcessing($id)) {
    throw new RuntimeException('Worker could not acquire initial claim');
}
$tx = $em->find(Transaction::class, $id);
$invoice = $em->find(Invoice::class, 1);
$client = $em->find(Client::class, 1);
$token = $tx->getProcessingToken();
$prepared = $db->prepare('UPDATE client_balance SET amount = 999 WHERE id = 1');
$clients = new Box\Mod\Client\Service();
$clients->setDi($di);
$invoices = new Box\Mod\Invoice\Service();
$invoices->setDi($di);
$otherEm = EntityManagerFactory::create(DriverManagerFactory::getConnection(dbConfig: $config));
$otherTx = $otherEm->find(Transaction::class, 1);
$claim = (string) getenv('PAYMENT_FENCE_CHARGE');
$chargeToken = $claim === '' ? null : $db->fetchOne('SELECT owner_token FROM invoice_gateway_charge_attempt WHERE id = ?', [$claim]);
$work = function () use ($db, $em, $tx, $invoice, $client, $prepared, $clients, $invoices, $service, $otherEm, $otherTx, $action, $ipn): void {
    fwrite(STDOUT, "ready\n");
    paymentWorkerWait();
    if (in_array($action, ['stripe_initial', 'stripe_initial_unpaid', 'stripe_invoice'], true)) {
        // The claim is already held by the outer flow; settle the stored
        // webhook payload through core like any other worker would.
        $tx->setIpn($ipn);
        $em->flush();
        $service->processTransaction((int) $tx->getId());
        fwrite(STDOUT, "settled\n");
        paymentWorkerWait();

        return;
    }
    if ($action === 'prefix_credit') {
        $clients->addFunds($client, 10, 'Credit before takeover');
        fwrite(STDOUT, "credited\n");
        paymentWorkerWait();
        $db->executeStatement("UPDATE invoice SET status = 'paid' WHERE id = 1");

        return;
    }
    if ($action === 'credit_snapshot') {
        $isolationSql = "SHOW SESSION VARIABLES WHERE Variable_name IN ('transaction_isolation', 'tx_isolation')";
        $sessionIsolation = $db->fetchAllAssociative($isolationSql);
        $db->transactional(function () use ($db, $clients, $client): void {
            $db->fetchOne('SELECT COUNT(*) FROM client_balance');
            fwrite(STDOUT, "snapshot\n");
            paymentWorkerWait();
            $clients->addFunds($client, 10, 'Same receipt after snapshot', ['type' => 'transaction', 'payment_reference' => 'pi_once']);
        });
        if ($db->fetchAllAssociative($isolationSql) !== $sessionIsolation) {
            throw new RuntimeException('Payment processing changed the session isolation level.');
        }

        return;
    }
    if ($action === 'credit_once') {
        $clients->addFunds($client, 10, 'Same provider receipt', ['type' => 'transaction', 'payment_reference' => 'pi_once']);

        return;
    }
    if ($action === 'settlement_commit' || $action === 'settlement_rollback') {
        $db->beginTransaction();
        $clients->addFunds($client, 10, 'Fenced settlement');
        $invoice->setStatus(Invoice::STATUS_PAID);
        $tx->setStatus(Transaction::STATUS_PROCESSED);
        $em->flush();
        fwrite(STDOUT, "written\n");
        paymentWorkerWait();
        if ($action === 'settlement_commit') {
            $db->commit();
        } else {
            $db->rollBack();
            fwrite(STDOUT, "rolled_back\n");
            paymentWorkerWait();
            $db->executeStatement('UPDATE invoice SET status = ? WHERE id = 1', ['paid']);
        }

        return;
    }
    match ($action) {
        'raw' => $db->executeStatement('UPDATE invoice SET status = ? WHERE id = 1', ['paid']),
        'swallowed' => (function () use ($db, $tx): void {
            $tx->setAmount('999');

            try {
                $db->fetchOne('SELECT 1');
            } catch (FOSSBilling\Core\Payment\OwnershipLost) { /* an adapter must not turn this into success */
            }
        })(),
        'reconnect' => (function () use ($db): void {
            $db->close();
            $db->executeStatement("UPDATE invoice SET status = 'paid' WHERE id = 1");
        })(),
        'refresh_then_write' => (function () use ($em, $tx): void {
            $em->refresh($tx);
            $tx->setAmount('999');
            $em->flush();
        })(),
        'refund_write' => $db->executeStatement('UPDATE invoice SET refund = 999 WHERE id = 1'),
        'query_write' => $db->executeQuery("UPDATE invoice SET status = 'paid' WHERE id = 1"),
        'prepared' => $prepared->executeStatement(),
        'wrapped_prepared' => $prepared->getWrappedStatement()->execute(),
        'client_funds' => $clients->addFunds($client, 10, 'Late credit'),
        'invoice_paid' => $invoices->markAsPaid($invoice, false, false),
        'clearing' => $invoices->settleClearingPayment($invoice, $tx, $tx, 'PayPal'),
        'transaction_update' => $service->update($tx, ['amount' => '999', 'status' => 'processed']),
        'orm' => (function () use ($em, $tx): void {
            $tx->setAmount('999');
            $em->flush();
        })(),
        'other_manager' => (function () use ($otherEm, $otherTx): void {
            $otherTx->setAmount('999');
            $otherEm->flush();
        })(),
        default => throw new RuntimeException('Unknown payment worker action'),
    };
};

try {
    if ($claim !== '') {
        ProcessingFence::charge($db, $claim, $chargeToken, $work);
    } else {
        ProcessingFence::transaction($db, $id, $token, $work);
    }
    echo json_encode(['completed' => true, 'scopes' => count(ProcessingFence::claims())]) . "\n";
} catch (Throwable $error) {
    // Exercise the real failure recorder after the manager may have closed.
    // A stale worker must not change the new owner's error/status either.
    if ($claim === '') {
        (new ReflectionClass($service))->getMethod('markTransactionError')->invoke($service, $id, $error);
    }
    echo json_encode(['error' => $error::class, 'message' => $error->getMessage(), 'trace' => $error->getTraceAsString(), 'scopes' => count(ProcessingFence::claims())]) . "\n";
}
