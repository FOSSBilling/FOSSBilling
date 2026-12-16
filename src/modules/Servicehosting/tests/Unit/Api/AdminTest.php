<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use Box\Mod\Order\Entity\Order;
use Box\Mod\Order\Repository\OrderRepository;
use Box\Mod\Order\Service as OrderService;
use Box\Mod\Servicehosting\Api\Admin;
use Box\Mod\Servicehosting\Entity\ServiceHosting;
use Box\Mod\Servicehosting\Entity\ServiceHostingHp;
use Box\Mod\Servicehosting\Entity\ServiceHostingServer;
use Box\Mod\Servicehosting\Repository\ServiceHostingHpRepository;
use Box\Mod\Servicehosting\Repository\ServiceHostingRepository;
use Box\Mod\Servicehosting\Repository\ServiceHostingServerRepository;
use Box\Mod\Servicehosting\Service;
use Doctrine\ORM\EntityManagerInterface;

use function Tests\Helpers\container;
use function Tests\Helpers\createEntity;
use function Tests\Helpers\moduleService;
use function Tests\Helpers\setEntityId;

/**
 * @param array<class-string, Mockery\MockInterface> $repositories
 */
function serviceHostingAdminEmWith(array $repositories): EntityManagerInterface
{
    $em = Mockery::mock(EntityManagerInterface::class);
    foreach ($repositories as $entityClass => $repository) {
        $repository->shouldIgnoreMissing();
        $em->shouldReceive('getRepository')->with($entityClass)->andReturn($repository);
    }
    $em->shouldIgnoreMissing();

    return $em;
}

afterEach(function (): void {
    Mockery::close();
});

test('testGetDi', function (): void {
    $api = apiEndpoint(new Admin());
    $di = container();
    $api->setDi($di);
    $getDi = $api->getDi();
    expect($getDi)->toBe($di);
});

test('testChangePlan', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'plan_id' => 1,
    ];

    $getServiceReturnValue = [createEntity(Order::class), new ServiceHosting()];
    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());

    $apiMock
    ->shouldReceive('_getService')
    ->atLeast()->once()
    ->andReturn($getServiceReturnValue);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock
    ->shouldReceive('changeAccountPlan')
    ->atLeast()->once()
    ->andReturn(true);

    $hpRepo = Mockery::mock(ServiceHostingHpRepository::class);
    $hpRepo->shouldReceive('find')->atLeast()->once()->andReturn(new ServiceHostingHp());

    $emMock = serviceHostingAdminEmWith([ServiceHostingHp::class => $hpRepo]);

    $di = container();
    $di['em'] = $emMock;

    $apiMock->setDi($di);
    $apiMock->setService($serviceMock);

    $result = $apiMock->change_plan($data);
    expect($result)->toBeBool();
    expect($result)->toBeTrue();
});

test('testChangePlanMissingPlanId', function (): void {
    $adminApi = apiEndpoint(new Admin());

    $dispatcher = new FOSSBilling\Core\Api\Dispatcher();

    expect(fn () => $dispatcher->validateRequiredParams($adminApi, 'change_plan', []))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'plan_id is missing');
});

test('testChangeUsername', function (): void {
    $api = apiEndpoint(new Admin());
    $getServiceReturnValue = [createEntity(Order::class), new ServiceHosting()];
    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());

    $apiMock
    ->shouldReceive('_getService')
    ->atLeast()->once()
    ->andReturn($getServiceReturnValue);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock
    ->shouldReceive('changeAccountUsername')
    ->atLeast()->once()
    ->andReturn(true);

    $apiMock->setService($serviceMock);

    $result = $apiMock->change_username([]);
    expect($result)->toBeBool();
    expect($result)->toBeTrue();
});

