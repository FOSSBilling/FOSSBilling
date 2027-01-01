<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

// cspell:words cancelrequest

use Box\Mod\Order\Api\Admin;
use Box\Mod\Order\Repository\OrderRepository;
use Box\Mod\Order\Service;

use function Tests\Helpers\container;
use function Tests\Helpers\createEntity;

test('gets an order', function (): void {
    $order = createEntity(Box\Mod\Order\Entity\Order::class);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn([]);

    $apiMock->setService($serviceMock);

    $data = ['id' => 1];
    $result = $apiMock->get($data);

    expect($result)->toBeArray();
});

test('gets the shared order list with the configured addon filter', function (): void {
    $api = apiEndpoint(new Admin());
    $service = Mockery::mock(Service::class);
    $service->expects('getPaginatedList')->with(['hide_addons' => 1], $api->getIdentity())->andReturn(['list' => []]);
    $module = Mockery::mock(FOSSBilling\Core\Module::class);
    $module->expects('getConfig')->andReturn(['show_addons' => 0]);

    $di = container();
    $di['mod'] = $di->protect(fn (): Mockery\MockInterface => $module);
    $api->setDi($di);
    $api->setService($service);

    expect($api->get_list([]))->toBe(['list' => []]);
});

test('creates an order', function (): void {
    $api = apiEndpoint(new Admin());

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('createOrder')->atLeast()->once()->andReturn(1);

    $productModel = new Box\Mod\Product\Entity\Product();
    $productServiceMock = Mockery::mock(Box\Mod\Product\Service::class);
    $productServiceMock->shouldReceive('findProductById')->once()->with(1)->andReturn($productModel);

    $clientEntity = new Box\Mod\Client\Entity\Client();

    $clientRepoMock = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
    $clientRepoMock->shouldReceive('find')->with(1)->once()->andReturn($clientEntity);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')
        ->with(Box\Mod\Client\Entity\Client::class)
        ->once()
        ->andReturn($clientRepoMock);

    $di = container();
    $di['em'] = $emMock;
    $di['mod_service'] = $di->protect(fn (string $name): Mockery\MockInterface => match (strtolower($name)) {
        'product' => $productServiceMock,
        default => Mockery::mock()->shouldIgnoreMissing(),
    });

    $api->setDi($di);
    $api->setService($serviceMock);

    $data = ['client_id' => 1, 'product_id' => 1];
    $result = $api->create($data);

    expect($result)->toBeInt();
    expect($result)->toBe(1);
});

test('rejects order create with mark invoice paid when invoice permission is missing', function (): void {
    $api = apiEndpoint(new Admin());

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('createOrder')->never();

    $staffServiceMock = Mockery::mock(Box\Mod\Staff\Service::class);
    $staffServiceMock->shouldReceive('hasPermission')->byDefault()->andReturn(true);
    $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')
        ->byDefault()
        ->andReturn(true);
    $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')
        ->once()
        ->with('invoice', null, null, Mockery::any())
        ->andThrow(new FOSSBilling\Core\Exception\InformationException('Denied', [], 403));

    $di = container();
    $di['mod_service'] = $di->protect(fn (string $name): Mockery\MockInterface => match (strtolower($name)) {
        'staff' => $staffServiceMock,
        default => Mockery::mock()->shouldIgnoreMissing(),
    });

    $api->setDi($di);
    $api->setService($serviceMock);

    expect(fn () => $api->create([
        'client_id' => 1,
        'product_id' => 1,
        'invoice_option' => 'issue-invoice',
        'mark_invoice_paid' => 1,
        'gateway_id' => 5,
    ]))->toThrow(FOSSBilling\Core\Exception\InformationException::class);
});

