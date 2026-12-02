<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use Box\Mod\Servicehosting\Service;

use function Tests\Helpers\container;
use function Tests\Helpers\createEntity;
use function Tests\Helpers\moduleService;

test('batch formats hosting timestamps and enriches accounts with orders and clients', function (string $createdAt, string $updatedAt): void {
    $service = new Service();
    $account = [
        'id' => 10,
        'sld' => 'example',
        'tld' => '.com',
        'client_id' => 7,
        'service_hosting_server_id' => 2,
        'service_hosting_hp_id' => 3,
        'reseller' => 0,
        'ip' => '192.0.2.10',
        'username' => 'example',
        'created_at' => $createdAt,
        'updated_at' => $updatedAt,
    ];

    $dbMock = Mockery::mock('\Box_Database');
    $dbMock->shouldReceive('getAll')
        ->once()
        ->with(Mockery::pattern('/FROM client_order/'), ['hosting', 10])
        ->andReturn([['id' => 50, 'service_id' => 10]]);
    $dbMock->shouldNotReceive('findOne');
    $dbMock->shouldNotReceive('dispense');

    $orderService = Mockery::mock(Box\Mod\Order\Service::class);
    $orderService->shouldReceive('getBatchForApi')
        ->once()
        ->with([50], Mockery::type(Model_Admin::class))
        ->andReturn([[
            'id' => 50,
            'service_id' => 10,
            'title' => 'Example hosting',
            'client' => ['id' => 7, 'email' => 'client@example.com'],
        ]]);

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(moduleService(['order' => $orderService]));
    $service->setDi($di);

    $admin = new Model_Admin();
    $admin->loadBean(new Tests\Helpers\DummyBean());
    $result = $service->getAccountsBatchForApi([$account], $admin);

    expect($result[0])
        ->toMatchArray([
            'id' => 10,
            'server_id' => 2,
            'plan_id' => 3,
            'created_at' => '2026-07-19 10:00:00',
            'updated_at' => '2026-07-19 10:01:00',
            'client' => ['id' => 7, 'email' => 'client@example.com'],
            'order' => ['id' => 50, 'service_id' => 10, 'title' => 'Example hosting'],
        ])
        ->and($result[0]['order'])->not->toHaveKey('client');
})->with([
    'legacy SQL rows' => ['2026-07-19 10:00:00', '2026-07-19 10:01:00'],
    'SQL rows with microseconds' => ['2026-07-19 10:00:00.123456', '2026-07-19 10:01:00.654321'],
]);

test('batch returns hosting accounts without orders', function (): void {
    $service = new Service();
    $dbMock = Mockery::mock('\Box_Database');
    $dbMock->shouldReceive('getAll')->once()->andReturn([]);

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    $result = $service->getAccountsBatchForApi([[
        'id' => 10,
        'sld' => 'example',
        'tld' => '.com',
        'client_id' => 7,
        'service_hosting_server_id' => 2,
        'service_hosting_hp_id' => 3,
        'reseller' => 0,
    ]]);

    expect($result[0]['order'])->toBeNull()
        ->and($result[0])->not->toHaveKey('client');
});

test('validate order data', function (string $field, string $exceptionMessage, int $excCode): void {
    $service = new Service();
    $data = [
        'server_id' => 1,
        'hosting_plan_id' => 2,
        'sld' => 'great',
        'tld' => 'com',
    ];

    unset($data[$field]);

    try {
        $service->validateOrderData($data);
        expect(true)->toBeFalse('Expected FOSSBilling\Exception was not thrown.');
    } catch (FOSSBilling\Exception $e) {
        expect($e->getMessage())->toBe($exceptionMessage);
        expect($e->getCode())->toBe($excCode);
    }
})->with([
    ['server_id', 'Hosting product is not configured completely. Configure server for hosting product.', 701],
    ['hosting_plan_id', 'Hosting product is not configured completely. Configure hosting plan for hosting product.', 702],
    ['sld', 'Domain name is invalid.', 703],
    ['tld', 'Domain extension is invalid.', 704],
]);

test('action create', function (): void {
    $service = new Service();
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());
    $confArr = [
        'server_id' => 1,
        'hosting_plan_id' => 2,
        'sld' => 'great',
        'tld' => 'com',
    ];
    $orderServiceMock = Mockery::mock(Box\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getConfig')->atLeast()->once()->andReturn($confArr);

    $hostingServerModel = new Model_ServiceHostingServer();
    $hostingServerModel->loadBean(new Tests\Helpers\DummyBean());
    $hostingServerModel->id = $confArr['server_id'];
    $hostingPlansModel = new Model_ServiceHostingHp();
    $hostingPlansModel->loadBean(new Tests\Helpers\DummyBean());
    $hostingPlansModel->id = $confArr['hosting_plan_id'];
    $dbMock = Mockery::mock('\Box_Database');
    $dbMock->shouldReceive('getExistingModelById')->atLeast()->once()->andReturn($hostingServerModel, $hostingPlansModel);

    $servhostingModel = new Model_ServiceHosting();
    $servhostingModel->loadBean(new Tests\Helpers\DummyBean());
    $dbMock->shouldReceive('dispense')->atLeast()->once()->andReturn($servhostingModel);

    $newserviceHostingId = 4;
    $dbMock->shouldReceive('store')->atLeast()->once()->andReturn($newserviceHostingId);

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);

    $service->setDi($di);
    $service->action_create($orderModel);

    expect($servhostingModel->service_hosting_server_id)->toBe($confArr['server_id']);
    expect($servhostingModel->service_hosting_hp_id)->toBe($confArr['hosting_plan_id']);
    expect($servhostingModel->sld)->toBe($confArr['sld']);
    expect($servhostingModel->tld)->toBe($confArr['tld']);
});

test('action renew', function (): void {
    $service = new Service();
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());

    $hostingServiceModel = new Model_ServiceHosting();
    $hostingServiceModel->loadBean(new Tests\Helpers\DummyBean());

    $orderServiceMock = Mockery::mock(Box\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getOrderService')->atLeast()->once()->andReturn($hostingServiceModel);

    $dbMock = Mockery::mock('\Box_Database');
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);

    $service->setDi($di);
    $result = $service->action_renew($orderModel);
    expect($result)->toBeTrue();
});

test('action renew order without active service', function (): void {
    $service = new Service();
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());
    $orderModel->id = 1;

    $orderServiceMock = Mockery::mock(Box\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getOrderService')->atLeast()->once()->andReturnNull();

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);

    $service->setDi($di);
    expect(fn (): bool => $service->action_renew($orderModel))
        ->toThrow(FOSSBilling\Exception::class, sprintf('Order %d has no active service', $orderModel->id));
});

test('action activate creates the account when it has not been provisioned yet', function (): void {
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());

    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->sld = 'example';
    $model->tld = '.com';

    $hostingServerModel = new Model_ServiceHostingServer();
    $hostingServerModel->loadBean(new Tests\Helpers\DummyBean());

    $orderServiceMock = Mockery::mock(Box\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getOrderService')->atLeast()->once()->andReturn($model);
    $orderServiceMock->shouldReceive('getConfig')->atLeast()->once()->andReturn([]);

    $dbMock = Mockery::mock('\Box_Database');
    $dbMock->shouldReceive('getExistingModelById')->atLeast()->once()->with('ServiceHostingServer', Mockery::any(), Mockery::any())->andReturn($hostingServerModel);
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);

    $serverManagerMock = Mockery::mock('\Server_Manager_Custom');
    $serverManagerMock->shouldReceive('getPasswordLength')->atLeast()->once()->andReturn(12);
    $serverManagerMock->shouldReceive('generateUsername')->atLeast()->once()->with('example.com')->andReturn('example');

    $adapterMock = Mockery::mock('\Server_Manager_Custom');
    $adapterMock->shouldReceive('createAccount')->once();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getServerManager')->atLeast()->once()->andReturn($serverManagerMock);
    $serviceMock->shouldReceive('_getAM')->once()->andReturn([$adapterMock, new Server_Account()]);
    $serviceMock->setDi($di);

    $result = $serviceMock->action_activate($orderModel);

    expect($result)->toBe(['username' => 'example'])
        ->and($model->username)->toBe('example');
});