test('testChangeIp', function (): void {
    $api = apiEndpoint(new Admin());
    $getServiceReturnValue = [createEntity(Order::class), new ServiceHosting()];
    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());

    $apiMock
    ->shouldReceive('_getService')
    ->atLeast()->once()
    ->andReturn($getServiceReturnValue);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock
    ->shouldReceive('changeAccountIp')
    ->atLeast()->once()
    ->andReturn(true);

    $apiMock->setService($serviceMock);

    $result = $apiMock->change_ip([]);
    expect($result)->toBeBool();
    expect($result)->toBeTrue();
});

test('testChangeDomain', function (): void {
    $api = apiEndpoint(new Admin());
    $getServiceReturnValue = [createEntity(Order::class), new ServiceHosting()];
    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());

    $apiMock
    ->shouldReceive('_getService')
    ->atLeast()->once()
    ->andReturn($getServiceReturnValue);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock
    ->shouldReceive('changeAccountDomain')
    ->atLeast()->once()
    ->andReturn(true);

    $apiMock->setService($serviceMock);

    $result = $apiMock->change_domain([]);
    expect($result)->toBeBool();
    expect($result)->toBeTrue();
});

test('testChangePassword', function (): void {
    $api = apiEndpoint(new Admin());
    $getServiceReturnValue = [createEntity(Order::class), new ServiceHosting()];
    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());

    $apiMock
    ->shouldReceive('_getService')
    ->atLeast()->once()
    ->andReturn($getServiceReturnValue);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock
    ->shouldReceive('changeAccountPassword')
    ->atLeast()->once()
    ->andReturn(true);

    $apiMock->setService($serviceMock);

    $result = $apiMock->change_password([]);
    expect($result)->toBeBool();
    expect($result)->toBeTrue();
});

test('testSync', function (): void {
    $api = apiEndpoint(new Admin());
    $getServiceReturnValue = [createEntity(Order::class), new ServiceHosting()];
    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());

    $apiMock
    ->shouldReceive('_getService')
    ->atLeast()->once()
    ->andReturn($getServiceReturnValue);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock
    ->shouldReceive('sync')
    ->atLeast()->once()
    ->andReturn(true);

    $apiMock->setService($serviceMock);

    $result = $apiMock->sync([]);
    expect($result)->toBeBool();
    expect($result)->toBeTrue();
});

test('testUpdate', function (): void {
    $api = apiEndpoint(new Admin());
    $getServiceReturnValue = [createEntity(Order::class), new ServiceHosting()];
    $apiMock = apiEndpoint(Mockery::mock(Admin::class)->makePartial());

    $apiMock
    ->shouldReceive('_getService')
    ->atLeast()->once()
    ->andReturn($getServiceReturnValue);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock
    ->shouldReceive('update')
    ->atLeast()->once()
    ->andReturn(true);

    $apiMock->setService($serviceMock);

    $result = $apiMock->update([]);
    expect($result)->toBeBool();
    expect($result)->toBeTrue();
});

test('testManagerGetPairs', function (): void {
    $api = apiEndpoint(new Admin());
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock
    ->shouldReceive('getServerManagers')
    ->atLeast()->once()
    ->andReturn([]);

    $api->setService($serviceMock);

    $result = $api->manager_get_pairs([]);
    expect($result)->toBeArray();
});

test('testServerGetPairs', function (): void {
    $api = apiEndpoint(new Admin());
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock
    ->shouldReceive('getServerPairs')
    ->atLeast()->once()
    ->andReturn([]);

    $api->setService($serviceMock);

    $result = $api->server_get_pairs([]);
    expect($result)->toBeArray();
});