test('uses invoice service to validate mark paid request when permission granted', function (): void {
    $api = apiEndpoint(new Admin());

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('createOrder')
        ->once()
        ->with(
            Mockery::type(Box\Mod\Client\Entity\Client::class),
            Mockery::type(Box\Mod\Product\Entity\Product::class),
            Mockery::on(fn (array $data): bool => $data['gateway_id'] === 5
                && $data['invoice_option'] === 'issue-invoice'
                && $data['mark_invoice_paid'] === true)
        )
        ->andReturn(55);

    $staffServiceMock = Mockery::mock(Box\Mod\Staff\Service::class);
    $staffServiceMock->shouldReceive('hasPermission')->byDefault()->andReturn(true);
    $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')
        ->byDefault()
        ->andReturn(true);
    $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')
        ->once()
        ->with('invoice', null, null, Mockery::any());

    $payGateway = new Box\Mod\Invoice\Entity\PayGateway();

    $invoiceServiceMock = Mockery::mock(Box\Mod\Invoice\Service::class);
    $invoiceServiceMock->shouldReceive('validateAdminMarkAsPaidRequest')
        ->once()
        ->with(Mockery::on(fn (array $data): bool => $data['gateway_id'] === 5
            && $data['invoice_option'] === 'issue-invoice'
            && $data['mark_invoice_paid'] === true))
        ->andReturn($payGateway);

    $productModel = new Box\Mod\Product\Entity\Product();

    $productServiceMock = Mockery::mock(Box\Mod\Product\Service::class);
    $productServiceMock->shouldReceive('findProductById')->once()->with(1)->andReturn($productModel);

    $clientEntity = new Box\Mod\Client\Entity\Client();

    $clientRepoMock = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
    $clientRepoMock->shouldReceive('find')->with(1)->once()->andReturn($clientEntity);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')
        ->with(Box\Mod\Client\Entity\Client::class)
        ->once()
        ->andReturn($clientRepoMock);

    $di = container();
    $di['em'] = $emMock;
    $di['mod_service'] = $di->protect(fn (string $name): Mockery\MockInterface => match (strtolower($name)) {
        'staff' => $staffServiceMock,
        'invoice' => $invoiceServiceMock,
        'product' => $productServiceMock,
        default => Mockery::mock()->shouldIgnoreMissing(),
    });

    $api->setDi($di);
    $api->setService($serviceMock);

    $result = $api->create([
        'client_id' => 1,
        'product_id' => 1,
        'invoice_option' => 'issue-invoice',
        'mark_invoice_paid' => 1,
        'gateway_id' => 5,
    ]);

    expect($result)->toBe(55);
});

test('rejects invalid invoice payment payload before order creation', function (): void {
    $api = apiEndpoint(new Admin());

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('createOrder')->never();

    $staffServiceMock = Mockery::mock(Box\Mod\Staff\Service::class);
    $staffServiceMock->shouldReceive('hasPermission')->byDefault()->andReturn(true);
    $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')
        ->byDefault()
        ->andReturn(true);
    $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')
        ->once()
        ->with('invoice', null, null, Mockery::any());

    $invoiceServiceMock = Mockery::mock(Box\Mod\Invoice\Service::class);
    $invoiceServiceMock->shouldReceive('validateAdminMarkAsPaidRequest')
        ->once()
        ->andThrow(new FOSSBilling\Core\Exception\InformationException('Transaction ID is required when using the Custom payment gateway.'));

    $di = container();
    $di['mod_service'] = $di->protect(fn (string $name): Mockery\MockInterface => match (strtolower($name)) {
        'staff' => $staffServiceMock,
        'invoice' => $invoiceServiceMock,
        default => Mockery::mock()->shouldIgnoreMissing(),
    });

    $api->setDi($di);
    $api->setService($serviceMock);

    expect(fn () => $api->create([
        'client_id' => 1,
        'product_id' => 1,
        'invoice_option' => 'issue-invoice',
        'mark_invoice_paid' => 1,
        'gateway_id' => 5,
    ]))->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Transaction ID is required when using the Custom payment gateway.');
});

test('updates an order', function (): void {
    $order = createEntity(Box\Mod\Order\Entity\Order::class);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('updateOrder')->atLeast()->once()->andReturn(true);

    $apiMock->setService($serviceMock);

    $data = ['client_id' => 1, 'product_id' => 1];
    $result = $apiMock->update($data);

    expect($result)->toBeTrue();
});