test('action activate does not recreate an account that was already provisioned', function (): void {
    // Regression test: if a previous activation attempt already created the
    // account on the server (its username was persisted), retrying must not
    // call createAccount() again - the account already exists remotely and
    // doing so only fails with a duplicate-account server error.
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());

    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->sld = 'example';
    $model->tld = '.com';
    $model->username = 'example';

    $hostingServerModel = new Model_ServiceHostingServer();
    $hostingServerModel->loadBean(new Tests\Helpers\DummyBean());

    $orderServiceMock = Mockery::mock(Box\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getOrderService')->atLeast()->once()->andReturn($model);
    $orderServiceMock->shouldReceive('getConfig')->atLeast()->once()->andReturn([]);

    $dbMock = Mockery::mock('\Box_Database');
    $dbMock->shouldReceive('getExistingModelById')->atLeast()->once()->with('ServiceHostingServer', Mockery::any(), Mockery::any())->andReturn($hostingServerModel);
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);

    $serverManagerMock = Mockery::mock('\Server_Manager_Custom');
    $serverManagerMock->shouldReceive('getPasswordLength')->atLeast()->once()->andReturn(12);
    $serverManagerMock->shouldNotReceive('generateUsername');

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getServerManager')->atLeast()->once()->andReturn($serverManagerMock);
    $serviceMock->shouldNotReceive('_getAM');
    $serviceMock->setDi($di);

    $result = $serviceMock->action_activate($orderModel);

    expect($result)->toBe(['username' => 'example']);
});

test('action suspend', function (): void {
    $service = new Service();
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());

    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $orderServiceMock = Mockery::mock(Box\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getOrderService')->atLeast()->once()->andReturn($model);

    $dbMock = Mockery::mock('\Box_Database');
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serverManagerMock = Mockery::mock('\Server_Manager_Custom');
    $serverManagerMock->shouldReceive('suspendAccount')->atLeast()->once();
    $AMresultArray = [$serverManagerMock, new Server_Account()];
    $serviceMock->shouldReceive('_getAM')->atLeast()->once()->andReturn($AMresultArray);

    $serviceMock->setDi($di);
    $result = $serviceMock->action_suspend($orderModel);
    expect($result)->toBeTrue();
});

test('action suspend order without active service', function (): void {
    $service = new Service();
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());
    $orderModel->id = 1;

    $orderServiceMock = Mockery::mock(Box\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getOrderService')->atLeast()->once()->andReturnNull();

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);

    $service->setDi($di);
    expect(fn (): bool => $service->action_suspend($orderModel))
        ->toThrow(FOSSBilling\Exception::class, sprintf('Order %d has no active service', $orderModel->id));
});

test('action unsuspend', function (): void {
    $service = new Service();
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());

    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $orderServiceMock = Mockery::mock(Box\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getOrderService')->atLeast()->once()->andReturn($model);

    $dbMock = Mockery::mock('\Box_Database');
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serverManagerMock = Mockery::mock('\Server_Manager_Custom');
    $serverManagerMock->shouldReceive('unsuspendAccount')->atLeast()->once();
    $AMresultArray = [$serverManagerMock, new Server_Account()];
    $serviceMock->shouldReceive('_getAM')->atLeast()->once()->andReturn($AMresultArray);

    $serviceMock->setDi($di);
    $result = $serviceMock->action_unsuspend($orderModel);
    expect($result)->toBeTrue();
});

test('action unsuspend order without active service', function (): void {
    $service = new Service();
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());
    $orderModel->id = 1;

    $orderServiceMock = Mockery::mock(Box\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getOrderService')->atLeast()->once()->andReturnNull();

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);

    $service->setDi($di);
    expect(fn (): bool => $service->action_unsuspend($orderModel))
        ->toThrow(FOSSBilling\Exception::class, sprintf('Order %d has no active service', $orderModel->id));
});

test('action cancel', function (): void {
    $service = new Service();
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());

    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $orderServiceMock = Mockery::mock(Box\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getOrderService')->atLeast()->once()->andReturn($model);

    $dbMock = Mockery::mock('\Box_Database');
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serverManagerMock = Mockery::mock('\Server_Manager_Custom');
    $serverManagerMock->shouldReceive('cancelAccount')->atLeast()->once();
    $AMresultArray = [$serverManagerMock, new Server_Account()];
    $serviceMock->shouldReceive('_getAM')->atLeast()->once()->andReturn($AMresultArray);

    $serviceMock->setDi($di);
    $result = $serviceMock->action_cancel($orderModel);
    expect($result)->toBeTrue();
});

test('action cancel order without active service', function (): void {
    $service = new Service();
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());
    $orderModel->id = 1;

    $orderServiceMock = Mockery::mock(Box\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getOrderService')->atLeast()->once()->andReturnNull();

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);

    $service->setDi($di);
    expect(fn (): bool => $service->action_cancel($orderModel))
        ->toThrow(FOSSBilling\Exception::class, sprintf('Order %d has no active service', $orderModel->id));
});

test('action delete', function (): void {
    $service = new Service();
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());
    $orderModel->status = 'active';

    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $orderServiceMock = Mockery::mock(Box\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getOrderService')->atLeast()->once()->andReturn($model);

    $dbMock = Mockery::mock('\Box_Database');
    $dbMock->shouldReceive('trash')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('action_cancel')->atLeast()->once();

    $serviceMock->setDi($di);
    $serviceMock->action_delete($orderModel);
});

test('change account plan', function (): void {
    $service = new Service();
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());

    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $modelHp = new Model_ServiceHostingHp();
    $modelHp->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('\Box_Database');
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Box_Log();

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serverManagerMock = Mockery::mock('\Server_Manager_Custom');
    $serverManagerMock->shouldReceive('changeAccountPackage')->atLeast()->once();
    $AMresultArray = [$serverManagerMock, new Server_Account()];
    $serviceMock->shouldReceive('_getAM')->atLeast()->once()->andReturn($AMresultArray);
    $serviceMock->shouldReceive('getServerPackage')->atLeast()->once()->andReturn(new Server_Package());

    $serviceMock->setDi($di);
    $result = $serviceMock->changeAccountPlan($orderModel, $model, $modelHp);
    expect($result)->toBeTrue();
});

test('change account username', function (): void {
    $service = new Service();
    $data = [
        'username' => 'u123456',
    ];

    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());

    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $serviceMock = Mockery::mock(Service::class)->makePartial();

    $serverManagerMock = Mockery::mock('\Server_Manager_Custom');
    $serverManagerMock->shouldReceive('changeAccountUsername')->atLeast()->once();

    $AMresultArray = [$serverManagerMock, new Server_Account()];
    $serviceMock->shouldReceive('_getAM')->atLeast()->once()->andReturn($AMresultArray);

    $dbMock = Mockery::mock('\Box_Database');
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Box_Log();

    $serviceMock->setDi($di);

    $result = $serviceMock->changeAccountUsername($orderModel, $model, $data);
    expect($result)->toBeTrue();
});

test('change account username missing username', function (): void {
    $service = new Service();
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());

    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $data = [];

    expect(fn (): bool => $service->changeAccountUsername($orderModel, $model, $data))
        ->toThrow(FOSSBilling\Exception::class, 'Account username is missing or is invalid');
});

test('change account ip', function (): void {
    $service = new Service();
    $data = [
        'ip' => '1.1.1.1',
    ];

    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());

    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $serviceMock = Mockery::mock(Service::class)->makePartial();

    $serverManagerMock = Mockery::mock('\Server_Manager_Custom');
    $serverManagerMock->shouldReceive('changeAccountIp')->atLeast()->once();

    $AMresultArray = [$serverManagerMock, new Server_Account()];
    $serviceMock->shouldReceive('_getAM')->atLeast()->once()->andReturn($AMresultArray);

    $dbMock = Mockery::mock('\Box_Database');
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Box_Log();

    $serviceMock->setDi($di);

    $result = $serviceMock->changeAccountIp($orderModel, $model, $data);
    expect($result)->toBeTrue();
});