test('testAccountGetList', function (): void {
    $api = apiEndpoint(new Admin());
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock
    ->shouldReceive('getAccountsSearchQuery')
    ->atLeast()->once()
    ->andReturn(['SQLstring', []]);
    $serviceMock
    ->shouldReceive('getAccountsBatchForApi')
    ->once()
    ->with([['id' => 1]], Mockery::type('object'))
    ->andReturn([['id' => 1, 'order' => null]]);

    $pagerMock = Mockery::mock(FOSSBilling\Core\Pagination\Service::class)->makePartial();
    $pagerMock
    ->shouldReceive('getPaginatedResultSet')
    ->atLeast()->once()
    ->andReturn(['list' => [['id' => 1]]]);

    $di = container();
    $di['em']->shouldReceive('getConnection')->never();
    $di['mod_service'] = $di->protect(moduleService());
    $di['pager'] = $pagerMock;

    $api->setDi($di);
    $api->setService($serviceMock);

    $result = $api->account_get_list([]);
    expect($result['list'])->toBe([['id' => 1, 'order' => null]]);
});

test('testServerGetList', function (): void {
    $api = apiEndpoint(new Admin());
    $server = setEntityId(new ServiceHostingServer(), 1);
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock
    ->shouldReceive('getServersSearchQuery')
    ->atLeast()->once()
    ->andReturn(['SQLstring', []]);
    $serviceMock
    ->shouldReceive('toHostingServerApiArray')
    ->once()
    ->with($server, false, Mockery::type('object'))
    ->andReturn(['id' => 1]);

    $pagerMock = Mockery::mock(FOSSBilling\Core\Pagination\Service::class)->makePartial();
    $pagerMock
    ->shouldReceive('getPaginatedResultSet')
    ->atLeast()->once()
    ->andReturn(['list' => [['id' => 1]]]);

    $serverRepo = Mockery::mock(ServiceHostingServerRepository::class);
    $serverRepo->shouldReceive('findBy')->once()->with(['id' => [1]])->andReturn([$server]);

    $di = container();
    $di['pager'] = $pagerMock;
    $di['em'] = serviceHostingAdminEmWith([ServiceHostingServer::class => $serverRepo]);

    $api->setDi($di);
    $api->setService($serviceMock);

    $result = $api->server_get_list([]);
    expect($result['list'])->toBe([['id' => 1]]);
});

test('server creation only overrides the provisioning default for an explicit choice', function (string $choice, array $config): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'name' => 'test',
        'ip' => '1.1.1.1',
        'manager' => 'CWP',
        'async_provisioning' => $choice,
    ];

    $newServerId = 1;

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock
        ->shouldReceive('createServer')
        ->once()
        ->with('test', '1.1.1.1', 'CWP', $data + ['config' => $config + ['userprefix' => null, 'tls_verify' => true]])
        ->andReturn($newServerId);

    $di = container();
    $api->setDi($di);

    $api->setService($serviceMock);

    $result = $api->server_create($data);
    expect($result)->toBeInt();
    expect($result)->toBe($newServerId);
})->with([
    'automatic' => ['auto', []],
    'disabled' => ['0', ['async_provisioning' => false]],
]);

test('testServerGet', function (): void {
    $api = apiEndpoint(new Admin());
    $data['id'] = 1;

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock
    ->shouldReceive('toHostingServerApiArray')
    ->atLeast()->once()
    ->andReturn([]);

    $serverRepo = Mockery::mock(ServiceHostingServerRepository::class);
    $serverRepo->shouldReceive('find')->atLeast()->once()->andReturn(new ServiceHostingServer());

    $emMock = serviceHostingAdminEmWith([ServiceHostingServer::class => $serverRepo]);

    $di = container();
    $di['em'] = $emMock;
    $api->setDi($di);
    $api->setService($serviceMock);

    $result = $api->server_get($data);
    expect($result)->toBeArray();
});