test('activates an order', function (): void {
    $order = createEntity(Box\Mod\Order\Entity\Order::class);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('activateOrder')->atLeast()->once()->andReturn(true);

    $apiMock->setService($serviceMock);

    $data = ['client_id' => 1, 'product_id' => 1];
    $result = $apiMock->activate($data);

    expect($result)->toBeTrue();
});

test('renews an order', function (): void {
    $order = createEntity(Box\Mod\Order\Entity\Order::class);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('renewOrder')->atLeast()->once()->andReturn(true);

    $apiMock->setService($serviceMock);

    $data = [];
    $result = $apiMock->renew($data);

    expect($result)->toBeTrue();
});

test('renewing a pending setup order delegates to activate', function (): void {
    $order = createEntity(Box\Mod\Order\Entity\Order::class, ['status' => Box\Mod\Order\Entity\Order::STATUS_PENDING_SETUP]);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);
    $apiMock->shouldReceive('activate')->atLeast()->once()->andReturn(true);

    $data = [];
    $result = $apiMock->renew($data);

    expect($result)->toBeTrue();
});

test('suspends an order', function (): void {
    $order = createEntity(Box\Mod\Order\Entity\Order::class);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('suspendFromOrder')->atLeast()->once()->andReturn(true);

    $di = container();
    $apiMock->setDi($di);
    $apiMock->setService($serviceMock);

    $data = [];
    $result = $apiMock->suspend($data);

    expect($result)->toBeTrue();
});

test('unsuspends a suspended order', function (): void {
    $order = createEntity(Box\Mod\Order\Entity\Order::class, ['status' => Box\Mod\Order\Entity\Order::STATUS_SUSPENDED]);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('unsuspendFromOrder')->atLeast()->once()->andReturn(true);

    $apiMock->setService($serviceMock);

    $data = [];
    $result = $apiMock->unsuspend($data);

    expect($result)->toBeTrue();
});

test('throws exception when unsuspending non-suspended order', function (): void {
    $order = createEntity(Box\Mod\Order\Entity\Order::class, ['status' => Box\Mod\Order\Entity\Order::STATUS_ACTIVE]);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('unsuspendFromOrder')->never()->andReturn(true);

    $apiMock->setService($serviceMock);

    $data = [];

    expect(fn () => $apiMock->unsuspend($data))->toThrow(FOSSBilling\Core\Exception\BaseException::class);
});

test('cancels an order', function (): void {
    $order = createEntity(Box\Mod\Order\Entity\Order::class);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('scheduleCancellationFromOrder')
        ->once()
        ->with($order, 'Customer request')
        ->andReturn(true);

    $di = container();
    $apiMock->setDi($di);
    $apiMock->setService($serviceMock);

    $data = ['reason' => 'Customer request', 'cancel_at_period_end' => '1'];
    $result = $apiMock->cancel($data);

    expect($result)->toBeTrue();
});

test('cancels an order immediately when cancellation timing is omitted', function (): void {
    $order = createEntity(Box\Mod\Order\Entity\Order::class);

    $api = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $api->shouldAllowMockingProtectedMethods();
    $api->shouldReceive('_getOrder')->once()->andReturn($order);

    $service = Mockery::mock(Service::class);
    $service->shouldReceive('cancelFromOrder')
        ->once()
        ->with($order, 'Customer request', false)
        ->andReturn(true);

    $api->setService($service);

    expect($api->cancel(['reason' => 'Customer request']))->toBeTrue();
});