test('change account ip missing ip', function (): void {
    $service = new Service();
    $data = [];
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());

    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());

    expect(fn (): bool => $service->changeAccountIp($orderModel, $model, $data))
        ->toThrow(FOSSBilling\Exception::class, 'Account IP address is missing or is invalid');
});

test('change account domain', function (): void {
    $service = new Service();
    $data = [
        'tld' => 'com',
        'sld' => 'testingSld',
    ];

    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());

    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $serviceMock = Mockery::mock(Service::class)->makePartial();

    $serverManagerMock = Mockery::mock('\Server_Manager_Custom');
    $serverManagerMock->shouldReceive('changeAccountDomain')->atLeast()->once();

    $AMresultArray = [$serverManagerMock, new Server_Account()];
    $serviceMock->shouldReceive('_getAM')->atLeast()->once()->andReturn($AMresultArray);

    $dbMock = Mockery::mock('\Box_Database');
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Box_Log();

    $serviceMock->setDi($di);

    $result = $serviceMock->changeAccountDomain($orderModel, $model, $data);
    expect($result)->toBeTrue();
});

test('change account domain missing params', function (): void {
    $service = new Service();
    $data = [];
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());

    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());

    expect(fn (): bool => $service->changeAccountDomain($orderModel, $model, $data))
        ->toThrow(FOSSBilling\Exception::class, 'Domain SLD or TLD is missing');
});

test('change account password', function (): void {
    $service = new Service();
    $data = [
        'password' => 'topsecret',
        'password_confirm' => 'topsecret',
    ];

    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());

    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $serviceMock = Mockery::mock(Service::class)->makePartial();

    $serverManagerMock = Mockery::mock('\Server_Manager_Custom');
    $serverManagerMock->shouldReceive('changeAccountPassword')->atLeast()->once();

    $AMresultArray = [$serverManagerMock, new Server_Account()];
    $serviceMock->shouldReceive('_getAM')->atLeast()->once()->andReturn($AMresultArray);

    $dbMock = Mockery::mock('\Box_Database');
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Box_Log();

    $serviceMock->setDi($di);

    $result = $serviceMock->changeAccountPassword($orderModel, $model, $data);
    expect($result)->toBeTrue();
});

test('change account password missing params', function (): void {
    $service = new Service();
    $data = [];
    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());

    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());

    expect(fn (): bool => $service->changeAccountPassword($orderModel, $model, $data))
        ->toThrow(FOSSBilling\Exception::class, 'Account password is missing or is invalid');
});

test('sync', function (): void {
    $service = new Service();
    $data = [
        'password' => 'topsecret',
        'password_confirm' => 'topsecret',
    ];

    $orderModel = new Model_ClientOrder();
    $orderModel->loadBean(new Tests\Helpers\DummyBean());

    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $serviceMock = Mockery::mock(Service::class)->makePartial();

    $accountObj = new Server_Account();
    $accountObj->setUsername('testUser1');
    $accountObj->setIp('1.1.1.1');

    $accountObj2 = new Server_Account();
    $accountObj2->setUsername('testUser2');
    $accountObj2->setIp('2.2.2.2');

    $serverManagerMock = Mockery::mock('\Server_Manager_Custom');
    $serverManagerMock->shouldReceive('synchronizeAccount')->atLeast()->once()->andReturn($accountObj2);

    $AMresultArray = [$serverManagerMock, $accountObj];
    $serviceMock->shouldReceive('_getAM')->atLeast()->once()->andReturn($AMresultArray);

    $dbMock = Mockery::mock('\Box_Database');
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Box_Log();

    $serviceMock->setDi($di);

    $result = $serviceMock->sync($orderModel, $model, $data);
    expect($result)->toBeTrue();
});

test('to api array', function (): void {
    $service = new Service();
    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $hostingServer = new Model_ServiceHostingServer();
    $hostingServer->loadBean(new Tests\Helpers\DummyBean());
    $hostingServer->manager = 'Custom';
    $hostingHp = new Model_ServiceHostingHp();
    $hostingHp->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('\Box_Database');
    $dbMock->shouldReceive('load')->atLeast()->once()->andReturn($hostingServer, $hostingHp);

    $orderServiceMock = Mockery::mock(Box\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getServiceOrder')->atLeast()->once();

    $serverManagerCustomMock = Mockery::mock('\Server_Manager_Custom')->shouldIgnoreMissing();

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);
    $di['server_manager'] = $di->protect(fn ($manager, $config) => $serverManagerCustomMock);

    $service->setDi($di);

    $result = $service->toApiArray($model, false, new Model_Admin());
    expect($result)->toBeArray();
});

test('update', function (): void {
    $service = new Service();
    $data = [
        'username' => 'testUser',
        'ip' => '1.1.1.1',
    ];
    $model = new Model_ServiceHosting();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('\Box_Database');
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Box_Log();
    $service->setDi($di);

    $result = $service->update($model, $data);
    expect($result)->toBeTrue();
});

test('get server managers', function (): void {
    $service = new Service();
    $result = $service->getServerManagers();
    expect($result)->toBeArray();
});

test('get server manager config', function (): void {
    $service = new Service();
    $manager = 'Custom';

    $expected = [
        'label' => 'Custom Server Manager',
    ];

    $result = $service->getServerManagerConfig($manager);
    expect($result)->toBeArray();
    expect($result)->toEqual($expected);
});

test('get server pairs', function (): void {
    $service = new Service();
    $expected = [
        '1' => 'name',
        '2' => 'ding',
    ];

    $queryResult = [
        [
            'id' => 1,
            'name' => 'name',
        ], [
            'id' => 2,
            'name' => 'ding',
        ],
    ];

    $dbMock = Mockery::mock('\Box_Database');
    $dbMock->shouldReceive('getAll')->atLeast()->once()->andReturn($queryResult);

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    $result = $service->getServerPairs();
    expect($result)->toBeArray();
    expect($result)->toEqual($expected);
});

test('get server search query', function (): void {
    $service = new Service();
    $result = $service->getServersSearchQuery([]);
    expect($result[0])->toBeString();
    expect($result[1])->toBeArray();
    expect($result[1])->toEqual([]);
});

test('create server', function (): void {
    $service = new Service();
    $dbMock = Mockery::mock('\Box_Database');

    $hostingServerModel = new Model_ServiceHostingServer();
    $hostingServerModel->loadBean(new Tests\Helpers\DummyBean());
    $dbMock->shouldReceive('dispense')->atLeast()->once()->andReturn($hostingServerModel);

    $newId = 1;
    $dbMock->shouldReceive('store')->atLeast()->once()->andReturn($newId);

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Box_Log();

    $service->setDi($di);

    $name = 'newSuperFastServer';
    $ip = '1.1.1.1';
    $manager = 'Custom';
    $data = [];
    $result = $service->createServer($name, $ip, $manager, $data);
    expect($result)->toBeInt();
    expect($result)->toBe($newId);
});

test('delete server', function (): void {
    $service = new Service();
    $hostingServerModel = new Model_ServiceHostingServer();
    $hostingServerModel->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('\Box_Database');
    $dbMock->shouldReceive('trash')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Box_Log();
    $service->setDi($di);

    $result = $service->deleteServer($hostingServerModel);
    expect($result)->toBeTrue();
});