test('testServerDelete', function (): void {
    $api = apiEndpoint(new Admin());
    // Test case 1: Server can be deleted
    $data['id'] = 1;

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock
    ->shouldReceive('deleteServer')
    ->atLeast()->once()
    ->andReturn(true);

    $serverRepo = Mockery::mock(ServiceHostingServerRepository::class);
    $serverEntity = new ServiceHostingServer();
    $serverRepo->shouldReceive('find')->atLeast()->once()->andReturn($serverEntity);

    $serviceHostingRepo = Mockery::mock(ServiceHostingRepository::class);
    $serviceHostingRepo->shouldReceive('count')->once()->with(['serviceHostingServer' => $serverEntity])->andReturn(0);

    $emMock = serviceHostingAdminEmWith([
        ServiceHostingServer::class => $serverRepo,
        ServiceHosting::class => $serviceHostingRepo,
    ]);

    $di = container();
    $di['em'] = $emMock;
    $api->setDi($di);
    $api->setService($serviceMock);

    $result = $api->server_delete($data);
    expect($result)->toBeTrue();

    // Test case 2: Server is used by service_hostings and cannot be deleted
    $data['id'] = 2;

    $serverRepo2 = Mockery::mock(ServiceHostingServerRepository::class);
    $serverEntity2 = new ServiceHostingServer();
    $serverRepo2->shouldReceive('find')->atLeast()->once()->andReturn($serverEntity2);

    $serviceHostingRepo2 = Mockery::mock(ServiceHostingRepository::class);
    $serviceHostingRepo2->shouldReceive('count')->once()->with(['serviceHostingServer' => $serverEntity2])->andReturn(1);

    $serviceMock
        ->shouldReceive('getServerUsageStats')
        ->once()->with($serverEntity2)
        ->andReturn(['total' => 1, 'active' => 1, 'orphaned' => 0, 'orphanedIds' => []]);

    $emMock2 = serviceHostingAdminEmWith([
        ServiceHostingServer::class => $serverRepo2,
        ServiceHosting::class => $serviceHostingRepo2,
    ]);

    $di = container();
    $di['em'] = $emMock2;
    $api->setDi($di);

    // Now, we expect an exception to be thrown because the server is used by service_hostings
    $this->expectException(FOSSBilling\Core\Exception\BaseException::class);
    $this->expectExceptionCode(704);

    $api->server_delete($data);
});

test('testServerDeleteOrphanWithoutForce', function (): void {
    $api = apiEndpoint(new Admin());
    $serverEntity = new ServiceHostingServer();

    $serverRepo = Mockery::mock(ServiceHostingServerRepository::class);
    $serverRepo->shouldReceive('find')->andReturn($serverEntity);

    $serviceHostingRepo = Mockery::mock(ServiceHostingRepository::class);
    $serviceHostingRepo->shouldReceive('count')->once()->with(['serviceHostingServer' => $serverEntity])->andReturn(2);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock
        ->shouldReceive('getServerUsageStats')->once()->with($serverEntity)
        ->andReturn(['total' => 2, 'active' => 0, 'orphaned' => 2, 'orphanedIds' => [1, 2]]);
    $serviceMock->shouldNotReceive('detachOrphanedServerUsages');
    $serviceMock->shouldNotReceive('deleteServer');

    $emMock = serviceHostingAdminEmWith([
        ServiceHostingServer::class => $serverRepo,
        ServiceHosting::class => $serviceHostingRepo,
    ]);

    $di = container();
    $di['em'] = $emMock;
    $api->setDi($di);
    $api->setService($serviceMock);

    expect(fn (): bool => $api->server_delete(['id' => 1]))->toThrow(FOSSBilling\Core\Exception\BaseException::class, 'orphaned');
});

