<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use Box\Mod\Invoice\Api\Admin;
use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Invoice\Entity\InvoiceItem;
use Box\Mod\Invoice\Entity\PayGateway;
use Box\Mod\Invoice\Entity\Subscription;
use Box\Mod\Invoice\Entity\Tax;
use Box\Mod\Invoice\Entity\Transaction;
use Box\Mod\Invoice\Event\BeforeAdminTransactionProcessEvent;
use Box\Mod\Invoice\Repository\InvoiceItemRepository;
use Box\Mod\Invoice\Repository\InvoiceRepository;
use Box\Mod\Invoice\Repository\PayGatewayRepository;
use Box\Mod\Invoice\Repository\SubscriptionRepository;
use Box\Mod\Invoice\Repository\TaxRepository;
use Box\Mod\Invoice\Repository\TransactionRepository;
use Box\Mod\Invoice\Service;
use Box\Mod\Invoice\ServicePayGateway;
use Box\Mod\Invoice\ServiceSubscription;
use Box\Mod\Invoice\ServiceTax;
use Box\Mod\Invoice\ServiceTransaction;
use Box\Mod\Order\Entity\Order;
use Box\Mod\Order\Repository\OrderRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher as SymfonyEventDispatcher;

use function Tests\Helpers\container;
use function Tests\Helpers\createEntity;
use function Tests\Helpers\moduleService;

test('gets dependency injection container', function (): void {
    $api = apiEndpoint(new Admin());
    $di = container();
    $api->setDi($di);
    $getDi = $api->getDi();
    expect($getDi)->toBe($di);
});

test('gets aged receivables with permission to view invoices', function (bool $allowed): void {
    $report = ['as_of' => '2026-12-15', 'currencies' => [], 'unresolved' => []];
    $staff = Mockery::mock(Box\Mod\Staff\Service::class);
    $permission = $staff->shouldReceive('checkPermissionsAndThrowException')->once()->withSomeOfArgs('invoice', 'view');
    if (!$allowed) {
        $permission->andThrow(new FOSSBilling\Core\Exception\InformationException('Not allowed', [], 403));
    }
    $service = Mockery::mock(Service::class);
    $service->shouldReceive('getAgedReceivables')->times($allowed ? 1 : 0)->andReturn($report);

    $api = apiEndpoint(new Admin());
    $di = container();
    $di['mod_service'] = $di->protect(static fn (): object => $staff);
    $api->setDi($di);
    $api->setService($service);

    if ($allowed) {
        expect($api->get_aged_receivables())->toBe($report);
    } else {
        expect(fn () => $api->get_aged_receivables())->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Not allowed');
    }
})->with([true, false]);

test('gets invoice list', function (): void {
    $api = apiEndpoint(new Admin());
    $identity = \Tests\Helpers\admin();

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('toApiArray')
        ->once()
        ->with(Mockery::on(fn ($inv): bool => $inv instanceof Invoice), true, $identity)
        ->andReturn(['id' => 1]);

    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('getSearchQueryBuilder')
        ->once()
        ->with([])
        ->andReturn(Mockery::mock(Doctrine\ORM\QueryBuilder::class));

    $paginatorMock = Mockery::mock(FOSSBilling\Core\Pagination\Service::class);
    $paginatorMock->shouldReceive('paginateMappedQuery')
        ->once()
        ->andReturnUsing(fn ($qb, $pagination, $mapper): array => ['list' => [$mapper(createEntity(Invoice::class))]]);

    $di = container();
    $di['pager'] = $paginatorMock;

    $api->setDi($di);
    $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($invoiceRepo);
    $api->setService($serviceMock);
    $api->setIdentity($identity);

    $result = $api->get_list([]);
    expect($result)->toBeArray()->and($result['list'])->toBe([['id' => 1]]);
});

test('gets invoice summaries without loading invoice models', function (): void {
    $api = apiEndpoint(new Admin());
    $summary = ['id' => 1, 'total' => 10.0];
    $invoice = createEntity(Invoice::class, ['id' => 1]);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('toApiSummaryFromEntity')
        ->once()
        ->with(Mockery::on(fn ($inv): bool => $inv instanceof Invoice), ['subtotal' => 25.0, 'taxable_subtotal' => 0.0])
        ->andReturn($summary);

    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $invoiceRepo->shouldReceive('getSearchQueryBuilder')
        ->once()
        ->with(['summary' => 1])
        ->andReturn(Mockery::mock(Doctrine\ORM\QueryBuilder::class));
    $invoiceRepo->shouldReceive('getInvoiceTotals')
        ->once()
        ->with([1])
        ->andReturn([1 => ['subtotal' => 25.0, 'taxable_subtotal' => 0.0]]);

    $paginatorMock = Mockery::mock(FOSSBilling\Core\Pagination\Service::class);
    $paginatorMock->shouldReceive('paginateMappedQuery')
        ->once()
        ->andReturnUsing(fn ($qb, $pagination, $mapper): array => ['list' => [$mapper($invoice)]]);

    $di = container();
    $di['pager'] = $paginatorMock;

    $api->setDi($di);
    $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($invoiceRepo);
    $api->setService($serviceMock);

    $result = $api->get_list(['summary' => 1]);

    expect($result['list'])->toBe([$summary]);
});

test('gets an invoice', function (): void {
    $api = apiEndpoint(new Admin());
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('toApiArray')
        ->atLeast()->once()
        ->andReturn([]);
    $serviceMock->shouldReceive('getInvoicePromoApplications')
        ->atLeast()->once()
        ->andReturn([]);
    $serviceMock->shouldReceive('getDebitingInvoiceIds')
        ->atLeast()->once()
        ->andReturn([]);

    $model = createEntity(Invoice::class);

    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('find')->atLeast()->once()->andReturn($model);

    $api->setDi($di);
    $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($di['em']->getRepository(Invoice::class));
    $api->setService($serviceMock);
    $api->setIdentity(\Tests\Helpers\admin());

    $data['id'] = 1;
    $result = $api->get($data);
    expect($result)->toBeArray();
});

test('gets an invoice journal', function (): void {
    $api = apiEndpoint(new Admin());
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('getJournalForInvoice')
        ->once()
        ->with(1)
        ->andReturn([['id' => 7, 'type' => 'issued']]);

    $model = createEntity(Invoice::class);
    \Tests\Helpers\setEntityId($model, 1);

    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('find')->atLeast()->once()->andReturn($model);

    $api->setDi($di);
    $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($di['em']->getRepository(Invoice::class));
    $api->setService($serviceMock);
    $api->setIdentity(\Tests\Helpers\admin());

    expect($api->journal(['id' => 1]))->toBe([['id' => 7, 'type' => 'issued']]);
});

test('gets an invoice with promo applications', function (): void {
    $api = apiEndpoint(new Admin());
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('toApiArray')
        ->once()
        ->andReturn(['id' => 1]);
    $serviceMock->shouldReceive('getInvoicePromoApplications')
        ->once()
        ->andReturn([['promo_id' => 7, 'code' => 'ADMIN10']]);
    $serviceMock->shouldReceive('getDebitingInvoiceIds')
        ->once()
        ->andReturn([9]);

    $model = createEntity(Invoice::class);

    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('find')->once()->andReturn($model);

    $api->setDi($di);
    $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($di['em']->getRepository(Invoice::class));
    $api->setService($serviceMock);
    $api->setIdentity(\Tests\Helpers\admin());

    $result = $api->get(['id' => 1]);
    expect($result['promo_applications'])->toBe([['promo_id' => 7, 'code' => 'ADMIN10']]);
    expect($result['debited_by_invoice_ids'])->toBe([9]);
});

test('marks invoice as paid', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
        'execute' => true,
    ];

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('markAsPaidByAdmin')
        ->atLeast()->once()
        ->andReturn(true);
    $serviceMock->shouldReceive('isInvoiceTypeDeposit')
        ->atLeast()->once()
        ->andReturn(false);

    $gatewayServiceMock = Mockery::mock(ServicePayGateway::class);
    $gatewayServiceMock->shouldReceive('toApiArray')
        ->byDefault()
        ->andReturn(['code' => 'PayPal', 'enabled' => 1]);

    $invoiceModel = createEntity(Invoice::class);

    $invoiceModel->gateway_id = '1';

    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('find')->atLeast()->once()->andReturn($invoiceModel);
    $di['mod_service'] = $di->protect(moduleService([
        'invoice' => $serviceMock,
        'invoice:paygateway' => $gatewayServiceMock,
    ]));
    $api->setDi($di);
    $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($di['em']->getRepository(Invoice::class));
    $api->setService($serviceMock);

    $result = $api->mark_as_paid($data);
    expect($result)->toBeTrue();
});

test('marking a deposit invoice as paid requires the balance permission', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
        'execute' => true,
    ];

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('isInvoiceTypeDeposit')
        ->once()
        ->andReturn(true);
    $serviceMock->shouldReceive('markAsPaidByAdmin')->never();

    $invoiceModel = createEntity(Invoice::class);
    $invoiceModel->gateway_id = '1';

    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('find')->atLeast()->once()->andReturn($invoiceModel);
    $di['mod_service'] = $di->protect(moduleService([
        'invoice' => $serviceMock,
    ]));
    $staffServiceMock = $di['mod_service']('staff');
    $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')
        ->byDefault()
        ->andReturn(true);
    $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')
        ->once()
        ->with('client', 'manage_balance', null, Mockery::any())
        ->andThrow(new FOSSBilling\Core\Exception\InformationException('You need the "client.manage_balance" permission to perform this action', [], 403));
    $api->setDi($di);
    $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($di['em']->getRepository(Invoice::class));
    $api->setService($serviceMock);

    expect(fn () => $api->mark_as_paid($data))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'client.manage_balance');
});

test('prepares an invoice', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'client_id' => 1,
    ];
    $newInvoiceId = 1;

    $invoiceModel = createEntity(Invoice::class);

    $invoiceModel->id = $newInvoiceId;

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('prepareInvoice')
        ->atLeast()->once()
        ->andReturn($invoiceModel);

    $clientRepo = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
    $clientRepo->shouldReceive('find')->atLeast()->once()->andReturn(createEntity(Box\Mod\Client\Entity\Client::class));

    $invoiceRepo = Mockery::mock(InvoiceRepository::class);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(Box\Mod\Client\Entity\Client::class)->andReturn($clientRepo);
    $em->shouldReceive('getRepository')->with(Invoice::class)->andReturn($invoiceRepo);

    $di = container();
    $di['em'] = $em;

    $api->setDi($di);
    $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($invoiceRepo);
    $api->setService($serviceMock);

    $result = $api->prepare($data);
    expect($result)->toBeInt()->toBe($newInvoiceId);
});