test('update server', function (): void {
    $service = new Service();
    $data = [
        'name' => 'newName',
        'ip' => '1.1.1.1',
        'hostname' => 'unknownStar',
        'active' => 1,
        'status_url' => 'na',
        'ns1' => 'ns1.testserver.eu',
        'ns2' => 'ns2.testserver.eu',
        'ns3' => 'ns3.testserver.eu',
        'ns4' => 'ns4.testserver.eu',
        'manager' => 'Custom',
        'username' => 'testingJohn',
        'password' => 'hardToGuess',
        'accesshash' => 'secret',
        'port' => '23',
        'secure' => 0,
    ];

    $hostingServerModel = new Model_ServiceHostingServer();
    $hostingServerModel->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('\Box_Database');
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Box_Log();

    $service->setDi($di);

    $result = $service->updateServer($hostingServerModel, $data);
    expect($result)->toBeTrue();
});

test('get server manager', function (): void {
    $service = new Service();
    $hostingServerModel = new Model_ServiceHostingServer();
    $hostingServerModel->loadBean(new Tests\Helpers\DummyBean());
    $hostingServerModel->manager = 'Custom';

    $serverManagerCustom = Mockery::mock('\Server_Manager_Custom')->shouldIgnoreMissing();

    $di = container();
    $di['server_manager'] = $di->protect(fn ($manager, $config) => $serverManagerCustom);
    $service->setDi($di);

    $result = $service->getServerManager($hostingServerModel);
    expect($result)->toBeInstanceOf('\Server_Manager_Custom');
});

test('get server manager manager not defined', function (): void {
    $service = new Service();
    $hostingServerModel = new Model_ServiceHostingServer();
    $hostingServerModel->loadBean(new Tests\Helpers\DummyBean());

    expect(fn () => $service->getServerManager($hostingServerModel))
        ->toThrow(FOSSBilling\Exception::class);
});

test('get server manager server manager invalid', function (): void {
    $service = new Service();
    $hostingServerModel = new Model_ServiceHostingServer();
    $hostingServerModel->loadBean(new Tests\Helpers\DummyBean());
    $hostingServerModel->manager = 'Custom';

    $di = container();
    $di['server_manager'] = $di->protect(fn ($manager, $config): null => null);
    $service->setDi($di);

    expect(fn () => $service->getServerManager($hostingServerModel))
        ->toThrow(FOSSBilling\Exception::class, "Server manager {$hostingServerModel->manager} is invalid.");
});

test('test connection', function (): void {
    $serverManagerMock = Mockery::mock('\Server_Manager_Custom');
    $serverManagerMock->shouldReceive('testConnection')->atLeast()->once()->andReturn(true);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getServerManager')->atLeast()->once()->andReturn($serverManagerMock);

    $hostingServerModel = new Model_ServiceHostingServer();
    $result = $serviceMock->testConnection($hostingServerModel);
    expect($result)->toBeBool();
    expect($result)->toBeTrue();
});

test('get hp pairs', function (): void {
    $service = new Service();
    $expected = [
        '1' => 'free',
        '2' => 'paid',
    ];

    $queryResult = [
        [
            'id' => 1,
            'name' => 'free',
        ], [
            'id' => 2,
            'name' => 'paid',
        ],
    ];

    $dbMock = Mockery::mock('\Box_Database');
    $dbMock->shouldReceive('getAll')->atLeast()->once()->andReturn($queryResult);

    $di = container();
    $di['db'] = $dbMock;
    $service->setDi($di);

    $result = $service->getHpPairs();
    expect($result)->toBeArray();
    expect($result)->toEqual($expected);
});

test('get hp search query', function (): void {
    $service = new Service();
    $result = $service->getHpSearchQuery([]);
    expect($result[0])->toBeString();
    expect($result[1])->toBeArray();
    expect($result[1])->toEqual([]);
});

test('delete hp', function (): void {
    $service = new Service();
    $model = new Model_ServiceHostingHp();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('\Box_Database');
    $dbMock->shouldReceive('trash')->atLeast()->once();
    $dbMock->shouldReceive('getAll')->atLeast()->once()->andReturn([]);

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Box_Log();
    $service->setDi($di);

    $result = $service->deleteHp($model);
    expect($result)->toBeTrue();
});

test('delete hp rejects orphaned accounts', function (): void {
    $service = new Service();
    $model = new Model_ServiceHostingHp();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('\Box_Database');
    $dbMock->shouldReceive('getAll')->atLeast()->once()->andReturn([['id' => 11]]);
    $dbMock->shouldNotReceive('trash');

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Box_Log();
    $service->setDi($di);

    expect(fn (): bool => $service->deleteHp($model))
        ->toThrow(FOSSBilling\InformationException::class, 'Cannot remove hosting plan which has orphaned accounts; detach them first');
});

test('server usage stats split active from orphaned usages', function (): void {
    $service = new Service();
    $server = new Model_ServiceHostingServer();
    $server->loadBean(new Tests\Helpers\DummyBean());
    $server->id = 1;

    $dbMock = Mockery::mock('\Box_Database');
    $dbMock->shouldReceive('getAll')
        ->once()
        ->with('SELECT id FROM service_hosting WHERE service_hosting_server_id = ?', [1])
        ->andReturn([['id' => 11], ['id' => 12]]);
    $dbMock->shouldReceive('getAll')
        ->once()
        ->withArgs(fn (string $sql, array $values): bool => str_contains($sql, 'client_order')
            && $values === [Box\Mod\Product\Service::HOSTING, 11, 12])
        ->andReturn([['service_id' => 11]]);

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Box_Log();
    $service->setDi($di);

    expect($service->getServerUsageStats($server))->toBe([
        'total' => 2,
        'active' => 1,
        'orphaned' => 1,
        'orphanedIds' => [12],
    ]);
});

test('detach orphaned server usages nulls the server link', function (): void {
    $service = new Service();
    $server = new Model_ServiceHostingServer();
    $server->loadBean(new Tests\Helpers\DummyBean());
    $server->id = 1;

    $orphan = new Model_ServiceHosting();
    $orphan->loadBean(new Tests\Helpers\DummyBean());
    $orphan->id = 12;
    $orphan->service_hosting_server_id = 1;

    $dbMock = Mockery::mock('\Box_Database');
    $dbMock->shouldReceive('getAll')
        ->once()
        ->with('SELECT id FROM service_hosting WHERE service_hosting_server_id = ?', [1])
        ->andReturn([['id' => 12]]);
    $dbMock->shouldReceive('getAll')
        ->once()
        ->withArgs(fn (string $sql, array $values): bool => str_contains($sql, 'client_order')
            && $values === [Box\Mod\Product\Service::HOSTING, 12])
        ->andReturn([]);
    $dbMock->shouldReceive('load')->once()->with('ServiceHosting', 12)->andReturn($orphan);
    $dbMock->shouldReceive('store')->once()->with($orphan);

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Box_Log();
    $service->setDi($di);

    expect($service->detachOrphanedServerUsages($server))->toBe(1);
    expect($orphan->service_hosting_server_id)->toBeNull();
});

test('to hosting hp api array', function (): void {
    $service = new Service();
    $model = new Model_ServiceHostingHp();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $result = $service->toHostingHpApiArray($model);
    expect($result)->toBeArray();
});

test('update hp', function (): void {
    $service = new Service();
    $data = [
        'name' => 'firstPlan',
        'bandwidth' => '100000',
        'quota' => '1000',
        'max_addon' => '0',
        'max_ft' => '1',
        'max_sql' => '2',
        'max_pop' => '1',
        'max_sub' => '2',
        'max_park' => '1',
    ];

    $model = new Model_ServiceHostingHp();
    $model->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('\Box_Database');
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Box_Log();

    $service->setDi($di);

    $result = $service->updateHp($model, $data);
    expect($result)->toBeTrue();
});

test('create hp', function (): void {
    $service = new Service();
    $model = new Model_ServiceHostingHp();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $newId = 1;

    $dbMock = Mockery::mock('\Box_Database');
    $dbMock->shouldReceive('dispense')->atLeast()->once()->andReturn($model);
    $dbMock->shouldReceive('store')->atLeast()->once()->andReturn($newId);

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Box_Log();

    $service->setDi($di);

    $result = $service->createHp('Free Plan', []);
    expect($result)->toBeInt();
    expect($result)->toBe($newId);
});