test('testServerDeleteOrphanWithForce', function (): void {
    $api = apiEndpoint(new Admin());
    $serverEntity = new ServiceHostingServer();

    $serverRepo = Mockery::mock(ServiceHostingServerRepository::class);
    $serverRepo->shouldReceive('find')->andReturn($serverEntity);

    $serviceHostingRepo = Mockery::mock(ServiceHostingRepository::class);
    $serviceHostingRepo->shouldReceive('count')->once()->with(['serviceHostingServer' => $serverEntity])->andReturn(2);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock
        ->shouldReceive('getServerUsageStats')->once()->with($serverEntity)
        ->andReturn(['total' => 2, 'active' => 0, 'orphaned' => 2, 'orphanedIds' => [1, 2]]);
    $serviceMock
        ->shouldReceive('detachOrphanedServerUsages')->once()->with($serverEntity)->andReturn(2);
    $serviceMock
        ->shouldReceive('deleteServer')->once()->with($serverEntity)->andReturn(true);

    $emMock = serviceHostingAdminEmWith([
        ServiceHostingServer::class => $serverRepo,
        ServiceHosting::class => $serviceHostingRepo,
    ]);

    $di = container();
    $di['em'] = $emMock;
    $api->setDi($di);
    $api->setService($serviceMock);

    expect($api->server_delete(['id' => 1, 'force' => true]))->toBeTrue();
});

test('testServerDeleteActiveStillBlockedWithForce', function (): void {
    $api = apiEndpoint(new Admin());
    $serverEntity = new ServiceHostingServer();

    $serverRepo = Mockery::mock(ServiceHostingServerRepository::class);
    $serverRepo->shouldReceive('find')->andReturn($serverEntity);

    $serviceHostingRepo = Mockery::mock(ServiceHostingRepository::class);
    $serviceHostingRepo->shouldReceive('count')->once()->with(['serviceHostingServer' => $serverEntity])->andReturn(2);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock
        ->shouldReceive('getServerUsageStats')->once()->with($serverEntity)
        ->andReturn(['total' => 2, 'active' => 1, 'orphaned' => 1, 'orphanedIds' => [2]]);
    $serviceMock->shouldNotReceive('detachOrphanedServerUsages');
    $serviceMock->shouldNotReceive('deleteServer');

    $emMock = serviceHostingAdminEmWith([
        ServiceHostingServer::class => $serverRepo,
        ServiceHosting::class => $serviceHostingRepo,
    ]);

    $di = container();
    $di['em'] = $emMock;
    $api->setDi($di);
    $api->setService($serviceMock);

    expect(fn (): bool => $api->server_delete(['id' => 1, 'force' => true]))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class, 'used by 1 service hostings');
});

test('testServerUpdate', function (): void {
    $api = apiEndpoint(new Admin());
    $data = ['id' => 1, 'manager' => 'Plesk', 'tls_verify' => '0'];
    $serverModel = (new ServiceHostingServer())->setManager('Hestia')->setConfig(['async_provisioning' => true, 'userprefix' => 'hosting']);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock
    ->shouldReceive('updateServer')
    ->with($serverModel, $data + ['config' => ['tls_verify' => false]])
    ->atLeast()->once()
    ->andReturn(true);
    $serviceMock
    ->shouldReceive('getServerManager')
    ->atLeast()->once()
    ->andReturn(new FOSSBilling\Extension\Manager\Custom\Custom([]));

    $serverRepo = Mockery::mock(ServiceHostingServerRepository::class);
    $serverRepo->shouldReceive('find')->atLeast()->once()->andReturn($serverModel);

    $emMock = serviceHostingAdminEmWith([ServiceHostingServer::class => $serverRepo]);

    $di = container();
    $di['em'] = $emMock;
    $api->setDi($di);
    $api->setService($serviceMock);

    $result = $api->server_update($data);
    expect($result)->toBeBool();
    expect($result)->toBeTrue();
});

test('testServerUpdateSurfacesServerManagerErrorsAsInformationException', function (): void {
    $api = apiEndpoint(new Admin());
    $data['id'] = 1;

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock
    ->shouldReceive('updateServer')
    ->atLeast()->once()
    ->andReturn(true);
    $serviceMock
    ->shouldReceive('getServerManager')
    ->atLeast()->once()
    ->andThrow(new FOSSBilling\Core\Extension\Contract\Server\Exception('Server manager is not fully configured.'));

    $serverModel = new ServiceHostingServer();
    $serverRepo = Mockery::mock(ServiceHostingServerRepository::class);
    $serverRepo->shouldReceive('find')->atLeast()->once()->andReturn($serverModel);

    $emMock = serviceHostingAdminEmWith([ServiceHostingServer::class => $serverRepo]);

    $di = container();
    $di['em'] = $emMock;
    $api->setDi($di);
    $api->setService($serviceMock);

    expect(fn (): bool => $api->server_update($data))->toThrow(FOSSBilling\Core\Exception\InformationException::class);
});