test('issues an invoice', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
    ];

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('issueInvoice')
        ->atLeast()->once()
        ->andReturn(true);

    $model = createEntity(Invoice::class);

    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('find')->atLeast()->once()->andReturn($model);

    $api->setDi($di);
    $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($di['em']->getRepository(Invoice::class));
    $api->setService($serviceMock);

    $result = $api->issue($data);
    expect($result)->toBeBool()->toBeTrue();
});

test('issue and update-and-issue do not forward internal renewal scheduling flags', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
        'use_credits' => true,
        'defer_renewal_notification' => true,
        'issue_notification_not_before' => '2026-01-01 09:00:00',
    ];
    $expected = ['id' => 1, 'use_credits' => true];
    $updateData = $data + ['issue' => true];
    $expectedIssue = $expected + ['issue' => true];

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('issueInvoice')
        ->once()
        ->with(Mockery::type(Invoice::class), Mockery::on(fn (array $passed): bool => $passed === $expected))
        ->andReturn(true);
    $serviceMock->shouldReceive('updateInvoice')
        ->once()
        ->with(Mockery::type(Invoice::class), $updateData)
        ->andReturn(true);
    $serviceMock->shouldReceive('issueInvoice')
        ->once()
        ->with(Mockery::type(Invoice::class), Mockery::on(fn (array $passed): bool => $passed === $expectedIssue))
        ->andReturn(true);

    $model = createEntity(Invoice::class);
    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('find')->atLeast()->once()->andReturn($model);
    $api->setDi($di);
    $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($di['em']->getRepository(Invoice::class));
    $api->setService($serviceMock);

    expect($api->issue($data))->toBeTrue()
        ->and($api->update($updateData))->toBeTrue();
});

test('refunds an invoice', function (?float $expectedAmount): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
        'items' => [5 => 2],
    ];
    $options = [];
    if ($expectedAmount !== null) {
        $data['expected_amount'] = $expectedAmount;
        $options['expected_amount'] = $expectedAmount;
    }
    $newNegativeInvoiceId = 2;
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('refundInvoice')
        ->once()
        ->with(Mockery::type(Invoice::class), null, [5 => 2], $options)
        ->andReturn($newNegativeInvoiceId);
    $serviceMock->shouldReceive('isInvoiceTypeDeposit')
        ->once()
        ->andReturn(false);

    $model = createEntity(Invoice::class);

    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('find')->atLeast()->once()->andReturn($model);

    $api->setDi($di);
    $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($di['em']->getRepository(Invoice::class));
    $api->setService($serviceMock);

    $result = $api->refund($data);
    expect($result)->toBeInt()->toBe($newNegativeInvoiceId);
})->with([null, 3.0]);

test('refunds an invoice without a gateway refund when requested', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
        'gateway_refund' => false,
    ];
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('refundInvoice')
        ->once()
        ->with(Mockery::type(Invoice::class), null, null, ['gateway_refund' => false])
        ->andReturn(3);

    $model = createEntity(Invoice::class);

    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('find')->atLeast()->once()->andReturn($model);

    $api->setDi($di);
    $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($di['em']->getRepository(Invoice::class));
    $api->setService($serviceMock);

    expect($api->refund($data))->toBe(3);
});

test('issues a debit note', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
        'note' => 'Undercharge',
        'items' => [['title' => 'Correction', 'price' => 25, 'quantity' => 1]],
    ];
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('debitInvoice')
        ->once()
        ->with(Mockery::type(Invoice::class), [['title' => 'Correction', 'price' => 25, 'quantity' => 1]], 'Undercharge')
        ->andReturn(9);

    $model = createEntity(Invoice::class);

    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('find')->atLeast()->once()->andReturn($model);

    $api->setDi($di);
    $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($di['em']->getRepository(Invoice::class));
    $api->setService($serviceMock);

    expect($api->debit($data))->toBe(9);
});

test('rejects a debit note without lines', function (): void {
    $api = apiEndpoint(new Admin());
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldNotReceive('debitInvoice');

    $model = createEntity(Invoice::class);

    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('find')->atLeast()->once()->andReturn($model);

    $api->setDi($di);
    $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($di['em']->getRepository(Invoice::class));
    $api->setService($serviceMock);

    expect(fn () => $api->debit(['id' => 1]))->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Debit lines are missing');
});

test('attaches a product order to an invoice', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
        'product_id' => 7,
        'quantity' => 2,
        'config' => ['username' => 'client'],
    ];
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('attachOrderToInvoice')
        ->once()
        ->with(Mockery::type(Invoice::class), $data)
        ->andReturn(42);

    $model = createEntity(Invoice::class);

    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('find')->atLeast()->once()->andReturn($model);

    $api->setDi($di);
    $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($di['em']->getRepository(Invoice::class));
    $api->setService($serviceMock);

    expect($api->attach_order($data))->toBe(42);
});

test('reissues an invoice', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
        'reason' => 'Client asked to add hosting',
    ];
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('reissueInvoice')
        ->once()
        ->with(Mockery::type(Invoice::class), $data)
        ->andReturn(11);

    $model = createEntity(Invoice::class);

    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('find')->atLeast()->once()->andReturn($model);

    $api->setDi($di);
    $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($di['em']->getRepository(Invoice::class));
    $api->setService($serviceMock);

    expect($api->reissue($data))->toBe(11);
});

test('cancels an invoice', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
        'reason' => 'Duplicate invoice',
    ];
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('cancelInvoice')
        ->once()
        ->with(Mockery::type(Invoice::class), $data)
        ->andReturn(true);

    $model = createEntity(Invoice::class);

    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('find')->atLeast()->once()->andReturn($model);

    $api->setDi($di);
    $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($di['em']->getRepository(Invoice::class));
    $api->setService($serviceMock);

    expect($api->cancel($data))->toBeTrue();
});

test('updates an invoice', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
    ];

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('updateInvoice')
        ->atLeast()->once()
        ->andReturn(true);

    $model = createEntity(Invoice::class);

    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('find')->atLeast()->once()->andReturn($model);

    $api->setDi($di);
    $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($di['em']->getRepository(Invoice::class));
    $api->setService($serviceMock);

    $result = $api->update($data);
    expect($result)->toBeBool()->toBeTrue();
});

test('updates an invoice before issuing it', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
        'issue' => 1,
        'new_item' => [
            'title' => 'Hosting',
            'quantity' => 1,
            'price' => '10.00',
        ],
    ];
    $model = createEntity(Invoice::class);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('updateInvoice')
        ->once()
        ->ordered()
        ->with($model, $data)
        ->andReturn(true);
    $serviceMock->shouldReceive('issueInvoice')
        ->once()
        ->ordered()
        ->with($model, $data)
        ->andReturn(true);

    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('find')->once()->andReturn($model);

    $api->setDi($di);
    $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($di['em']->getRepository(Invoice::class));
    $api->setService($serviceMock);

    $result = $api->update($data);
    expect($result)->toBeTrue();
});

test('deletes an invoice item', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
    ];

    $invoiceItemService = Mockery::mock(Box\Mod\Invoice\ServiceInvoiceItem::class);
    $invoiceItemService->shouldReceive('remove')
        ->atLeast()->once()
        ->andReturn(true);

    $model = createEntity(InvoiceItem::class, ['id' => 1]);

    $invoiceItemRepo = Mockery::mock(InvoiceItemRepository::class);
    $invoiceItemRepo->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn($model);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($invoiceItemRepo);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['invoice:invoiceitem' => $invoiceItemService]));

    $api->setDi($di);

    $result = $api->item_delete($data);
    expect($result)->toBeBool()->toBeTrue();
});

test('deletes an invoice', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
    ];

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('deleteInvoiceByAdmin')
        ->atLeast()->once()
        ->andReturn(true);

    $model = createEntity(Invoice::class);

    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('find')->atLeast()->once()->andReturn($model);

    $api->setDi($di);
    $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($di['em']->getRepository(Invoice::class));
    $api->setService($serviceMock);

    $result = $api->delete($data);
    expect($result)->toBeBool()->toBeTrue();
});

test('creates renewal invoice', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
    ];
    $newInvoiceId = 3;
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('renewInvoice')
        ->atLeast()->once()
        ->andReturn($newInvoiceId);

    $orderRepoMock = Mockery::mock(OrderRepository::class);
    $orderRepoMock->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn(createEntity(Order::class, ['price' => 10]));

    $di = container();
    $di['em']->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);

    $api->setDi($di);
    $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($di['em']->getRepository(Invoice::class));
    $api->setService($serviceMock);

    $result = $api->renewal_invoice($data);
    expect($result)->toBeInt()->toBe($newInvoiceId);
});

test('creates renewal invoice for free order', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
    ];
    $newInvoiceId = 3;
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('renewInvoice')
        ->atLeast()->once()
        ->andReturn($newInvoiceId);

    $orderRepoMock = Mockery::mock(OrderRepository::class);
    $orderRepoMock->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn(createEntity(Order::class, ['id' => 1, 'price' => 0]));

    $di = container();
    $di['em']->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);

    $api->setDi($di);
    $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($di['em']->getRepository(Invoice::class));
    $api->setService($serviceMock);

    $result = $api->renewal_invoice($data);
    expect($result)->toBeInt()->toBe($newInvoiceId);
});

test('processes batch pay with credits', function (): void {
    $api = apiEndpoint(new Admin());
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('doBatchPayWithCredits')
        ->atLeast()->once()
        ->andReturn(true);

    $api->setService($serviceMock);

    $result = $api->batch_pay_with_credits([]);
    expect($result)->toBeBool()->toBeTrue();
});

test('pays invoice with credits', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
    ];

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('payInvoiceWithCredits')
        ->atLeast()->once()
        ->andReturn(true);

    $model = createEntity(Invoice::class);

    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('find')->atLeast()->once()->andReturn($model);

    $api->setDi($di);
    $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($di['em']->getRepository(Invoice::class));
    $api->setService($serviceMock);

    $result = $api->pay_with_credits($data);
    expect($result)->toBeBool()->toBeTrue();
});

test('generates batch invoices', function (): void {
    $api = apiEndpoint(new Admin());
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('generateInvoicesForExpiringOrders')
        ->atLeast()->once()
        ->andReturn(true);

    $api->setService($serviceMock);

    $result = $api->batch_generate();
    expect($result)->toBeBool()->toBeTrue();
});