test('checks whether an order supports cancellation at period end', function (): void {
    $order = createEntity(Box\Mod\Order\Entity\Order::class);

    $api = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $api->shouldAllowMockingProtectedMethods();
    $api->shouldReceive('_getOrder')->once()->andReturn($order);

    $subscriptionService = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
    $subscriptionService->shouldReceive('canCancelAtPeriodEndForOrder')->once()->with($order)->andReturn(true);

    $staffService = Mockery::mock(Box\Mod\Staff\Service::class);
    $staffService->shouldReceive('checkPermissionsAndThrowException')->once()->andReturn(true);

    $di = container();
    $di['mod_service'] = $di->protect(fn (string $module) => strtolower($module) === 'staff' ? $staffService : $subscriptionService);
    $api->setDi($di);
    $api->setService(Mockery::mock(Service::class));

    expect($api->can_cancel_at_period_end(['id' => 1]))->toBeTrue();
});

test('uncancels a canceled order', function (): void {
    $order = createEntity(Box\Mod\Order\Entity\Order::class, ['status' => Box\Mod\Order\Entity\Order::STATUS_CANCELED]);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('uncancelFromOrder')->atLeast()->once()->andReturn(true);

    $apiMock->setService($serviceMock);

    $data = [];
    $result = $apiMock->uncancel($data);

    expect($result)->toBeTrue();
});

test('throws exception when uncanceling non-canceled order', function (): void {
    $order = createEntity(Box\Mod\Order\Entity\Order::class, ['status' => Box\Mod\Order\Entity\Order::STATUS_ACTIVE]);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('uncancelFromOrder')->never()->andReturn(true);

    $apiMock->setService($serviceMock);

    $data = [];

    expect(fn () => $apiMock->uncancel($data))->toThrow(FOSSBilling\Core\Exception\BaseException::class);
});

test('deletes an order', function (): void {
    $order = createEntity(Box\Mod\Order\Entity\Order::class);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('deleteFromOrder')->atLeast()->once()->andReturn(true);

    $apiMock->setService($serviceMock);

    $data = [];
    $result = $apiMock->delete($data);

    expect($result)->toBeTrue();
});

test('deletes an order with addons', function (): void {
    $order = createEntity(Box\Mod\Order\Entity\Order::class);

    $addon = createEntity(Box\Mod\Order\Entity\Order::class);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('deleteFromOrderSet')->once()->with([$addon, $order], false, $apiMock->getIdentity())->andReturn(true);
    $serviceMock->shouldReceive('getOrderAddonsList')->atLeast()->once()->andReturn([$addon]);

    $apiMock->setService($serviceMock);

    $data = ['delete_addons' => true];
    $result = $apiMock->delete($data);

    expect($result)->toBeTrue();
});

test('batch suspends expired orders', function (): void {
    $api = apiEndpoint(new Admin());

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('batchSuspendExpired')->atLeast()->once()->andReturn(true);

    $api->setService($serviceMock);

    $data = [];
    $result = $api->batch_suspend_expired($data);

    expect($result)->toBeTrue();
});

test('batch sends suspension warnings', function (): void {
    $api = apiEndpoint(new Admin());

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('batchSendSuspensionWarnings')->once()->andReturn(true);
    $api->setService($serviceMock);

    expect($api->batch_send_suspension_warnings([]))->toBeTrue();
});

test('batch cancels suspended orders', function (): void {
    $api = apiEndpoint(new Admin());

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('batchCancelSuspended')->atLeast()->once()->andReturn(true);

    $api->setService($serviceMock);

    $data = [];
    $result = $api->batch_cancel_suspended($data);

    expect($result)->toBeTrue();
});

test('batch cancels unpaid orders', function (): void {
    $api = apiEndpoint(new Admin());

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('batchCancelUnpaid')->atLeast()->once()->andReturn(true);

    $api->setService($serviceMock);

    $data = [];
    $result = $api->batch_cancel_unpaid($data);

    expect($result)->toBeTrue();
});

test('updates order config', function (): void {
    $order = createEntity(Box\Mod\Order\Entity\Order::class);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('updateOrderConfig')->atLeast()->once()->andReturn(true);

    $apiMock->setService($serviceMock);

    $data = ['config' => []];
    $result = $apiMock->update_config($data);

    expect($result)->toBeTrue();
});