test('testServerTestConnection', function (): void {
    $api = apiEndpoint(new Admin());
    $data['id'] = 1;

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock
    ->shouldReceive('testConnection')
    ->atLeast()->once()
    ->andReturn(true);

    $serverRepo = Mockery::mock(ServiceHostingServerRepository::class);
    $serverRepo->shouldReceive('find')->atLeast()->once()->andReturn(new ServiceHostingServer());

    $emMock = serviceHostingAdminEmWith([ServiceHostingServer::class => $serverRepo]);

    $di = container();
    $di['em'] = $emMock;
    $api->setDi($di);
    $api->setService($serviceMock);

    $result = $api->server_test_connection($data);
    expect($result)->toBeBool();
    expect($result)->toBeTrue();
});

test('testHpGetPairs', function (): void {
    $api = apiEndpoint(new Admin());
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock
    ->shouldReceive('getHpPairs')
    ->atLeast()->once()
    ->andReturn([]);

    $api->setService($serviceMock);
    $result = $api->hp_get_pairs([]);
    expect($result)->toBeArray();
});

test('testHpGetList', function (): void {
    $api = apiEndpoint(new Admin());
    $hp = setEntityId(new ServiceHostingHp(), 1);
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock
    ->shouldReceive('getHpSearchQuery')
    ->atLeast()->once()
    ->andReturn(['SQLstring', []]);
    $serviceMock
    ->shouldReceive('toHostingHpApiArray')
    ->once()
    ->with($hp, false, Mockery::type('object'))
    ->andReturn(['id' => 1]);

    $pagerMock = Mockery::mock(FOSSBilling\Core\Pagination\Service::class)->makePartial();
    $pagerMock
    ->shouldReceive('getPaginatedResultSet')
    ->atLeast()->once()
    ->andReturn(['list' => [['id' => 1]]]);

    $hpRepo = Mockery::mock(ServiceHostingHpRepository::class);
    $hpRepo->shouldReceive('findBy')->once()->with(['id' => [1]])->andReturn([$hp]);

    $di = container();
    $di['pager'] = $pagerMock;
    $di['em'] = serviceHostingAdminEmWith([ServiceHostingHp::class => $hpRepo]);

    $api->setDi($di);
    $api->setService($serviceMock);

    $result = $api->hp_get_list([]);
    expect($result['list'])->toBe([['id' => 1]]);
});

test('testHpDelete', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
    ];

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock
    ->shouldReceive('deleteHp')
    ->atLeast()->once()
    ->andReturn(true);

    $hpRepo = Mockery::mock(ServiceHostingHpRepository::class);
    $hpEntity = new ServiceHostingHp();
    $hpRepo->shouldReceive('find')->atLeast()->once()->andReturn($hpEntity);

    $serviceHostingRepo = Mockery::mock(ServiceHostingRepository::class);
    $serviceHostingRepo->shouldReceive('count')->once()->with(['serviceHostingHp' => $hpEntity])->andReturn(0);

    $emMock = serviceHostingAdminEmWith([
        ServiceHostingHp::class => $hpRepo,
        ServiceHosting::class => $serviceHostingRepo,
    ]);

    $di = container();
    $di['em'] = $emMock;
    $api->setDi($di);
    $api->setService($serviceMock);

    // Add a try-catch block to handle the exception thrown in the hp_delete function
    try {
        $result = $api->hp_delete($data);

        // If the function doesn't throw an exception, then the test should assert the result
        expect($result)->toBeBool();
        expect($result)->toBeTrue();
    } catch (FOSSBilling\Core\Exception\BaseException $e) {
        // If the function throws an exception, the test should fail
        $this->fail('Exception thrown: ' . $e->getMessage());
    }
});