test('activates paid invoices in batch', function (): void {
    $api = apiEndpoint(new Admin());
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('doBatchPaidInvoiceActivation')
        ->atLeast()->once()
        ->andReturn(true);

    $api->setService($serviceMock);

    $result = $api->batch_activate_paid();
    expect($result)->toBeBool()->toBeTrue();
});

test('sends reminders in batch', function (): void {
    $api = apiEndpoint(new Admin());
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('doBatchRemindersSend')
        ->atLeast()->once()
        ->andReturn(true);

    $api->setService($serviceMock);

    $result = $api->batch_send_reminders([]);
    expect($result)->toBeBool()->toBeTrue();
});

test('invokes due event in batch', function (): void {
    $api = apiEndpoint(new Admin());
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('doBatchInvokeDueEvent')
        ->atLeast()->once()
        ->andReturn(true);

    $api->setService($serviceMock);

    $result = $api->batch_invoke_due_event([]);
    expect($result)->toBeBool()->toBeTrue();
});

test('sends reminder for an invoice', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
    ];

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('sendInvoiceReminder')
        ->atLeast()->once()
        ->andReturn(true);

    $model = createEntity(Invoice::class);

    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('find')->atLeast()->once()->andReturn($model);

    $api->setDi($di);
    $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($di['em']->getRepository(Invoice::class));
    $api->setService($serviceMock);

    $result = $api->send_reminder($data);
    expect($result)->toBeBool()->toBeTrue();
});

test('gets invoice statuses', function (): void {
    $api = apiEndpoint(new Admin());
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('counter')
        ->atLeast()->once()
        ->andReturn([]);

    $api->setService($serviceMock);

    $result = $api->get_statuses([]);
    expect($result)->toBeArray();
});

test('processes all transactions', function (): void {
    $api = apiEndpoint(new Admin());
    $transactionService = Mockery::mock(ServiceTransaction::class);
    $transactionService->shouldReceive('processReceivedATransactions')
        ->atLeast()->once()
        ->andReturn(true);

    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['invoice:transaction' => $transactionService]));

    $api->setDi($di);
    $result = $api->transaction_process_all([]);
    expect($result)->toBeBool()->toBeTrue();
});

test('processes a transaction', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
    ];

    $steps = [];
    $transactionService = Mockery::mock(ServiceTransaction::class);
    $transactionService->shouldReceive('preProcessTransaction')
        ->atLeast()->once()
        ->andReturnUsing(function () use (&$steps): bool {
            $steps[] = 'process';

            return true;
        });

    $model = createEntity(Transaction::class, ['id' => 1]);
    $transactionRepo = Mockery::mock(TransactionRepository::class);
    $transactionRepo->shouldReceive('find')->atLeast()->once()->andReturn($model);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($transactionRepo);

    $dispatcher = new SymfonyEventDispatcher();
    $dispatcher->addListener(BeforeAdminTransactionProcessEvent::class, static function (BeforeAdminTransactionProcessEvent $event) use (&$steps): void {
        $steps[] = $event;
    });

    $di = container();
    $di['em'] = $em;
    $di['event_dispatcher'] = $dispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod_service'] = $di->protect(moduleService(['invoice:transaction' => $transactionService]));

    $api->setDi($di);

    $result = $api->transaction_process($data);
    expect($result)->toBeBool()->toBeTrue()
        ->and($steps)->toHaveCount(2)
        ->and($steps[0])->toBeInstanceOf(BeforeAdminTransactionProcessEvent::class)
        ->and($steps[0]->transactionId)->toBe(1)
        ->and($steps[1])->toBe('process');
});

test('processing a manual transaction directs the admin to approve', function (): void {
    $api = apiEndpoint(new Admin());

    $transactionService = Mockery::mock(ServiceTransaction::class);
    $transactionService->shouldNotReceive('preProcessTransaction');
    $transactionService->shouldReceive('manualApprovalException')
        ->once()
        ->andReturnUsing(fn (PayGateway $gateway): Payment_Exception => new Payment_Exception('Custom payments must be approved by an administrator.', [], 7002));

    $gateway = createEntity(PayGateway::class, ['id' => 1]);
    $gateway->setGateway('Custom');
    $model = createEntity(Transaction::class, ['id' => 1]);
    $model->setGateway($gateway);
    $model->setStatus(Transaction::STATUS_RECEIVED);

    $transactionRepo = Mockery::mock(TransactionRepository::class);
    $transactionRepo->shouldReceive('find')->atLeast()->once()->andReturn($model);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($transactionRepo);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['invoice:transaction' => $transactionService]));

    $api->setDi($di);

    expect(fn () => $api->transaction_process(['id' => 1]))
        ->toThrow(Payment_Exception::class, 'approved by an administrator');
});

test('processing an already processed manual transaction stays a success', function (): void {
    $api = apiEndpoint(new Admin());

    $transactionService = Mockery::mock(ServiceTransaction::class);
    $transactionService->shouldReceive('preProcessTransaction')
        ->once()
        ->andReturn(true);

    $gateway = createEntity(PayGateway::class, ['id' => 1]);
    $gateway->setGateway('Custom');
    $model = createEntity(Transaction::class, ['id' => 1]);
    $model->setGateway($gateway);
    $model->setStatus(Transaction::STATUS_PROCESSED);

    $transactionRepo = Mockery::mock(TransactionRepository::class);
    $transactionRepo->shouldReceive('find')->atLeast()->once()->andReturn($model);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($transactionRepo);

    $dispatcher = new SymfonyEventDispatcher();

    $di = container();
    $di['em'] = $em;
    $di['event_dispatcher'] = $dispatcher;
    $di['mod_service'] = $di->protect(moduleService(['invoice:transaction' => $transactionService]));

    $api->setDi($di);

    expect($api->transaction_process(['id' => 1]))->toBeTrue();
});

test('approving a transaction delegates to the service', function (): void {
    $api = apiEndpoint(new Admin());

    $steps = [];
    $transactionService = Mockery::mock(ServiceTransaction::class);
    $transactionService->shouldReceive('approveTransaction')
        ->once()
        ->andReturnUsing(function () use (&$steps): bool {
            $steps[] = 'approve';

            return true;
        });

    $model = createEntity(Transaction::class, ['id' => 1]);
    $transactionRepo = Mockery::mock(TransactionRepository::class);
    $transactionRepo->shouldReceive('find')->atLeast()->once()->andReturn($model);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($transactionRepo);

    $dispatcher = new SymfonyEventDispatcher();
    $dispatcher->addListener(BeforeAdminTransactionProcessEvent::class, static function (BeforeAdminTransactionProcessEvent $event) use (&$steps): void {
        $steps[] = $event;
    });

    $di = container();
    $di['em'] = $em;
    $di['event_dispatcher'] = $dispatcher;
    $di['mod_service'] = $di->protect(moduleService(['invoice:transaction' => $transactionService]));

    $api->setDi($di);

    $result = $api->transaction_approve(['id' => 1]);
    expect($result)->toBeBool()->toBeTrue()
        ->and($steps)->toHaveCount(2)
        ->and($steps[0])->toBeInstanceOf(BeforeAdminTransactionProcessEvent::class)
        ->and($steps[1])->toBe('approve');
});

test('updates a transaction', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
    ];

    $transactionService = Mockery::mock(ServiceTransaction::class);
    $transactionService->shouldReceive('update')
        ->atLeast()->once()
        ->andReturn(true);

    $model = createEntity(Transaction::class, ['id' => 1]);
    $transactionRepo = Mockery::mock(TransactionRepository::class);
    $transactionRepo->shouldReceive('find')->atLeast()->once()->andReturn($model);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($transactionRepo);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['invoice:transaction' => $transactionService]));

    $api->setDi($di);

    $result = $api->transaction_update($data);
    expect($result)->toBeBool()->toBeTrue();
});

test('creates a transaction', function (): void {
    $api = apiEndpoint(new Admin());
    $newTransactionId = 1;
    $transactionService = Mockery::mock(ServiceTransaction::class);
    $transactionService->shouldReceive('create')
        ->atLeast()->once()
        ->andReturn($newTransactionId);

    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['invoice:transaction' => $transactionService]));
    $api->setDi($di);

    $result = $api->transaction_create([]);
    expect($result)->toBeInt()->toBe($newTransactionId);
});

test('deletes a transaction', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
    ];

    $transactionService = Mockery::mock(ServiceTransaction::class);
    $transactionService->shouldReceive('delete')
        ->atLeast()->once()
        ->andReturn(true);

    $model = createEntity(Transaction::class, ['id' => 1]);
    $transactionRepo = Mockery::mock(TransactionRepository::class);
    $transactionRepo->shouldReceive('find')->atLeast()->once()->andReturn($model);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($transactionRepo);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['invoice:transaction' => $transactionService]));

    $api->setDi($di);

    $result = $api->transaction_delete($data);
    expect($result)->toBeBool()->toBeTrue();
});

test('gets a transaction', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
    ];

    $transactionService = Mockery::mock(ServiceTransaction::class);
    $transactionService->shouldReceive('toApiArray')
        ->atLeast()->once()
        ->andReturn([]);

    $model = createEntity(Transaction::class, ['id' => 1]);
    $transactionRepo = Mockery::mock(TransactionRepository::class);
    $transactionRepo->shouldReceive('find')->atLeast()->once()->andReturn($model);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(Transaction::class)->andReturn($transactionRepo);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['invoice:transaction' => $transactionService]));

    $api->setDi($di);

    $result = $api->transaction_get($data);
    expect($result)->toBeArray();
});

test('gets transaction list', function (): void {
    $api = apiEndpoint(new Admin());
    $transactionService = Mockery::mock(ServiceTransaction::class);
    $transactionService->shouldReceive('transactionResultToApiArray')
        ->once()
        ->with(Mockery::on(fn ($t): bool => $t instanceof Transaction), 'Stripe', 'Stripe')
        ->andReturn(['id' => 1, 'gateway' => 'Stripe']);

    $transactionRepo = Mockery::mock(TransactionRepository::class);
    $transactionRepo->shouldReceive('getSearchQueryBuilder')
        ->once()
        ->with([])
        ->andReturn(Mockery::mock(Doctrine\ORM\QueryBuilder::class));

    $paginatorMock = Mockery::mock(FOSSBilling\Core\Pagination\Service::class);
    $paginatorMock->shouldReceive('paginateMappedQuery')
        ->once()
        ->andReturnUsing(fn ($qb, $pagination, $mapper): array => ['list' => [$mapper([0 => createEntity(Transaction::class, ['id' => 1]), 'gateway' => 'Stripe', 'gateway_code' => 'Stripe'])]]);

    $di = container();
    $di['pager'] = $paginatorMock;
    $di['mod_service'] = $di->protect(moduleService(['invoice:transaction' => $transactionService]));

    $api->setDi($di);
    $transactionService->shouldReceive('getTransactionRepository')->andReturn($transactionRepo);

    $result = $api->transaction_get_list([]);
    expect($result['list'])->toBe([['id' => 1, 'gateway' => 'Stripe']]);
});