test('get server package', function (): void {
    $service = new Service();
    $model = new Model_ServiceHostingHp();
    $model->loadBean(new Tests\Helpers\DummyBean());
    $model->config = '{}';

    $di = container();

    $service->setDi($di);
    $result = $service->getServerPackage($model);
    expect($result)->toBeInstanceOf('\Server_Package');
});

test('get server manager with log', function (): void {
    $hostingServerModel = new Model_ServiceHostingServer();
    $hostingServerModel->loadBean(new Tests\Helpers\DummyBean());
    $hostingServerModel->manager = 'Custom';

    $clientOrderModel = new Model_ClientOrder();
    $clientOrderModel->loadBean(new Tests\Helpers\DummyBean());

    $serverManagerMock = Mockery::mock('\Server_Manager_Custom')->shouldIgnoreMissing();
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getServerManager')->atLeast()->once()->andReturn($serverManagerMock);

    $orderServiceMock = Mockery::mock(Box\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getLogger')->atLeast()->once()->andReturn(new Box_Log());

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);

    $serviceMock->setDi($di);
    $result = $serviceMock->getServerManagerWithLog($hostingServerModel, $clientOrderModel);
    expect($result)->toBeInstanceOf('\Server_Manager_Custom');
});

test('get manager urls', function (): void {
    $hostingServerModel = new Model_ServiceHostingServer();
    $hostingServerModel->loadBean(new Tests\Helpers\DummyBean());
    $hostingServerModel->manager = 'Custom';

    $serverManagerMock = Mockery::mock('\Server_Manager_Custom');
    $serverManagerMock->shouldReceive('getLoginUrl')->atLeast()->once()->andReturn('/login');
    $serverManagerMock->shouldReceive('getResellerLoginUrl')->atLeast()->once()->andReturn('/admin/login');

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getServerManager')->atLeast()->once()->andReturn($serverManagerMock);

    $di = container();
    $serviceMock->setDi($di);

    expect($serviceMock->getManagerUrls($hostingServerModel))->toBe(['/login', '/admin/login'])
        ->and($di['logger']->calls)->toBe([]);
});

test('get manager urls logs adapter failures and returns unavailable links', function (Throwable $error): void {
    $hostingServerModel = new Model_ServiceHostingServer();
    $hostingServerModel->loadBean(new Tests\Helpers\DummyBean());
    $hostingServerModel->id = 42;
    $hostingServerModel->manager = 'Custom';

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getServerManager')->once()->with($hostingServerModel)->andThrow($error);

    $di = container();
    $serviceMock->setDi($di);

    expect($serviceMock->getManagerUrls($hostingServerModel))->toBe([false, false])
        ->and($di['logger']->calls)->toBe([
            [
                'method' => 'error',
                'params' => ['Failed to retrieve control panel URLs.', [
                    'server_id' => 42,
                    'manager' => 'Custom',
                    'exception_class' => $error::class,
                    'exception_file' => $error->getFile(),
                    'exception_line' => $error->getLine(),
                ]],
            ],
        ]);
})->with([
    'exception' => [new Exception('Adapter credentials: secret')],
    'parse error' => [new ParseError('Adapter credentials: secret')],
    'type error' => [new TypeError('Adapter credentials: secret')],
]);

test('get manager urls returns unavailable links when reseller URL generation fails', function (): void {
    $server = new Model_ServiceHostingServer();
    $server->loadBean(new Tests\Helpers\DummyBean());
    $server->manager = 'Custom';
    $manager = Mockery::mock('\Server_Manager_Custom');
    $manager->shouldReceive('getLoginUrl')->once()->with(null)->andReturn('/login');
    $manager->shouldReceive('getResellerLoginUrl')->once()->with(null)->andThrow(new TypeError('Controlled URL failure'));

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getServerManager')->once()->with($server)->andReturn($manager);
    $di = container();
    $service->setDi($di);

    expect($service->getManagerUrls($server))->toBe([false, false])
        ->and($di['logger']->calls)->toHaveCount(1)
        ->and($di['logger']->calls[0]['method'])->toBe('error');
});

test('get free tlds free tlds are not set', function (): void {
    $service = new Service();
    $di = container();

    $tldArray = ['tld' => '.com'];
    $serviceDomainServiceMock = Mockery::mock(Box\Mod\Servicedomain\Service::class);
    $serviceDomainServiceMock->shouldReceive('tldToApiArray')->atLeast()->once()->andReturn($tldArray);
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $serviceDomainServiceMock);

    $tldModel = new Model_Tld();
    $tldModel->loadBean(new Tests\Helpers\DummyBean());

    $dbMock = Mockery::mock('\Box_Database');
    $dbMock->shouldReceive('find')->atLeast()->once()->andReturn([$tldModel]);
    $di['db'] = $dbMock;

    $service->setDi($di);
    $product = new Box\Mod\Product\Entity\Product();
    $result = $service->getFreeTlds($product);
    expect($result)->toBeArray();
});

test('get free tlds', function (): void {
    $service = new Service();
    $config = [
        'free_tlds' => ['.com'],
    ];

    $fullRow = [
        'id' => 1,
        'tld' => '.com',
        'price_registration' => '0.00',
        'active' => 1,
        'allow_register' => 1,
    ];
    $serviceDomainServiceMock = Mockery::mock(Box\Mod\Servicedomain\Service::class);
    $serviceDomainServiceMock->shouldReceive('tldFindOneByTld')->once()->with('.com')->andReturn(
        (function (): Model_Tld {
            $model = new Model_Tld();
            $model->loadBean(new Tests\Helpers\DummyBean());
            $model->id = 1;

            return $model;
        })()
    );
    $serviceDomainServiceMock->shouldReceive('tldToApiArray')->once()->andReturn($fullRow);

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $serviceDomainServiceMock);

    $service->setDi($di);
    $product = new Box\Mod\Product\Entity\Product();
    $product->setConfig(json_encode($config));

    $result = $service->getFreeTlds($product);
    expect($result)->toBe([$fullRow]);
});

test('get free tlds skips unknown entries and duplicates', function (): void {
    $service = new Service();
    $config = [
        'free_tlds' => ['.com', '.nu', '.com', '.unknown', '', null],
    ];

    $comRow = [
        'id' => 1,
        'tld' => '.com',
        'price_registration' => '0.00',
        'active' => 1,
        'allow_register' => 1,
    ];
    $nuRow = [
        'id' => 2,
        'tld' => '.nu',
        'price_registration' => '0.00',
        'active' => 1,
        'allow_register' => 1,
    ];
    $comTld = new Model_Tld();
    $comTld->loadBean(new Tests\Helpers\DummyBean());
    $comTld->id = 1;
    $nuTld = new Model_Tld();
    $nuTld->loadBean(new Tests\Helpers\DummyBean());
    $nuTld->id = 2;

    $serviceDomainServiceMock = Mockery::mock(Box\Mod\Servicedomain\Service::class);
    $serviceDomainServiceMock->shouldReceive('tldFindOneByTld')->twice()->with('.com')->andReturn($comTld);
    $serviceDomainServiceMock->shouldReceive('tldFindOneByTld')->once()->with('.nu')->andReturn($nuTld);
    $serviceDomainServiceMock->shouldReceive('tldFindOneByTld')->once()->with('.unknown')->andReturn(null);
    $serviceDomainServiceMock->shouldReceive('tldToApiArray')->once()->with($comTld, null)->andReturn($comRow);
    $serviceDomainServiceMock->shouldReceive('tldToApiArray')->once()->with($nuTld, null)->andReturn($nuRow);

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $serviceDomainServiceMock);

    $service->setDi($di);
    $product = new Box\Mod\Product\Entity\Product();
    $product->setConfig(json_encode($config));

    $result = $service->getFreeTlds($product);
    expect($result)->toBe([$comRow, $nuRow]);
});