test('throws exception when config is not set', function (): void {
    $order = createEntity(Box\Mod\Order\Entity\Order::class);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('updateOrderConfig')->never()->andReturn(true);

    $apiMock->setService($serviceMock);

    $data = [];

    expect(fn () => $apiMock->update_config($data))->toThrow(FOSSBilling\Core\Exception\BaseException::class);
});

test('gets order service', function (): void {
    $order = createEntity(Box\Mod\Order\Entity\Order::class);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('getOrderServiceData')->atLeast()->once()->andReturn([]);

    $admin = \Tests\Helpers\admin(['id' => 1]);

    $apiMock->setService($serviceMock);
    $apiMock->setIdentity($admin);

    $data = ['id' => 1];
    $result = $apiMock->service($data);

    expect($result)->toBeArray();
});

test('gets order status history', function (): void {
    $order = createEntity(Box\Mod\Order\Entity\Order::class);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('getOrderStatusSearchQuery')->atLeast()->once()->andReturn(['query', []]);

    $paginatorMock = Mockery::mock(FOSSBilling\Core\Pagination\Service::class);
    $paginatorMock->shouldReceive('getPaginatedResultSet')->atLeast()->once()->andReturn(['list' => [['created_at' => '2026-07-19 10:00:00.123456']]]);

    $di = container();
    $di['pager'] = $paginatorMock;

    $apiMock->setDi($di);
    $apiMock->setService($serviceMock);

    $result = $apiMock->status_history_get_list([]);

    expect($result['list'])->toBe([['created_at' => '2026-07-19 10:00:00']]);
});

test('adds order status history', function (): void {
    $order = createEntity(Box\Mod\Order\Entity\Order::class);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('orderStatusAdd')->atLeast()->once()->andReturn(true);

    $di = container();
    $apiMock->setDi($di);
    $apiMock->setService($serviceMock);

    $data = ['status' => Box\Mod\Order\Entity\Order::STATUS_ACTIVE];
    $result = $apiMock->status_history_add($data);

    expect($result)->toBeTrue();
});

test('deletes order status history', function (): void {
    $api = apiEndpoint(new Admin());

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('orderStatusRm')->atLeast()->once()->andReturn(true);

    $di = container();
    $api->setDi($di);
    $api->setService($serviceMock);

    $data = ['id' => 1];
    $result = $api->status_history_delete($data);

    expect($result)->toBeTrue();
});

test('gets statuses', function (): void {
    $api = apiEndpoint(new Admin());

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('counter')->atLeast()->once()->andReturn([]);

    $api->setService($serviceMock);

    $result = $api->get_statuses();

    expect($result)->toBeArray();
});

test('gets invoice options', function (): void {
    $api = apiEndpoint(new Admin());
    $result = $api->get_invoice_options([]);

    expect($result)->toBeArray();
});

test('gets status pairs', function (): void {
    $api = apiEndpoint(new Admin());
    $result = $api->get_status_pairs([]);

    expect($result)->toBeArray();
});

test('gets addons for an order', function (): void {
    $order = createEntity(Box\Mod\Order\Entity\Order::class);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->atLeast()->once()->andReturn($order);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('getOrderAddonsList')->atLeast()->once()->andReturn([createEntity(Box\Mod\Order\Entity\Order::class)]);
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn([]);

    $apiMock->setService($serviceMock);

    $data = ['status' => Box\Mod\Order\Entity\Order::STATUS_ACTIVE];
    $result = $apiMock->addons($data);

    expect($result)->toBeArray();
    expect($result[0])->toBeArray();
});

test('gets an order via getOrder', function (): void {
    $order = createEntity(Box\Mod\Order\Entity\Order::class, ['id' => 1]);
    $orderRepository = Mockery::mock(OrderRepository::class);
    $orderRepository->shouldReceive('find')->once()->with(1)->andReturn($order);

    $api = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $api->shouldAllowMockingProtectedMethods();
    $api->shouldReceive('getOrderRepository')->once()->andReturn($orderRepository);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn([]);

    $api->setService($serviceMock);

    $data = ['id' => 1];
    $api->get($data);
});