test('gets transaction statuses', function (): void {
    $api = apiEndpoint(new Admin());
    $transactionService = Mockery::mock(ServiceTransaction::class);
    $transactionService->shouldReceive('counter')
        ->atLeast()->once()
        ->andReturn([]);

    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['invoice:transaction' => $transactionService]));

    $api->setDi($di);

    $result = $api->transaction_get_statuses([]);
    expect($result)->toBeArray();
});

test('gets transaction status pairs', function (): void {
    $api = apiEndpoint(new Admin());
    $transactionService = Mockery::mock(ServiceTransaction::class);
    $transactionService->shouldReceive('getStatusPairs')
        ->atLeast()->once()
        ->andReturn([]);

    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['invoice:transaction' => $transactionService]));

    $api->setDi($di);

    $result = $api->transaction_get_statuses_pairs([]);
    expect($result)->toBeArray();
});

test('gets transaction statuses list', function (): void {
    $api = apiEndpoint(new Admin());
    $transactionService = Mockery::mock(ServiceTransaction::class);
    $transactionService->shouldReceive('getStatuses')
        ->atLeast()->once()
        ->andReturn([]);

    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['invoice:transaction' => $transactionService]));

    $api->setDi($di);

    $result = $api->transaction_statuses([]);
    expect($result)->toBeArray();
});

test('gets transaction gateway statuses', function (): void {
    $api = apiEndpoint(new Admin());
    $transactionService = Mockery::mock(ServiceTransaction::class);
    $transactionService->shouldReceive('getGatewayStatuses')
        ->atLeast()->once()
        ->andReturn([]);

    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['invoice:transaction' => $transactionService]));

    $api->setDi($di);

    $result = $api->transaction_gateway_statuses([]);
    expect($result)->toBeArray();
});

test('gets transaction types', function (): void {
    $api = apiEndpoint(new Admin());
    $transactionService = Mockery::mock(ServiceTransaction::class);
    $transactionService->shouldReceive('getTypes')
        ->atLeast()->once()
        ->andReturn([]);

    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['invoice:transaction' => $transactionService]));

    $api->setDi($di);

    $result = $api->transaction_types([]);
    expect($result)->toBeArray();
});

test('gets gateway list', function (): void {
    $api = apiEndpoint(new Admin());
    $gatewayEntity = createEntity(PayGateway::class, ['id' => 1, 'name' => 'Custom']);
    $qb = Mockery::mock(Doctrine\ORM\QueryBuilder::class);

    $gatewayRepo = Mockery::mock(PayGatewayRepository::class);
    $gatewayRepo->shouldReceive('getSearchQueryBuilder')
        ->once()
        ->with([])
        ->andReturn($qb);

    $gatewayService = Mockery::mock(ServicePayGateway::class);
    $gatewayService->shouldReceive('getPayGatewayRepository')->andReturn($gatewayRepo);
    $gatewayService->shouldReceive('toApiArray')
        ->andReturn(['id' => 1, 'code' => 'Custom']);

    $paginatorMock = Mockery::mock(FOSSBilling\Core\Pagination\Service::class);
    $paginatorMock->shouldReceive('paginateMappedQuery')
        ->once()
        ->with($qb, Mockery::any(), Mockery::any())
        ->andReturn(['list' => [['id' => 1, 'code' => 'Custom']], 'page' => 1, 'per_page' => 25, 'total' => 1, 'pages' => 1]);

    $di = container();
    $di['pager'] = $paginatorMock;
    $di['mod_service'] = $di->protect(moduleService(['invoice:paygateway' => $gatewayService]));

    $api->setDi($di);
    $result = $api->gateway_get_list([]);
    expect($result)->toBeArray();
});

test('gets gateway pairs', function (): void {
    $api = apiEndpoint(new Admin());
    $gatewayService = Mockery::mock(ServicePayGateway::class);
    $gatewayService->shouldReceive('getPairs')
        ->atLeast()->once()
        ->andReturn([]);

    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['invoice:paygateway' => $gatewayService]));
    $api->setDi($di);

    $result = $api->gateway_get_pairs([]);
    expect($result)->toBeArray();
});

test('gets available gateways', function (): void {
    $api = apiEndpoint(new Admin());
    $gatewayService = Mockery::mock(ServicePayGateway::class);
    $gatewayService->shouldReceive('getAvailable')
        ->atLeast()->once()
        ->andReturn([]);

    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['invoice:paygateway' => $gatewayService]));
    $api->setDi($di);

    $result = $api->gateway_get_available([]);
    expect($result)->toBeArray();
});

test('installs a gateway', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'code' => 'PP',
    ];

    $gatewayService = Mockery::mock(ServicePayGateway::class);
    $gatewayService->shouldReceive('install')
        ->atLeast()->once()
        ->andReturn(true);

    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['invoice:paygateway' => $gatewayService]));
    $api->setDi($di);

    $result = $api->gateway_install($data);
    expect($result)->toBeBool()->toBeTrue();
});

test('gets a gateway', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
    ];

    $gatewayService = Mockery::mock(ServicePayGateway::class);
    $gatewayService->shouldReceive('toApiArray')
        ->atLeast()->once()
        ->andReturn([]);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(PayGateway::class)->andReturn($gatewayRepo = Mockery::mock(PayGatewayRepository::class));
    $gatewayRepo->shouldReceive('find')->with(1)->andReturn(createEntity(PayGateway::class, ['id' => 1]));

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['invoice:paygateway' => $gatewayService]));

    $api->setDi($di);

    $result = $api->gateway_get($data);
    expect($result)->toBeArray();
});

test('copies a gateway', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
    ];
    $newGatewayId = 1;
    $gatewayService = Mockery::mock(ServicePayGateway::class);
    $gatewayService->shouldReceive('copy')
        ->atLeast()->once()
        ->andReturn($newGatewayId);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(PayGateway::class)->andReturn($gatewayRepo = Mockery::mock(PayGatewayRepository::class));
    $gatewayRepo->shouldReceive('find')->with(1)->andReturn(createEntity(PayGateway::class, ['id' => 1]));

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['invoice:paygateway' => $gatewayService]));

    $api->setDi($di);

    $result = $api->gateway_copy($data);
    expect($result)->toBeInt()->toBe($newGatewayId);
});

test('updates a gateway', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
    ];

    $gatewayService = Mockery::mock(ServicePayGateway::class);
    $gatewayService->shouldReceive('update')
        ->atLeast()->once()
        ->andReturn(true);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(PayGateway::class)->andReturn($gatewayRepo = Mockery::mock(PayGatewayRepository::class));
    $gatewayRepo->shouldReceive('find')->with(1)->andReturn(createEntity(PayGateway::class, ['id' => 1]));

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['invoice:paygateway' => $gatewayService]));

    $api->setDi($di);

    $result = $api->gateway_update($data);
    expect($result)->toBeBool()->toBeTrue();
});

test('uploads a gateway image from the multipart request', function (): void {
    $api = apiEndpoint(new Admin());
    $model = createEntity(PayGateway::class, ['id' => 1]);
    $file = Mockery::mock(Symfony\Component\HttpFoundation\File\UploadedFile::class);
    $service = Mockery::mock(ServicePayGateway::class);
    $service->shouldReceive('update')->once()->with($model, ['id' => 1, 'title' => 'Cards'], $file)->andReturn(true);
    $em = Mockery::mock(EntityManagerInterface::class);
    $repo = Mockery::mock(PayGatewayRepository::class);
    $em->shouldReceive('getRepository')->with(PayGateway::class)->andReturn($repo);
    $repo->shouldReceive('find')->with(1)->andReturn($model);
    $di = container();
    $di['em'] = $em;
    $di['request']->files->set('logo_file', $file);
    $di['mod_service'] = $di->protect(moduleService(['invoice:paygateway' => $service]));
    $api->setDi($di);

    expect($api->gateway_update(['id' => 1, 'title' => 'Cards']))->toBeTrue();
});

test('gateway image upload requires gateway management permission before processing the file', function (): void {
    $api = apiEndpoint(new Admin());
    $staff = Mockery::mock(Box\Mod\Staff\Service::class);
    $staff->shouldReceive('checkPermissionsAndThrowException')->once()->with('invoice', 'manage_gateways', Mockery::any(), Mockery::any())
        ->andThrow(new FOSSBilling\Core\Exception\BaseException('Denied'));
    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['staff' => $staff]));
    $api->setDi($di);

    expect(fn () => $api->gateway_update(['id' => 1]))->toThrow(FOSSBilling\Core\Exception\BaseException::class, 'Denied');
});

test('deletes a gateway', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
    ];

    $gatewayService = Mockery::mock(ServicePayGateway::class);
    $gatewayService->shouldReceive('delete')
        ->atLeast()->once()
        ->andReturn(true);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(PayGateway::class)->andReturn($gatewayRepo = Mockery::mock(PayGatewayRepository::class));
    $gatewayRepo->shouldReceive('find')->with(1)->andReturn(createEntity(PayGateway::class, ['id' => 1]));

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['invoice:paygateway' => $gatewayService]));

    $api->setDi($di);

    $result = $api->gateway_delete($data);
    expect($result)->toBeBool()->toBeTrue();
});

test('gets subscription list', function (): void {
    $api = apiEndpoint(new Admin());

    $subscriptionQueryBuilder = Mockery::mock(Doctrine\ORM\QueryBuilder::class);
    $subscriptionRepository = Mockery::mock(SubscriptionRepository::class);
    $subscriptionRepository->shouldReceive('getSearchQueryBuilder')
        ->atLeast()->once()
        ->andReturn($subscriptionQueryBuilder);

    $subscriptionService = Mockery::mock(ServiceSubscription::class);
    $subscriptionService->shouldReceive('getSubscriptionRepository')->andReturn($subscriptionRepository);
    $subscriptionService->shouldReceive('toApiArray')->andReturn([]);

    $paginatorMock = Mockery::mock(FOSSBilling\Core\Pagination\Service::class);
    $paginatorMock->shouldReceive('paginateMappedQuery')
        ->atLeast()->once()
        ->andReturn(['list' => [], 'total' => 0, 'pages' => 0, 'page' => 1, 'per_page' => 20]);

    $di = container();
    $di['pager'] = $paginatorMock;
    $di['mod_service'] = $di->protect(moduleService(['invoice:subscription' => $subscriptionService]));

    $api->setDi($di);
    $result = $api->subscription_get_list([]);
    expect($result)->toBeArray();
});