test('get free tlds skips entries that fail tld normalization', function (): void {
    $service = new Service();
    $config = [
        'free_tlds' => [' ', '.com'],
    ];

    $fullRow = [
        'id' => 1,
        'tld' => '.com',
        'price_registration' => '0.00',
        'active' => 1,
        'allow_register' => 1,
    ];
    $tldModel = new Model_Tld();
    $tldModel->loadBean(new Tests\Helpers\DummyBean());
    $tldModel->id = 1;

    $serviceDomainServiceMock = Mockery::mock(Box\Mod\Servicedomain\Service::class);
    $serviceDomainServiceMock->shouldReceive('tldFindOneByTld')->once()->with(' ')->andThrow(new FOSSBilling\InformationException('TLD is invalid.'));
    $serviceDomainServiceMock->shouldReceive('tldFindOneByTld')->once()->with('.com')->andReturn($tldModel);
    $serviceDomainServiceMock->shouldReceive('tldToApiArray')->once()->with($tldModel, null)->andReturn($fullRow);

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $serviceDomainServiceMock);

    $service->setDi($di);
    $product = new Box\Mod\Product\Entity\Product();
    $product->setConfig(json_encode($config));

    $result = $service->getFreeTlds($product);
    expect($result)->toBe([$fullRow]);
});

test('get free tlds keeps explicitly configured inactive tlds', function (): void {
    $service = new Service();
    $config = [
        'free_tlds' => ['.com'],
    ];

    $inactiveRow = [
        'id' => 2,
        'tld' => '.com',
        'price_registration' => '0.00',
        'active' => 0,
        'allow_register' => 1,
    ];
    $serviceDomainServiceMock = Mockery::mock(Box\Mod\Servicedomain\Service::class);
    $serviceDomainServiceMock->shouldReceive('tldFindOneByTld')->once()->with('.com')->andReturn(
        (function (): Model_Tld {
            $model = new Model_Tld();
            $model->loadBean(new Tests\Helpers\DummyBean());
            $model->id = 2;

            return $model;
        })()
    );
    $serviceDomainServiceMock->shouldReceive('tldToApiArray')->once()->andReturn($inactiveRow);

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $serviceDomainServiceMock);

    $service->setDi($di);
    $product = new Box\Mod\Product\Entity\Product();
    $product->setConfig(json_encode($config));

    $result = $service->getFreeTlds($product);
    expect($result)->toBe([$inactiveRow]);
});

test('get server manager secret fields', function (string $manager, array $expected): void {
    $service = new Service();
    $di = container();
    $service->setDi($di);

    $result = $service->getServerManagerSecretFields($manager);

    sort($expected);
    $sorted = $result;
    sort($sorted);

    expect($sorted)->toBe($expected);
})->with([
    'WHM' => ['Whm', ['username', 'accesshash', 'password']],
    'Hestia' => ['Hestia', ['username', 'accesshash', 'password']],
    'CWP' => ['CWP', ['accesshash', 'password']],
    'DirectAdmin' => ['Directadmin', ['username', 'password', 'accesshash']],
    'Plesk' => ['Plesk', ['username', 'password', 'accesshash']],
    'unknown manager' => ['DoesNotExist', ['password', 'accesshash']],
]);

test('to hosting server api array masks secrets for an admin', function (): void {
    $service = new Service();

    $identity = new Model_Admin();
    $identity->loadBean(new Tests\Helpers\DummyBean());

    $hostingServerModel = new Model_ServiceHostingServer();
    $hostingServerModel->loadBean(new Tests\Helpers\DummyBean());
    $hostingServerModel->id = 1;
    $hostingServerModel->name = 'Test';
    $hostingServerModel->hostname = 'host.example.com';
    $hostingServerModel->ip = '127.0.0.1';
    $hostingServerModel->manager = 'Whm';
    $hostingServerModel->username = 'real-admin';
    $hostingServerModel->accesshash = 'super-secret-hash';

    $di = container();
    $service->setDi($di);

    $result = $service->toHostingServerApiArray($hostingServerModel, true, $identity);

    expect($result['username'])->toBeNull();
    expect($result['accesshash'])->toBeNull();
    expect($result['password'])->toBeNull();
    expect($result['username_set'])->toBeTrue();
    expect($result['accesshash_set'])->toBeTrue();
    expect($result['password_set'])->toBeFalse();
    expect($result['secret_fields'])->toContain('username');
    expect($result['secret_fields'])->toContain('accesshash');
});

test('to hosting server api array does not leak secrets to non-admin callers', function (): void {
    $service = new Service();

    $identity = new Model_Client();
    $identity->loadBean(new Tests\Helpers\DummyBean());

    $hostingServerModel = new Model_ServiceHostingServer();
    $hostingServerModel->loadBean(new Tests\Helpers\DummyBean());
    $hostingServerModel->id = 1;
    $hostingServerModel->name = 'Test';
    $hostingServerModel->ip = '127.0.0.1';
    $hostingServerModel->manager = 'Whm';
    $hostingServerModel->accesshash = 'super-secret-hash';

    $di = container();
    $service->setDi($di);

    $result = $service->toHostingServerApiArray($hostingServerModel, true, $identity);

    expect($result)->not->toHaveKey('username');
    expect($result)->not->toHaveKey('password');
    expect($result)->not->toHaveKey('accesshash');
    expect($result)->not->toHaveKey('secret_fields');
});

test('updateServer keeps the existing secret when the incoming value is blank', function (): void {
    $service = new Service();
    $data = [
        'name' => 'Test',
        'ip' => '127.0.0.1',
        'manager' => 'Whm',
        'username' => '',
        'accesshash' => Service::CREDENTIAL_KEEP_SENTINEL,
        'password' => '   ',
    ];

    $hostingServerModel = new Model_ServiceHostingServer();
    $hostingServerModel->loadBean(new Tests\Helpers\DummyBean());
    $hostingServerModel->id = 1;
    $hostingServerModel->name = 'Test';
    $hostingServerModel->ip = '127.0.0.1';
    $hostingServerModel->manager = 'Whm';
    $hostingServerModel->username = 'real-admin';
    $hostingServerModel->accesshash = 'super-secret-hash';

    $dbMock = Mockery::mock('\Box_Database');
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Box_Log();
    $di['loggedin_admin'] = (object) ['id' => 7];
    $service->setDi($di);

    $result = $service->updateServer($hostingServerModel, $data);
    expect($result)->toBeTrue();
    expect($hostingServerModel->username)->toBe('real-admin');
    expect($hostingServerModel->accesshash)->toBe('super-secret-hash');
    expect($hostingServerModel->password)->toBeNull();
});

test('updateServer replaces the stored secret when a new value is submitted', function (): void {
    $service = new Service();
    $data = [
        'name' => 'Test',
        'ip' => '127.0.0.1',
        'manager' => 'Whm',
        'username' => 'new-admin',
        'accesshash' => 'new-hash',
    ];

    $hostingServerModel = new Model_ServiceHostingServer();
    $hostingServerModel->loadBean(new Tests\Helpers\DummyBean());
    $hostingServerModel->id = 1;
    $hostingServerModel->name = 'Test';
    $hostingServerModel->ip = '127.0.0.1';
    $hostingServerModel->manager = 'Whm';
    $hostingServerModel->username = 'real-admin';
    $hostingServerModel->accesshash = 'old-hash';

    $dbMock = Mockery::mock('\Box_Database');
    $dbMock->shouldReceive('store')->atLeast()->once();

    $di = container();
    $di['db'] = $dbMock;
    $di['logger'] = new Box_Log();
    $di['loggedin_admin'] = (object) ['id' => 7];
    $service->setDi($di);

    $result = $service->updateServer($hostingServerModel, $data);
    expect($result)->toBeTrue();
    expect($hostingServerModel->username)->toBe('new-admin');
    expect($hostingServerModel->accesshash)->toBe('new-hash');
});