test('batch deletes orders', function (): void {
    $api = apiEndpoint(new Admin());

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('delete')->atLeast()->once()->andReturn(true);

    $di = container();
    $apiMock->setDi($di);

    $result = $apiMock->batch_delete(['ids' => [1, 2, 3]]);

    expect($result)->toBeTrue();
});

test('batch delete resolves later targets through the manager replaced by an earlier deletion', function (): void {
    $first = createEntity(Box\Mod\Order\Entity\Order::class, ['id' => 1]);
    $second = createEntity(Box\Mod\Order\Entity\Order::class, ['id' => 2]);

    $firstRepository = Mockery::mock(OrderRepository::class);
    $firstRepository->shouldReceive('find')->once()->with(1)->andReturn($first);
    $firstEm = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $firstEm->shouldReceive('getRepository')->with(Box\Mod\Order\Entity\Order::class)->andReturn($firstRepository);

    $secondRepository = Mockery::mock(OrderRepository::class);
    $secondRepository->shouldReceive('find')->once()->with(2)->andReturn($second);
    $secondEm = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $secondEm->shouldReceive('getRepository')->with(Box\Mod\Order\Entity\Order::class)->andReturn($secondRepository);

    $api = apiEndpoint(new Admin());
    $di = $api->getDi();
    $di['em'] = $firstEm;

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('deleteFromOrder')
        ->twice()
        ->andReturnUsing(function () use ($di, $secondEm): bool {
            $di['em'] = $secondEm;

            return true;
        });
    $api->setService($serviceMock);

    expect($api->batch_delete(['ids' => [1, 2]]))->toBeTrue();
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
        ->with('order', 'view', null, Mockery::any())
        ->andThrow(new FOSSBilling\Core\Exception\InformationException('You need the "order.view" permission to perform this action', [], 403));

    $api->setDi($di);
    $api->setService($serviceMock);

    expect(fn () => $api->export_csv(['headers' => ['id']]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class);
});

test('export_csv delegates to service when permissions granted', function (): void {
    $api = apiEndpoint(new Admin());

    $response = new Symfony\Component\HttpFoundation\Response('id,status', 200, ['Content-Type' => 'text/csv']);
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('exportCSV')
        ->once()
        ->with(['id'])
        ->andReturn($response);

    $di = container();
    $staffServiceMock = $di['mod_service']('staff');
    $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')
        ->once()
        ->with('order', 'view', null, Mockery::any())
        ->andReturn(true)
        ->ordered();
    $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')
        ->once()
        ->with('order', 'export', null, Mockery::any())
        ->andReturn(true)
        ->ordered();

    $api->setDi($di);
    $api->setService($serviceMock);

    $result = $api->export_csv(['headers' => ['id']]);

    expect($result)->toBeInstanceOf(Symfony\Component\HttpFoundation\Response::class);
});

test('rejects order create with promo when product promo permission is missing', function (): void {
    $api = apiEndpoint(new Admin());

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('createOrder')->never();

    $staffServiceMock = Mockery::mock(Box\Mod\Staff\Service::class);
    $staffServiceMock->shouldReceive('hasPermission')->byDefault()->andReturn(true);
    $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')
        ->byDefault()
        ->andReturn(true);
    $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')
        ->once()
        ->with('product', 'manage_promos', null, Mockery::any())
        ->andThrow(new FOSSBilling\Core\Exception\InformationException('Denied', [], 403));

    $di = container();
    $di['mod_service'] = $di->protect(fn (string $name): Mockery\MockInterface => match (strtolower($name)) {
        'staff' => $staffServiceMock,
        default => Mockery::mock()->shouldIgnoreMissing(),
    });

    $api->setDi($di);
    $api->setService($serviceMock);

    expect(fn () => $api->create([
        'client_id' => 1,
        'product_id' => 1,
        'promo_code' => 'ADMIN10',
    ]))->toThrow(FOSSBilling\Core\Exception\InformationException::class);
});

test('batch processes cancellation requests', function (): void {
    $api = apiEndpoint(new Admin());

    $cancelService = Mockery::mock(Box\Mod\Order\ServiceCancelRequest::class);
    $cancelService->shouldReceive('runAutoProcess')->once()->andReturn(true);

    $di = container();
    $di['mod_service'] = $di->protect(Tests\Helpers\moduleService(['order:cancelrequest' => $cancelService]));
    $api->setDi($di);

    expect($api->batch_process_cancel_requests([]))->toBeTrue();
});

test('lists waiting cancellation requests', function (): void {
    $api = apiEndpoint(new Admin());

    $cancelService = Mockery::mock(Box\Mod\Order\ServiceCancelRequest::class);
    $cancelService->shouldReceive('pendingList')->once()->andReturn([['id' => 1]]);

    $di = container();
    $di['mod_service'] = $di->protect(Tests\Helpers\moduleService(['order:cancelrequest' => $cancelService]));
    $api->setDi($di);

    expect($api->cancel_request_list([]))->toBe([['id' => 1]]);
});

test('gets a waiting cancellation request', function (): void {
    $order = createEntity(Box\Mod\Order\Entity\Order::class);
    $request = createEntity(Box\Mod\Order\Entity\ClientOrderCancelRequest::class, ['id' => 3]);

    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());
    $apiMock->shouldAllowMockingProtectedMethods();
    $apiMock->shouldReceive('_getOrder')->once()->andReturn($order);

    $cancelService = Mockery::mock(Box\Mod\Order\ServiceCancelRequest::class);
    $cancelService->shouldReceive('pending')->once()->with($order)->andReturn($request);
    $cancelService->shouldReceive('toApiArray')->once()->with($request)->andReturn(['id' => 3]);

    $di = container();
    $di['mod_service'] = $di->protect(Tests\Helpers\moduleService(['order:cancelrequest' => $cancelService]));
    $apiMock->setDi($di);

    expect($apiMock->cancel_request_get(['id' => 1]))->toBe(['id' => 3]);
});

