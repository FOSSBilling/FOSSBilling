<?php

declare(strict_types=1);

use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Invoice\Service;
use Box\Mod\System\Service as SystemService;
use Doctrine\ORM\Tools\SchemaTool;

use function Tests\Helpers\container;

require_once dirname(__DIR__) . '/Fixtures/GatewayReceiptContext.php';

test('deferred invoice issuance survives listener failure and is retried', function (): void {
    [$service, $em, $client] = receiptTestContext();
    $invoice = (new Invoice())->setClientId($client->getId())->setCurrency('USD')->setStatus(Invoice::STATUS_UNPAID)->setIssued(true)->setIssueNotificationState(2);
    $em->persist($invoice);
    $em->flush();
    $calls = 0;
    $dispatcher = new Symfony\Component\EventDispatcher\EventDispatcher();
    $dispatcher->addListener(Box\Mod\Invoice\Event\AfterAdminInvoiceIssueEvent::class, function () use (&$calls): void {
        if (++$calls === 1) {
            throw new RuntimeException('interrupted notification');
        }
    });
    $di = $service->getDi();
    unset($di['event_dispatcher']);
    $di['event_dispatcher'] = $dispatcher;
    expect(fn () => $service->notifyDeferredInvoiceIssued($invoice))->toThrow(RuntimeException::class, 'interrupted notification');
    expect((int) $em->getConnection()->fetchOne('SELECT issue_notification_state FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe(2);
    $service->doBatchDeliverIssuedNotifications();
    expect($calls)->toBe(2)->and((int) $em->getConnection()->fetchOne('SELECT issue_notification_state FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe(0);
    $service->doBatchDeliverIssuedNotifications();
    expect($calls)->toBe(2);
});

test('persisted renewal notification waits for its due time and retries after it passes', function (): void {
    [, $em, $client] = receiptTestContext();
    $invoice = (new Invoice())->setClientId($client->getId())->setCurrency('USD')->setStatus(Invoice::STATUS_UNPAID)->setIssued(true)
        ->setIssueNotificationState(2 | 8);
    $invoice->setIssueNotificationNotBefore((new DateTimeImmutable())->modify('+1 hour'));
    $em->persist($invoice);
    $em->flush();
    $service = gatewayDepositTestService($em);
    $service->shouldReceive('notifyDeferredInvoiceIssued')->once()->with($invoice, true, true, false);
    $di = $service->getDi();
    $di['is_cron'] = true;
    $baseModService = $di['mod_service'];
    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_renewal_send_time', '')->andReturn('09:00');
    $di['mod_service'] = $di->protect(fn (string $module, string $sub = ''): object => $module === 'system' && $sub === ''
        ? $systemService
        : $baseModService($module, $sub));

    $service->doBatchDeliverIssuedNotifications();
    expect((int) $em->getConnection()->fetchOne('SELECT issue_notification_state FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe(2 | 8);

    $invoice->setIssueNotificationNotBefore((new DateTimeImmutable())->modify('-1 minute'));
    $em->flush();
    $service->doBatchDeliverIssuedNotifications();
});

test('cleared renewal send time releases a held notification', function (): void {
    [, $em, $client] = receiptTestContext();
    $invoice = (new Invoice())->setClientId($client->getId())->setCurrency('USD')->setStatus(Invoice::STATUS_UNPAID)->setIssued(true)
        ->setIssueNotificationState(2 | 8);
    $invoice->setIssueNotificationNotBefore((new DateTimeImmutable())->modify('+1 hour'));
    $em->persist($invoice);
    $em->flush();
    $em->getConnection()->executeStatement('CREATE TABLE setting (param TEXT, value TEXT)');
    $em->getConnection()->insert('setting', ['param' => 'invoice_renewal_send_time', 'value' => '']);
    $service = gatewayDepositTestService($em);
    $service->shouldReceive('sendIssuedInvoiceEmail')->once()->with(Mockery::on(
        fn (Box\Mod\Invoice\Event\AfterAdminInvoiceIssueEvent $event): bool => $event->emailOnly
            && $event->ignoreNotBefore
            && !$event->suppressCreatedEmail
    ));
    $di = $service->getDi();
    $di['is_cron'] = true;
    $baseModService = $di['mod_service'];
    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_renewal_send_time', '')->andReturn('');
    $di['mod_service'] = $di->protect(fn (string $module, string $sub = ''): object => $module === 'system' && $sub === ''
        ? $systemService
        : $baseModService($module, $sub));

    $service->doBatchDeliverIssuedNotifications();

    expect((int) $em->getConnection()->fetchOne('SELECT issue_notification_state FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe(0)
        ->and($em->getConnection()->fetchOne('SELECT issue_notification_not_before FROM invoice WHERE id = ?', [$invoice->getId()]))->toBeNull();
});

test('held renewal notification is not acknowledged before its deadline', function (): void {
    [, $em, $client] = receiptTestContext();
    $notBefore = (new DateTimeImmutable())->modify('+1 hour');
    $invoice = (new Invoice())->setClientId($client->getId())->setCurrency('USD')->setStatus(Invoice::STATUS_UNPAID)->setIssued(true)
        ->setIssueNotificationState(2 | 8);
    $invoice->setIssueNotificationNotBefore($notBefore);
    $em->persist($invoice);
    $em->flush();
    $service = gatewayDepositTestService($em);
    $service->shouldNotReceive('sendIssuedInvoiceEmail');

    $service->notifyDeferredInvoiceIssued($invoice, false, true);

    expect($invoice->getIssueNotificationState())->toBe(2 | 8)
        ->and($invoice->getIssueNotificationNotBefore()?->format('Y-m-d H:i:s'))->toBe($notBefore->format('Y-m-d H:i:s'));
});

test('failed renewal notification remains eligible on the next batch', function (): void {
    [, $em, $client] = receiptTestContext();
    $invoice = (new Invoice())->setClientId($client->getId())->setCurrency('USD')->setStatus(Invoice::STATUS_UNPAID)->setIssued(true)
        ->setIssueNotificationState(2 | 8);
    $invoice->setIssueNotificationNotBefore((new DateTimeImmutable())->modify('-1 minute'));
    $em->persist($invoice);
    $em->flush();
    $service = gatewayDepositTestService($em);
    $attempts = 0;
    $service->shouldReceive('notifyDeferredInvoiceIssued')->twice()->with($invoice, true, true, false)->andReturnUsing(function () use (&$attempts): void {
        if (++$attempts === 1) {
            throw new RuntimeException('temporary failure');
        }
    });
    $di = $service->getDi();
    $di['is_cron'] = true;
    $baseModService = $di['mod_service'];
    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_renewal_send_time', '')->andReturn('09:00');
    $di['mod_service'] = $di->protect(fn (string $module, string $sub = ''): object => $module === 'system' && $sub === ''
        ? $systemService
        : $baseModService($module, $sub));

    $service->doBatchDeliverIssuedNotifications();
    $service->doBatchDeliverIssuedNotifications();

    expect($attempts)->toBe(2);
});

test('held renewal notification still retries pending credit recovery', function (): void {
    [, $em, $client] = receiptTestContext();
    $invoice = (new Invoice())->setClientId($client->getId())->setCurrency('USD')->setStatus(Invoice::STATUS_UNPAID)->setIssued(true)
        ->setIssueNotificationState(1 | 8);
    $invoice->setIssueNotificationNotBefore((new DateTimeImmutable())->modify('+1 hour'));
    $em->persist($invoice);
    $em->flush();
    $service = gatewayDepositTestService($em);
    $service->shouldReceive('tryPayWithCredits')->twice()->with($invoice)->andReturn(false, true);
    $service->shouldReceive('notifyDeferredInvoiceIssued')->never();
    $di = $service->getDi();
    $di['is_cron'] = true;
    $baseModService = $di['mod_service'];
    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_renewal_send_time', '')->andReturn('09:00');
    $di['mod_service'] = $di->protect(fn (string $module, string $sub = ''): object => $module === 'system' && $sub === ''
        ? $systemService
        : $baseModService($module, $sub));

    $service->doBatchDeliverIssuedNotifications();
    expect((int) $em->getConnection()->fetchOne('SELECT issue_notification_state FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe(1 | 8);

    $service->doBatchDeliverIssuedNotifications();
    expect((int) $em->getConnection()->fetchOne('SELECT issue_notification_state FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe(2 | 8);
});

test('scheduled renewal recovers unfinished issuance dispatch without sending the email', function (): void {
    [, $em, $client] = receiptTestContext();
    $notBefore = (new DateTimeImmutable())->modify('+1 hour');
    $invoice = (new Invoice())->setClientId($client->getId())->setCurrency('USD')->setStatus(Invoice::STATUS_UNPAID)->setIssued(true)
        ->setIssueNotificationState(2);
    $invoice->setIssueNotificationNotBefore($notBefore);
    $em->persist($invoice);
    $em->flush();
    $service = gatewayDepositTestService($em);
    $di = $service->getDi();
    $di['is_cron'] = true;
    $baseModService = $di['mod_service'];
    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_renewal_send_time', '')->andReturn('09:00');
    $di['mod_service'] = $di->protect(fn (string $module, string $sub = ''): object => $module === 'system' && $sub === ''
        ? $systemService
        : $baseModService($module, $sub));
    $events = new Symfony\Component\EventDispatcher\EventDispatcher();
    $received = 0;
    $events->addListener(Box\Mod\Invoice\Event\AfterAdminInvoiceIssueEvent::class, function (Box\Mod\Invoice\Event\AfterAdminInvoiceIssueEvent $event) use (&$received): void {
        ++$received;
        expect($event->suppressCreatedEmail)->toBeTrue();
    });
    $di['event_dispatcher'] = $events;

    $service->doBatchDeliverIssuedNotifications();
    expect($received)->toBe(1)
        ->and((int) $em->getConnection()->fetchOne('SELECT issue_notification_state FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe(2 | 8);

    $service->doBatchDeliverIssuedNotifications();
    expect($received)->toBe(1);
});

test('deferred credit recovery does not resurrect an acknowledged notification', function (): void {
    [, $em, $client] = receiptTestContext();
    $invoice = (new Invoice())->setClientId($client->getId())->setCurrency('USD')->setStatus(Invoice::STATUS_UNPAID)->setIssued(true)
        ->setIssueNotificationState(1 | 8);
    $invoice->setIssueNotificationNotBefore((new DateTimeImmutable())->modify('+1 hour'));
    $em->persist($invoice);
    $em->flush();
    $service = gatewayDepositTestService($em);
    $service->shouldNotReceive('tryPayWithCredits');
    $di = $service->getDi();
    $di['is_cron'] = true;
    $baseModService = $di['mod_service'];
    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_renewal_send_time', '')->andReturn('09:00');
    $di['mod_service'] = $di->protect(fn (string $module, string $sub = ''): object => $module === 'system' && $sub === ''
        ? $systemService
        : $baseModService($module, $sub));

    $lockName = 'fb:invoice-issued:' . $invoice->getId();
    $connection = $em->getConnection();
    expect(FOSSBilling\Core\Doctrine\NamedLock::acquire($connection, $lockName, 0))->toBeTrue();

    try {
        $service->doBatchDeliverIssuedNotifications();
        $connection->executeStatement('UPDATE invoice SET issue_notification_state = 0 WHERE id = ?', [$invoice->getId()]);
    } finally {
        FOSSBilling\Core\Doctrine\NamedLock::release($connection, $lockName);
    }

    $service->doBatchDeliverIssuedNotifications();
    expect((int) $connection->fetchOne('SELECT issue_notification_state FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe(0);
});

test('deferred credit recovery ignores an acknowledgment that lands after batch selection', function (): void {
    [, $em, $client] = receiptTestContext();
    $invoice = (new Invoice())->setClientId($client->getId())->setCurrency('USD')->setStatus(Invoice::STATUS_UNPAID)->setIssued(true)
        ->setIssueNotificationState(1 | 8);
    $invoice->setIssueNotificationNotBefore((new DateTimeImmutable())->modify('+1 hour'));
    $em->persist($invoice);
    $em->flush();
    $service = gatewayDepositTestService($em);
    $service->shouldNotReceive('tryPayWithCredits');
    $connection = $em->getConnection();
    $repository = Mockery::mock(Box\Mod\Invoice\Repository\InvoiceRepository::class);
    $repository->shouldReceive('findIdsByIssueNotificationState')->once()->andReturn([$invoice->getId()]);
    $repository->shouldReceive('find')->once()->with($invoice->getId())->andReturnUsing(function () use ($connection, $invoice): Invoice {
        // Another worker acknowledges the notification after the selection
        // returned the stale entity but before recovery acquires the lock.
        $connection->executeStatement('UPDATE invoice SET issue_notification_state = 0 WHERE id = ?', [$invoice->getId()]);

        return $invoice;
    });
    $service->shouldReceive('getInvoiceRepository')->andReturn($repository);
    $di = $service->getDi();
    $di['is_cron'] = true;
    $baseModService = $di['mod_service'];
    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_renewal_send_time', '')->andReturn('09:00');
    $di['mod_service'] = $di->protect(fn (string $module, string $sub = ''): object => $module === 'system' && $sub === ''
        ? $systemService
        : $baseModService($module, $sub));

    $service->doBatchDeliverIssuedNotifications();

    expect((int) $connection->fetchOne('SELECT issue_notification_state FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe(0);
});

test('checkout issuance persists pending notification and credit intent in its transaction', function (): void {
    [, $em, $client] = receiptTestContext();
    $invoice = (new Invoice())->setClientId($client->getId())->setCurrency('USD')->setStatus(Invoice::STATUS_UNPAID)->setIssued(true)->setNr('42')->setIssueNotificationState(1);
    $em->persist($invoice);
    $em->flush();
    $service = gatewayDepositTestService($em);
    expect($service->issueInvoice($invoice, ['use_credits' => false, 'defer_issue_event' => true, 'deferred_issue_use_credits' => true]))->toBeTrue();
    expect((int) $em->getConnection()->fetchOne('SELECT issue_notification_state FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe(1);
});

test('a recovered checkout attempts its intended credit payment before issuing its notification', function (): void {
    [, $em, $client] = receiptTestContext();
    $invoice = (new Invoice())->setClientId($client->getId())->setCurrency('USD')->setStatus(Invoice::STATUS_UNPAID)->setIssued(true)->setIssueNotificationState(1);
    $em->persist($invoice);
    $em->flush();
    $service = gatewayDepositTestService($em);
    $service->shouldReceive('tryPayWithCredits')->once()->with($invoice)->andReturnUsing(function () use ($invoice, $em): bool {
        $invoice->setStatus(Invoice::STATUS_PAID);
        $em->flush();

        return true;
    });
    $observed = [];
    $dispatcher = new Symfony\Component\EventDispatcher\EventDispatcher();
    $dispatcher->addListener(Box\Mod\Invoice\Event\AfterAdminInvoiceIssueEvent::class, function () use (&$observed, $invoice): void { $observed[] = $invoice->getStatus(); });
    $di = $service->getDi();
    unset($di['event_dispatcher']);
    $di['event_dispatcher'] = $dispatcher;
    $service->doBatchDeliverIssuedNotifications();
    expect($observed)->toBe([Invoice::STATUS_PAID])->and($invoice->getIssueNotificationState())->toBe(0);
});

test('a deferred issued invoice email is retried after the built-in listener fails', function (): void {
    [, $em, $client] = receiptTestContext();
    $invoice = (new Invoice())->setClientId($client->getId())->setCurrency('USD')->setStatus(Invoice::STATUS_UNPAID)->setIssued(true)->setIssueNotificationState(2);
    $em->persist($invoice);
    $em->flush();
    $attempts = 0;
    $email = Mockery::mock(Box\Mod\Email\Service::class);
    $email->shouldReceive('sendTemplate')->twice()->andReturnUsing(function () use (&$attempts): bool {
        if (++$attempts === 1) {
            throw new RuntimeException('temporary email failure');
        }

        return true;
    });
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('toApiArray')->twice()->andReturn(['id' => $invoice->getId(), 'total' => 15.0, 'status' => Invoice::STATUS_UNPAID, 'client' => ['id' => $client->getId()]]);
    $service->shouldReceive('getInvoicePdfAttachment')->twice()->with($invoice)->andReturnNull();
    $service->shouldNotReceive('extendInvoiceHashLifetime');
    $dispatcher = new Symfony\Component\EventDispatcher\EventDispatcher();
    $dispatcher->addListener(Box\Mod\Invoice\Event\AfterAdminInvoiceIssueEvent::class, [$service, 'sendIssuedInvoiceEmail']);
    $di = container();
    $di['em'] = $em;
    unset($di['event_dispatcher']);
    $di['event_dispatcher'] = $dispatcher;
    $di['mod_service'] = $di->protect(fn (): object => $email);
    $service->setDi($di);
    expect(fn () => $service->notifyDeferredInvoiceIssued($invoice))->toThrow(RuntimeException::class, 'temporary email failure');
    expect((int) $em->getConnection()->fetchOne('SELECT issue_notification_state FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe(2);
    $service->doBatchDeliverIssuedNotifications();
    expect($attempts)->toBe(2)
        ->and((int) $em->getConnection()->fetchOne('SELECT issue_notification_state FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe(0);
    $service->doBatchDeliverIssuedNotifications();
    expect($attempts)->toBe(2);
});

test('issuance retries preserve the queued email checkpoint after a later listener fails', function (): void {
    [, $em, $client] = receiptTestContext();
    $invoice = (new Invoice())->setClientId($client->getId())->setCurrency('USD')->setStatus(Invoice::STATUS_UNPAID)->setIssued(true)->setIssueNotificationState(2)->setNr('42');
    $em->persist($invoice);
    $em->flush();
    $email = Mockery::mock(Box\Mod\Email\Service::class);
    $email->shouldReceive('sendTemplate')->once()->andReturn(true);
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('recordJournalEvent')->zeroOrMoreTimes();
    $service->shouldReceive('toApiArray')->once()->andReturn(['id' => $invoice->getId(), 'total' => 15.0, 'status' => Invoice::STATUS_UNPAID, 'client' => ['id' => $client->getId()]]);
    $service->shouldReceive('getInvoicePdfAttachment')->once()->andReturnNull();
    $service->shouldNotReceive('extendInvoiceHashLifetime');
    $dispatcher = new Symfony\Component\EventDispatcher\EventDispatcher();
    $dispatcher->addListener(Box\Mod\Invoice\Event\AfterAdminInvoiceIssueEvent::class, [$service, 'sendIssuedInvoiceEmail']);
    $dispatcher->addListener(Box\Mod\Invoice\Event\AfterAdminInvoiceIssueEvent::class, function (): void { throw new RuntimeException('later listener failed'); }, -10);
    $di = container();
    $di['em'] = $em;
    unset($di['event_dispatcher']);
    $di['event_dispatcher'] = $dispatcher;
    $di['mod_service'] = $di->protect(fn (): object => $email);
    $service->setDi($di);
    expect(fn () => $service->issueInvoice($invoice, []))->toThrow(RuntimeException::class);
    expect($invoice->getIssueNotificationState())->toBe(6);
    expect(fn () => $service->issueInvoice($invoice, []))->toThrow(RuntimeException::class);
    expect($invoice->getIssueNotificationState())->toBe(6);
});

test('a canceled invoice does not send a deferred issue email', function (): void {
    [, $em, $client] = receiptTestContext();
    $invoice = (new Invoice())->setClientId($client->getId())->setCurrency('USD')->setStatus(Invoice::STATUS_CANCELED)->setIssued(true)->setIssueNotificationState(2);
    $em->persist($invoice);
    $em->flush();
    $email = Mockery::mock(Box\Mod\Email\Service::class);
    $email->shouldNotReceive('sendTemplate');
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('toApiArray')->once()->andReturn(['id' => $invoice->getId(), 'total' => 15.0, 'status' => Invoice::STATUS_CANCELED, 'client' => ['id' => $client->getId()]]);
    $service->shouldNotReceive('extendInvoiceHashLifetime');
    $dispatcher = new Symfony\Component\EventDispatcher\EventDispatcher();
    $dispatcher->addListener(Box\Mod\Invoice\Event\AfterAdminInvoiceIssueEvent::class, [$service, 'sendIssuedInvoiceEmail']);
    $di = container();
    $di['em'] = $em;
    unset($di['event_dispatcher']);
    $di['event_dispatcher'] = $dispatcher;
    $di['mod_service'] = $di->protect(fn (): object => $email);
    $service->setDi($di);
    $service->doBatchDeliverIssuedNotifications();
    expect($invoice->getIssueNotificationState())->toBe(0);
});

test('a failure after queue insertion rolls back the email checkpoint and permits retry', function (): void {
    [, $em, $client] = receiptTestContext();
    $invoice = (new Invoice())->setClientId($client->getId())->setCurrency('USD')->setStatus(Invoice::STATUS_UNPAID)->setIssued(true)->setIssueNotificationState(2);
    $em->persist($invoice);
    $em->flush();
    (new SchemaTool($em))->createSchema([$em->getClassMetadata(Box\Mod\Email\Entity\QueuedEmail::class)]);
    $attempt = 0;
    $email = Mockery::mock(Box\Mod\Email\Service::class);
    $email->shouldReceive('sendTemplate')->twice()->andReturnUsing(function () use ($em, &$attempt): bool {
        $queue = (new Box\Mod\Email\Entity\QueuedEmail())->setRecipient('client@example.test')->setSender('admin@example.test')->setSubject('test')->setContent('content');
        $em->persist($queue);
        $em->flush();
        if (++$attempt === 1) {
            throw new RuntimeException('queue failure');
        }

        return true;
    });
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('toApiArray')->twice()->andReturn(['id' => $invoice->getId(), 'total' => 15.0, 'status' => Invoice::STATUS_UNPAID, 'client' => ['id' => $client->getId()]]);
    $service->shouldReceive('getInvoicePdfAttachment')->twice()->andReturnNull();
    $service->shouldNotReceive('extendInvoiceHashLifetime');
    $dispatcher = new Symfony\Component\EventDispatcher\EventDispatcher();
    $dispatcher->addListener(Box\Mod\Invoice\Event\AfterAdminInvoiceIssueEvent::class, [$service, 'sendIssuedInvoiceEmail']);
    $di = container();
    $di['em'] = $em;
    unset($di['event_dispatcher']);
    $di['event_dispatcher'] = $dispatcher;
    $di['mod_service'] = $di->protect(fn (): object => $email);
    $service->setDi($di);
    expect(fn () => $service->notifyDeferredInvoiceIssued($invoice))->toThrow(RuntimeException::class, 'queue failure');
    expect((int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM email_queue'))->toBe(0)
        ->and($invoice->getIssueNotificationState())->toBe(2);
    $service->notifyDeferredInvoiceIssued($invoice);
    expect((int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM email_queue'))->toBe(1)
        ->and($invoice->getIssueNotificationState())->toBe(0);
});

test('deferred email rechecks invoice status after acquiring its row lock', function (): void {
    [, $em, $client] = receiptTestContext();
    $invoice = (new Invoice())->setClientId($client->getId())->setCurrency('USD')->setStatus(Invoice::STATUS_UNPAID)->setIssued(true)->setIssueNotificationState(2);
    $em->persist($invoice);
    $em->flush();
    $email = Mockery::mock(Box\Mod\Email\Service::class);
    $email->shouldNotReceive('sendTemplate');
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('lockInvoiceState')->once()->andReturnUsing(function () use ($em, $invoice): array {
        $em->getConnection()->executeStatement('UPDATE invoice SET status = ? WHERE id = ?', [Invoice::STATUS_CANCELED, $invoice->getId()]);

        return ['status' => Invoice::STATUS_CANCELED, 'issued' => true];
    });
    $service->shouldReceive('toApiArray')->once()->andReturnUsing(fn (): array => ['id' => $invoice->getId(), 'total' => 15.0, 'status' => $invoice->getStatus(), 'client' => ['id' => $client->getId()]]);
    $service->shouldNotReceive('extendInvoiceHashLifetime');
    $dispatcher = new Symfony\Component\EventDispatcher\EventDispatcher();
    $dispatcher->addListener(Box\Mod\Invoice\Event\AfterAdminInvoiceIssueEvent::class, [$service, 'sendIssuedInvoiceEmail']);
    $di = container();
    $di['em'] = $em;
    unset($di['event_dispatcher']);
    $di['event_dispatcher'] = $dispatcher;
    $di['mod_service'] = $di->protect(fn (): object => $email);
    $service->setDi($di);
    $service->notifyDeferredInvoiceIssued($invoice);
    expect($invoice->getStatus())->toBe(Invoice::STATUS_CANCELED)->and($invoice->getIssueNotificationState())->toBe(0);
});

test('ordinary issuance still notifies after credit failure and recovers an interrupted notification', function (bool $closed): void {
    [, $em, $client] = receiptTestContext();
    $invoice = (new Invoice())->setClientId($client->getId())->setCurrency('USD')->setStatus('unpaid')->setIssued(true)->setNr('42')->setIssueNotificationState(2);
    $em->persist($invoice);
    $em->flush();
    $service = gatewayDepositTestService($em);
    $service->shouldReceive('tryPayWithCredits')->once()->andReturnUsing(function () use ($em, $closed): void {
        if ($closed) {
            $em->close();
        }

        throw new RuntimeException('credit lock unavailable');
    });
    $fresh = new Doctrine\ORM\EntityManager($em->getConnection(), $em->getConfiguration());
    $service->shouldAllowMockingProtectedMethods()->shouldReceive('createEntityManager')->zeroOrMoreTimes()->andReturn($fresh);
    $calls = 0;
    $events = new Symfony\Component\EventDispatcher\EventDispatcher();
    $events->addListener(Box\Mod\Invoice\Event\AfterAdminInvoiceIssueEvent::class, function () use (&$calls): void {
        if (++$calls === 1) {
            throw new Error('notification crash');
        }
    });
    $service->getDi()['event_dispatcher'] = $events;
    expect(fn () => $service->issueInvoice($invoice, ['use_credits' => true]))->toThrow(Error::class, 'notification crash');
    expect($calls)->toBe(1)
        ->and((int) $em->getConnection()->fetchOne('SELECT issue_notification_state FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe(2);
    $service->doBatchDeliverIssuedNotifications();
    expect($calls)->toBe(2)
        ->and((int) $em->getConnection()->fetchOne('SELECT issue_notification_state FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe(0);
})->with([false, true]);

function firstIssuanceTestService(Doctrine\ORM\EntityManager $em, bool $autoIssued = true, ?callable $paramValue = null): Service
{
    $service = gatewayDepositTestService($em);
    $settings = Mockery::mock(SystemService::class);
    $settings->shouldReceive('getCompany')->andReturn(['name' => 'Issuer']);
    $settings->shouldReceive('getParamValue')->andReturnUsing($paramValue ?? fn (string $key, mixed $default = null): mixed => $key === 'invoice_auto_issue' ? $autoIssued : $default);
    $clients = Mockery::mock(Box\Mod\Client\Service::class);
    $clients->shouldReceive('toApiArray')->andReturn(['first_name' => 'Buyer']);
    $subscriptions = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
    $subscriptions->shouldReceive('getSubscriptionPeriod')->andReturn(null);
    $di = $service->getDi();
    $services = $di['mod_service'];
    unset($di['mod_service']);
    $di['mod_service'] = $di->protect(fn (string $module, string $sub = ''): object => match (true) {
        $module === 'system' => $settings,
        $module === 'Client' => $clients,
        $module === 'Invoice' && $sub === 'Subscription' => $subscriptions,
        default => $services($module, $sub),
    });

    return $service;
}

test('manual notification batch still honors a held renewal deadline', function (): void {
    [, $em, $client] = receiptTestContext();
    $notBefore = (new DateTimeImmutable())->modify('+1 hour');
    $invoice = (new Invoice())->setClientId($client->getId())->setCurrency('USD')->setStatus(Invoice::STATUS_UNPAID)->setIssued(true)
        ->setIssueNotificationState(2 | 8);
    $invoice->setIssueNotificationNotBefore($notBefore);
    $em->persist($invoice);
    $em->flush();
    $service = gatewayDepositTestService($em);
    $service->shouldReceive('notifyDeferredInvoiceIssued')->never();
    $di = $service->getDi();
    $di['is_cron'] = false;
    $baseModService = $di['mod_service'];
    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_renewal_send_time', '')->andReturn('09:00');
    $di['mod_service'] = $di->protect(fn (string $module, string $sub = ''): object => $module === 'system' && $sub === ''
        ? $systemService
        : $baseModService($module, $sub));

    $service->doBatchDeliverIssuedNotifications();

    expect((int) $em->getConnection()->fetchOne('SELECT issue_notification_state FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe(2 | 8)
        ->and($em->getConnection()->fetchOne('SELECT issue_notification_not_before FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe($notBefore->format('Y-m-d H:i:s'));
});

test('renewal notification batch keeps holds when the send time lookup fails', function (): void {
    [, $em, $client] = receiptTestContext();
    $notBefore = (new DateTimeImmutable())->modify('+1 hour');
    $invoice = (new Invoice())->setClientId($client->getId())->setCurrency('USD')->setStatus(Invoice::STATUS_UNPAID)->setIssued(true)
        ->setIssueNotificationState(2 | 8);
    $invoice->setIssueNotificationNotBefore($notBefore);
    $em->persist($invoice);
    $em->flush();
    $service = gatewayDepositTestService($em);
    $service->shouldNotReceive('notifyDeferredInvoiceIssued');
    $di = $service->getDi();
    $di['is_cron'] = true;
    $baseModService = $di['mod_service'];
    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_renewal_send_time', '')->andThrow(new RuntimeException('settings unavailable'));
    $di['mod_service'] = $di->protect(fn (string $module, string $sub = ''): object => $module === 'system' && $sub === ''
        ? $systemService
        : $baseModService($module, $sub));

    $service->doBatchDeliverIssuedNotifications();

    expect((int) $em->getConnection()->fetchOne('SELECT issue_notification_state FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe(2 | 8)
        ->and($em->getConnection()->fetchOne('SELECT issue_notification_not_before FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe($notBefore->format('Y-m-d H:i:s'));
});

test('notification delivery rechecks a cleared send time after restoring it', function (): void {
    [, $em, $client] = receiptTestContext();
    $notBefore = (new DateTimeImmutable())->modify('+1 hour');
    $invoice = (new Invoice())->setClientId($client->getId())->setCurrency('USD')->setStatus(Invoice::STATUS_UNPAID)->setIssued(true)
        ->setIssueNotificationState(2 | 8);
    $invoice->setIssueNotificationNotBefore($notBefore);
    $em->persist($invoice);
    $em->flush();
    $connection = $em->getConnection();
    $connection->executeStatement('CREATE TABLE setting (param TEXT, value TEXT)');
    $connection->insert('setting', ['param' => 'invoice_renewal_send_time', 'value' => '09:00']);
    $service = gatewayDepositTestService($em);
    $service->shouldNotReceive('sendIssuedInvoiceEmail');
    $di = $service->getDi();
    $di['is_cron'] = true;
    $baseModService = $di['mod_service'];
    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_renewal_send_time', '')->once()->andReturn('');
    $di['mod_service'] = $di->protect(fn (string $module, string $sub = ''): object => $module === 'system' && $sub === ''
        ? $systemService
        : $baseModService($module, $sub));

    $service->doBatchDeliverIssuedNotifications();

    expect((int) $connection->fetchOne('SELECT issue_notification_state FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe(2 | 8)
        ->and($connection->fetchOne('SELECT issue_notification_not_before FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe($notBefore->format('Y-m-d H:i:s'));
});

test('notification delivery fails closed when the release recheck cannot read settings', function (): void {
    [, $em, $client] = receiptTestContext();
    $notBefore = (new DateTimeImmutable())->modify('+1 hour');
    $invoice = (new Invoice())->setClientId($client->getId())->setCurrency('USD')->setStatus(Invoice::STATUS_UNPAID)->setIssued(true)
        ->setIssueNotificationState(2 | 8);
    $invoice->setIssueNotificationNotBefore($notBefore);
    $em->persist($invoice);
    $em->flush();
    $service = gatewayDepositTestService($em);
    $service->shouldNotReceive('sendIssuedInvoiceEmail');
    $di = $service->getDi();
    $di['is_cron'] = true;
    $baseModService = $di['mod_service'];
    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_renewal_send_time', '')->once()->andReturn('');
    $di['mod_service'] = $di->protect(fn (string $module, string $sub = ''): object => $module === 'system' && $sub === ''
        ? $systemService
        : $baseModService($module, $sub));

    $service->doBatchDeliverIssuedNotifications();

    expect((int) $em->getConnection()->fetchOne('SELECT issue_notification_state FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe(2 | 8)
        ->and($em->getConnection()->fetchOne('SELECT issue_notification_not_before FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe($notBefore->format('Y-m-d H:i:s'));
});

test('notification delivery ignores a cached cleared setting after the policy is restored', function (): void {
    [, $em, $client] = receiptTestContext();
    $notBefore = (new DateTimeImmutable())->modify('+1 hour');
    $invoice = (new Invoice())->setClientId($client->getId())->setCurrency('USD')->setStatus(Invoice::STATUS_UNPAID)->setIssued(true)
        ->setIssueNotificationState(2 | 8);
    $invoice->setIssueNotificationNotBefore($notBefore);
    $em->persist($invoice);
    $em->flush();
    $connection = $em->getConnection();
    $connection->executeStatement('CREATE TABLE setting (param TEXT, value TEXT)');
    $connection->insert('setting', ['param' => 'invoice_renewal_send_time', 'value' => '09:00']);
    $service = gatewayDepositTestService($em);
    $service->shouldNotReceive('sendIssuedInvoiceEmail');
    $di = $service->getDi();
    $di['is_cron'] = true;
    $baseModService = $di['mod_service'];
    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_renewal_send_time', '')->once()->andReturn('');
    $di['mod_service'] = $di->protect(fn (string $module, string $sub = ''): object => $module === 'system' && $sub === ''
        ? $systemService
        : $baseModService($module, $sub));

    $service->doBatchDeliverIssuedNotifications();

    expect((int) $connection->fetchOne('SELECT issue_notification_state FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe(2 | 8)
        ->and($connection->fetchOne('SELECT issue_notification_not_before FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe($notBefore->format('Y-m-d H:i:s'));
});

test('notification delivery derives email-only mode when the deadline is cleared', function (): void {
    [, $em, $client] = receiptTestContext();
    $invoice = (new Invoice())->setClientId($client->getId())->setCurrency('USD')->setStatus(Invoice::STATUS_UNPAID)->setIssued(true)
        ->setIssueNotificationState(2 | 8);
    $em->persist($invoice);
    $em->flush();
    $service = gatewayDepositTestService($em);
    $service->shouldReceive('sendIssuedInvoiceEmail')->once()->with(Mockery::on(
        fn (Box\Mod\Invoice\Event\AfterAdminInvoiceIssueEvent $event): bool => $event->emailOnly
            && !$event->ignoreNotBefore
            && !$event->suppressCreatedEmail
    ));
    $events = new Symfony\Component\EventDispatcher\EventDispatcher();
    $listeners = 0;
    $events->addListener(Box\Mod\Invoice\Event\AfterAdminInvoiceIssueEvent::class, function () use (&$listeners): void {
        ++$listeners;
    });
    $service->getDi()['event_dispatcher'] = $events;

    $service->notifyDeferredInvoiceIssued($invoice, false, false);

    expect($listeners)->toBe(0)
        ->and($invoice->getIssueNotificationState())->toBe(0)
        ->and($invoice->getIssueNotificationNotBefore())->toBeNull();
});

test('renewal issuance with unreadable send time persists a pending policy hold', function (): void {
    [, $em, $client] = receiptTestContext();
    $invoice = (new Invoice())->setClientId($client->getId())->setCurrency('USD')->setStatus(Invoice::STATUS_UNPAID);
    $em->persist($invoice);
    $em->flush();
    $service = firstIssuanceTestService($em);
    $service->shouldReceive('getNextInvoiceNumber')->once()->andReturn(42);
    $service->shouldReceive('getRenewalInvoiceNotificationNotBefore')->once()->andThrow(new RuntimeException('settings unavailable'));
    $service->shouldReceive('sendIssuedInvoiceEmail')->once()->with(Mockery::on(
        fn (Box\Mod\Invoice\Event\AfterAdminInvoiceIssueEvent $event): bool => $event->emailOnly
            && !$event->ignoreNotBefore
            && !$event->suppressCreatedEmail
    ));
    $events = new Symfony\Component\EventDispatcher\EventDispatcher();
    $received = 0;
    $events->addListener(Box\Mod\Invoice\Event\AfterAdminInvoiceIssueEvent::class, function (Box\Mod\Invoice\Event\AfterAdminInvoiceIssueEvent $event) use (&$received): void {
        ++$received;
        expect($event->suppressCreatedEmail)->toBeTrue();
    });
    $service->getDi()['event_dispatcher'] = $events;

    expect($service->issueInvoice($invoice, ['use_credits' => false, 'defer_renewal_notification' => true]))->toBeTrue();
    $connection = $em->getConnection();
    expect($received)->toBe(1)
        ->and((int) $connection->fetchOne('SELECT issue_notification_state FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe(2 | 16 | 8)
        ->and($connection->fetchOne('SELECT issue_notification_not_before FROM invoice WHERE id = ?', [$invoice->getId()]))->not->toBeNull();

    // Still unreadable: the persisted hold is preserved and no email is sent.
    $service->doBatchDeliverIssuedNotifications();
    expect((int) $connection->fetchOne('SELECT issue_notification_state FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe(2 | 16 | 8);

    $connection->executeStatement('CREATE TABLE setting (param TEXT, value TEXT)');
    $connection->insert('setting', ['param' => 'invoice_renewal_send_time', 'value' => '']);
    $service->doBatchDeliverIssuedNotifications();
    expect((int) $connection->fetchOne('SELECT issue_notification_state FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe(0)
        ->and($connection->fetchOne('SELECT issue_notification_not_before FROM invoice WHERE id = ?', [$invoice->getId()]))->toBeNull();
});

test('notification delivery derives email-only mode after refreshing under lock', function (): void {
    [, $em, $client] = receiptTestContext();
    $invoice = (new Invoice())->setClientId($client->getId())->setCurrency('USD')->setStatus(Invoice::STATUS_UNPAID)->setIssued(true)
        ->setIssueNotificationState(2 | 8);
    $invoice->setIssueNotificationNotBefore((new DateTimeImmutable())->modify('-1 minute'));
    $em->persist($invoice);
    $em->flush();
    $service = gatewayDepositTestService($em);
    $service->shouldReceive('sendIssuedInvoiceEmail')->once()->with(Mockery::on(
        fn (Box\Mod\Invoice\Event\AfterAdminInvoiceIssueEvent $event): bool => $event->emailOnly
            && !$event->ignoreNotBefore
            && !$event->suppressCreatedEmail
    ));
    $events = new Symfony\Component\EventDispatcher\EventDispatcher();
    $listeners = 0;
    $events->addListener(Box\Mod\Invoice\Event\AfterAdminInvoiceIssueEvent::class, function () use (&$listeners): void {
        ++$listeners;
    });
    $service->getDi()['event_dispatcher'] = $events;

    $service->notifyDeferredInvoiceIssued($invoice, false, false);

    expect($listeners)->toBe(0)
        ->and($invoice->getIssueNotificationState())->toBe(0)
        ->and($invoice->getIssueNotificationNotBefore())->toBeNull();
});

test('issuance rollback keeps link expiry in the first-issuance transaction', function (): void {
    [, $em, $client] = receiptTestContext();
    $invoice = (new Invoice())->setClientId($client->getId())->setCurrency('USD')->setStatus(Invoice::STATUS_UNPAID);
    $em->persist($invoice);
    $em->flush();
    $service = firstIssuanceTestService($em);
    $service->shouldReceive('getNextInvoiceNumber')->once()->andReturn(42);
    $service->shouldReceive('extendInvoiceHashLifetime')->once()->andThrow(new RuntimeException('expiry failed'));

    expect(fn () => $service->issueInvoice($invoice, ['use_credits' => false]))->toThrow(RuntimeException::class, 'expiry failed');

    expect((int) $em->getConnection()->fetchOne('SELECT issued FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe(0)
        ->and($em->getConnection()->fetchOne('SELECT hash_expires_at FROM invoice WHERE id = ?', [$invoice->getId()]))->toBeNull();
});

test('issuance commits and preserves the existing link expiry when the lifetime read fails', function (): void {
    [, $em, $client] = receiptTestContext();
    $existingExpiry = new DateTimeImmutable('+1 day');
    $invoice = (new Invoice())->setClientId($client->getId())->setCurrency('USD')->setStatus(Invoice::STATUS_UNPAID)
        ->setNr('42')->setHash(str_repeat('a', 40))->setHashExpiresAt($existingExpiry);
    $em->persist($invoice);
    $em->flush();
    $service = firstIssuanceTestService($em, true, function (string $key, mixed $default = null): mixed {
        if ($key === 'invoice_hash_lifetime_days') {
            throw new RuntimeException('expiry settings unavailable');
        }

        return $key === 'invoice_auto_issue' ? true : $default;
    });

    expect($service->issueInvoice($invoice, ['use_credits' => false, 'defer_issue_event' => true]))->toBeTrue();
    $row = $em->getConnection()->fetchAssociative('SELECT issued, hash_expires_at FROM invoice WHERE id = ?', [$invoice->getId()]);
    expect((int) $row['issued'])->toBe(1)
        ->and($row['hash_expires_at'])->toBe($existingExpiry->format('Y-m-d H:i:s'));
});

test('first issuance rotates an expired draft link instead of extending it in place', function (): void {
    [, $em, $client] = receiptTestContext();
    $oldHash = str_repeat('c', 40);
    $invoice = (new Invoice())->setClientId($client->getId())->setCurrency('USD')->setStatus(Invoice::STATUS_UNPAID)
        ->setNr('42')->setHash($oldHash)->setHashExpiresAt(new DateTimeImmutable('-1 day'));
    $em->persist($invoice);
    $em->flush();
    $service = firstIssuanceTestService($em, true, function (string $key, mixed $default = null): mixed {
        return $key === 'invoice_auto_issue' ? true : ($key === 'invoice_hash_lifetime_days' ? '30' : $default);
    });

    expect($service->issueInvoice($invoice, ['use_credits' => false, 'defer_issue_event' => true]))->toBeTrue();
    $row = $em->getConnection()->fetchAssociative('SELECT hash, hash_expires_at FROM invoice WHERE id = ?', [$invoice->getId()]);
    expect($row['hash'])->not->toBe($oldHash)
        ->and(strtotime((string) $row['hash_expires_at']))->toBeGreaterThan(time());
});

test('unresolved renewal hold rechecks the policy after a failed release', function (): void {
    [, $em, $client] = receiptTestContext();
    $anchor = new DateTimeImmutable('tomorrow 00:00');
    $invoice = (new Invoice())->setClientId($client->getId())->setCurrency('USD')->setStatus(Invoice::STATUS_UNPAID)->setIssued(true)
        ->setIssueNotificationState(2 | 16 | 8);
    $invoice->setIssueNotificationNotBefore($anchor);
    $em->persist($invoice);
    $em->flush();
    $connection = $em->getConnection();
    $connection->executeStatement('CREATE TABLE setting (param TEXT, value TEXT)');
    $connection->insert('setting', ['param' => 'invoice_renewal_send_time', 'value' => '']);
    $service = gatewayDepositTestService($em);
    $service->shouldReceive('sendIssuedInvoiceEmail')->once()->andThrow(new RuntimeException('queue unavailable'));
    $di = $service->getDi();
    $di['is_cron'] = true;
    $baseModService = $di['mod_service'];
    $systemService = Mockery::mock(SystemService::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_renewal_send_time', '')->andReturn('');
    $di['mod_service'] = $di->protect(fn (string $module, string $sub = ''): object => $module === 'system' && $sub === ''
        ? $systemService
        : $baseModService($module, $sub));

    $service->doBatchDeliverIssuedNotifications();
    expect((int) $connection->fetchOne('SELECT issue_notification_state FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe(2 | 16 | 8)
        ->and($connection->fetchOne('SELECT issue_notification_not_before FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe($anchor->format('Y-m-d H:i:s'));

    $connection->executeStatement("UPDATE setting SET value = '12:00' WHERE param = 'invoice_renewal_send_time'");
    $service->doBatchDeliverIssuedNotifications();
    expect((int) $connection->fetchOne('SELECT issue_notification_state FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe(2 | 8)
        ->and($connection->fetchOne('SELECT issue_notification_not_before FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe($anchor->setTime(12, 0)->format('Y-m-d H:i:s'));
});

test('scheduled renewal email deferral still dispatches issuance listeners', function (): void {
    [, $em, $client] = receiptTestContext();
    $invoice = (new Invoice())->setClientId($client->getId())->setCurrency('USD')->setStatus('unpaid');
    $em->persist($invoice);
    $em->flush();
    $item = (new Box\Mod\Invoice\Entity\InvoiceItem())->setInvoice($invoice)->setType('custom')->setTask('custom')
        ->setTitle('Plan')->setPrice(10)->setQuantity(1);
    $em->persist($item);
    $em->flush();
    $service = firstIssuanceTestService($em);
    $service->shouldReceive('getNextInvoiceNumber')->once()->andReturn(42);
    $notBefore = (new DateTimeImmutable())->modify('+1 hour');
    $service->shouldReceive('getRenewalInvoiceNotificationNotBefore')->once()->andReturn($notBefore);
    $events = new Symfony\Component\EventDispatcher\EventDispatcher();
    $received = 0;
    $events->addListener(Box\Mod\Invoice\Event\AfterAdminInvoiceIssueEvent::class, function (Box\Mod\Invoice\Event\AfterAdminInvoiceIssueEvent $event) use (&$received): void {
        ++$received;
        expect($event->retryOnFailure)->toBeFalse()
            ->and($event->suppressCreatedEmail)->toBeTrue();
    });
    $service->getDi()['event_dispatcher'] = $events;

    expect($service->issueInvoice($invoice, ['use_credits' => false, 'defer_renewal_notification' => true]))->toBeTrue()
        ->and($received)->toBe(1)
        ->and(((int) $em->getConnection()->fetchOne('SELECT issue_notification_state FROM invoice WHERE id = ?', [$invoice->getId()])) & 8)->toBe(8)
        ->and($em->getConnection()->fetchOne('SELECT issue_notification_not_before FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe($notBefore->format('Y-m-d H:i:s'))
        ->and($em->getConnection()->fetchOne('SELECT hash_expires_at FROM invoice WHERE id = ?', [$invoice->getId()]))->not->toBeNull();

    expect($service->issueInvoice($invoice, ['use_credits' => false]))->toBeTrue()
        ->and($received)->toBe(1);
});

test('first issuance commits notification intent from a draft with the default checkpoint', function (bool $deferred): void {
    [, $em, $client] = receiptTestContext();
    $invoice = (new Invoice())->setClientId($client->getId())->setCurrency('USD')->setStatus('unpaid');
    $em->persist($invoice);
    $em->flush();
    expect($invoice->isIssued())->toBeFalse()->and($invoice->getIssueNotificationState())->toBe(0);
    $service = firstIssuanceTestService($em);
    $service->shouldReceive('getNextInvoiceNumber')->once()->andReturn(42);
    $service->shouldReceive('extendInvoiceHashLifetime')->once();
    if (!$deferred) {
        $service->shouldReceive('tryPayWithCredits')->once()->andReturnUsing(function () use ($em, $invoice): never {
            expect((int) $em->getConnection()->fetchOne('SELECT issue_notification_state FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe(2);

            throw new RuntimeException('credit failed after issuance commit');
        });
        $events = new Symfony\Component\EventDispatcher\EventDispatcher();
        $events->addListener(Box\Mod\Invoice\Event\AfterAdminInvoiceIssueEvent::class, function () use ($em, $invoice): never {
            expect((int) $em->getConnection()->fetchOne('SELECT issue_notification_state FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe(2);

            throw new Error('notification interrupted');
        });
        $service->getDi()['event_dispatcher'] = $events;
    }
    $issue = fn () => $service->issueInvoice($invoice, [
        'defer_issue_event' => $deferred,
        'deferred_issue_use_credits' => $deferred,
        'use_credits' => !$deferred,
        'issue_notification_not_before' => $deferred ? new DateTimeImmutable('2026-01-01 09:00:00') : null,
    ]);
    if ($deferred) {
        expect($issue())->toBeTrue();
    } else {
        expect($issue)->toThrow(Error::class, 'notification interrupted');
    }
    expect((int) $em->getConnection()->fetchOne('SELECT issued FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe(1)
        ->and((int) $em->getConnection()->fetchOne('SELECT issue_notification_state FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe($deferred ? 1 : 2)
        ->and($em->getConnection()->fetchOne('SELECT issue_notification_not_before FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe($deferred ? '2026-01-01 09:00:00' : null);
})->with([true, false]);

test('Add Funds initializes auto-issued notification intent after creating its deposit line', function (bool $autoIssued): void {
    [, $em, $client] = receiptTestContext();
    $service = firstIssuanceTestService($em, $autoIssued);
    // Configuration defaults are separate from the creation/issuance protocol.
    $service->shouldReceive('setInvoiceDefaults')->once();
    $service->shouldReceive('getNextInvoiceNumber')->once()->andReturn(42);
    $events = 0;
    $dispatcher = new Symfony\Component\EventDispatcher\EventDispatcher();
    $dispatcher->addListener(Box\Mod\Invoice\Event\AfterAdminInvoiceIssueEvent::class, function () use (&$events): void { ++$events; });
    $service->getDi()['event_dispatcher'] = $dispatcher;
    $invoice = $service->generateFundsInvoice($client, 25);
    expect($invoice->getNr())->toBe($autoIssued ? '42' : null)
        ->and($invoice->isIssued())->toBe($autoIssued)->and($invoice->getIssueNotificationState())->toBe($autoIssued ? 2 : 0)
        ->and((int) $em->getConnection()->fetchOne("SELECT COUNT(*) FROM invoice_item WHERE invoice_id = ? AND type = 'deposit'", [$invoice->getId()]))->toBe(1);
    expect($service->issueInvoice($invoice, []))->toBeTrue()->and($events)->toBe(1)
        ->and($invoice->getIssueNotificationState())->toBe(0);
    expect($service->issueInvoice($invoice, []))->toBeTrue()->and($events)->toBe(1);
})->with([true, false]);

test('Add Funds publishes its number and notification atomically and rolls back interrupted creation', function (bool $crash): void {
    $path = Symfony\Component\Filesystem\Path::join(sys_get_temp_dir(), 'funds-issuance-' . bin2hex(random_bytes(8)) . '.sqlite');
    $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);
    $reader = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);

    try {
        [, $em, $client] = receiptTestContext($connection);
        $clientId = $client->getId();
        $configuration = $em->getConfiguration();
        $connection->executeStatement('CREATE TABLE setting (id INTEGER PRIMARY KEY AUTOINCREMENT, param VARCHAR(255) UNIQUE, value TEXT, created_at TEXT, updated_at TEXT)');
        $connection->insert('setting', ['param' => 'invoice_starting_number', 'value' => '42']);
        $makeService = function (Doctrine\ORM\EntityManagerInterface $manager) {
            $service = firstIssuanceTestService($manager);
            $service->shouldReceive('setInvoiceDefaults')->once();
            $settings = new SystemService();
            $settings->setDi(new Pimple\Container(['em' => $manager, 'dbal' => $manager->getConnection()]));
            $service->shouldReceive('getNextInvoiceNumber')->once()->andReturnUsing(fn () => $settings->reserveNextNumericParamValue('invoice_starting_number'));

            return $service;
        };
        $service = $makeService($em);
        $observer = new class($reader, $crash) {
            public int $checks = 0;

            public function __construct(private readonly Doctrine\DBAL\Connection $reader, private readonly bool $crash)
            {
            }

            public function postFlush(Doctrine\ORM\Event\PostFlushEventArgs $event): void
            {
                ++$this->checks;
                expect((int) $this->reader->fetchOne('SELECT COUNT(*) FROM invoice'))->toBe(0)
                    ->and($this->reader->fetchOne("SELECT value FROM setting WHERE param = 'invoice_starting_number'"))->toBe('42');
                if ($this->crash && $event->getObjectManager()->getConnection()->fetchOne('SELECT issue_notification_state FROM invoice') == 2) {
                    throw new Error('creation interrupted before commit');
                }
            }
        };
        $em->getEventManager()->addEventListener(['postFlush'], $observer);
        if ($crash) {
            expect(fn () => $service->generateFundsInvoice($client, 25))->toThrow(Error::class, 'creation interrupted before commit');
            expect((int) $reader->fetchOne('SELECT COUNT(*) FROM invoice'))->toBe(0)
                ->and((int) $reader->fetchOne('SELECT COUNT(*) FROM invoice_item'))->toBe(0)
                ->and($reader->fetchOne("SELECT value FROM setting WHERE param = 'invoice_starting_number'"))->toBe('42');
            $em = new Doctrine\ORM\EntityManager($connection, $configuration);
            $service = $makeService($em);
            $client = $em->find(Box\Mod\Client\Entity\Client::class, $clientId);
        }
        $invoice = $service->generateFundsInvoice($client, 25);
        $em->getEventManager()->removeEventListener(['postFlush'], $observer);
        expect($observer->checks)->toBeGreaterThan(1)
            ->and($reader->fetchAssociative('SELECT nr, issued, issue_notification_state FROM invoice'))->toMatchArray(['nr' => '42', 'issued' => 1, 'issue_notification_state' => 2])
            ->and((int) $reader->fetchOne("SELECT COUNT(*) FROM invoice_item WHERE type = 'deposit'"))->toBe(1)
            ->and($reader->fetchOne("SELECT value FROM setting WHERE param = 'invoice_starting_number'"))->toBe('43');
        $events = 0;
        $dispatcher = new Symfony\Component\EventDispatcher\EventDispatcher();
        $dispatcher->addListener(Box\Mod\Invoice\Event\AfterAdminInvoiceIssueEvent::class, function () use (&$events, $reader): void {
            ++$events;
            expect($reader->fetchOne('SELECT nr FROM invoice'))->toBe('42');
        });
        $service->getDi()['event_dispatcher'] = $dispatcher;
        $service->issueInvoice($invoice, []);
        $service->issueInvoice($invoice, []);
        expect($events)->toBe(1)->and($invoice->getNr())->toBe('42')
            ->and((int) $reader->fetchOne('SELECT issue_notification_state FROM invoice'))->toBe(0);
    } finally {
        $reader->close();
        $connection->close();
        (new Symfony\Component\Filesystem\Filesystem())->remove($path);
    }
})->with([false, true]);

test('notification recovery continues past a receipt reconciliation hold after replacing its manager', function (int $checkpoint, int $readyCheckpoint): void {
    [, $em, $client, , $transaction] = receiptTestContext();
    $held = (new Invoice())->setClientId($client->getId())->setCurrency('USD')->setIssued(true)->setStatus(Invoice::STATUS_UNPAID)->setIssueNotificationState($checkpoint);
    $ready = (new Invoice())->setClientId($client->getId())->setCurrency('USD')->setIssued(true)->setStatus(Invoice::STATUS_UNPAID)->setIssueNotificationState($readyCheckpoint);
    $em->persist($held);
    $em->persist($ready);
    $em->flush();
    $transaction->setInvoice($held)->setStatus(Box\Mod\Invoice\Entity\Transaction::STATUS_PROCESSED)->setTxnId('pi_held');
    $receipt = (new Box\Mod\Client\Entity\ClientBalance())->setClient($client)->setType('transaction')->setRelId((string) $transaction->getId())->setDescription('Stripe transaction pi_held')->setAmount('15');
    $em->persist($receipt);
    $em->persist((new Box\Mod\Invoice\Entity\InvoiceItem())->setInvoice($held)->setType('custom')->setPrice(100)->setQuantity(1));
    $em->persist((new Box\Mod\Invoice\Entity\InvoiceItem())->setInvoice($ready)->setType('custom')->setPrice(100)->setQuantity(1));
    $em->flush();
    $service = gatewayDepositTestService($em);
    $replacements = 0;
    $service->shouldAllowMockingProtectedMethods()->shouldReceive('createEntityManager')->twice()->andReturnUsing(function ($connection) use ($em, &$replacements): Doctrine\ORM\EntityManager {
        ++$replacements;

        return new Doctrine\ORM\EntityManager($connection, $em->getConfiguration());
    });
    $delivered = [];
    $dispatcher = new Symfony\Component\EventDispatcher\EventDispatcher();
    $dispatcher->addListener(Box\Mod\Invoice\Event\AfterAdminInvoiceIssueEvent::class, function ($event) use (&$delivered): void { $delivered[] = $event->invoiceId; });
    $service->getDi()['event_dispatcher'] = $dispatcher;
    foreach ([1, 2] as $attempt) {
        expect($service->doBatchDeliverIssuedNotifications())->toBeTrue()
            ->and($replacements)->toBe($attempt)
            ->and($delivered)->toBe([$ready->getId()])
            ->and($service->getDi()['em']->isOpen())->toBeTrue()
            ->and((int) $em->getConnection()->fetchOne('SELECT issue_notification_state FROM invoice WHERE id = ?', [$held->getId()]))->toBe($checkpoint)
            ->and((int) $em->getConnection()->fetchOne('SELECT issue_notification_state FROM invoice WHERE id = ?', [$ready->getId()]))->toBe(0)
            ->and($em->getConnection()->fetchOne('SELECT gateway_transaction_id FROM client_balance WHERE id = ?', [$receipt->getId()]))->toBeNull();
    }
    expect($em->isOpen())->toBeFalse();
})->with([[1, 1], [1, 2], [5, 1], [5, 6]]);

test('issuance and direct credit retries preserve refunded invoices and their returned credit', function (): void {
    [, $em, $client, $gateway] = receiptTestContext();
    $invoice = (new Invoice())->setClientId($client->getId())->setGateway($gateway)->setCurrency('USD')->setNr('42')->setStatus(Invoice::STATUS_REFUNDED)->setIssued(true);
    $em->persist($invoice);
    $em->persist((new Box\Mod\Client\Entity\ClientBalance())->setClient($client)->setType('refund')->setAmount('100'));
    $em->persist((new Box\Mod\Invoice\Entity\InvoiceItem())->setInvoice($invoice)->setType('custom')->setTask('gateway_fee')->setPrice(10)->setQuantity(1));
    $em->flush();
    $service = gatewayDepositTestService($em);
    expect($service->issueInvoice($invoice, ['use_credits' => true]))->toBeTrue()
        ->and($service->tryPayWithCredits($invoice))->toBeFalse()
        ->and($invoice->getStatus())->toBe(Invoice::STATUS_REFUNDED)
        ->and((float) $em->getConnection()->fetchOne('SELECT SUM(amount) FROM client_balance'))->toBe(100.0)
        ->and((int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM invoice_item'))->toBe(1)
        ->and((int) $em->getConnection()->fetchOne("SELECT COUNT(*) FROM client_balance WHERE type = 'invoice'"))->toBe(0);
    expect(fn () => $service->markAsPaid($invoice))->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Only an unpaid invoice');
    expect($em->getConnection()->fetchOne('SELECT status FROM invoice WHERE id = ?', [$invoice->getId()]))->toBe(Invoice::STATUS_REFUNDED);
});