test('testHpDeleteOrphanWithForce', function (): void {
    $api = apiEndpoint(new Admin());
    $hpEntity = new ServiceHostingHp();

    $hpRepo = Mockery::mock(ServiceHostingHpRepository::class);
    $hpRepo->shouldReceive('find')->andReturn($hpEntity);

    $serviceHostingRepo = Mockery::mock(ServiceHostingRepository::class);
    $serviceHostingRepo->shouldReceive('count')->once()->with(['serviceHostingHp' => $hpEntity])->andReturn(1);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock
        ->shouldReceive('getHpUsageStats')->once()->with($hpEntity)
        ->andReturn(['total' => 1, 'active' => 0, 'orphaned' => 1, 'orphanedIds' => [5]]);
    $serviceMock
        ->shouldReceive('detachOrphanedHpUsages')->once()->with($hpEntity)->andReturn(1);
    $serviceMock
        ->shouldReceive('deleteHp')->once()->with($hpEntity)->andReturn(true);

    $emMock = serviceHostingAdminEmWith([
        ServiceHostingHp::class => $hpRepo,
        ServiceHosting::class => $serviceHostingRepo,
    ]);

    $di = container();
    $di['em'] = $emMock;
    $api->setDi($di);
    $api->setService($serviceMock);

    expect($api->hp_delete(['id' => 1, 'force' => true]))->toBeTrue();
});

test('testHpDeleteOrphanWithoutForce', function (): void {
    $api = apiEndpoint(new Admin());
    $hpEntity = new ServiceHostingHp();

    $hpRepo = Mockery::mock(ServiceHostingHpRepository::class);
    $hpRepo->shouldReceive('find')->andReturn($hpEntity);

    $serviceHostingRepo = Mockery::mock(ServiceHostingRepository::class);
    $serviceHostingRepo->shouldReceive('count')->once()->with(['serviceHostingHp' => $hpEntity])->andReturn(1);

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock
        ->shouldReceive('getHpUsageStats')->once()->with($hpEntity)
        ->andReturn(['total' => 1, 'active' => 0, 'orphaned' => 1, 'orphanedIds' => [5]]);
    $serviceMock->shouldNotReceive('detachOrphanedHpUsages');
    $serviceMock->shouldNotReceive('deleteHp');

    $emMock = serviceHostingAdminEmWith([
        ServiceHostingHp::class => $hpRepo,
        ServiceHosting::class => $serviceHostingRepo,
    ]);

    $di = container();
    $di['em'] = $emMock;
    $api->setDi($di);
    $api->setService($serviceMock);

    expect(fn (): bool => $api->hp_delete(['id' => 1]))->toThrow(FOSSBilling\Core\Exception\BaseException::class, 'orphaned');
});

test('testHpGet', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
    ];

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock
    ->shouldReceive('toHostingHpApiArray')
    ->atLeast()->once()
    ->andReturn([]);

    $hpRepo = Mockery::mock(ServiceHostingHpRepository::class);
    $hpRepo->shouldReceive('find')->atLeast()->once()->andReturn(new ServiceHostingHp());

    $emMock = serviceHostingAdminEmWith([ServiceHostingHp::class => $hpRepo]);

    $di = container();
    $di['em'] = $emMock;
    $api->setDi($di);
    $api->setService($serviceMock);

    $result = $api->hp_get($data);
    expect($result)->toBeArray();
});