test('creates a subscription', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'client_id' => 1,
        'gateway_id' => 1,
        'currency' => 'EU',
    ];
    $newSubscriptionId = 1;
    $subscriptionService = Mockery::mock(ServiceSubscription::class);
    $subscriptionService->shouldReceive('create')
        ->atLeast()->once()
        ->andReturn($newSubscriptionId);

    $clientRepo = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
    $client = createEntity(Box\Mod\Client\Entity\Client::class, ['currency' => 'EU']);
    $clientRepo->shouldReceive('find')->atLeast()->once()->andReturn($client);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(PayGateway::class)->andReturn($gatewayRepo = Mockery::mock(PayGatewayRepository::class));
    $em->shouldReceive('getRepository')->with(Box\Mod\Client\Entity\Client::class)->andReturn($clientRepo);
    $gatewayRepo->shouldReceive('find')->with(1)->andReturn(createEntity(PayGateway::class, ['id' => 1]));

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['invoice:subscription' => $subscriptionService]));

    $api->setDi($di);

    $result = $api->subscription_create($data);
    expect($result)->toBeInt()->toBe($newSubscriptionId);
});

test('throws exception when creating subscription with currency mismatch', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'client_id' => 1,
        'gateway_id' => 1,
        'currency' => 'EU',
    ];

    $clientRepo = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
    $clientRepo->shouldReceive('find')->atLeast()->once()->andReturn(createEntity(Box\Mod\Client\Entity\Client::class));

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(PayGateway::class)->andReturn($gatewayRepo = Mockery::mock(PayGatewayRepository::class));
    $em->shouldReceive('getRepository')->with(Box\Mod\Client\Entity\Client::class)->andReturn($clientRepo);
    $gatewayRepo->shouldReceive('find')->with(1)->andReturn(createEntity(PayGateway::class, ['id' => 1]));

    $di = container();
    $di['em'] = $em;

    $api->setDi($di);

    expect(fn () => $api->subscription_create($data))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class, 'Client currency must match subscription currency. Check if clients currency is defined.');
});

test('creates a subscription with case-insensitive currency match', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'client_id' => 1,
        'gateway_id' => 1,
        'currency' => 'usd',
    ];
    $newSubscriptionId = 2;
    $subscriptionService = Mockery::mock(ServiceSubscription::class);
    $subscriptionService->shouldReceive('create')
        ->atLeast()->once()
        ->andReturn($newSubscriptionId);

    $clientRepo = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
    $client = createEntity(Box\Mod\Client\Entity\Client::class, ['currency' => 'USD']);
    $clientRepo->shouldReceive('find')->atLeast()->once()->andReturn($client);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(PayGateway::class)->andReturn($gatewayRepo = Mockery::mock(PayGatewayRepository::class));
    $em->shouldReceive('getRepository')->with(Box\Mod\Client\Entity\Client::class)->andReturn($clientRepo);
    $gatewayRepo->shouldReceive('find')->with(1)->andReturn(createEntity(PayGateway::class, ['id' => 1]));

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['invoice:subscription' => $subscriptionService]));

    $api->setDi($di);

    $result = $api->subscription_create($data);
    expect($result)->toBeInt()->toBe($newSubscriptionId);
});

test('updates a subscription', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
    ];

    $subscriptionService = Mockery::mock(ServiceSubscription::class);
    $subscriptionService->shouldReceive('update')
        ->atLeast()->once()
        ->andReturn(true);

    $model = createEntity(Subscription::class, ['id' => 1]);
    $subscriptionRepo = Mockery::mock(SubscriptionRepository::class);
    $subscriptionRepo->shouldReceive('find')->atLeast()->once()->andReturn($model);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(Subscription::class)->andReturn($subscriptionRepo);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['invoice:subscription' => $subscriptionService]));

    $api->setDi($di);

    $result = $api->subscription_update($data);
    expect($result)->toBeBool()->toBeTrue();
});

test('gets a subscription', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
    ];

    $subscriptionService = Mockery::mock(ServiceSubscription::class);
    $subscriptionService->shouldReceive('toApiArray')
        ->atLeast()->once()
        ->andReturn([]);

    $model = createEntity(Subscription::class, ['id' => 1]);
    $subscriptionRepo = Mockery::mock(SubscriptionRepository::class);
    $subscriptionRepo->shouldReceive('find')->atLeast()->once()->andReturn($model);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(Subscription::class)->andReturn($subscriptionRepo);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['invoice:subscription' => $subscriptionService]));

    $api->setDi($di);

    $result = $api->subscription_get($data);
    expect($result)->toBeArray();
});

test('deletes a subscription', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
    ];

    $subscriptionService = Mockery::mock(ServiceSubscription::class);
    $subscriptionService->shouldReceive('delete')
        ->atLeast()->once()
        ->andReturn(true);

    $model = createEntity(Subscription::class, ['id' => 1]);
    $subscriptionRepo = Mockery::mock(SubscriptionRepository::class);
    $subscriptionRepo->shouldReceive('find')->atLeast()->once()->andReturn($model);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(Subscription::class)->andReturn($subscriptionRepo);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['invoice:subscription' => $subscriptionService]));

    $api->setDi($di);

    $result = $api->subscription_delete($data);
    expect($result)->toBeBool()->toBeTrue();
});

test('deletes a tax', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
    ];

    $taxEntity = createEntity(Tax::class, ['id' => 1]);

    $taxRepo = Mockery::mock(TaxRepository::class);
    $taxRepo->shouldReceive('find')->with(1)->andReturn($taxEntity);

    $taxService = Mockery::mock(ServiceTax::class);
    $taxService->shouldReceive('getTaxRepository')->andReturn($taxRepo);
    $taxService->shouldReceive('delete')
        ->atLeast()->once()
        ->andReturn(true);

    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['invoice:tax' => $taxService]));

    $api->setDi($di);

    $result = $api->tax_delete($data);
    expect($result)->toBeBool()->toBeTrue();
});

test('creates a tax', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
    ];
    $newTaxId = 1;
    $taxService = Mockery::mock(ServiceTax::class);
    $taxService->shouldReceive('create')
        ->atLeast()->once()
        ->andReturn($newTaxId);

    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['invoice:tax' => $taxService]));

    $api->setDi($di);

    $result = $api->tax_create($data);
    expect($result)->toBeInt()->toBe($newTaxId);
});

test('gets tax list', function (): void {
    $api = apiEndpoint(new Admin());

    $qb = Mockery::mock(Doctrine\ORM\QueryBuilder::class);
    $taxRepo = Mockery::mock(TaxRepository::class);
    $taxRepo->shouldReceive('getSearchQueryBuilder')
        ->atLeast()->once()
        ->andReturn($qb);

    $taxService = Mockery::mock(ServiceTax::class);
    $taxService->shouldReceive('getTaxRepository')->andReturn($taxRepo);

    $paginatorMock = Mockery::mock(FOSSBilling\Core\Pagination\Service::class);
    $paginatorMock->shouldReceive('paginateDoctrineQuery')
        ->atLeast()->once()
        ->andReturn([]);

    $di = container();
    $di['pager'] = $paginatorMock;
    $di['mod_service'] = $di->protect(moduleService(['invoice:tax' => $taxService]));

    $api->setDi($di);

    $result = $api->tax_get_list([]);
    expect($result)->toBeArray();
});

test('does not expose a tax_setup_eu endpoint (removed with the EU VAT seeder)', function (): void {
    expect(method_exists(Admin::class, 'tax_setup_eu'))->toBeFalse();
});

test('deletes invoices in batch', function (): void {
    $api = apiEndpoint(new Admin());
    $activityMock = Mockery::mock(Admin::class)->makePartial();
    $activityMock->shouldReceive('delete')->atLeast()->once()->andReturn(true);

    $di = container();
    $activityMock->setDi($di);

    $result = $activityMock->batch_delete(['ids' => [1, 2, 3]]);
    expect($result)->toBeTrue();
});

test('deletes subscriptions in batch', function (): void {
    $api = apiEndpoint(new Admin());
    $activityMock = Mockery::mock(Admin::class)->makePartial();
    $activityMock->shouldReceive('subscription_delete')->atLeast()->once()->andReturn(true);

    $di = container();
    $activityMock->setDi($di);

    $result = $activityMock->batch_delete_subscription(['ids' => [1, 2, 3]]);
    expect($result)->toBeTrue();
});

test('deletes transactions in batch', function (): void {
    $api = apiEndpoint(new Admin());
    $activityMock = Mockery::mock(Admin::class)->makePartial();
    $activityMock->shouldReceive('transaction_delete')->atLeast()->once()->andReturn(true);

    $di = container();
    $activityMock->setDi($di);

    $result = $activityMock->batch_delete_transaction(['ids' => [1, 2, 3]]);
    expect($result)->toBeTrue();
});

test('deletes taxes in batch', function (): void {
    $api = apiEndpoint(new Admin());
    $activityMock = Mockery::mock(Admin::class)->makePartial();
    $activityMock->shouldReceive('tax_delete')->atLeast()->once()->andReturn(true);

    $di = container();
    $activityMock->setDi($di);

    $result = $activityMock->batch_delete_tax(['ids' => [1, 2, 3]]);
    expect($result)->toBeTrue();
});

test('batch delete aborts on the first failure instead of skipping it', function (): void {
    $api = apiEndpoint(new Admin());
    $activityMock = Mockery::mock(Admin::class)->makePartial();
    // Batch deletes are fail-fast by design: a deletion the operator is not
    // allowed to perform (or that fails validation) must surface instead of
    // being silently skipped while the rest of the batch proceeds.
    $activityMock->shouldReceive('delete')->once()->with(['id' => 1])->andReturn(true);
    $activityMock->shouldReceive('delete')->once()->with(['id' => 2])->andThrow(new FOSSBilling\Core\Exception\InformationException('Only unissued, unpaid invoices (drafts) can be deleted'));
    $activityMock->shouldNotReceive('delete')->with(['id' => 3]);

    $di = container();
    $activityMock->setDi($di);

    expect(fn () => $activityMock->batch_delete(['ids' => [1, 2, 3]]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Only unissued, unpaid invoices');
});

test('gets a tax', function (): void {
    $api = apiEndpoint(new Admin());

    $taxEntity = createEntity(Tax::class, ['id' => 1]);

    $taxRepo = Mockery::mock(TaxRepository::class);
    $taxRepo->shouldReceive('find')->with(1)->andReturn($taxEntity);

    $taxService = Mockery::mock(ServiceTax::class);
    $taxService->shouldReceive('getTaxRepository')->andReturn($taxRepo);
    $taxService->shouldReceive('toApiArray')
        ->atLeast()->once()
        ->andReturn([]);

    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['invoice:tax' => $taxService]));

    $api->setDi($di);
    $api->setService($taxService);
    $api->setIdentity(\Tests\Helpers\admin());

    $data['id'] = 1;
    $result = $api->tax_get($data);
    expect($result)->toBeArray();
});