test('accepts and stops a cancellation request', function (): void {
    $api = apiEndpoint(new Admin());

    $cancelService = Mockery::mock(Box\Mod\Order\ServiceCancelRequest::class);
    $cancelService->shouldReceive('accept')->once()->with(3)->andReturnNull();
    $cancelService->shouldReceive('stop')->once()->with(4)->andReturnNull();

    $di = container();
    $di['mod_service'] = $di->protect(Tests\Helpers\moduleService(['order:cancelrequest' => $cancelService]));
    $api->setDi($di);

    expect($api->cancel_request_accept(['id' => 3]))->toBeTrue();
    expect($api->cancel_request_stop(['id' => 4]))->toBeTrue();
});

test('runs the cancellation request cron batch', function (): void {
    $api = apiEndpoint(new Admin());

    $cancelService = Mockery::mock(Box\Mod\Order\ServiceCancelRequest::class);
    $cancelService->shouldReceive('runAutoProcess')->once()->andReturn(true);

    $di = container();
    $di['mod_service'] = $di->protect(Tests\Helpers\moduleService(['order:cancelrequest' => $cancelService]));
    $api->setDi($di);

    expect($api->batch_process_cancel_requests([]))->toBeTrue();
});

test('cancellation actions reject malformed request ids before invoking the service', function (mixed $id): void {
    $api = apiEndpoint(new Admin());
    $cancel = Mockery::mock(Box\Mod\Order\ServiceCancelRequest::class);
    $cancel->shouldNotReceive('accept', 'stop');
    $di = container();
    $di['mod_service'] = $di->protect(Tests\Helpers\moduleService(['order:cancelrequest' => $cancel]));
    $api->setDi($di);
    expect(fn () => $api->cancel_request_accept(['id' => $id]))->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'A positive cancellation request ID is required.')
        ->and(fn () => $api->cancel_request_stop(['id' => $id]))->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'A positive cancellation request ID is required.');
})->with([[true], [false], [0], [-1], [1.5], ['bad'], [[]], [null], ['99999999999999999999999999']]);