test('testHpUpdate', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'id' => 1,
    ];

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock
    ->shouldReceive('updateHp')
    ->atLeast()->once()
    ->andReturn(true);

    $hpRepo = Mockery::mock(ServiceHostingHpRepository::class);
    $hpRepo->shouldReceive('find')->atLeast()->once()->andReturn(new ServiceHostingHp());

    $emMock = serviceHostingAdminEmWith([ServiceHostingHp::class => $hpRepo]);

    $di = container();
    $di['em'] = $emMock;
    $api->setDi($di);
    $api->setService($serviceMock);

    $result = $api->hp_update($data);
    expect($result)->toBeBool();
    expect($result)->toBeTrue();
});

test('testHpCreate', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'name' => 'test',
    ];

    $newHpId = 2;

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock
    ->shouldReceive('createHp')
    ->atLeast()->once()
    ->andReturn($newHpId);

    $di = container();
    $api->setDi($di);

    $api->setService($serviceMock);

    $result = $api->hp_create($data);
    expect($result)->toBeInt();
    expect($result)->toBe($newHpId);
});

test('testGetService', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'order_id' => 1,
    ];

    $clientOrderModel = createEntity(Order::class);
    $orderRepoMock = Mockery::mock(OrderRepository::class);
    $orderRepoMock->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn($clientOrderModel);

    $model = new ServiceHosting();
    $orderServiceMock = Mockery::mock(OrderService::class);
    $orderServiceMock
    ->shouldReceive('getOrderService')
    ->atLeast()->once()
    ->andReturn($model);

    $di = container();
    $di['em']->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);

    $api->setDi($di);

    $result = $api->_getService($data);
    expect($result)->toBeArray();
    expect($result[0])->toBeInstanceOf(Order::class);
    expect($result[1])->toBeInstanceOf(ServiceHosting::class);
});

test('testGetServiceOrderNotActivated', function (): void {
    $api = apiEndpoint(new Admin());
    $data = [
        'order_id' => 1,
    ];

    $clientOrderModel = createEntity(Order::class);
    $orderRepoMock = Mockery::mock(OrderRepository::class);
    $orderRepoMock->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn($clientOrderModel);

    $model = null;
    $orderServiceMock = Mockery::mock(OrderService::class);
    $orderServiceMock
    ->shouldReceive('getOrderService')
    ->atLeast()->once()
    ->andReturn($model);

    $di = container();
    $di['em']->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);
    $api->setDi($di);

    $this->expectException(FOSSBilling\Core\Exception\BaseException::class);
    $this->expectExceptionMessage('Order is not activated');
    $api->_getService($data);
});

test('refreshes configuration for an order without requiring an existing service', function (): void {
    $order = createEntity(Order::class, ['id' => 50]);
    $repo = Mockery::mock(OrderRepository::class);
    $repo->shouldReceive('find')->once()->with(50)->andReturn($order);
    $di = container();
    $di['em'] = serviceHostingAdminEmWith([Order::class => $repo]);
    $service = Mockery::mock(Service::class);
    $service->shouldReceive('refreshProductConfiguration')->once()->with($order)->andReturn(true);
    $api = apiEndpoint(new Admin());
    $api->setDi($di);
    $api->setService($service);
    expect($api->refresh_product_config(['order_id' => 50]))->toBeTrue();
});

test('previews configuration without requiring an existing service', function (): void {
    $order = createEntity(Order::class, ['id' => 50]);
    $repo = Mockery::mock(OrderRepository::class);
    $repo->shouldReceive('find')->once()->with(50)->andReturn($order);
    $di = container();
    $di['em'] = serviceHostingAdminEmWith([Order::class => $repo]);
    $service = Mockery::mock(Service::class);
    $preview = ['current' => [], 'proposed' => [], 'can_refresh' => false, 'has_saved_username' => true];
    $service->shouldReceive('previewProductConfiguration')->once()->with($order)->andReturn($preview);
    $api = apiEndpoint(new Admin());
    $api->setDi($di);
    $api->setService($service);
    expect($api->refresh_product_config_preview(['order_id' => 50]))->toBe($preview);
});