test('_performOnService rejects expired active order', function (): void {
    $service = new Service();

    $reflection = new ReflectionMethod($service, '_performOnService');

    $expiredOrder = new Model_ClientOrder();
    $expiredOrder->loadBean(new Tests\Helpers\DummyBean());
    $expiredOrder->status = Model_ClientOrder::STATUS_ACTIVE;
    $expiredOrder->expires_at = date('Y-m-d H:i:s', time() - 3600);

    expect($reflection->invoke($service, $expiredOrder))->toBeFalse();
});

test('_performOnService rejects suspended order', function (): void {
    $service = new Service();

    $reflection = new ReflectionMethod($service, '_performOnService');

    $suspendedOrder = new Model_ClientOrder();
    $suspendedOrder->loadBean(new Tests\Helpers\DummyBean());
    $suspendedOrder->status = Model_ClientOrder::STATUS_SUSPENDED;

    expect($reflection->invoke($service, $suspendedOrder))->toBeFalse();
});

test('_performOnService accepts active order with future expires_at', function (): void {
    $service = new Service();

    $reflection = new ReflectionMethod($service, '_performOnService');

    $activeOrder = new Model_ClientOrder();
    $activeOrder->loadBean(new Tests\Helpers\DummyBean());
    $activeOrder->status = Model_ClientOrder::STATUS_ACTIVE;
    $activeOrder->expires_at = date('Y-m-d H:i:s', time() + 86400);

    expect($reflection->invoke($service, $activeOrder))->toBeTrue();
});

test('_performOnService accepts one-time active order with null expires_at', function (): void {
    $service = new Service();

    $reflection = new ReflectionMethod($service, '_performOnService');

    $oneTimeOrder = new Model_ClientOrder();
    $oneTimeOrder->loadBean(new Tests\Helpers\DummyBean());
    $oneTimeOrder->status = Model_ClientOrder::STATUS_ACTIVE;
    $oneTimeOrder->expires_at = null;

    expect($reflection->invoke($service, $oneTimeOrder))->toBeTrue();
});

test('clientSettableConfigKeys returns the hosting allowlist', function (): void {
    $service = new Service();
    $allowed = $service->clientSettableConfigKeys();

    expect($allowed)->toBeArray();
    // Client may choose billing period, domain options, quantity, and
    // whether multiple items are allowed in a single cart-add. Admin-
    // controlled fields (hosting_plan_id, server_id, reseller, ...) are
    // deliberately absent and will be stripped by the central filter in
    // Product\Service::prepareCartProductConfig before attachOrderConfig runs.
    expect($allowed)->toContain('period');
    expect($allowed)->toContain('domain');
    expect($allowed)->toContain('quantity');
    expect($allowed)->toContain('multiple');
    expect($allowed)->not->toContain('hosting_plan_id');
    expect($allowed)->not->toContain('server_id');
    expect($allowed)->not->toContain('reseller');
});

test('validateOrderData rejects admin-controlled values differing from product config', function (string $field, mixed $injectedValue): void {
    $service = new Service();
    $product = createEntity(Box\Mod\Product\Entity\Product::class, [
        'config' => json_encode(['server_id' => 1, 'hosting_plan_id' => 2, 'reseller' => false]),
    ]);
    $data = [
        'server_id' => 1,
        'hosting_plan_id' => 2,
        'reseller' => false,
        'sld' => 'great',
        'tld' => 'com',
    ];

    $data[$field] = $injectedValue;

    try {
        $service->validateOrderData($data, $product);
        expect(true)->toBeFalse('Expected FOSSBilling\InformationException was not thrown.');
    } catch (FOSSBilling\InformationException $e) {
        expect($e->getMessage())->toBe('The requested configuration does not match the selected product.');
        expect($e->getCode())->toBe(705);
    }
})->with([
    ['hosting_plan_id', 999],
    ['server_id', 42],
    ['reseller', true],
]);

test('validateOrderData accepts values matching product config', function (): void {
    $service = new Service();
    $product = createEntity(Box\Mod\Product\Entity\Product::class, [
        'config' => json_encode(['server_id' => 1, 'hosting_plan_id' => 2, 'reseller' => false]),
    ]);
    $data = [
        'server_id' => 1,
        'hosting_plan_id' => 2,
        'reseller' => false,
        'sld' => 'great',
        'tld' => 'com',
    ];

    $service->validateOrderData($data, $product);
    expect(true)->toBeTrue();
});