test('updates a tax', function (): void {
    $api = apiEndpoint(new Admin());

    $taxEntity = createEntity(Tax::class, ['id' => 1]);

    $taxRepo = Mockery::mock(TaxRepository::class);
    $taxRepo->shouldReceive('find')->with(1)->andReturn($taxEntity);

    $taxService = Mockery::mock(ServiceTax::class);
    $taxService->shouldReceive('getTaxRepository')->andReturn($taxRepo);
    $taxService->shouldReceive('update')
        ->atLeast()->once()
        ->andReturn(true);

    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['invoice:tax' => $taxService]));

    $api->setDi($di);
    $api->setService($taxService);
    $api->setIdentity(\Tests\Helpers\admin());

    $data['id'] = 1;
    $result = $api->tax_update($data);
    expect($result)->toBeBool()->toBeTrue();
});

test('export_csv requires both view and export permissions', function (): void {
    $api = apiEndpoint(new Admin());

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('exportCSV')->never();

    $di = container();
    $staffServiceMock = $di['mod_service']('staff');
    $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')->byDefault()->andReturn(true);
    $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')
        ->once()
        ->with('invoice', 'view', null, Mockery::any())
        ->andThrow(new FOSSBilling\Core\Exception\InformationException('You need the "invoice.view" permission to perform this action', [], 403));

    $api->setDi($di);
    $api->setService($serviceMock);

    expect(fn () => $api->export_csv(['headers' => ['id']]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class);
});

test('export_csv delegates to service when permissions granted', function (): void {
    $api = apiEndpoint(new Admin());

    $response = new Symfony\Component\HttpFoundation\Response('id,total', 200, ['Content-Type' => 'text/csv']);
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('exportCSV')
        ->once()
        ->with(['id'])
        ->andReturn($response);

    $di = container();
    $staffServiceMock = $di['mod_service']('staff');
    $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')
        ->once()
        ->with('invoice', 'view', null, Mockery::any())
        ->andReturn(true)
        ->ordered();
    $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')
        ->once()
        ->with('invoice', 'export', null, Mockery::any())
        ->andReturn(true)
        ->ordered();

    $api->setDi($di);
    $api->setService($serviceMock);

    $result = $api->export_csv(['headers' => ['id']]);

    expect($result)->toBeInstanceOf(Symfony\Component\HttpFoundation\Response::class);
});

test('requires an invoice id on invoice endpoints', function ($method): void {
    $adminApi = apiEndpoint(new Admin());
    $dispatcher = new FOSSBilling\Core\Api\Dispatcher();

    expect(fn () => $dispatcher->validateRequiredParams($adminApi, $method, []))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Invoice ID is missing');
})->with([
    'get',
    'mark_as_paid',
    'issue',
    'refund',
    'update',
    'delete',
    'pay_with_credits',
    'send_reminder',
]);

test('adds a promo to an invoice', function (): void {
    $api = apiEndpoint(new Admin());

    $promo = createEntity(Box\Mod\Product\Entity\Promo::class, ['id' => 7]);
    $invoice = createEntity(Invoice::class, ['id' => 10]);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('promoAddToInvoice')->once()->with($invoice, $promo, null)->andReturn(25.0);
    $serviceMock->shouldReceive('getInvoiceRepository')->andReturn(
        (function () use ($invoice) {
            $repo = Mockery::mock(InvoiceRepository::class);
            $repo->shouldReceive('find')->once()->with(10)->andReturn($invoice);

            return $repo;
        })()
    );

    $productServiceMock = Mockery::mock(Box\Mod\Product\Service::class);
    $productServiceMock->shouldReceive('resolvePromoReference')->once()->with('ADMIN10', null)->andReturn($promo);

    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['product' => $productServiceMock]));

    $api->setDi($di);
    $api->setService($serviceMock);

    expect($api->promo_add(['id' => 10, 'promo_code' => 'ADMIN10']))->toEqual(25.0);
});

test('removes a promo from an invoice', function (): void {
    $api = apiEndpoint(new Admin());

    $promo = createEntity(Box\Mod\Product\Entity\Promo::class, ['id' => 7]);
    $invoice = createEntity(Invoice::class, ['id' => 10]);
    $order = createEntity(Order::class, ['id' => 20]);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('promoRemoveFromInvoice')->once()->with($invoice, $promo, $order)->andReturn(25.0);
    $serviceMock->shouldReceive('getInvoiceRepository')->andReturn(
        (function () use ($invoice) {
            $repo = Mockery::mock(InvoiceRepository::class);
            $repo->shouldReceive('find')->once()->with(10)->andReturn($invoice);

            return $repo;
        })()
    );

    $productServiceMock = Mockery::mock(Box\Mod\Product\Service::class);
    $productServiceMock->shouldReceive('resolvePromoReference')->once()->with(null, 7)->andReturn($promo);

    $orderRepo = Mockery::mock(OrderRepository::class);
    $orderRepo->shouldReceive('find')->once()->with(20)->andReturn($order);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepo);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['product' => $productServiceMock]));

    $api->setDi($di);
    $api->setService($serviceMock);

    expect($api->promo_remove(['id' => 10, 'promo_id' => 7, 'order_id' => 20]))->toEqual(25.0);
});

test('promo endpoints require a promo reference', function (): void {
    $api = apiEndpoint(new Admin());

    $invoice = createEntity(Invoice::class, ['id' => 10]);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('getInvoiceRepository')->andReturn(
        (function () use ($invoice) {
            $repo = Mockery::mock(InvoiceRepository::class);
            $repo->shouldReceive('find')->andReturn($invoice);

            return $repo;
        })()
    );

    $productServiceMock = Mockery::mock(Box\Mod\Product\Service::class);
    $productServiceMock->shouldReceive('resolvePromoReference')->andReturn(null);

    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['product' => $productServiceMock]));

    $api->setDi($di);
    $api->setService($serviceMock);

    expect(fn () => $api->promo_add(['id' => 10]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Promo code or promo ID was not passed');
    expect(fn () => $api->promo_remove(['id' => 10]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Promo code or promo ID was not passed');
});

test('refunding a deposit invoice as a gateway refund requires the balance permission', function (): void {
    $api = apiEndpoint(new Admin());
    $data = ['id' => 1];

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('isInvoiceTypeDeposit')
        ->once()
        ->andReturn(true);
    $serviceMock->shouldReceive('refundInvoice')->never();

    $model = createEntity(Invoice::class);

    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('find')->atLeast()->once()->andReturn($model);
    $di['mod_service'] = $di->protect(moduleService([
        'invoice' => $serviceMock,
    ]));
    $staffServiceMock = $di['mod_service']('staff');
    $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')
        ->byDefault()
        ->andReturn(true);
    $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')
        ->once()
        ->with('client', 'manage_balance', null, Mockery::any())
        ->andThrow(new FOSSBilling\Core\Exception\InformationException('You need the "client.manage_balance" permission to perform this action', [], 403));
    $api->setDi($di);
    $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($di['em']->getRepository(Invoice::class));
    $api->setService($serviceMock);

    expect(fn () => $api->refund($data))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'client.manage_balance');
});

test('ignores the gateway_returned flag from API callers', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
        'gateway_refund' => false,
        'gateway_returned' => true,
    ];
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('refundInvoice')
        ->once()
        ->with(Mockery::type(Invoice::class), null, null, ['gateway_refund' => false])
        ->andReturn(3);
    $serviceMock->shouldReceive('isInvoiceTypeDeposit')->never();

    $model = createEntity(Invoice::class);

    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('find')->atLeast()->once()->andReturn($model);

    $api->setDi($di);
    $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($di['em']->getRepository(Invoice::class));
    $api->setService($serviceMock);

    expect($api->refund($data))->toBe(3);
});

test('applies credit to an invoice', function (): void {
    $api = apiEndpoint(new Admin());
    $data = ['id' => 1, 'amount' => 25.5];

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('applyCredit')
        ->once()
        ->with(Mockery::type(Invoice::class), 25.5)
        ->andReturn(true);

    $model = createEntity(Invoice::class);

    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('find')->atLeast()->once()->andReturn($model);

    $api->setDi($di);
    $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($di['em']->getRepository(Invoice::class));
    $api->setService($serviceMock);

    expect($api->apply_credit($data))->toBeTrue();
});

test('removes credit from an invoice', function (): void {
    $api = apiEndpoint(new Admin());
    $data = ['id' => 1];

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('removeCredit')
        ->once()
        ->with(Mockery::type(Invoice::class))
        ->andReturn(true);

    $model = createEntity(Invoice::class);

    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('find')->atLeast()->once()->andReturn($model);

    $api->setDi($di);
    $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($di['em']->getRepository(Invoice::class));
    $api->setService($serviceMock);

    expect($api->remove_credit($data))->toBeTrue();
});

test('gets an invoice with the client free credit', function (): void {
    $api = apiEndpoint(new Admin());
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('toApiArray')
        ->once()
        ->andReturn(['id' => 1]);
    $serviceMock->shouldReceive('getInvoicePromoApplications')
        ->once()
        ->andReturn([]);
    $serviceMock->shouldReceive('getDebitingInvoiceIds')
        ->once()
        ->andReturn([]);
    $serviceMock->shouldReceive('getFreeCredit')
        ->once()
        ->with(7)
        ->andReturn(42.50);

    $model = createEntity(Invoice::class, ['client_id' => 7]);

    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('find')->once()->andReturn($model);

    $api->setDi($di);
    $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($di['em']->getRepository(Invoice::class));
    $api->setService($serviceMock);
    $api->setIdentity(\Tests\Helpers\admin());

    $result = $api->get(['id' => 1]);
    expect($result['client_credit'])->toBe(42.50);
});

test('refunds an invoice to account credit instead of the gateway', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
        'to_credit' => true,
    ];
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('refundInvoice')
        ->once()
        ->with(Mockery::type(Invoice::class), null, null, ['to_credit' => true, 'gateway_refund' => false])
        ->andReturn(3);
    $serviceMock->shouldReceive('isInvoiceTypeDeposit')
        ->once()
        ->andReturn(false);

    $model = createEntity(Invoice::class);

    $di = container();
    $di['em']->getRepository(Invoice::class)->shouldReceive('find')->atLeast()->once()->andReturn($model);

    $api->setDi($di);
    $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($di['em']->getRepository(Invoice::class));
    $api->setService($serviceMock);

    expect($api->refund($data))->toBeInt()->toBe(3);
});

test('domain renewal review requires permission to manage invoices', function (): void {
    $api = apiEndpoint(new Admin());
    $di = container();
    $staff = $di['mod_service']('staff');
    $staff->shouldReceive('checkPermissionsAndThrowException')
        ->once()->with('invoice', 'manage_invoices', null, Mockery::any())
        ->andThrow(new FOSSBilling\Core\Exception\InformationException('Permission denied'));
    $api->setDi($di);

    expect(fn () => $api->item_review_domain_renewal(['id' => 11, 'decision' => 'retry_zero']))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Permission denied');
});

test('paid renewal review requires permission to manage invoices', function (): void {
    $api = apiEndpoint(new Admin());
    $di = container();
    $di['mod_service']('staff')->shouldReceive('checkPermissionsAndThrowException')
        ->once()->with('invoice', 'manage_invoices', null, Mockery::any())
        ->andThrow(new FOSSBilling\Core\Exception\InformationException('Permission denied'));
    $api->setDi($di);
    expect(fn () => $api->item_review_paid_renewal(['id' => 11, 'decision' => 'retry']))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Permission denied');
});

test('receipt reconciliation requires permission to manage both invoices and client balances', function (): void {
    $api = apiEndpoint(new Admin());
    $di = container();
    $staff = $di['mod_service']('staff');
    $staff->shouldReceive('checkPermissionsAndThrowException')->once()->with('invoice', 'manage_invoices', null, Mockery::any())->andReturn(true);
    $staff->shouldReceive('checkPermissionsAndThrowException')->once()->with('client', 'manage_balance', null, Mockery::any())->andThrow(new FOSSBilling\Core\Exception\InformationException('Permission denied'));
    $api->setDi($di);
    expect(fn () => $api->transaction_reconcile_receipt(['receipt_id' => 1, 'transaction_id' => 2, 'provider_object_id' => 'pi_1']))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Permission denied');
});

test('charges saved cards in batch', function (): void {
    $api = apiEndpoint(new Admin());

    $savedCards = Mockery::mock(Box\Mod\Invoice\ServiceSavedCards::class);
    $savedCards->shouldReceive('runDue')->once();

    $di = $api->getDi();
    $di['mod_service'] = $di->protect(moduleService(['invoice:savedcards' => $savedCards]));
    $api->setDi($di);

    expect($api->batch_charge_saved_cards([]))->toBeTrue();
});

test('updates saved card charge settings', function (): void {
    $api = apiEndpoint(new Admin());

    $savedCards = Mockery::mock(Box\Mod\Invoice\ServiceSavedCards::class);
    $savedCards->shouldReceive('saveSettings')->once()->with(['card_days_before' => '3']);

    $di = $api->getDi();
    $di['mod_service'] = $di->protect(moduleService(['invoice:savedcards' => $savedCards]));
    $api->setDi($di);

    expect($api->card_settings_update(['card_days_before' => '3']))->toBeTrue();
});

describe('saved cards', function (): void {
    test('shows the invoice client saved method', function (): void {
        $api = apiEndpoint(new Admin());

        $invoice = createEntity(Invoice::class, ['id' => 21, 'client_id' => 7]);
        $serviceMock = Mockery::mock(Service::class);
        $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($invoiceRepo = Mockery::mock(InvoiceRepository::class));
        $invoiceRepo->shouldReceive('find')->once()->with(21)->andReturn($invoice);
        $api->setService($serviceMock);

        $savedCards = Mockery::mock(Box\Mod\Invoice\ServiceSavedCards::class);
        $savedCards->shouldReceive('card')->once()->with(7)->andReturn(['payment_method' => 'pm_1', 'card' => 'Visa •••• 4242', 'auto_pay_at' => '2026-01-05 10:00:00']);

        $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
        $connection->shouldReceive('quoteSingleIdentifier')->with('transaction')->andReturn('"transaction"');
        $connection->shouldReceive('fetchAssociative')->once()->andReturn(false);

        $di = $api->getDi();
        $di['em']->shouldReceive('getConnection')->andReturn($connection);
        $di['mod_service'] = $di->protect(moduleService(['invoice:savedcards' => $savedCards]));
        $api->setDi($di);

        expect($api->card_get(['id' => 21]))->toBe('Visa •••• 4242');
    });

    test('hides the saved method while a payment is still clearing', function (): void {
        $api = apiEndpoint(new Admin());

        $invoice = createEntity(Invoice::class, ['id' => 21, 'client_id' => 7]);
        $serviceMock = Mockery::mock(Service::class);
        $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($invoiceRepo = Mockery::mock(InvoiceRepository::class));
        $invoiceRepo->shouldReceive('find')->once()->with(21)->andReturn($invoice);
        $api->setService($serviceMock);

        $savedCards = Mockery::mock(Box\Mod\Invoice\ServiceSavedCards::class);
        $savedCards->shouldNotReceive('card');

        $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
        $connection->shouldReceive('quoteSingleIdentifier')->with('transaction')->andReturn('"transaction"');
        $connection->shouldReceive('fetchAssociative')->once()->andReturn(['amount' => '10.00', 'currency' => 'USD', 'created_at' => '2026-01-01 10:00:00']);

        $di = $api->getDi();
        $di['em']->shouldReceive('getConnection')->andReturn($connection);
        $di['mod_service'] = $di->protect(moduleService(['invoice:savedcards' => $savedCards]));
        $api->setDi($di);

        expect($api->card_get(['id' => 21]))->toBeNull();
    });

    test('charges the saved method for an invoice', function (string $adapterClass): void {
        $api = apiEndpoint(new Admin());

        $invoice = createEntity(Invoice::class, ['id' => 21, 'client_id' => 7]);
        $serviceMock = Mockery::mock(Service::class);
        $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($invoiceRepo = Mockery::mock(InvoiceRepository::class));
        $invoiceRepo->shouldReceive('find')->once()->with(21)->andReturn($invoice);
        $api->setService($serviceMock);

        $adapter = Mockery::mock($adapterClass);
        $savedCards = Mockery::mock(Box\Mod\Invoice\ServiceSavedCards::class);
        $savedCards->shouldReceive('method')->once()->with(7)->andReturn(['adapter' => $adapter, 'payment_method' => 'pm_1', 'card' => 'Visa •••• 4242', 'auto_pay_at' => 'x']);
        $savedCards->shouldReceive('charge')->once()->with($invoice, $adapter, true)->andReturn(['paid' => true, 'error' => null]);

        $di = $api->getDi();
        $di['mod_service'] = $di->protect(moduleService(['invoice:savedcards' => $savedCards]));
        $api->setDi($di);

        expect($api->card_charge(['id' => 21]))->toBeTrue();
    })->with([Payment_Adapter_Stripe::class, Payment_Adapter_PayPalAutoPay::class, Payment_Adapter_PayPalEmail::class]);

    test('refuses to charge without a saved method', function (): void {
        $api = apiEndpoint(new Admin());

        $invoice = createEntity(Invoice::class, ['id' => 21, 'client_id' => 7]);
        $serviceMock = Mockery::mock(Service::class);
        $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($invoiceRepo = Mockery::mock(InvoiceRepository::class));
        $invoiceRepo->shouldReceive('find')->once()->with(21)->andReturn($invoice);
        $api->setService($serviceMock);

        $savedCards = Mockery::mock(Box\Mod\Invoice\ServiceSavedCards::class);
        $savedCards->shouldReceive('method')->once()->with(7)->andReturn(null);
        $savedCards->shouldNotReceive('charge');

        $di = $api->getDi();
        $di['mod_service'] = $di->protect(moduleService(['invoice:savedcards' => $savedCards]));
        $api->setDi($di);

        expect(fn () => $api->card_charge(['id' => 21]))
            ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'no saved payment method');
    });

    test('refuses to charge when the charge fails', function (): void {
        $api = apiEndpoint(new Admin());

        $invoice = createEntity(Invoice::class, ['id' => 21, 'client_id' => 7]);
        $serviceMock = Mockery::mock(Service::class);
        $serviceMock->shouldReceive('getInvoiceRepository')->andReturn($invoiceRepo = Mockery::mock(InvoiceRepository::class));
        $invoiceRepo->shouldReceive('find')->once()->with(21)->andReturn($invoice);
        $api->setService($serviceMock);

        $adapter = Mockery::mock(Payment_Adapter_Stripe::class);
        $savedCards = Mockery::mock(Box\Mod\Invoice\ServiceSavedCards::class);
        $savedCards->shouldReceive('method')->once()->with(7)->andReturn(['adapter' => $adapter]);
        $savedCards->shouldReceive('charge')->once()->andReturn(['paid' => false, 'error' => 'The card was declined.']);

        $di = $api->getDi();
        $di['mod_service'] = $di->protect(moduleService(['invoice:savedcards' => $savedCards]));
        $api->setDi($di);

        expect(fn () => $api->card_charge(['id' => 21]))
            ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'declined');
    });

    test('finds saved cards at Stripe for clients without one', function (): void {
        $api = apiEndpoint(new Admin());

        $adapter = Mockery::mock(Payment_Adapter_Stripe::class);
        $adapter->shouldReceive('findCards')->once()->with(0, 25)->andReturn(['checked' => 25, 'found' => 3, 'next' => 40]);
        $savedCards = Mockery::mock(Box\Mod\Invoice\ServiceSavedCards::class);
        $savedCards->shouldReceive('stripe')->once()->andReturn($adapter);

        $di = $api->getDi();
        $di['mod_service'] = $di->protect(moduleService(['invoice:savedcards' => $savedCards]));
        $api->setDi($di);

        expect($api->card_find([]))->toBe(['checked' => 25, 'found' => 3, 'next' => 40]);
    });
});