test('getOrderableHpPairs returns only plans referenced by enabled products', function (): void {
    $service = new Service();

    $hostingProduct = createEntity(Box\Mod\Product\Entity\Product::class, [
        'config' => json_encode(['server_id' => 1, 'hosting_plan_id' => 3]),
    ]);
    $unrelatedProduct = createEntity(Box\Mod\Product\Entity\Product::class, [
        'config' => '{}',
    ]);

    $plan = new Model_ServiceHostingHp();
    $plan->loadBean(new Tests\Helpers\DummyBean());
    $plan->id = 3;
    $plan->name = 'Gold';

    $productRepo = Mockery::mock(Box\Mod\Product\Repository\ProductRepository::class);
    $productRepo->shouldReceive('findBy')
        ->once()
        ->with([
            'type' => Box\Mod\Product\Service::HOSTING,
            'active' => true,
            'status' => 'enabled',
            'isAddon' => false,
        ])
        ->andReturn([$hostingProduct, $unrelatedProduct]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')
        ->with(Box\Mod\Product\Entity\Product::class)
        ->andReturn($productRepo);

    $dbMock = Mockery::mock('\Box_Database');
    $dbMock->shouldReceive('find')
        ->once()
        ->with('ServiceHostingHp', 'id IN (:hp_id_0)', ['hp_id_0' => 3])
        ->andReturn([$plan]);

    $di = container();
    $di['em'] = $emMock;
    $di['db'] = $dbMock;
    $service->setDi($di);

    expect($service->getOrderableHpPairs())->toBe([3 => 'Gold']);
});

test('getOrderableHpPairs returns empty array when no products reference plans', function (): void {
    $service = new Service();

    $productRepo = Mockery::mock(Box\Mod\Product\Repository\ProductRepository::class);
    $productRepo->shouldReceive('findBy')->once()->andReturn([]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')
        ->with(Box\Mod\Product\Entity\Product::class)
        ->andReturn($productRepo);

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    expect($service->getOrderableHpPairs())->toBe([]);
});

test('refreshes provisioning defaults while preserving order choices', function (bool $hasService): void {
    $original = ['server_id' => 1, 'hosting_plan_id' => 2, 'sld' => 'example', 'tld' => '.com', 'password' => 'secret', 'import' => false, 'period' => '1Y'];
    $order = createEntity(Box\Mod\Order\Entity\Order::class, ['id' => 50, 'product_id' => 9, 'service_type' => 'hosting', 'status' => Box\Mod\Order\Entity\Order::STATUS_FAILED_SETUP, 'config' => json_encode($original)]);
    $product = createEntity(Box\Mod\Product\Entity\Product::class, ['config' => json_encode(['server_id' => 3, 'hosting_plan_id' => 4, 'reseller' => true, 'period' => '1M'])]);
    $server = Tests\Helpers\model(Model_ServiceHostingServer::class, ['id' => 3, 'ip' => '192.0.2.3']);
    $plan = Tests\Helpers\model(Model_ServiceHostingHp::class, ['id' => 4]);
    $model = $hasService ? Tests\Helpers\model(Model_ServiceHosting::class) : null;
    $orderService = Mockery::mock(Box\Mod\Order\Service::class);
    $orderService->shouldReceive('getOrderService')->once()->with($order)->andReturn($model);
    $orderService->shouldReceive('getConfig')->once()->with($order)->andReturn($original);
    $db = Mockery::mock(Box_Database::class);
    $db->shouldReceive('getExistingModelById')->with('ServiceHostingServer', 3, Mockery::type('string'))->once()->andReturn($server);
    $db->shouldReceive('getExistingModelById')->with('ServiceHostingHp', 4, Mockery::type('string'))->once()->andReturn($plan);
    if ($hasService) {
        $db->shouldReceive('store')->once()->with($model);
    } else {
        $db->shouldNotReceive('store');
    }
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('find')->once()->with(Box\Mod\Product\Entity\Product::class, 9)->andReturn($product);
    $em->shouldReceive('flush')->once();
    $di = container();
    $di['em'] = $em;
    $di['db'] = $db;
    $di['mod_service'] = $di->protect(fn () => $orderService);
    $service = new Service();
    $service->setDi($di);

    expect($service->refreshProductConfiguration($order))->toBeTrue();
    expect(json_decode($order->getConfig(), true))->toBe(array_replace($original, ['server_id' => 3, 'hosting_plan_id' => 4, 'reseller' => true]));
    if ($hasService) {
        expect($model->service_hosting_server_id)->toBe(3);
        expect($model->service_hosting_hp_id)->toBe(4);
        expect($model->ip)->toBe('192.0.2.3');
        expect(FOSSBilling\Tools::normalizeBoolean($model->reseller))->toBeTrue();
    }
})->with([true, false]);

test('rejects refreshing active hosting orders', function (): void {
    $service = new Service();
    $order = createEntity(Box\Mod\Order\Entity\Order::class, ['service_type' => 'hosting', 'status' => Box\Mod\Order\Entity\Order::STATUS_ACTIVE]);
    expect(fn (): bool => $service->refreshProductConfiguration($order))->toThrow(FOSSBilling\InformationException::class);
});

test('rejects refreshing a failed order with a saved username', function (): void {
    $order = createEntity(Box\Mod\Order\Entity\Order::class, ['service_type' => 'hosting', 'status' => Box\Mod\Order\Entity\Order::STATUS_FAILED_SETUP]);
    $model = Tests\Helpers\model(Model_ServiceHosting::class, ['username' => 'existing']);
    $orderService = Mockery::mock(Box\Mod\Order\Service::class);
    $orderService->shouldReceive('getOrderService')->once()->with($order)->andReturn($model);
    $di = container();
    $di['mod_service'] = $di->protect(fn () => $orderService);
    $service = new Service();
    $service->setDi($di);
    expect(fn (): bool => $service->refreshProductConfiguration($order))->toThrow(FOSSBilling\InformationException::class);
});

test('previews legacy hosting settings without writing', function (bool $hasUsername): void {
    $order = createEntity(Box\Mod\Order\Entity\Order::class, ['product_id' => 9, 'service_type' => 'hosting', 'status' => 'failed_setup']);
    $product = createEntity(Box\Mod\Product\Entity\Product::class, ['config' => json_encode(['server_id' => 3, 'hosting_plan_id' => 4, 'reseller' => true])]);
    $model = Tests\Helpers\model(Model_ServiceHosting::class, ['service_hosting_server_id' => 1, 'service_hosting_hp_id' => 2, 'reseller' => false, 'username' => $hasUsername ? 'existing' : null]);
    $orderService = Mockery::mock(Box\Mod\Order\Service::class);
    $orderService->shouldReceive('getOrderService')->with($order)->once()->andReturn($model);
    $orderService->shouldReceive('getConfig')->with($order)->once()->andReturn([]);
    $db = Mockery::mock(Box_Database::class);
    $db->shouldReceive('load')->with('ServiceHostingServer', 1)->once()->andReturn(Tests\Helpers\model(Model_ServiceHostingServer::class, ['id' => 1, 'name' => 'Old server']));
    $db->shouldReceive('load')->with('ServiceHostingServer', 3)->once()->andReturn(Tests\Helpers\model(Model_ServiceHostingServer::class, ['id' => 3, 'name' => 'New server']));
    $db->shouldReceive('load')->with('ServiceHostingHp', 2)->once()->andReturn(Tests\Helpers\model(Model_ServiceHostingHp::class, ['id' => 2, 'name' => 'Old plan']));
    $db->shouldReceive('load')->with('ServiceHostingHp', 4)->once()->andReturn(Tests\Helpers\model(Model_ServiceHostingHp::class, ['id' => 4, 'name' => 'New plan']));
    $db->shouldNotReceive('store');
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('find')->with(Box\Mod\Product\Entity\Product::class, 9)->once()->andReturn($product);
    $em->shouldNotReceive('flush');
    $di = container();
    $di['em'] = $em;
    $di['db'] = $db;
    $di['mod_service'] = $di->protect(fn () => $orderService);
    $service = new Service();
    $service->setDi($di);

    $preview = $service->previewProductConfiguration($order);
    expect($preview['current']['server_name'])->toBe('Old server');
    expect($preview['current']['hosting_plan_name'])->toBe('Old plan');
    expect($preview['current']['reseller'])->toBeFalse();
    expect($preview['proposed']['server_name'])->toBe('New server');
    expect($preview['proposed']['hosting_plan_name'])->toBe('New plan');
    expect($preview['proposed']['reseller'])->toBeTrue();
    expect($preview['can_refresh'])->toBe(!$hasUsername);
})->with([true, false]);

test('attachOrderConfig strips nested free domain keys from client input', function (): void {
    $service = new Service();
    $validatorMock = Mockery::mock(FOSSBilling\Validate::class);
    $validatorMock->shouldReceive('checkRequiredParamsForArray')->atLeast()->once();

    $di = container();
    $di['validator'] = $validatorMock;
    $service->setDi($di);

    $product = createEntity(Box\Mod\Product\Entity\Product::class, [
        'config' => json_encode(['server_id' => 1, 'hosting_plan_id' => 2]),
    ]);

    $data = [
        'period' => '1Y',
        'domain' => [
            'action' => 'register',
            'register_sld' => 'example',
            'register_tld' => '.com',
            'free_domain' => true,
            'free_transfer' => true,
            'free_tlds' => [],
            'free_domain_periods' => ['1Y'],
        ],
    ];

    $result = $service->attachOrderConfig($product, $data);

    expect($result['domain'])->not->toHaveKey('free_domain');
    expect($result['domain'])->not->toHaveKey('free_transfer');
    expect($result['domain'])->not->toHaveKey('free_tlds');
    expect($result['domain'])->not->toHaveKey('free_domain_periods');
    expect($result['domain'])->toHaveKey('action', 'register');
});

test('getDomainProductFromConfig drops client offer keys without product offer', function (): void {
    $service = new Service();
    $validatorMock = Mockery::mock(FOSSBilling\Validate::class);
    $validatorMock->shouldReceive('checkRequiredParamsForArray')->atLeast()->once();

    $domainProduct = createEntity(Box\Mod\Product\Entity\Product::class, ['type' => Box\Mod\Product\Service::DOMAIN]);
    $productService = Mockery::mock(Box\Mod\Product\Service::class);
    $productService->shouldReceive('getMainDomainProduct')->once()->andReturn($domainProduct);
    $domainService = Mockery::mock(Box\Mod\Servicedomain\Service::class);
    $domainService->shouldReceive('validateOrderData')->once()->andReturnNull();

    $di = container();
    $di['validator'] = $validatorMock;
    $di['mod_service'] = $di->protect(fn (string $name): object => match ($name) {
        'servicedomain' => $domainService,
        'product' => $productService,
        default => throw new RuntimeException('Unexpected service request ' . $name),
    });
    $service->setDi($di);

    $product = createEntity(Box\Mod\Product\Entity\Product::class, [
        'title' => 'Hosting',
        'config' => json_encode(['server_id' => 1, 'hosting_plan_id' => 2]),
    ]);

    $data = [
        'period' => '1Y',
        'domain' => [
            'action' => 'register',
            'register_sld' => 'example',
            'register_tld' => '.com',
            'register_years' => 1,
            'free_domain' => true,
            'free_domain_periods' => ['1Y'],
            'free_tlds' => [],
        ],
    ];

    $result = $service->getDomainProductFromConfig($product, $data);

    expect($result)->toBeArray();
    expect($result['config'])->not->toHaveKey('free_domain');
    expect($result['config'])->not->toHaveKey('free_domain_periods');
});