describe('paypal balances', function (): void {
    test('returns the cached balances of enabled PayPal gateways', function (): void {
        $api = apiEndpoint(new Admin());

        $autopay = createEntity(PayGateway::class, ['id' => 5, 'gateway' => 'PayPalAutoPay', 'name' => 'PayPalAutoPay']);
        $stripe = createEntity(PayGateway::class, ['id' => 1, 'gateway' => 'Stripe', 'name' => 'Stripe']);

        $repo = Mockery::mock(PayGatewayRepository::class);
        $repo->shouldReceive('findEnabledOrderedByIdDesc')->once()->andReturn([$autopay, $stripe]);

        $adapter = Mockery::mock(Payment_Adapter_PayPalAutoPay::class);
        $adapter->shouldReceive('balances')->once()->andReturn([['currency' => 'USD', 'amount' => 10.0]]);
        $payGatewayService = Mockery::mock(ServicePayGateway::class);
        $payGatewayService->shouldReceive('getPaymentAdapter')->once()->with($autopay)->andReturn($adapter);

        $item = Mockery::mock(Psr\Cache\CacheItemInterface::class);
        $item->shouldReceive('isHit')->once()->andReturn(false);
        $item->shouldReceive('set')->once();
        $item->shouldReceive('expiresAfter')->once()->with(600);
        $item->shouldReceive('get')->andReturn(['balances' => [['currency' => 'USD', 'amount' => 10.0]], 'error' => null]);
        $cache = Mockery::mock(Psr\Cache\CacheItemPoolInterface::class);
        $cache->shouldReceive('getItem')->once()->with('fossbilling_paypal_balance_5_0')->andReturn($item);
        $cache->shouldReceive('save')->once()->with($item);

        $di = $api->getDi();
        $di['em']->shouldReceive('getRepository')->with(PayGateway::class)->andReturn($repo);
        $di['mod_service'] = $di->protect(moduleService(['invoice:paygateway' => $payGatewayService]));
        $di['cache'] = $cache;
        $api->setDi($di);

        expect($api->paypal_balances())->toBe([
            ['gateway' => 'PayPal Auto-Pay', 'test_mode' => false, 'balances' => [['currency' => 'USD', 'amount' => 10.0]], 'error' => null],
        ]);
    });

    test('a gateway that fails to answer reports the error', function (): void {
        $api = apiEndpoint(new Admin());

        $gateway = createEntity(PayGateway::class, ['id' => 5, 'gateway' => 'PayPalAutoPay', 'name' => 'Shop PayPal']);

        $repo = Mockery::mock(PayGatewayRepository::class);
        $repo->shouldReceive('findEnabledOrderedByIdDesc')->once()->andReturn([$gateway]);

        $adapter = Mockery::mock(Payment_Adapter_PayPalAutoPay::class);
        $adapter->shouldReceive('balances')->once()->andThrow(new FOSSBilling\Core\Exception\InformationException('nope'));
        $payGatewayService = Mockery::mock(ServicePayGateway::class);
        $payGatewayService->shouldReceive('getPaymentAdapter')->once()->with($gateway)->andReturn($adapter);

        $item = Mockery::mock(Psr\Cache\CacheItemInterface::class);
        $item->shouldReceive('isHit')->once()->andReturn(false);
        $item->shouldReceive('set')->once();
        $item->shouldReceive('expiresAfter')->once()->with(600);
        $item->shouldReceive('get')->andReturn(['balances' => [], 'error' => 'nope']);
        $cache = Mockery::mock(Psr\Cache\CacheItemPoolInterface::class);
        $cache->shouldReceive('getItem')->once()->andReturn($item);
        $cache->shouldReceive('save')->once();

        $di = $api->getDi();
        $di['em']->shouldReceive('getRepository')->with(PayGateway::class)->andReturn($repo);
        $di['mod_service'] = $di->protect(moduleService(['invoice:paygateway' => $payGatewayService]));
        $di['cache'] = $cache;
        $api->setDi($di);

        expect($api->paypal_balances())->toBe([
            ['gateway' => 'Shop PayPal', 'test_mode' => false, 'balances' => [], 'error' => 'nope'],
        ]);
    });
});

test('staff must explicitly verify the PayPal outcome before reconciliation', function (): void {
    $api = apiEndpoint(new Admin());
    $invoice = createEntity(Invoice::class, ['id' => 10]);
    $service = Mockery::mock(Service::class);
    $repo = Mockery::mock(InvoiceRepository::class);
    $repo->shouldReceive('find')->with(10)->andReturn($invoice);
    $service->shouldReceive('getInvoiceRepository')->andReturn($repo);
    $service->shouldNotReceive('dismissGatewayRefundAttempt');
    $api->setDi(container());
    $api->setService($service);

    expect(fn () => $api->refund_attempt_reconcile(['id' => 10, 'attempt_id' => str_repeat('a', 32), 'outcome' => 'not_refunded']))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Confirm that you checked PayPal');
});

test('staff can record a returned PayPal refund with its original selection', function (): void {
    $api = apiEndpoint(new Admin());
    $invoice = createEntity(Invoice::class, ['id' => 10]);
    $identity = Tests\Helpers\admin();
    $service = Mockery::mock(Service::class);
    $repo = Mockery::mock(InvoiceRepository::class);
    $repo->shouldReceive('find')->with(10)->andReturn($invoice);
    $service->shouldReceive('getInvoiceRepository')->andReturn($repo);
    $service->shouldReceive('isInvoiceTypeDeposit')->once()->with($invoice)->andReturnFalse();
    $service->shouldReceive('reconcileGatewayRefund')->once()->with($invoice, str_repeat('a', 32), 'REF-1', [5 => '2'], (int) $identity->getId())->andReturn(42);
    $api->setDi(container());
    $api->setService($service);
    $api->setIdentity($identity);

    expect($api->refund_attempt_reconcile(['id' => 10, 'attempt_id' => str_repeat('a', 32), 'outcome' => 'refunded', 'verified' => '1', 'selection' => 'partial', 'items' => [5 => '2'], 'refund_id' => 'REF-1']))->toBe(42);
});

test('PayPal reconciliation requires invoice management permission', function (): void {
    $api = apiEndpoint(new Admin());
    $service = Mockery::mock(Service::class);
    $service->shouldNotReceive('getInvoiceRepository');
    $staff = Mockery::mock();
    $staff->shouldReceive('checkPermissionsAndThrowException')->once()->with('invoice', 'manage_invoices', null, Mockery::any())
        ->andThrow(new FOSSBilling\Core\Exception\InformationException('Permission denied'));
    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['staff' => $staff]));
    $api->setDi($di);
    $api->setService($service);

    expect(fn () => $api->refund_attempt_reconcile(['id' => 10, 'attempt_id' => str_repeat('a', 32), 'outcome' => 'not_refunded', 'verified' => '1']))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Permission denied');
});

test('recording a returned deposit refund requires balance management permission', function (): void {
    $api = apiEndpoint(new Admin());
    $invoice = createEntity(Invoice::class, ['id' => 10]);
    $service = Mockery::mock(Service::class);
    $repo = Mockery::mock(InvoiceRepository::class);
    $repo->shouldReceive('find')->with(10)->andReturn($invoice);
    $service->shouldReceive('getInvoiceRepository')->andReturn($repo);
    $service->shouldReceive('isInvoiceTypeDeposit')->once()->andReturnTrue();
    $service->shouldNotReceive('reconcileGatewayRefund');
    $staff = Mockery::mock();
    $staff->shouldReceive('checkPermissionsAndThrowException')->with('invoice', 'manage_invoices', null, Mockery::any())->andReturnTrue();
    $staff->shouldReceive('checkPermissionsAndThrowException')->with('client', 'manage_balance', null, Mockery::any())
        ->andThrow(new FOSSBilling\Core\Exception\InformationException('Balance permission denied'));
    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['staff' => $staff]));
    $api->setDi($di);
    $api->setService($service);

    expect(fn () => $api->refund_attempt_reconcile(['id' => 10, 'attempt_id' => str_repeat('a', 32), 'outcome' => 'refunded', 'verified' => '1', 'selection' => 'full', 'refund_id' => 'REF-1']))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Balance permission denied');
});

test('staff can clear an attempt after confirming PayPal issued no refund', function (): void {
    $api = apiEndpoint(new Admin());
    $invoice = createEntity(Invoice::class, ['id' => 10]);
    $identity = Tests\Helpers\admin();
    $service = Mockery::mock(Service::class);
    $repo = Mockery::mock(InvoiceRepository::class);
    $repo->shouldReceive('find')->with(10)->andReturn($invoice);
    $service->shouldReceive('getInvoiceRepository')->andReturn($repo);
    $service->shouldReceive('dismissGatewayRefundAttempt')->once()->with($invoice, str_repeat('a', 32), (int) $identity->getId())->andReturnTrue();
    $api->setDi(container());
    $api->setService($service);
    $api->setIdentity($identity);

    expect($api->refund_attempt_reconcile(['id' => 10, 'attempt_id' => str_repeat('a', 32), 'outcome' => 'not_refunded', 'verified' => '1']))->toBeTrue();
});

test('releasing a stale transaction requires explicit reconciliation confirmation', function (): void {
    $api = apiEndpoint(new Admin());
    $service = Mockery::mock(ServiceTransaction::class);
    $service->shouldReceive('releaseStaleProcessing')->once()->with(10, $api->getIdentity()->getId(), str_repeat('a', 32))->andReturnTrue();
    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['invoice:transaction' => $service]));
    $api->setDi($di);
    expect(fn () => $api->transaction_release_stale(['id' => 10]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Confirm');
    expect(fn () => $api->transaction_release_stale(['id' => 10, 'confirmed' => '1']))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Reload');
    expect($api->transaction_release_stale(['id' => 10, 'confirmed' => '1', 'claim_token' => str_repeat('a', 32)]))->toBeTrue();
});

test('wallet reconciliation requires confirmation and binds to the reviewed claim', function (): void {
    $api = apiEndpoint(new Admin());
    $service = Mockery::mock(ServiceTransaction::class);
    $service->shouldReceive('reconcileWalletCredit')->once()->with(10, null, true, str_repeat('a', 32), $api->getIdentity()->getId(), 'Wallet checked')->andReturnTrue();
    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['invoice:transaction' => $service]));
    $api->setDi($di);
    expect(fn () => $api->transaction_reconcile_wallet(['id' => 10, 'note' => 'Wallet checked']))->toThrow(FOSSBilling\Core\Exception\InformationException::class);
    expect($api->transaction_reconcile_wallet(['id' => 10, 'note' => 'Wallet checked', 'confirmed' => '1', 'claim_token' => str_repeat('a', 32), 'no_credit' => '1']))->toBeTrue();
});
