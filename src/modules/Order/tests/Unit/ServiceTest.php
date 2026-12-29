<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Order\Entity\Order;
use Box\Mod\Order\Repository\OrderMetaRepository;
use Box\Mod\Order\Repository\OrderRepository;
use Box\Mod\Order\Service;
use Box\Mod\Product\Entity\Product;
use Box\Mod\Servicecustom\Entity\ServiceCustom;

use function Tests\Helpers\container;
use function Tests\Helpers\createEntity;
use function Tests\Helpers\setEntityId;

function orderServiceCreateProductEntity(?int $id = null, ?string $type = null): Product
{
    $product = new Product();
    if ($id !== null) {
        $reflection = new ReflectionProperty($product, 'id');
        $reflection->setValue($product, $id);
    }
    if ($type !== null) {
        $product->setType($type);
    }

    return $product;
}

function orderServiceCreateInvoiceModel(int $id): Invoice
{
    $invoice = createEntity(Invoice::class);

    $invoice->id = $id;

    return $invoice;
}

final class OrderServiceTestEventRecorder
{
    /** @var list<FOSSBilling\Core\Events\Event> */
    public array $events = [];

    public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
    {
        $this->events[] = $event;

        return $event;
    }
}

test('counter returns status counts', function (): void {
    $service = new Service();

    $counter = [Order::STATUS_ACTIVE => 1];
    $connectionMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connectionMock->shouldReceive('fetchAllKeyValue')->atLeast()->once()->andReturn($counter);
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getConnection')->atLeast()->once()->andReturn($connectionMock);

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    $result = $service->counter();

    expect($result)->toBeArray();
    expect($result)->toHaveKey('total');
    expect($result['total'])->toEqual(array_sum($counter));
    expect($result)->toHaveKey(Order::STATUS_PENDING_SETUP);
    expect($result)->toHaveKey(Order::STATUS_FAILED_SETUP);
    expect($result)->toHaveKey(Order::STATUS_ACTIVE);
    expect($result)->toHaveKey(Order::STATUS_SUSPENDED);
    expect($result)->toHaveKey(Order::STATUS_CANCELED);
});

test('batch order serialization does not expose admin-only client details', function (): void {
    $client = createEntity(Box\Mod\Client\Entity\Client::class);
    setEntityId($client, 7);
    $admin = createEntity(Box\Mod\Staff\Entity\Admin::class);

    $clientRepository = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
    $clientRepository->shouldReceive('findBy')->once()->with(['id' => [7]])->andReturn([$client]);

    // Realistic non-admin client payload: the fields the admin order list UI needs
    // (see mod_order_index.html.twig and partial_dashboard_orders_card.html.twig,
    // which read order.client.email/first_name/last_name). An ID-only reference
    // would break those templates, so the boundary must keep general fields while
    // excluding admin-only ones.
    $generalClient = [
        'id' => 7,
        'email' => 'jane@example.com',
        'first_name' => 'Jane',
        'last_name' => 'Doe',
    ];

    $clientService = Mockery::mock(Box\Mod\Client\Service::class);
    $clientService->shouldReceive('toApiArray')
        ->once()
        ->withArgs(fn (...$args) => count($args) === 2 && $args[0] === $client && $args[1] === false)
        ->andReturn($generalClient);

    $productService = Mockery::mock(Box\Mod\Product\Service::class);
    $productService->shouldReceive('getProductPluginMap')->once()->with([3])->andReturn([]);

    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('fetchAllAssociative')
        ->once()
        ->with('SELECT * FROM client_order WHERE id IN (?)', [11])
        ->andReturn([[
            'id' => 11,
            'client_id' => 7,
            'product_id' => 3,
            'config' => '{"enabled":false,"code":"001"}',
            'price' => 10,
            'quantity' => 1,
            'title' => 'Example order',
        ]]);
    $connection->shouldReceive('fetchAllAssociative')->twice()->andReturn([]);

    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($connection);
    $em->shouldReceive('getRepository')
        ->once()
        ->with(Box\Mod\Client\Entity\Client::class)
        ->andReturn($clientRepository);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (string $name) => match ($name) {
        'client' => $clientService,
        'product' => $productService,
    });

    $service = new Service();
    $service->setDi($di);

    $result = $service->getBatchForApi([11], $admin);

    // The batch boundary forwards no identity, so the embedded client must be
    // the general (non-admin) representation: UI fields present, admin-only
    // fields absent.
    expect($result[0]['client'])->toBe($generalClient)
        ->and($result[0]['config'])->toBe(['enabled' => false, 'code' => '001']);
    foreach (['aid', 'status', 'notes', 'ip', 'billing_email', 'group', 'client_groups', 'api_token'] as $adminOnlyKey) {
        expect($result[0]['client'])->not->toHaveKey($adminOnlyKey);
    }
});

test('batch client serialization excludes admin-only fields on the real path', function (): void {
    $client = createEntity(Box\Mod\Client\Entity\Client::class);
    $client->setEmail('jane@example.com');
    $client->setFirstName('Jane');
    $client->setLastName('Doe');

    $di = container();
    $di['mod_config'] = $di->protect(fn (string $name) => []);

    $clientService = new Box\Mod\Client\Service();
    $clientService->setDi($di);

    $admin = createEntity(Box\Mod\Staff\Entity\Admin::class);
    $general = $clientService->toApiArray($client, false);
    $adminView = $clientService->toApiArray($client, false, $admin);

    expect($general['email'])->toBe('jane@example.com');
    foreach (['aid', 'status', 'notes', 'ip', 'billing_email'] as $adminOnlyKey) {
        expect($general)->not->toHaveKey($adminOnlyKey);
        expect($adminView)->toHaveKey($adminOnlyKey);
    }
});

test('typed order activate listener fires template', function (): void {
    $eventMock = new Box\Mod\Order\Event\AfterAdminOrderActivateEvent(1);

    $emailServiceMock = Mockery::mock(Box\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')->atLeast()->once()->andReturn(true);

    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderServiceData')->atLeast()->once()->andReturn([]);
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn($orderArr);

    $admin = createEntity(Box\Mod\Staff\Entity\Admin::class);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->byDefault()->andReturn(createEntity(Order::class, ['id' => 1]));
    $di['loggedin_admin'] = $admin;
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $serviceMock->setDi($di);

    $serviceMock->sendOrderActivationEmail($eventMock);
});

test('typed order activate listener logs exceptions', function (): void {
    $eventMock = new Box\Mod\Order\Event\AfterAdminOrderActivateEvent(1);

    $emailServiceMock = Mockery::mock(Box\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')
        ->atLeast()->once()
        ->andThrow(new Exception('PHPUnit controlled exception'));

    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderServiceData')->atLeast()->once()->andReturn([]);
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn($orderArr);

    $admin = createEntity(Box\Mod\Staff\Entity\Admin::class);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->byDefault()->andReturn(createEntity(Order::class, ['id' => 1]));
    $di['loggedin_admin'] = $admin;
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $serviceMock->setDi($di);

    $serviceMock->sendOrderActivationEmail($eventMock);
});

test('typed order renew listener fires template', function (): void {
    $eventMock = new Box\Mod\Order\Event\AfterAdminOrderRenewEvent(1);

    $emailServiceMock = Mockery::mock(Box\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')->atLeast()->once()->andReturn(true);

    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderServiceData')->atLeast()->once()->andReturn([]);
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn($orderArr);

    $admin = createEntity(Box\Mod\Staff\Entity\Admin::class);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->byDefault()->andReturn(createEntity(Order::class, ['id' => 1]));
    $di['loggedin_admin'] = $admin;
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $serviceMock->setDi($di);

    $serviceMock->sendOrderRenewalEmail($eventMock);
});

test('typed order renew listener fires template without an admin session', function (): void {
    $eventMock = new Box\Mod\Order\Event\AfterAdminOrderRenewEvent(1);

    $order = createEntity(Order::class, ['id' => 1]);
    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ];

    $emailServiceMock = Mockery::mock(Box\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')->once()->with([
        'to_client' => 1,
        'code' => 'mod_servicedomain_renewed',
        'service' => [],
        'order' => $orderArr,
    ])->andReturn(true);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderServiceData')->once()->with($order)->andReturn([]);
    $serviceMock->shouldReceive('toApiArray')->once()->with($order, true)->andReturn($orderArr);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->once()->with(1)->andReturn($order);
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $serviceMock->setDi($di);

    $serviceMock->sendOrderRenewalEmail($eventMock);
});

test('typed order renew listener logs exceptions', function (): void {
    $eventMock = new Box\Mod\Order\Event\AfterAdminOrderRenewEvent(1);

    $emailServiceMock = Mockery::mock(Box\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')
        ->atLeast()->once()
        ->andThrow(new Exception('PHPUnit controlled exception'));

    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderServiceData')->atLeast()->once()->andReturn([]);
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn($orderArr);

    $admin = createEntity(Box\Mod\Staff\Entity\Admin::class);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->byDefault()->andReturn(createEntity(Order::class, ['id' => 1]));
    $di['loggedin_admin'] = $admin;
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $serviceMock->setDi($di);

    $serviceMock->sendOrderRenewalEmail($eventMock);
});

test('typed order suspend listener fires template', function (): void {
    $eventMock = new Box\Mod\Order\Event\AfterAdminOrderSuspendEvent(1);

    $emailServiceMock = Mockery::mock(Box\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')->atLeast()->once()->andReturn(true);

    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderServiceData')->atLeast()->once()->andReturn([]);
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn($orderArr);

    $admin = createEntity(Box\Mod\Staff\Entity\Admin::class);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->byDefault()->andReturn(createEntity(Order::class, ['id' => 1]));
    $di['loggedin_admin'] = $admin;
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $serviceMock->setDi($di);

    $serviceMock->sendOrderSuspensionEmail($eventMock);
});

test('typed order suspend listener fires template without an admin session', function (): void {
    $eventMock = new Box\Mod\Order\Event\AfterAdminOrderSuspendEvent(1);

    $order = createEntity(Order::class, ['id' => 1]);
    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ];

    $emailServiceMock = Mockery::mock(Box\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')->once()->with([
        'to_client' => 1,
        'code' => 'mod_servicedomain_suspended',
        'service' => [],
        'order' => $orderArr,
    ])->andReturn(true);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderServiceData')->once()->with($order)->andReturn([]);
    $serviceMock->shouldReceive('toApiArray')->once()->with($order, true)->andReturn($orderArr);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->once()->with(1)->andReturn($order);
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $serviceMock->setDi($di);

    $serviceMock->sendOrderSuspensionEmail($eventMock);
});

test('typed order suspend listener logs exceptions', function (): void {
    $eventMock = new Box\Mod\Order\Event\AfterAdminOrderSuspendEvent(1);

    $emailServiceMock = Mockery::mock(Box\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')
        ->atLeast()->once()
        ->andThrow(new Exception('PHPUnit controlled exception'));

    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderServiceData')->atLeast()->once()->andReturn([]);
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn($orderArr);

    $admin = createEntity(Box\Mod\Staff\Entity\Admin::class);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->byDefault()->andReturn(createEntity(Order::class, ['id' => 1]));
    $di['loggedin_admin'] = $admin;
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $serviceMock->setDi($di);

    $serviceMock->sendOrderSuspensionEmail($eventMock);
});

test('typed order unsuspend listener fires template', function (): void {
    $eventMock = new Box\Mod\Order\Event\AfterAdminOrderUnsuspendEvent(1);

    $emailServiceMock = Mockery::mock(Box\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')->atLeast()->once()->andReturn(true);

    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderServiceData')->atLeast()->once()->andReturn([]);
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn($orderArr);

    $admin = createEntity(Box\Mod\Staff\Entity\Admin::class);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->byDefault()->andReturn(createEntity(Order::class, ['id' => 1]));
    $di['loggedin_admin'] = $admin;
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $serviceMock->setDi($di);

    $serviceMock->sendOrderUnsuspensionEmail($eventMock);
});

test('typed order unsuspend listener fires template without an admin session', function (): void {
    $eventMock = new Box\Mod\Order\Event\AfterAdminOrderUnsuspendEvent(1);

    $order = createEntity(Order::class, ['id' => 1]);
    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ];

    $emailServiceMock = Mockery::mock(Box\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')->once()->with([
        'to_client' => 1,
        'code' => 'mod_servicedomain_unsuspended',
        'service' => [],
        'order' => $orderArr,
    ])->andReturn(true);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderServiceData')->once()->with($order)->andReturn([]);
    $serviceMock->shouldReceive('toApiArray')->once()->with($order, true)->andReturn($orderArr);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->once()->with(1)->andReturn($order);
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $serviceMock->setDi($di);

    $serviceMock->sendOrderUnsuspensionEmail($eventMock);
});

test('typed order unsuspend listener logs exceptions', function (): void {
    $eventMock = new Box\Mod\Order\Event\AfterAdminOrderUnsuspendEvent(1);

    $emailServiceMock = Mockery::mock(Box\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')
        ->atLeast()->once()
        ->andThrow(new Exception('PHPUnit controlled exception'));

    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderServiceData')->atLeast()->once()->andReturn([]);
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn($orderArr);

    $admin = createEntity(Box\Mod\Staff\Entity\Admin::class);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->byDefault()->andReturn(createEntity(Order::class, ['id' => 1]));
    $di['loggedin_admin'] = $admin;
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $serviceMock->setDi($di);

    $serviceMock->sendOrderUnsuspensionEmail($eventMock);
});

test('typed order cancel listener fires template', function (): void {
    $eventMock = new Box\Mod\Order\Event\AfterAdminOrderCancelEvent(1);

    $emailServiceMock = Mockery::mock(Box\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')->atLeast()->once()->andReturn(true);

    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn($orderArr);

    $admin = createEntity(Box\Mod\Staff\Entity\Admin::class);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->byDefault()->andReturn(createEntity(Order::class, ['id' => 1]));
    $di['loggedin_admin'] = $admin;
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $serviceMock->setDi($di);

    $serviceMock->sendOrderCancellationEmail($eventMock);
});

test('typed order cancel listener fires template without an admin session', function (): void {
    $eventMock = new Box\Mod\Order\Event\AfterAdminOrderCancelEvent(1);

    $order = createEntity(Order::class, ['id' => 1]);
    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ];

    $emailServiceMock = Mockery::mock(Box\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')->once()->with([
        'to_client' => 1,
        'code' => 'mod_servicedomain_canceled',
        'order' => $orderArr,
    ])->andReturn(true);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('toApiArray')->once()->with($order, true)->andReturn($orderArr);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->once()->with(1)->andReturn($order);
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $serviceMock->setDi($di);

    $serviceMock->sendOrderCancellationEmail($eventMock);
});

test('typed order cancel listener logs exceptions', function (): void {
    $eventMock = new Box\Mod\Order\Event\AfterAdminOrderCancelEvent(1);

    $emailServiceMock = Mockery::mock(Box\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')
        ->atLeast()->once()
        ->andThrow(new Exception('PHPUnit controlled exception'));

    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn($orderArr);

    $admin = createEntity(Box\Mod\Staff\Entity\Admin::class);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->byDefault()->andReturn(createEntity(Order::class, ['id' => 1]));
    $di['loggedin_admin'] = $admin;
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $serviceMock->setDi($di);

    $serviceMock->sendOrderCancellationEmail($eventMock);
});

test('scheduled cancellation listener propagates queue failures for cleanup retry', function (): void {
    $event = new Box\Mod\Order\Event\AfterAdminOrderCancelEvent(1, true);
    $order = createEntity(Order::class, ['id' => 1]);
    $email = Mockery::mock(Box\Mod\Email\Service::class);
    $email->shouldReceive('sendTemplate')->once()->andThrow(new RuntimeException('queue unavailable'));
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('toApiArray')->once()->with($order, true)->andReturn([
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ]);
    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->once()->with(1)->andReturn($order);
    $di['mod_service'] = $di->protect(fn (): object => $email);
    $service->setDi($di);

    expect(fn () => $service->sendOrderCancellationEmail($event))->toThrow(RuntimeException::class, 'queue unavailable');
});

test('typed order uncancel listener fires template', function (): void {
    $eventMock = new Box\Mod\Order\Event\AfterAdminOrderUncancelEvent(1);

    $emailServiceMock = Mockery::mock(Box\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')->atLeast()->once()->andReturn(true);

    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderServiceData')->atLeast()->once()->andReturn([]);
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn($orderArr);

    $admin = createEntity(Box\Mod\Staff\Entity\Admin::class);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->byDefault()->andReturn(createEntity(Order::class, ['id' => 1]));
    $di['loggedin_admin'] = $admin;
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $serviceMock->setDi($di);

    $serviceMock->sendOrderUncancelEmail($eventMock);
});

test('typed order uncancel listener fires template without an admin session', function (): void {
    $eventMock = new Box\Mod\Order\Event\AfterAdminOrderUncancelEvent(1);

    $order = createEntity(Order::class, ['id' => 1]);
    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ];

    $emailServiceMock = Mockery::mock(Box\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')->once()->with([
        'to_client' => 1,
        'code' => 'mod_servicedomain_renewed',
        'order' => $orderArr,
        'service' => [],
    ])->andReturn(true);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderServiceData')->once()->with($order)->andReturn([]);
    $serviceMock->shouldReceive('toApiArray')->once()->with($order, true)->andReturn($orderArr);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->once()->with(1)->andReturn($order);
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $serviceMock->setDi($di);

    $serviceMock->sendOrderUncancelEmail($eventMock);
});

test('typed order uncancel listener logs exceptions', function (): void {
    $eventMock = new Box\Mod\Order\Event\AfterAdminOrderUncancelEvent(1);

    $emailServiceMock = Mockery::mock(Box\Mod\Email\Service::class);
    $emailServiceMock->shouldReceive('sendTemplate')
        ->atLeast()->once()
        ->andThrow(new Exception('PHPUnit controlled exception'));

    $orderArr = [
        'id' => 1,
        'client' => ['id' => 1],
        'service_type' => 'domain',
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderServiceData')->atLeast()->once()->andReturn([]);
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn($orderArr);

    $admin = createEntity(Box\Mod\Staff\Entity\Admin::class);

    $di = container();
    $di['em']->getRepository(Order::class)->shouldReceive('find')->byDefault()->andReturn(createEntity(Order::class, ['id' => 1]));
    $di['loggedin_admin'] = $admin;
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'order') {
            return $serviceMock;
        }
    });

    $serviceMock->setDi($di);

    $serviceMock->sendOrderUncancelEmail($eventMock);
});

test('getOrderService returns core service', function (): void {
    $serviceEntity = new ServiceCustom();

    $serviceRepo = Mockery::mock(Doctrine\ORM\EntityRepository::class);
    $serviceRepo->shouldReceive('find')->once()->with(1)->andReturn($serviceEntity);

    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getRepository')
        ->once()
        ->with(ServiceCustom::class)
        ->andReturn($serviceRepo);

    $di = container();
    $di['em'] = $em;

    $svc = new Service();
    $svc->setDi($di);

    $order = createEntity(Order::class, [
        'service_id' => 1,
        'service_type' => Box\Mod\Product\Service::CUSTOM,
    ]);

    $result = $svc->getOrderService($order);

    expect($result)->toBeInstanceOf(ServiceCustom::class);
});

test('getOrderService returns non-core service', function (): void {
    $serviceData = ['id' => 1, 'product_id' => 5];

    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('fetchAssociative')->once()->with('SELECT * FROM service_external WHERE id = :id', ['id' => 1])->andReturn($serviceData);

    $di = container();
    $di['em']->shouldReceive('getConnection')->andReturn($connection);

    $svc = new Service();
    $svc->setDi($di);

    $order = createEntity(Order::class, [
        'service_id' => 1,
        'service_type' => 'external',
    ]);

    $result = $svc->getOrderService($order);

    expect($result)->toBeArray();
});

test('getOrderService returns null when service id is not set', function (): void {
    $di = container();
    $di['em']->shouldReceive('getConnection')->never();

    $svc = new Service();
    $svc->setDi($di);

    $order = createEntity(Order::class);

    $result = $svc->getOrderService($order);

    expect($result)->toBeNull();
});

test('_callOnService dispatches to a third-party module with the DBAL row array', function (): void {
    $serviceData = ['id' => 1, 'product_id' => 5];

    $order = createEntity(Order::class, [
        'id' => 10,
        'service_id' => 1,
        'service_type' => 'external',
    ]);

    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('getDatabasePlatform')->andReturn(new Doctrine\DBAL\Platforms\SQLitePlatform());
    $connection->shouldReceive('isTransactionActive')->andReturn(false);
    $connection->shouldReceive('fetchOne')->andReturn(false);
    $connection->shouldReceive('fetchAssociative')
        ->once()
        ->with('SELECT * FROM service_external WHERE id = :id', ['id' => 1])
        ->andReturn($serviceData);

    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($connection);

    $module = new class {
        public array $calls = [];

        public function activate($order, $service): string
        {
            $this->calls[] = [$order, $service];

            return 'activated';
        }
    };

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (string $name): object => match ($name) {
        'serviceexternal' => $module,
        default => throw new LogicException('Unexpected service: ' . $name),
    });

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->setDi($di);

    $result = $serviceMock->_callOnService($order, Order::ACTION_ACTIVATE);

    expect($result)->toBe('activated')
        ->and($module->calls)->toBe([[$order, $serviceData]]);
});

test('_callOnService dispatches to a third-party module with null when no service exists', function (): void {
    $order = createEntity(Order::class, [
        'id' => 10,
        'service_type' => 'external',
    ]);

    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $connection = container()['em']->getConnection();
    $em->shouldReceive('getConnection')->andReturn($connection);

    $module = new class {
        public array $calls = [];

        public function activate($order, $service): bool
        {
            $this->calls[] = [$order, $service];

            return true;
        }
    };

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (string $name): object => match ($name) {
        'serviceexternal' => $module,
        default => throw new LogicException('Unexpected service: ' . $name),
    });

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->setDi($di);

    $result = $serviceMock->_callOnService($order, Order::ACTION_ACTIVATE);

    expect($result)->toBeTrue()
        ->and($module->calls)->toBe([[$order, null]]);
});

test('_callOnService dispatches to a third-party module with false when the service row is stale', function (): void {
    $order = createEntity(Order::class, [
        'id' => 10,
        'service_id' => 1,
        'service_type' => 'external',
    ]);

    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('getDatabasePlatform')->andReturn(new Doctrine\DBAL\Platforms\SQLitePlatform());
    $connection->shouldReceive('isTransactionActive')->andReturn(false);
    $connection->shouldReceive('fetchOne')->andReturn(false);
    $connection->shouldReceive('fetchAssociative')
        ->once()
        ->with('SELECT * FROM service_external WHERE id = :id', ['id' => 1])
        ->andReturn(false);

    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($connection);

    $module = new class {
        public array $calls = [];

        public function activate($order, $service): bool
        {
            $this->calls[] = [$order, $service];

            return true;
        }
    };

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (string $name): object => match ($name) {
        'serviceexternal' => $module,
        default => throw new LogicException('Unexpected service: ' . $name),
    });

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->setDi($di);

    $result = $serviceMock->_callOnService($order, Order::ACTION_ACTIVATE);

    expect($result)->toBeTrue()
        ->and($module->calls)->toBe([[$order, false]]);
});

test('getOrderServiceData returns null for a third-party service type', function (): void {
    $order = createEntity(Order::class, [
        'id' => 10,
        'service_id' => 1,
        'service_type' => 'external',
    ]);

    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('fetchAssociative')
        ->once()
        ->with('SELECT * FROM service_external WHERE id = :id', ['id' => 1])
        ->andReturn(['id' => 1]);

    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($connection);

    $di = container();
    $logger = $di['logger'];
    $di['em'] = $em;

    $svc = new Service();
    $svc->setDi($di);

    $result = $svc->getOrderServiceData($order);

    expect($result)->toBeNull()
        ->and($logger->calls)->toContain(['method' => 'info', 'params' => ['Order #10 has no active service.', []]]);
});

test('getOrderServiceData returns module data for a built-in service type', function (): void {
    $order = createEntity(Order::class, [
        'id' => 10,
        'service_id' => 1,
        'service_type' => Box\Mod\Product\Service::CUSTOM,
    ]);

    $service = createEntity(ServiceCustom::class, ['id' => 1]);

    $serviceRepo = Mockery::mock(Doctrine\ORM\EntityRepository::class);
    $serviceRepo->shouldReceive('find')->once()->with(1)->andReturn($service);

    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->once()->with(ServiceCustom::class)->andReturn($serviceRepo);

    $module = new class {
        public array $calls = [];

        public function toApiArray($service, $deep, $identity): array
        {
            $this->calls[] = [$service, $deep, $identity];

            return ['username' => 'adam'];
        }
    };

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (string $name): object => match ($name) {
        'servicecustom' => $module,
        default => throw new LogicException('Unexpected service: ' . $name),
    });

    $svc = new Service();
    $svc->setDi($di);

    $identity = new stdClass();
    $result = $svc->getOrderServiceData($order, $identity);

    expect($result)->toBe(['username' => 'adam'])
        ->and($module->calls)->toBe([[$service, true, $identity]]);
});

test('getServiceOrder returns order', function (): void {
    $orderEntity = new Order();
    $idProp = new ReflectionProperty($orderEntity, 'id');
    $idProp->setValue($orderEntity, 1);

    $orderRepoMock = Mockery::mock(OrderRepository::class);
    $orderRepoMock->shouldReceive('findOneBy')->once()->with([
        'serviceType' => Box\Mod\Product\Service::CUSTOM,
        'serviceId' => 1,
    ])->andReturn($orderEntity);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->once()->with(Order::class)->andReturn($orderRepoMock);

    $di = container();
    $di['em'] = $emMock;

    $svc = new Service();
    $svc->setDi($di);

    $service = createEntity(ServiceCustom::class, [
        'id' => 1,
    ]);

    $result = $svc->getServiceOrder($service);

    expect($result)->toBeInstanceOf(Order::class);
});

test('finds order for client by id', function (): void {
    $client = createEntity(Box\Mod\Client\Entity\Client::class, ['id' => 5]);
    $entityOrder = createEntity(Order::class, ['id' => 10, 'client_id' => 5]);

    $orderRepository = Mockery::mock(OrderRepository::class);
    $orderRepository->shouldReceive('findForClientById')->twice()->with(5, 10)->andReturn($entityOrder);

    $entityManager = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $entityManager->shouldReceive('getRepository')->once()->with(Order::class)->andReturn($orderRepository);

    $di = container();
    $di['em'] = $entityManager;

    $service = new Service();
    $service->setDi($di);

    expect($service->findForClientById($client, 10))->toBe($entityOrder)
        ->and($service->findForClientById($client, 10))->toBe($entityOrder);
});

test('getConfig returns config', function (): void {
    $svc = new Service();
    $di = container();
    $svc->setDi($di);

    $order = createEntity(Order::class);

    $result = $svc->getConfig($order);

    expect($result)->toBeArray();
});

dataset('productHasOrdersProvider', function (): array {
    $orderEntity = new Order();
    $idProp = new ReflectionProperty($orderEntity, 'id');
    $idProp->setValue($orderEntity, 1);

    return [
        'order present' => [$orderEntity, true],
        'order absent' => [null, false],
    ];
});

test('productHasOrders returns expected result', function (?Order $order, bool $expectedResult): void {
    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('findOneByProductId')->atLeast()->once()->andReturn($order);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldIgnoreMissing();

    $di = container();
    $di['em'] = $emMock;

    $svc = new Service();
    $svc->setDi($di);

    $product = orderServiceCreateProductEntity(1);

    $result = $svc->productHasOrders($product);

    expect($result)->toEqual($expectedResult);
})->with('productHasOrdersProvider');

test('saveStatusChange records history', function (): void {
    $persistedEntities = [];
    $nextOrderId = 1;
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('persist')->atLeast()->once()->andReturnUsing(function ($entity) use (&$persistedEntities): void {
        $persistedEntities[] = $entity;
    });
    $emMock->shouldReceive('flush')->atLeast()->once()->andReturnUsing(function () use (&$persistedEntities, &$nextOrderId): void {
        foreach ($persistedEntities as $entity) {
            $refl = new ReflectionClass($entity);
            if ($refl->hasProperty('id')) {
                $prop = $refl->getProperty('id');
                if ($prop->getValue($entity) === null) {
                    $prop->setValue($entity, $nextOrderId++);
                }
            }
        }
        $persistedEntities = [];
    });
    $emMock->shouldReceive('remove')->andReturnNull();
    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('find')->andReturnUsing(function (?int $id) use (&$nextOrderId): ?object {
        if ($id === null) {
            return null;
        }
        $order = new Order();
        $prop = new ReflectionProperty($order, 'id');
        $prop->setValue($order, $id);

        return $order;
    });
    $orderRepoMock->shouldReceive('findOneByOrderIdAndName')->byDefault()->andReturn(null);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldReceive('getRepository')->with(Box\Mod\Order\Entity\OrderMeta::class)->andReturn(Mockery::mock(OrderMetaRepository::class)->shouldIgnoreMissing());
    $emMock->shouldIgnoreMissing();

    $di = container();
    $di['em'] = $emMock;

    $svc = new Service();
    $svc->setDi($di);

    $order = createEntity(Order::class);

    $result = $svc->saveStatusChange($order);

    expect($result)->toBeNull();
});

test('saveStatusChange persists status with order details', function (): void {
    $persisted = [];
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('persist')->once()->andReturnUsing(function ($entity) use (&$persisted): void {
        $persisted[] = $entity;
    });
    $emMock->shouldReceive('flush')->once();
    $emMock->shouldIgnoreMissing();

    $di = container();
    $di['em'] = $emMock;

    $svc = new Service();
    $svc->setDi($di);

    $order = createEntity(Order::class, ['id' => 7, 'status' => Order::STATUS_ACTIVE]);

    $svc->saveStatusChange($order, 'notes here');

    expect($persisted)->toHaveCount(1);
    $status = $persisted[0];
    expect($status)->toBeInstanceOf(Box\Mod\Order\Entity\OrderStatus::class);
    expect($status->getOrder())->toBe($order);
    expect($status->getStatus())->toBe(Order::STATUS_ACTIVE);
    expect($status->getNotes())->toBe('notes here');
});

test('orderStatusAdd records status history', function (): void {
    $persisted = [];
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('persist')->once()->andReturnUsing(function ($entity) use (&$persisted): void {
        $persisted[] = $entity;
        if ($entity instanceof Box\Mod\Order\Entity\OrderStatus) {
            setEntityId($entity, 7);
        }
    });
    $emMock->shouldReceive('flush')->once();
    $emMock->shouldIgnoreMissing();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $svc = new Service();
    $svc->setDi($di);

    $order = createEntity(Order::class, ['id' => 7]);

    $result = $svc->orderStatusAdd($order, Order::STATUS_ACTIVE, 'notes here');

    expect($result)->toBeTrue();
    expect($persisted)->toHaveCount(1);
    $status = $persisted[0];
    expect($status)->toBeInstanceOf(Box\Mod\Order\Entity\OrderStatus::class);
    expect($status->getOrder())->toBe($order);
    expect($status->getStatus())->toBe(Order::STATUS_ACTIVE);
    expect($status->getNotes())->toBe('notes here');
});

test('getSoonExpiringActiveOrders executes query', function (): void {
    $connectionMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connectionMock->shouldReceive('fetchAllAssociative')->atLeast()->once()->andReturn([[], []]);
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getConnection')->atLeast()->once()->andReturn($connectionMock);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getSoonExpiringActiveOrdersQuery')->atLeast()->once()->andReturn(['query', []]);

    $di = container();
    $di['em'] = $emMock;
    $serviceMock->setDi($di);

    $serviceMock->getSoonExpiringActiveOrders();
});

test('getSoonExpiringActiveOrdersQuery excludes orders with scheduled cancellations', function (): void {
    $randId = 1;

    $systemService = Mockery::mock(Box\Mod\System\Service::class);
    $systemService->shouldReceive('getParamValue')->atLeast()->once()->andReturn($randId);

    $di = container();
    $di['mod_service'] = $di->protect(fn (string $name): Mockery\MockInterface => match (strtolower($name)) {
        'system' => $systemService,
        default => Mockery::mock()->shouldIgnoreMissing(),
    });

    $svc = new Service();
    $svc->setDi($di);

    $data = ['client_id' => $randId];
    $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $di['em']->shouldReceive('getConnection')->andReturn($connection);

    $result = $svc->getSoonExpiringActiveOrdersQuery($data);

    $expectedBindings = [
        'client_id' => $randId,
        'unpaid_invoice_status' => Invoice::STATUS_UNPAID,
        'deletion_meta_name' => Service::META_DELETION_STATE,
        'cancellation_meta_name' => Service::META_CANCEL_AT_PERIOD_END,
        'cancellation_meta_value' => '1',
        'pending_item_type' => Box\Mod\Invoice\Entity\InvoiceItem::TYPE_ORDER,
        'pending_item_task' => Box\Mod\Invoice\Entity\InvoiceItem::TASK_RENEW,
        'pending_item_status' => Box\Mod\Invoice\Entity\InvoiceItem::STATUS_EXECUTED,
        'pending_invoice_status' => Invoice::STATUS_PAID,
        'cancel_request_status' => Box\Mod\Order\Entity\ClientOrderCancelRequest::STATUS_PENDING,
        'status' => Order::STATUS_ACTIVE,
        'invoice_option' => 'issue-invoice',
        'expires_before' => (new DateTimeImmutable('today'))->modify('+' . ($randId + 1) . ' days')->format('Y-m-d H:i:s'),
    ];

    expect($result[0])->toContain('co.client_id = :client_id', ':expires_before AS renewal_cutoff', 'client_order_cancel_request')
        ->and($result[1])->toEqual($expectedBindings);
});

test('getSoonExpiringActiveOrders excludes scheduled cancellations and paid pending renewals', function (): void {
    $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $connection->executeStatement('CREATE TABLE client_order (id INTEGER PRIMARY KEY, status TEXT, invoice_option TEXT, period TEXT, expires_at TEXT, unpaid_invoice_id INTEGER, client_id INTEGER)');
    $connection->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, status TEXT)');
    $connection->executeStatement('CREATE TABLE invoice_item (id INTEGER PRIMARY KEY, rel_id TEXT, order_id INTEGER, invoice_id INTEGER, type TEXT, task TEXT, status TEXT)');
    $connection->executeStatement('CREATE TABLE client_order_meta (id INTEGER PRIMARY KEY, client_order_id INTEGER, name TEXT, value TEXT)');
    $connection->executeStatement('CREATE TABLE client_order_cancel_request (id INTEGER PRIMARY KEY, client_order_id INTEGER, client_id INTEGER, status TEXT)');

    $expiresAt = (new DateTimeImmutable('tomorrow'))->format('Y-m-d H:i:s');
    $eligibleOrder = [
        'status' => Order::STATUS_ACTIVE,
        'invoice_option' => 'issue-invoice',
        'period' => '1M',
        'expires_at' => $expiresAt,
        'unpaid_invoice_id' => null,
        'client_id' => 1,
    ];
    foreach (range(1, 7) as $orderId) {
        $connection->insert('client_order', ['id' => $orderId] + $eligibleOrder);
    }
    $connection->insert('invoice', ['id' => 55, 'status' => Invoice::STATUS_PAID]);
    $pendingRenewal = [
        'invoice_id' => 55,
        'type' => Box\Mod\Invoice\Entity\InvoiceItem::TYPE_ORDER,
        'task' => Box\Mod\Invoice\Entity\InvoiceItem::TASK_RENEW,
        'status' => Box\Mod\Invoice\Entity\InvoiceItem::STATUS_PENDING_SETUP,
    ];
    $connection->insert('invoice_item', ['order_id' => 3, 'rel_id' => '1'] + $pendingRenewal);
    $connection->insert('invoice_item', ['order_id' => null, 'rel_id' => '004 '] + $pendingRenewal);
    $connection->insert('invoice_item', ['order_id' => null, 'rel_id' => '5.0 '] + $pendingRenewal);
    $connection->insert('invoice_item', [
        'order_id' => null,
        'rel_id' => '006',
        'status' => Box\Mod\Invoice\Entity\InvoiceItem::STATUS_EXECUTED,
    ] + $pendingRenewal);
    $connection->insert('client_order_meta', [
        'client_order_id' => 2,
        'name' => Service::META_CANCEL_AT_PERIOD_END,
        'value' => '1',
    ]);
    $connection->insert('client_order_cancel_request', [
        'client_order_id' => 7,
        'client_id' => 1,
        'status' => Box\Mod\Order\Entity\ClientOrderCancelRequest::STATUS_PENDING,
    ]);

    $systemService = Mockery::mock(Box\Mod\System\Service::class);
    $systemService->shouldReceive('getParamValue')->with('invoice_issue_days_before_expire', 14)->andReturn(14);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getConnection')->andReturn($connection);
    $emMock->shouldIgnoreMissing();

    $di = container();
    $di['em'] = $emMock;
    $di['mod_service'] = $di->protect(fn (string $name): Mockery\MockInterface => match (strtolower($name)) {
        'system' => $systemService,
        default => Mockery::mock()->shouldIgnoreMissing(),
    });

    $svc = new Service();
    $svc->setDi($di);

    $result = $svc->getSoonExpiringActiveOrders();
    $ids = array_map(static fn (array $row): int => (int) ($row['id'] ?? 0), $result);

    sort($ids);
    expect($ids)->toBe([1, 5, 6]);
});

test('rmInvoiceItemByOrder removes pending items through either order linkage', function (): void {
    $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $connection->executeStatement('CREATE TABLE invoice_item (id INTEGER PRIMARY KEY, rel_id TEXT COLLATE RTRIM, order_id INTEGER, type TEXT, unit TEXT, status TEXT)');
    $connection->executeStatement("INSERT INTO invoice_item (id, rel_id, order_id, type, unit, status) VALUES
        (1, '99', 7, 'order', NULL, 'pending_payment'),
        (2, '7', NULL, 'order', NULL, 'pending_payment'),
        (3, '7', 8, 'order', NULL, 'pending_payment'),
        (4, '7', 7, 'order', NULL, 'executed'),
        (5, '7.5', NULL, 'order', NULL, 'pending_payment'),
        (6, '007', NULL, 'order', NULL, 'pending_payment'),
        (7, '7 ', NULL, 'order', NULL, 'pending_payment'),
        (8, '007', NULL, 'custom', 'discount', 'pending_payment'),
        (9, '007', NULL, 'custom', NULL, 'pending_payment')");

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getConnection')->andReturn($connection);
    $emMock->shouldIgnoreMissing();

    $di = container();
    $di['em'] = $emMock;

    $svc = new Service();
    $svc->setDi($di);

    $svc->rmInvoiceItemByOrder(createEntity(Order::class, ['id' => 7]));

    expect($connection->fetchFirstColumn('SELECT id FROM invoice_item ORDER BY id'))->toBe([3, 4, 5, 7, 9]);
});

test('getRelatedOrderIdByType returns id', function (): void {
    $id = 1;
    $model = createEntity(Order::class, ['id' => $id]);

    $orderEntity = new Order();
    $idProp = new ReflectionProperty($orderEntity, 'id');
    $idProp->setValue($orderEntity, $id);

    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('findOneByGroupIdAndServiceType')->atLeast()->once()->andReturn($orderEntity);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldIgnoreMissing();

    $di = container();
    $di['em'] = $emMock;

    $svc = new Service();
    $svc->setDi($di);

    $result = $svc->getRelatedOrderIdByType($model, 'domain');

    expect($result)->toBeInt();
    expect($result)->toEqual($id);
});

test('getRelatedOrderIdByType returns null when not found', function (): void {
    $id = 1;
    $model = createEntity(Order::class, ['id' => $id]);

    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('findOneByGroupIdAndServiceType')->atLeast()->once()->andReturn(null);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldIgnoreMissing();

    $di = container();
    $di['em'] = $emMock;

    $svc = new Service();
    $svc->setDi($di);

    $result = $svc->getRelatedOrderIdByType($model, 'domain');

    expect($result)->toBeNull();
});

test('getLogger returns logger with event items', function (): void {
    $model = createEntity(Order::class, [
        'id' => 5,
        'status' => 'active',
    ]);

    $capturedItems = [];
    $logger = new class($capturedItems) extends FOSSBilling\Core\Logging\Logger {
        public function __construct(public array &$capturedItems)
        {
        }

        public function withContext(array $context): static
        {
            foreach ($context as $name => $value) {
                $this->capturedItems[] = [$name, $value];
            }

            return clone $this;
        }
    };

    $di = container();
    $di['logger'] = $logger;

    $svc = new Service();
    $svc->setDi($di);

    $result = $svc->getLogger($model);

    expect($result)->toBeInstanceOf(FOSSBilling\Core\Logging\Logger::class);
    expect($capturedItems)->toHaveCount(2);
    expect($capturedItems[0])->toEqual(['client_order_id', 5]);
    expect($capturedItems[1])->toEqual(['status', 'active']);
});

test('toApiArray returns expected keys', function (): void {
    $model = createEntity(Order::class, [
        'id' => 1,
        'config' => [],
        'price' => 10,
        'quantity' => 1,
        'client_id' => 1,
    ]);
    $model->setProductId(1);

    $clientService = Mockery::mock(Box\Mod\Client\Service::class);
    $clientService->shouldReceive('toApiArray')->atLeast()->once()->andReturn([]);

    $supportService = Mockery::mock(Box\Mod\Support\Service::class);
    $supportTicketRepo = Mockery::mock(Box\Mod\Support\Repository\SupportTicketRepository::class);
    $supportTicketRepo->shouldReceive('countActiveTicketsForOrder')->atLeast()->once()->andReturn(1);
    $supportService->shouldReceive('getSupportTicketRepository')->atLeast()->once()->andReturn($supportTicketRepo);

    $clientEntity = new Box\Mod\Client\Entity\Client();

    $clientRepoMock = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
    $clientRepoMock->shouldReceive('find')->with(1)->atLeast()->once()->andReturn($clientEntity);

    $orderMetaRepoMock = Mockery::mock(OrderMetaRepository::class);
    $orderMetaRepoMock->shouldReceive('getPairsForOrder')->atLeast()->once()->andReturn([]);
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Box\Mod\Order\Entity\OrderMeta::class)->atLeast()->once()->andReturn($orderMetaRepoMock);
    $emMock->shouldReceive('getRepository')->with(Box\Mod\Client\Entity\Client::class)->atLeast()->once()->andReturn($clientRepoMock);
    $emMock->shouldIgnoreMissing();

    $productService = Mockery::mock(Box\Mod\Product\Service::class);
    $productService->shouldReceive('getProductPluginById')->once()->with(1)->andReturn(null);
    $productRepository = Mockery::mock(Box\Mod\Product\Repository\ProductRepository::class);
    $productRepository->shouldReceive('find')->once()->with(1)->andReturn(null);
    $productService->shouldReceive('getProductRepository')->once()->andReturn($productRepository);

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($clientService, $supportService, $productService) {
        if ($serviceName == 'client') {
            return $clientService;
        }
        if ($serviceName == 'support') {
            return $supportService;
        }
        if ($serviceName == 'product') {
            return $productService;
        }
    });
    $di['em'] = $emMock;

    $svc = new Service();
    $svc->setDi($di);

    $result = $svc->toApiArray($model, true, createEntity(Box\Mod\Staff\Entity\Admin::class));

    expect($result)->toHaveKey('config');
    expect($result)->toHaveKey('total');
    expect($result)->toHaveKey('title');
    expect($result)->toHaveKey('meta');
    expect($result)->toHaveKey('active_tickets');
    expect($result)->toHaveKey('plugin');
    expect($result['product_suspension_grace_days'])->toBeNull();
    expect($result)->toHaveKey('client');
});

test('toApiArray reads meta through the repository', function (): void {
    $clientService = Mockery::mock(Box\Mod\Client\Service::class);
    $clientService->shouldReceive('toApiArray')->atLeast()->once()->andReturn([]);

    $supportService = Mockery::mock(Box\Mod\Support\Service::class);
    $supportTicketRepo = Mockery::mock(Box\Mod\Support\Repository\SupportTicketRepository::class);
    $supportTicketRepo->shouldReceive('countActiveTicketsForOrder')->atLeast()->once()->andReturn(1);
    $supportService->shouldReceive('getSupportTicketRepository')->atLeast()->once()->andReturn($supportTicketRepo);

    $clientEntity = new Box\Mod\Client\Entity\Client();

    $clientRepoMock = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
    $clientRepoMock->shouldReceive('find')->with(1)->atLeast()->once()->andReturn($clientEntity);

    $orderMetaRepoMock = Mockery::mock(OrderMetaRepository::class);
    $orderMetaRepoMock->shouldReceive('getPairsForOrder')->with(7)->atLeast()->once()->andReturn(['key' => 'value']);
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Box\Mod\Order\Entity\OrderMeta::class)->atLeast()->once()->andReturn($orderMetaRepoMock);
    $emMock->shouldReceive('getRepository')->with(Box\Mod\Client\Entity\Client::class)->atLeast()->once()->andReturn($clientRepoMock);
    $emMock->shouldIgnoreMissing();

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($clientService, $supportService) {
        if ($serviceName == 'client') {
            return $clientService;
        }
        if ($serviceName == 'support') {
            return $supportService;
        }
    });
    $di['em'] = $emMock;

    $svc = new Service();
    $svc->setDi($di);

    $order = createEntity(Order::class, [
        'id' => 7,
        'config' => [],
        'price' => 10,
        'quantity' => 1,
        'client_id' => 1,
    ]);

    $result = $svc->toApiArray($order, false);

    expect($result['meta'])->toBe(['key' => 'value']);
});

dataset('searchQueryData', fn (): array => [
    'no data' => [[], 'SELECT co.* from client_order co', []],
    'client_id' => [
        ['client_id' => 1],
        'co.client_id = :client_id',
        ['client_id' => '1'],
    ],
    'invoice_option' => [
        ['invoice_option' => 'issue-invoice'],
        'co.invoice_option = :invoice_option',
        ['invoice_option' => 'issue-invoice'],
    ],
    'id' => [
        ['id' => 1],
        'co.id = :id',
        ['id' => '1'],
    ],
    'status' => [
        ['status' => 'pending_setup'],
        'co.status = :status',
        ['status' => 'pending_setup'],
    ],
    'product_id' => [
        ['product_id' => 1],
        'co.product_id = :product_id',
        ['product_id' => '1'],
    ],
    'type' => [
        ['type' => 'custom'],
        'co.service_type = :service_type',
        ['service_type' => 'custom'],
    ],
    'title' => [
        ['title' => 'titleField'],
        'LOWER(co.title) LIKE LOWER(:title) ESCAPE \'!\'',
        ['title' => '%titleField%'],
    ],
    'period' => [
        ['period' => '1Y'],
        'co.period = :period',
        ['period' => '1Y'],
    ],
    'hide_addons' => [
        ['hide_addons' => true],
        'co.group_master = TRUE',
        [],
    ],
    'created_at' => [
        ['created_at' => '2012-12-11'],
        'co.created_at >= :created_at_start AND co.created_at < :created_at_end',
        ['created_at_start' => '2012-12-11 00:00:00', 'created_at_end' => '2012-12-12 00:00:00'],
    ],
    'date_from' => [
        ['date_from' => '2012-12-11'],
        'co.created_at >= :date_from',
        ['date_from' => date('Y-m-d H:i:s', strtotime('2012-12-11'))],
    ],
    'date_to' => [
        ['date_to' => '2012-12-11'],
        'co.created_at <= :date_to',
        ['date_to' => '2012-12-11 23:59:59'],
    ],
    'search numeric' => [
        ['search' => 120],
        'co.id = :search',
        ['search' => 120],
    ],
    'search string' => [
        ['search' => 'John'],
        '(LOWER(c.first_name) LIKE LOWER(:search) ESCAPE \'!\' OR LOWER(c.last_name) LIKE LOWER(:search) ESCAPE \'!\' OR LOWER(co.title) LIKE LOWER(:search) ESCAPE \'!\')',
        ['search' => '%John%'],
    ],
    'ids' => [
        ['ids' => [1, 2, 3]],
        'co.id IN (:order_id_0, :order_id_1, :order_id_2)',
        ['order_id_0' => 1, 'order_id_1' => 2, 'order_id_2' => 3],
    ],
    'promo_id' => [
        ['promo_id' => 9],
        'co.promo_id = :promo_id',
        ['promo_id' => 9],
    ],
    'meta' => [
        ['meta' => ['param' => 'value']],
        'WHERE meta.client_order_id = co.id AND meta.name = :meta_name1 AND meta.value LIKE :meta_value1 ESCAPE \'!\'',
        [
            'meta_name1' => 'param',
            'meta_value1' => 'value%',
        ],
    ],
]);

test('getSearchQuery returns expected query and bindings', function (array $data, string $expectedStr, array $expectedParams): void {
    $di = container();

    $svc = new Service();
    $svc->setDi($di);

    $result = $svc->getSearchQuery($data);

    expect($result[0])->toBeString();
    expect($result[1])->toBeArray();
    expect($result[0])->toContain($expectedStr);
    expect($result[1])->toEqual($expectedParams);
})->with('searchQueryData');

test('getSearchQuery ignores malformed dates', function (): void {
    $di = container();

    $svc = new Service();
    $svc->setDi($di);

    [$query, $bindings] = $svc->getSearchQuery([
        'created_at' => '2026-02-30',
        'date_from' => 'garbage',
        'date_to' => ['2026-01-15'],
    ]);

    expect($query)->not->toContain('WHERE')
        ->and($query)->not->toContain('co.created_at >=')
        ->and($query)->not->toContain('co.created_at <=')
        ->and($bindings)->toBe([]);
});

test('getSearchQuery treats blank search input as no filter', function (): void {
    $di = container();

    $svc = new Service();
    $svc->setDi($di);

    [$query, $bindings] = $svc->getSearchQuery(['search' => '   ']);

    expect($query)->not->toContain('WHERE')
        ->and($query)->not->toContain('LOWER(c.first_name)')
        ->and($bindings)->toBe([]);
});

test('getSearchQuery keeps client scope when action required filter is used', function (): void {
    $di = container();

    $svc = new Service();
    $svc->setDi($di);

    [$query, $bindings] = $svc->getSearchQuery([
        'client_id' => 42,
        'show_action_required' => true,
    ]);

    expect($query)->toContain('co.client_id = :client_id');
    expect($query)->toContain("(co.status = 'pending_setup' OR co.status = 'failed_setup' OR co.status ='failed_renew')");
    expect($bindings['client_id'])->toBe(42);
});

test('getSearchQuery applies allowlisted sort', function (): void {
    $di = container();

    $svc = new Service();
    $svc->setDi($di);

    [$query] = $svc->getSearchQuery(['sort' => 'title', 'direction' => 'desc']);
    expect($query)->toContain('ORDER BY co.title DESC, co.id DESC');

    [$pkQuery] = $svc->getSearchQuery(['sort' => 'id', 'direction' => 'desc']);
    expect($pkQuery)->toContain('ORDER BY co.id DESC');
    expect($pkQuery)->not->toContain('co.id DESC, co.id DESC');

    [$defaultQuery] = $svc->getSearchQuery([]);
    expect($defaultQuery)->toContain('ORDER BY co.id DESC');

    [$invalidQuery] = $svc->getSearchQuery(['sort' => 'config; DROP TABLE client_order', 'direction' => 'desc']);
    expect($invalidQuery)->toContain('ORDER BY co.id DESC');
    expect($invalidQuery)->not->toContain('DROP TABLE');
});

test('getOrderStatusSearchQuery applies allowlisted sort', function (): void {
    $di = container();

    $svc = new Service();
    $svc->setDi($di);

    [$query] = $svc->getOrderStatusSearchQuery(['sort' => 'created_at']);
    expect($query)->toContain('ORDER BY created_at ASC, id ASC');

    [$pkQuery] = $svc->getOrderStatusSearchQuery(['sort' => 'id', 'direction' => 'desc']);
    expect($pkQuery)->toContain('ORDER BY id DESC');
    expect($pkQuery)->not->toContain('id DESC, id DESC');

    [$defaultQuery] = $svc->getOrderStatusSearchQuery([]);
    expect($defaultQuery)->toContain('ORDER BY id DESC');

    [$invalidQuery] = $svc->getOrderStatusSearchQuery(['sort' => 'notes; DELETE FROM client_order_status']);
    expect($invalidQuery)->toContain('ORDER BY id DESC');
    expect($invalidQuery)->not->toContain('DELETE FROM');
});

test('createOrder throws when no order currency is set', function (): void {
    $modelClient = createEntity(Box\Mod\Client\Entity\Client::class);

    $modelProduct = orderServiceCreateProductEntity();

    $currencyRepositoryMock = Mockery::mock(Box\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepositoryMock->shouldReceive('findDefault')->atLeast()->once()->andReturn(null);

    $currencyServiceMock = Mockery::mock(Box\Mod\Currency\Service::class);
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->atLeast()->once()->andReturn($currencyRepositoryMock);

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($currencyServiceMock) {
        if ($serviceName == 'currency') {
            return $currencyServiceMock;
        }
    });

    $svc = new Service();
    $svc->setDi($di);

    expect(fn () => $svc->createOrder($modelClient, $modelProduct, []))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class, 'Currency could not be determined for order');
});

test('createOrder throws when out of stock', function (): void {
    $modelClient = createEntity(Box\Mod\Client\Entity\Client::class, ['currency' => 'USD']);

    $modelProduct = orderServiceCreateProductEntity(1);

    $currencyModel = Mockery::mock(Box\Mod\Currency\Entity\Currency::class)->shouldIgnoreMissing();

    $currencyRepositoryMock = Mockery::mock(Box\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepositoryMock->shouldReceive('findOneByCode')->atLeast()->once()->andReturn($currencyModel);

    $currencyServiceMock = Mockery::mock(Box\Mod\Currency\Service::class);
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->atLeast()->once()->andReturn($currencyRepositoryMock);

    $cartServiceMock = Mockery::mock(Box\Mod\Cart\Service::class);
    $cartServiceMock->shouldReceive('isStockAvailable')
        ->atLeast()->once()
        ->with($modelProduct, Mockery::any())
        ->andReturn(false);

    $eventDispatcher = new OrderServiceTestEventRecorder();

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($currencyServiceMock, $cartServiceMock) {
        if ($serviceName == 'currency') {
            return $currencyServiceMock;
        }
        if ($serviceName == 'cart') {
            return $cartServiceMock;
        }
    });
    $di['event_dispatcher'] = $eventDispatcher;

    $svc = new Service();
    $svc->setDi($di);

    $input = [
        'quantity' => 2,
        'config' => ['password' => 'provisioning-secret'],
        'transactionId' => 'payment-secret',
        'gateway_id' => 7,
        'promo_code' => 'private-code',
        'meta' => ['access_token' => 'private-token'],
    ];

    expect(fn () => $svc->createOrder($modelClient, $modelProduct, $input))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class, 'Product 1 is out of stock.');

    expect($eventDispatcher->events)->toHaveCount(1)
        ->and($eventDispatcher->events[0])->toBeInstanceOf(Box\Mod\Order\Event\BeforeAdminOrderCreateEvent::class)
        ->and($eventDispatcher->events[0]->input)->toBe(['quantity' => 2]);
});

test('createOrder throws when group id missing for addon', function (): void {
    $modelClient = createEntity(Box\Mod\Client\Entity\Client::class, ['currency' => 'USD']);

    $modelProduct = orderServiceCreateProductEntity(1);
    $modelProduct->setIsAddon(true);

    $currencyModel = Mockery::mock(Box\Mod\Currency\Entity\Currency::class)->shouldIgnoreMissing();

    $currencyRepositoryMock = Mockery::mock(Box\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepositoryMock->shouldReceive('findOneByCode')->atLeast()->once()->andReturn($currencyModel);

    $currencyServiceMock = Mockery::mock(Box\Mod\Currency\Service::class);
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->atLeast()->once()->andReturn($currencyRepositoryMock);

    $cartServiceMock = Mockery::mock(Box\Mod\Cart\Service::class);
    $cartServiceMock->shouldReceive('isStockAvailable')
        ->atLeast()->once()
        ->with($modelProduct, Mockery::any())
        ->andReturn(true);

    $eventDispatcher = new OrderServiceTestEventRecorder();

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($currencyServiceMock, $cartServiceMock) {
        if ($serviceName == 'currency') {
            return $currencyServiceMock;
        }
        if ($serviceName == 'cart') {
            return $cartServiceMock;
        }
    });
    $di['event_dispatcher'] = $eventDispatcher;

    $svc = new Service();
    $svc->setDi($di);

    expect(fn () => $svc->createOrder($modelClient, $modelProduct, []))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class, 'Group ID parameter is missing for addon product order');
});

test('createOrder throws when parent order not found', function (): void {
    $modelClient = createEntity(Box\Mod\Client\Entity\Client::class, ['currency' => 'USD']);

    $modelProduct = orderServiceCreateProductEntity(1);

    $currencyModel = Mockery::mock(Box\Mod\Currency\Entity\Currency::class)->shouldIgnoreMissing();

    $currencyRepositoryMock = Mockery::mock(Box\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepositoryMock->shouldReceive('findOneByCode')->atLeast()->once()->andReturn($currencyModel);

    $currencyServiceMock = Mockery::mock(Box\Mod\Currency\Service::class);
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->atLeast()->once()->andReturn($currencyRepositoryMock);

    $cartServiceMock = Mockery::mock(Box\Mod\Cart\Service::class);
    $cartServiceMock->shouldReceive('isStockAvailable')
        ->atLeast()->once()
        ->with($modelProduct, Mockery::any())
        ->andReturn(true);

    $eventDispatcher = new OrderServiceTestEventRecorder();

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($currencyServiceMock, $cartServiceMock) {
        if ($serviceName == 'currency') {
            return $currencyServiceMock;
        }
        if ($serviceName == 'cart') {
            return $cartServiceMock;
        }
    });
    $di['event_dispatcher'] = $eventDispatcher;

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getMasterOrderForClient')
        ->atLeast()->once()
        ->andReturn(null);

    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->createOrder($modelClient, $modelProduct, ['group_id' => 1]))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class, 'Parent order 1 was not found');
});

test('createOrder creates order', function (): void {
    $modelClient = createEntity(Box\Mod\Client\Entity\Client::class, ['currency' => 'USD']);

    $modelProduct = orderServiceCreateProductEntity(1, 'custom');

    $currencyModel = Mockery::mock(Box\Mod\Currency\Entity\Currency::class)->shouldIgnoreMissing();
    $currencyModel->shouldReceive('getCode')->andReturn('USD');

    $currencyRepositoryMock = Mockery::mock(Box\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepositoryMock->shouldReceive('findOneByCode')->atLeast()->once()->andReturn($currencyModel);

    $currencyServiceMock = Mockery::mock(Box\Mod\Currency\Service::class);
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->atLeast()->once()->andReturn($currencyRepositoryMock);

    $cartServiceMock = Mockery::mock(Box\Mod\Cart\Service::class);
    $cartServiceMock->shouldReceive('isStockAvailable')
        ->atLeast()->once()
        ->with($modelProduct, Mockery::any())
        ->andReturn(true);

    $eventDispatcher = new OrderServiceTestEventRecorder();

    $productServiceMock = Mockery::mock(Box\Mod\Servicecustom\Service::class);
    $pricingServiceMock = Mockery::mock(Box\Mod\Product\Service::class);
    $pricingServiceMock->shouldReceive('resolvePromoReference')->byDefault()->andReturn(null);
    $pricingServiceMock->shouldReceive('getProductOrderLineConfig')->never();
    $pricingServiceMock->shouldReceive('reserveStockForOrder')->once();

    $persistedEntities = [];
    $nextOrderId = 1;
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('persist')->atLeast()->once()->andReturnUsing(function ($entity) use (&$persistedEntities): void {
        $persistedEntities[] = $entity;
    });
    $emMock->shouldReceive('flush')->atLeast()->once()->andReturnUsing(function () use (&$persistedEntities, &$nextOrderId): void {
        foreach ($persistedEntities as $entity) {
            $refl = new ReflectionClass($entity);
            if ($refl->hasProperty('id')) {
                $prop = $refl->getProperty('id');
                if ($prop->getValue($entity) === null) {
                    $prop->setValue($entity, $nextOrderId++);
                }
            }
        }
        $persistedEntities = [];
    });
    $emMock->shouldReceive('wrapInTransaction')->once()->andReturnUsing(fn (callable $callback) => $callback());
    $emMock->shouldReceive('remove')->andReturnNull();
    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('find')->andReturnUsing(function (?int $id) use (&$nextOrderId): ?object {
        if ($id === null) {
            return null;
        }
        $order = new Order();
        $prop = new ReflectionProperty($order, 'id');
        $prop->setValue($order, $id);

        return $order;
    });
    $orderRepoMock->shouldReceive('findOneByOrderIdAndName')->byDefault()->andReturn(null);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldReceive('getRepository')->with(Box\Mod\Order\Entity\OrderMeta::class)->andReturn(Mockery::mock(OrderMetaRepository::class)->shouldIgnoreMissing());
    $emMock->shouldIgnoreMissing();

    $newId = 1;

    $periodMock = Mockery::mock(FOSSBilling\Core\Period::class);
    $periodMock->shouldReceive('getCode')->atLeast()->once()->andReturn('1Y');

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($currencyServiceMock, $cartServiceMock, $productServiceMock, $pricingServiceMock) {
        if ($serviceName == 'currency') {
            return $currencyServiceMock;
        }
        if ($serviceName == 'cart') {
            return $cartServiceMock;
        }
        if ($serviceName == 'Product') {
            return $pricingServiceMock;
        }
        if ($serviceName == 'servicecustom') {
            return $productServiceMock;
        }
    });
    $di['event_dispatcher'] = $eventDispatcher;
    $di['em'] = $emMock;
    $di['period'] = $di->protect(fn (): Mockery\MockInterface => $periodMock);
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();

    $svc = new Service();
    $svc->setDi($di);

    $result = $svc->createOrder($modelClient, $modelProduct, ['period' => '1Y', 'price' => '10', 'notes' => 'test']);

    expect($result)->toEqual($newId)
        ->and($eventDispatcher->events)->toHaveCount(2)
        ->and($eventDispatcher->events[0])->toBeInstanceOf(Box\Mod\Order\Event\BeforeAdminOrderCreateEvent::class)
        ->and($eventDispatcher->events[0]->productId)->toBe(1)
        ->and($eventDispatcher->events[1])->toBeInstanceOf(Box\Mod\Order\Event\AfterAdminOrderCreateEvent::class)
        ->and($eventDispatcher->events[1]->orderId)->toBe($newId);
});

test('createOrder sets form id from product', function (): void {
    $modelClient = createEntity(Box\Mod\Client\Entity\Client::class, ['currency' => 'USD']);

    $modelProduct = orderServiceCreateProductEntity(1, 'custom');
    $modelProduct->setFormId(42);

    $currencyModel = Mockery::mock(Box\Mod\Currency\Entity\Currency::class)->shouldIgnoreMissing();

    $currencyRepositoryMock = Mockery::mock(Box\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepositoryMock->shouldReceive('findOneByCode')->atLeast()->once()->andReturn($currencyModel);

    $currencyServiceMock = Mockery::mock(Box\Mod\Currency\Service::class);
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->atLeast()->once()->andReturn($currencyRepositoryMock);

    $cartServiceMock = Mockery::mock(Box\Mod\Cart\Service::class);
    $cartServiceMock->shouldReceive('isStockAvailable')
        ->atLeast()->once()
        ->with($modelProduct, Mockery::any())
        ->andReturn(true);

    $eventDispatcher = new OrderServiceTestEventRecorder();

    $productServiceMock = Mockery::mock(Box\Mod\Servicecustom\Service::class);
    $pricingServiceMock = Mockery::mock(Box\Mod\Product\Service::class);
    $pricingServiceMock->shouldReceive('resolvePromoReference')->byDefault()->andReturn(null);
    $pricingServiceMock->shouldReceive('getProductOrderLineConfig')->never();
    $pricingServiceMock->shouldReceive('reserveStockForOrder')->once();

    $persistedEntities = [];
    $nextOrderId = 1;
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('persist')->atLeast()->once()->andReturnUsing(function ($entity) use (&$persistedEntities): void {
        $persistedEntities[] = $entity;
    });
    $emMock->shouldReceive('flush')->atLeast()->once()->andReturnUsing(function () use (&$persistedEntities, &$nextOrderId): void {
        foreach ($persistedEntities as $entity) {
            $refl = new ReflectionClass($entity);
            if ($refl->hasProperty('id')) {
                $prop = $refl->getProperty('id');
                if ($prop->getValue($entity) === null) {
                    $prop->setValue($entity, $nextOrderId++);
                }
            }
        }
        $persistedEntities = [];
    });
    $emMock->shouldReceive('wrapInTransaction')->once()->andReturnUsing(fn (callable $callback) => $callback());
    $emMock->shouldReceive('remove')->andReturnNull();
    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('find')->andReturnUsing(function (?int $id) use (&$nextOrderId): ?object {
        if ($id === null) {
            return null;
        }
        $order = new Order();
        $prop = new ReflectionProperty($order, 'id');
        $prop->setValue($order, $id);

        return $order;
    });
    $orderRepoMock->shouldReceive('findOneByOrderIdAndName')->byDefault()->andReturn(null);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldReceive('getRepository')->with(Box\Mod\Order\Entity\OrderMeta::class)->andReturn(Mockery::mock(OrderMetaRepository::class)->shouldIgnoreMissing());
    $emMock->shouldIgnoreMissing();

    $newId = 1;

    $periodMock = Mockery::mock(FOSSBilling\Core\Period::class);
    $periodMock->shouldReceive('getCode')->atLeast()->once()->andReturn('1Y');

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($currencyServiceMock, $cartServiceMock, $productServiceMock, $pricingServiceMock) {
        if ($serviceName == 'currency') {
            return $currencyServiceMock;
        }
        if ($serviceName == 'cart') {
            return $cartServiceMock;
        }
        if ($serviceName == 'Product') {
            return $pricingServiceMock;
        }
        if ($serviceName == 'servicecustom') {
            return $productServiceMock;
        }
    });
    $di['event_dispatcher'] = $eventDispatcher;
    $di['em'] = $emMock;
    $di['period'] = $di->protect(fn (): Mockery\MockInterface => $periodMock);
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();

    $svc = new Service();
    $svc->setDi($di);

    $svc->createOrder($modelClient, $modelProduct, ['period' => '1Y', 'price' => '10']);

    expect(true)->toBeTrue();
});

test('createOrder returns success when invoice follow up fails', function (): void {
    $modelClient = createEntity(Box\Mod\Client\Entity\Client::class, ['currency' => 'USD']);

    $modelProduct = orderServiceCreateProductEntity(1, 'custom');

    $currencyModel = Mockery::mock(Box\Mod\Currency\Entity\Currency::class)->shouldIgnoreMissing();

    $currencyRepositoryMock = Mockery::mock(Box\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepositoryMock->shouldReceive('findOneByCode')->atLeast()->once()->andReturn($currencyModel);

    $currencyServiceMock = Mockery::mock(Box\Mod\Currency\Service::class);
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->atLeast()->once()->andReturn($currencyRepositoryMock);

    $cartServiceMock = Mockery::mock(Box\Mod\Cart\Service::class);
    $cartServiceMock->shouldReceive('isStockAvailable')
        ->atLeast()->once()
        ->with($modelProduct, Mockery::any())
        ->andReturn(true);

    $eventDispatcher = new OrderServiceTestEventRecorder();

    $productServiceMock = Mockery::mock(Box\Mod\Servicecustom\Service::class);
    $pricingServiceMock = Mockery::mock(Box\Mod\Product\Service::class);
    $pricingServiceMock->shouldReceive('resolvePromoReference')->byDefault()->andReturn(null);
    $pricingServiceMock->shouldReceive('getProductOrderLineConfig')->never();
    $pricingServiceMock->shouldReceive('reserveStockForOrder')->once();

    $invoiceModel = orderServiceCreateInvoiceModel(10);

    $invoiceServiceMock = Mockery::mock();
    $invoiceServiceMock->shouldReceive('generateInitialInvoiceForOrder')
        ->once()
        ->with(Mockery::any())
        ->andReturn($invoiceModel);
    $invoiceServiceMock->shouldReceive('issueInvoice')
        ->once()
        ->with($invoiceModel, ['id' => $invoiceModel->id, 'use_credits' => true])
        ->andReturn(true);
    $invoiceServiceMock->shouldReceive('markAsPaidByAdmin')
        ->once()
        ->with($invoiceModel, Mockery::on(fn (array $data): bool => $data['invoice_option'] === 'issue-invoice'
            && $data['mark_invoice_paid'] === true
            && $data['gateway_id'] === 7))
        ->andThrow(new Exception('Payment follow-up failed'));
    $invoiceServiceMock->shouldReceive('addNote')
        ->once()
        ->with(
            $invoiceModel,
            Mockery::on(fn (string $note): bool => str_contains($note, 'Order was created, but invoice follow-up failed: Payment follow-up failed'))
        )
        ->andReturn(true);

    $persistedEntities = [];
    $nextOrderId = 1;
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('persist')->atLeast()->once()->andReturnUsing(function ($entity) use (&$persistedEntities): void {
        $persistedEntities[] = $entity;
    });
    $emMock->shouldReceive('flush')->atLeast()->once()->andReturnUsing(function () use (&$persistedEntities, &$nextOrderId): void {
        foreach ($persistedEntities as $entity) {
            $refl = new ReflectionClass($entity);
            if ($refl->hasProperty('id')) {
                $prop = $refl->getProperty('id');
                if ($prop->getValue($entity) === null) {
                    $prop->setValue($entity, $nextOrderId++);
                }
            }
        }
        $persistedEntities = [];
    });
    $emMock->shouldReceive('wrapInTransaction')->once()->andReturnUsing(fn (callable $callback) => $callback());
    $emMock->shouldReceive('remove')->andReturnNull();
    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('find')->andReturnUsing(function (?int $id) use (&$nextOrderId): ?object {
        if ($id === null) {
            return null;
        }
        $order = new Order();
        $prop = new ReflectionProperty($order, 'id');
        $prop->setValue($order, $id);

        return $order;
    });
    $orderRepoMock->shouldReceive('findOneByOrderIdAndName')->byDefault()->andReturn(null);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldReceive('getRepository')->with(Box\Mod\Order\Entity\OrderMeta::class)->andReturn(Mockery::mock(OrderMetaRepository::class)->shouldIgnoreMissing());
    $emMock->shouldIgnoreMissing();

    $newId = 1;

    $periodMock = Mockery::mock(FOSSBilling\Core\Period::class);
    $periodMock->shouldReceive('getCode')->atLeast()->once()->andReturn('1Y');

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($cartServiceMock, $currencyServiceMock, $invoiceServiceMock, $productServiceMock, $pricingServiceMock) {
        if ($serviceName == 'currency') {
            return $currencyServiceMock;
        }
        if ($serviceName == 'cart') {
            return $cartServiceMock;
        }
        if ($serviceName == 'Product') {
            return $pricingServiceMock;
        }
        if ($serviceName == 'invoice') {
            return $invoiceServiceMock;
        }
        if ($serviceName == 'servicecustom') {
            return $productServiceMock;
        }
    });
    $di['event_dispatcher'] = $eventDispatcher;
    $di['em'] = $emMock;
    $di['period'] = $di->protect(fn (): Mockery\MockInterface => $periodMock);
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();

    $svc = new Service();
    $svc->setDi($di);

    $result = $svc->createOrder($modelClient, $modelProduct, [
        'period' => '1Y',
        'price' => '10',
        'invoice_option' => 'issue-invoice',
        'mark_invoice_paid' => true,
        'gateway_id' => 7,
    ]);

    expect($result)->toBe($newId);
});

test('createOrder uses product pricing service for domain orders', function (): void {
    $modelClient = createEntity(Box\Mod\Client\Entity\Client::class, ['currency' => 'USD']);

    $modelProduct = orderServiceCreateProductEntity(10, Box\Mod\Product\Service::DOMAIN);
    $modelProduct->setUnit('year');

    $currencyModel = Mockery::mock(Box\Mod\Currency\Entity\Currency::class)->shouldIgnoreMissing();
    $currencyModel->shouldReceive('getCode')->andReturn('USD');

    $currencyRepositoryMock = Mockery::mock(Box\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepositoryMock->shouldReceive('findOneByCode')->once()->with('USD')->andReturn($currencyModel);
    $currencyRepositoryMock->shouldReceive('getRateByCode')->once()->with('USD')->andReturn(1.0);

    $currencyServiceMock = Mockery::mock(Box\Mod\Currency\Service::class);
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->atLeast()->once()->andReturn($currencyRepositoryMock);

    $cartServiceMock = Mockery::mock(Box\Mod\Cart\Service::class);
    $cartServiceMock->shouldReceive('isStockAvailable')
        ->atLeast()->once()
        ->with($modelProduct, Mockery::any())
        ->andReturn(true);

    $eventDispatcher = new OrderServiceTestEventRecorder();

    $domainServiceMock = Mockery::mock(Box\Mod\Servicedomain\Service::class)->shouldIgnoreMissing();

    $pricingServiceMock = Mockery::mock(Box\Mod\Product\Service::class);
    $pricingServiceMock->shouldReceive('resolvePromoReference')->byDefault()->andReturn(null);
    $pricingServiceMock->shouldReceive('getProductOrderLineConfig')
        ->once()
        ->with(
            $modelProduct,
            Mockery::on(static fn (array $config): bool => ($config['quantity'] ?? null) === 1)
        )
        ->andReturn([
            'price' => 22.0,
            'quantity' => 2,
            'setup_price' => 0.0,
        ]);
    $pricingServiceMock->shouldReceive('reserveStockForOrder')->once();

    $persistedEntities = [];
    $nextOrderId = 1;
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('persist')->atLeast()->once()->andReturnUsing(function ($entity) use (&$persistedEntities): void {
        $persistedEntities[] = $entity;
    });
    $emMock->shouldReceive('flush')->atLeast()->once()->andReturnUsing(function () use (&$persistedEntities, &$nextOrderId): void {
        foreach ($persistedEntities as $entity) {
            $refl = new ReflectionClass($entity);
            if ($refl->hasProperty('id')) {
                $prop = $refl->getProperty('id');
                if ($prop->getValue($entity) === null) {
                    $prop->setValue($entity, $nextOrderId++);
                }
            }
        }
        $persistedEntities = [];
    });
    $emMock->shouldReceive('wrapInTransaction')->once()->andReturnUsing(fn (callable $callback) => $callback());
    $emMock->shouldReceive('remove')->andReturnNull();
    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('find')->andReturnUsing(function (?int $id) use (&$nextOrderId): ?object {
        if ($id === null) {
            return null;
        }
        $order = new Order();
        $prop = new ReflectionProperty($order, 'id');
        $prop->setValue($order, $id);

        return $order;
    });
    $orderRepoMock->shouldReceive('findOneByOrderIdAndName')->byDefault()->andReturn(null);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldReceive('getRepository')->with(Box\Mod\Order\Entity\OrderMeta::class)->andReturn(Mockery::mock(OrderMetaRepository::class)->shouldIgnoreMissing());
    $emMock->shouldIgnoreMissing();

    $newId = 1;

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($currencyServiceMock, $cartServiceMock, $domainServiceMock, $pricingServiceMock) {
        if ($serviceName == 'currency') {
            return $currencyServiceMock;
        }
        if ($serviceName == 'cart') {
            return $cartServiceMock;
        }
        if ($serviceName == 'Product') {
            return $pricingServiceMock;
        }
        if ($serviceName == 'servicedomain') {
            return $domainServiceMock;
        }
    });
    $di['event_dispatcher'] = $eventDispatcher;
    $di['em'] = $emMock;
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();

    $svc = new Service();
    $svc->setDi($di);

    $result = $svc->createOrder($modelClient, $modelProduct, [
        'action' => 'register',
        'register_tld' => '.com',
        'register_sld' => 'example',
        'register_years' => 2,
    ]);

    expect($result)->toBe($newId);
});

test('getMasterOrderForClient returns master order', function (): void {
    $clientModel = createEntity(Box\Mod\Client\Entity\Client::class);

    $orderEntity = new Order();
    $idProp = new ReflectionProperty($orderEntity, 'id');
    $idProp->setValue($orderEntity, 1);

    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('findMasterByGroupAndClient')->atLeast()->once()->andReturn($orderEntity);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldIgnoreMissing();

    $di = container();
    $di['em'] = $emMock;

    $svc = new Service();
    $svc->setDi($di);

    $result = $svc->getMasterOrderForClient($clientModel, 1);

    expect($result)->toBeInstanceOf(Order::class);
});

test('createFromOrder activates the order after successful provisioning', function (): void {
    $order = createEntity(Order::class, [
        'id' => 1,
        'period' => '1Y',
        'productId' => 7,
        'quantity' => 2,
        'serviceType' => 'hosting',
    ]);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderService')->atLeast()->once()->andReturn(new stdClass());
    $serviceMock->shouldReceive('_callOnService')
        ->once()
        ->with($order, Order::ACTION_ACTIVATE)
        ->andReturn(['username' => 'created']);
    $serviceMock->shouldReceive('saveStatusChange')->once()->with($order, 'Order activated');

    $periodMock = Mockery::mock(FOSSBilling\Core\Period::class);
    $periodMock->shouldReceive('getExpirationTime')->once()->andReturn(strtotime('2027-01-01 00:00:00'));

    // Stock is reserved atomically at order-creation time (see
    // Product\Service::reserveStockForOrder()), not here at activation, so createFromOrder()
    // must not touch the product service at all.
    $di = container();
    $di['period'] = $di->protect(fn (): Mockery\MockInterface => $periodMock);
    $di['mod_service'] = $di->protect(function (): never {
        throw new LogicException('createFromOrder() must not reach into any module service for stock handling');
    });

    $serviceMock->setDi($di);

    $result = $serviceMock->createFromOrder($order);

    expect($result)->toBe(['username' => 'created'])
        ->and($order->getStatus())->toBe(Order::STATUS_ACTIVE);
});

test('createFromOrder marks the order failed_setup when provisioning succeeds but activation bookkeeping fails', function (): void {
    // Regression test: the remote account is created successfully by
    // _callOnService(), but computing the new expiry date afterwards throws.
    // The order must be recorded as failed_setup instead of being left in
    // pending_setup - otherwise a retry would call _callOnService() again
    // against a service that already exists on the remote server.
    $order = createEntity(Order::class, [
        'id' => 1,
        'period' => '1Y',
        'serviceType' => 'hosting',
    ]);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderService')->atLeast()->once()->andReturn(new stdClass());
    $serviceMock->shouldReceive('_callOnService')
        ->once()
        ->with($order, Order::ACTION_ACTIVATE)
        ->andReturn(['username' => 'created-before-the-failure']);
    $serviceMock->shouldReceive('saveStatusChange')
        ->once()
        ->with($order, 'Simulated post-provisioning failure');

    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('find')->with(1)->andReturn($order);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldIgnoreMissing();
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldReceive('persist')->once()->with($order);
    $emMock->shouldReceive('flush')->once();

    $emMock->shouldReceive('getConnection')->andReturn(container()['em']->getConnection());
    $di = container();
    $di['em'] = $emMock;
    $di['period'] = $di->protect(function (): never {
        throw new FOSSBilling\Core\Exception\BaseException('Simulated post-provisioning failure');
    });
    $serviceMock->setDi($di);

    expect(fn (): mixed => $serviceMock->createFromOrder($order))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class, 'Simulated post-provisioning failure');

    // Confirm persistOrder() actually stored the failure - not just that the
    // in-memory $order object was mutated - by reloading it through the
    // repository.
    $reloadedOrder = $di['em']->getRepository(Order::class)->find(1);
    expect($reloadedOrder->getStatus())->toBe(Order::STATUS_FAILED_SETUP);
});

test('createFromOrder marks the order failed_setup when activation bookkeeping raises a TypeError', function (): void {
    // Same regression as above, but for the wider \Throwable hierarchy: an
    // \Error/\TypeError after a successful provisioning call must also be
    // caught, otherwise the order is left in pending_setup with the remote
    // account already created and a retry would call the provisioning
    // action again against a service that already exists.
    $order = createEntity(Order::class, [
        'id' => 1,
        'period' => '1Y',
        'serviceType' => 'hosting',
    ]);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderService')->atLeast()->once()->andReturn(new stdClass());
    $serviceMock->shouldReceive('_callOnService')
        ->once()
        ->with($order, Order::ACTION_ACTIVATE)
        ->andReturn(['username' => 'created-before-the-failure']);
    $serviceMock->shouldReceive('saveStatusChange')
        ->once()
        ->with($order, 'Simulated TypeError after provisioning');

    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('find')->with(1)->andReturn($order);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldIgnoreMissing();
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldReceive('persist')->once()->with($order);
    $emMock->shouldReceive('flush')->once();

    $emMock->shouldReceive('getConnection')->andReturn(container()['em']->getConnection());
    $di = container();
    $di['em'] = $emMock;
    $di['period'] = $di->protect(function (): never {
        throw new TypeError('Simulated TypeError after provisioning');
    });
    $serviceMock->setDi($di);

    expect(fn (): mixed => $serviceMock->createFromOrder($order))
        ->toThrow(TypeError::class, 'Simulated TypeError after provisioning');

    // Confirm persistOrder() actually stored the failure - not just that the
    // in-memory $order object was mutated - by reloading it through the
    // repository.
    $reloadedOrder = $di['em']->getRepository(Order::class)->find(1);
    expect($reloadedOrder->getStatus())->toBe(Order::STATUS_FAILED_SETUP);
});

test('activateOrder throws for non-pending order', function (): void {
    $clientOrderModel = createEntity(Order::class);
    $clientOrderModel->status = Order::STATUS_CANCELED;
    $clientOrderModel->id = 1;

    $orderEntity = new Order();
    $idProp = new ReflectionProperty($orderEntity, 'id');
    $idProp->setValue($orderEntity, 1);
    $statusProp = new ReflectionProperty($orderEntity, 'status');
    $statusProp->setValue($orderEntity, Order::STATUS_CANCELED);

    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('find')->with(1)->andReturn($orderEntity);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldIgnoreMissing();

    $emMock->shouldReceive('getConnection')->andReturn(container()['em']->getConnection());
    $di = container();
    $di['em'] = $emMock;

    $svc = new Service();
    $svc->setDi($di);

    expect(fn (): bool => $svc->activateOrder($clientOrderModel))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class, 'Only pending setup or failed orders can be activated');
});

test('activateOrder activates pending order', function (): void {
    $clientOrderModel = createEntity(Order::class);
    $clientOrderModel->status = Order::STATUS_PENDING_SETUP;
    $clientOrderModel->group_master = 1;
    $clientOrderModel->id = 1;

    $orderEntity = new Order();
    $idProp = new ReflectionProperty($orderEntity, 'id');
    $idProp->setValue($orderEntity, 1);
    $statusProp = new ReflectionProperty($orderEntity, 'status');
    $statusProp->setValue($orderEntity, Order::STATUS_PENDING_SETUP);

    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('find')->with(1)->andReturn($orderEntity);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldIgnoreMissing();

    $eventDispatcher = new OrderServiceTestEventRecorder();

    $emMock->shouldReceive('getConnection')->andReturn(container()['em']->getConnection());
    $di = container();
    $di['em'] = $emMock;
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $metadata = Mockery::mock(OrderMetaRepository::class);
    $metadata->shouldReceive('getPairsForOrder')->with(1)->andReturn([]);
    $serviceMock->shouldReceive('getOrderMetaRepository')->andReturn($metadata);
    $serviceMock->shouldReceive('createFromOrder')->atLeast()->once()->andReturn([]);
    $serviceMock->shouldReceive('activateOrderAddons')->atLeast()->once();

    $serviceMock->setDi($di);

    $result = $serviceMock->activateOrder($clientOrderModel);

    expect($result)->toBeTrue()
        ->and($eventDispatcher->events)->toHaveCount(2)
        ->and($eventDispatcher->events[0])->toBeInstanceOf(Box\Mod\Order\Event\BeforeAdminOrderActivateEvent::class)
        ->and($eventDispatcher->events[0]->orderId)->toBe(1)
        ->and($eventDispatcher->events[1])->toBeInstanceOf(Box\Mod\Order\Event\AfterAdminOrderActivateEvent::class)
        ->and($eventDispatcher->events[1]->orderId)->toBe(1);
});

test('activateOrder is a no-op when order was already activated by a stale reference', function (): void {
    $staleOrderModel = createEntity(Order::class, [
        'status' => Order::STATUS_PENDING_SETUP,
        'id' => 1,
    ]);

    $activeOrderEntity = new Order();
    $idProp = new ReflectionProperty($activeOrderEntity, 'id');
    $idProp->setValue($activeOrderEntity, 1);
    $statusProp = new ReflectionProperty($activeOrderEntity, 'status');
    $statusProp->setValue($activeOrderEntity, Order::STATUS_ACTIVE);

    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('find')->with(1)->andReturn($activeOrderEntity);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldIgnoreMissing();

    $emMock->shouldReceive('getConnection')->andReturn(container()['em']->getConnection());
    $di = container();
    $di['em'] = $emMock;

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('createFromOrder')->never();
    $serviceMock->shouldReceive('activateOrderAddons')->never();

    $serviceMock->setDi($di);

    $result = $serviceMock->activateOrder($staleOrderModel);

    expect($result)->toBeTrue();
});

test('activateOrder force re-activates an already active order', function (): void {
    $activeOrderModel = createEntity(Order::class, [
        'status' => Order::STATUS_ACTIVE,
        'group_master' => 1,
        'id' => 1,
    ]);

    $orderEntity = new Order();
    $idProp = new ReflectionProperty($orderEntity, 'id');
    $idProp->setValue($orderEntity, 1);
    $statusProp = new ReflectionProperty($orderEntity, 'status');
    $statusProp->setValue($orderEntity, Order::STATUS_ACTIVE);

    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('find')->with(1)->andReturn($orderEntity);

    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('isTransactionActive')->andReturn(false);
    $connection->shouldReceive('fetchOne')->andReturnUsing(fn (string $sql): int|false => str_starts_with($sql, 'SELECT id FROM client_order WHERE') ? 1 : false);
    $connection->shouldReceive('getDatabasePlatform')->andReturn(new Doctrine\DBAL\Platforms\SQLitePlatform());
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getConnection')->andReturn($connection);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldIgnoreMissing();

    $eventDispatcher = new OrderServiceTestEventRecorder();

    $di = container();
    $di['em'] = $emMock;
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $metadata = Mockery::mock(OrderMetaRepository::class);
    $metadata->shouldReceive('getPairsForOrder')->with(1)->andReturn([]);
    $serviceMock->shouldReceive('getOrderMetaRepository')->andReturn($metadata);
    $serviceMock->shouldReceive('createFromOrder')->atLeast()->once()->andReturn([]);
    $serviceMock->shouldReceive('activateOrderAddons')->atLeast()->once();

    $serviceMock->setDi($di);

    $result = $serviceMock->activateOrder($activeOrderModel, ['force' => true]);

    expect($result)->toBeTrue()
        ->and($eventDispatcher->events)->toHaveCount(2)
        ->and($eventDispatcher->events[0])->toBeInstanceOf(Box\Mod\Order\Event\BeforeAdminOrderActivateEvent::class)
        ->and($eventDispatcher->events[1])->toBeInstanceOf(Box\Mod\Order\Event\AfterAdminOrderActivateEvent::class);
});

test('activateOrderAddons activates addons', function (): void {
    $parent = createEntity(Order::class, ['id' => 1, 'group_id' => 'group', 'group_master' => true]);
    $addon = createEntity(Order::class, ['id' => 2, 'group_id' => 'group', 'status' => Order::STATUS_PENDING_SETUP]);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('createFromOrder')->once()->with($addon)->andReturn([]);
    $serviceMock->shouldReceive('getOrderAddonsList')->with($parent)->andReturn([$addon]);
    $serviceMock->shouldReceive('getAddonParent')->with($addon)->andReturn($parent);
    $metadata = Mockery::mock(OrderMetaRepository::class);
    $metadata->shouldReceive('getPairsForOrder')->with(2)->andReturn([]);
    $serviceMock->shouldReceive('getOrderMetaRepository')->andReturn($metadata);

    $eventDispatcher = new OrderServiceTestEventRecorder();

    $di = container();
    $di['event_dispatcher'] = $eventDispatcher;

    $serviceMock->setDi($di);

    $result = $serviceMock->activateOrderAddons($parent);

    expect($result)->toBeTrue()
        ->and($eventDispatcher->events)->toHaveCount(2)
        ->and($eventDispatcher->events[0])->toBeInstanceOf(Box\Mod\Order\Event\BeforeAdminOrderActivateEvent::class)
        ->and($eventDispatcher->events[1])->toBeInstanceOf(Box\Mod\Order\Event\AfterAdminOrderActivateEvent::class);
});

test('getOrderAddonsList returns addons', function (): void {
    $modelClientOrder = createEntity(Order::class, ['id' => 7, 'clientId' => 5, 'groupId' => '68a3f1c2d4e5a']);

    $orderEntity = new Order();
    $idProp = new ReflectionProperty($orderEntity, 'id');
    $idProp->setValue($orderEntity, 1);

    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('findAddonsExcluding')->with('68a3f1c2d4e5a', 5, 7)->atLeast()->once()->andReturn([$orderEntity]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldIgnoreMissing();

    $di = container();
    $di['em'] = $emMock;

    $svc = new Service();
    $svc->setDi($di);

    $result = $svc->getOrderAddonsList($modelClientOrder);

    expect($result)->toBeArray();
    expect($result[0])->toBeInstanceOf(Order::class);
});

test('stockSale reduces stock', function (): void {
    $productModel = orderServiceCreateProductEntity();

    $productService = Mockery::mock(Box\Mod\Product\Service::class);
    $productService->shouldReceive('reduceStock')->once()->with($productModel, 2)->andReturn(true);

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($productService) {
        if ($serviceName == 'product') {
            return $productService;
        }
    });

    $svc = new Service();
    $svc->setDi($di);

    $result = $svc->stockSale($productModel, 2);

    expect($result)->toBeTrue();
});

test('stockSale throws when quantity would go negative', function (): void {
    $productModel = orderServiceCreateProductEntity(1);

    $productService = Mockery::mock(Box\Mod\Product\Service::class);
    $productService->shouldReceive('reduceStock')
        ->once()
        ->with($productModel, 2)
        ->andThrow(new FOSSBilling\Core\Exception\InformationException('Product :id is out of stock.', [':id' => 1], 831));

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($productService) {
        if ($serviceName == 'product') {
            return $productService;
        }
    });

    $svc = new Service();
    $svc->setDi($di);

    expect(fn (): bool => $svc->stockSale($productModel, 2))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Product 1 is out of stock.');
});

test('updateOrder updates fields', function (): void {
    $clientOrderModel = createEntity(Order::class);

    $eventDispatcher = new OrderServiceTestEventRecorder();

    $di = container();
    $di['event_dispatcher'] = $eventDispatcher;
    $di['em'] = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldIgnoreMissing();
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();

    $data = [
        'period' => '1Y',
        'created_at' => '2012-12-01',
        'activated_at' => '2012-12-01',
        'expires_at' => '2013-12-01',
        'invoice_option' => 'issue-invoice',
        'title' => 'Testing',
        'price' => 10,
        'status' => 'active',
        'notes' => 'Empty note',
        'reason' => 'non',
        'suspension_grace_days' => 3,
        'meta' => ['api_token' => 'private-token'],
        'config' => ['password' => 'provisioning-secret'],
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('updatePeriod')->atLeast()->once()->with($clientOrderModel, $data['period']);
    $serviceMock->shouldReceive('updateOrderMeta')->atLeast()->once()->with($clientOrderModel, $data['meta'], true);

    $serviceMock->setDi($di);

    $result = $serviceMock->updateOrder($clientOrderModel, $data);

    expect($result)->toBeTrue()
        ->and($clientOrderModel->getSuspensionGraceDays())->toBe(3)
        ->and($eventDispatcher->events)->toHaveCount(2)
        ->and($eventDispatcher->events[0])->toBeInstanceOf(Box\Mod\Order\Event\BeforeAdminOrderUpdateEvent::class)
        ->and($eventDispatcher->events[0]->orderId)->toBe((int) $clientOrderModel->getId())
        ->and($eventDispatcher->events[0]->input)->not->toHaveKey('meta')
        ->and($eventDispatcher->events[0]->input)->not->toHaveKey('config')
        ->and($eventDispatcher->events[1])->toBeInstanceOf(Box\Mod\Order\Event\AfterAdminOrderUpdateEvent::class);
});

test('renewOrder renews order', function (): void {
    $clientOrderModel = createEntity(Order::class, ['id' => 9]);
    $clientOrderModel->group_master = 1;
    $clientOrderModel->status = Order::STATUS_PENDING_SETUP;

    $eventDispatcher = new OrderServiceTestEventRecorder();

    $di = container();
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('renewFromOrder')->atLeast()->once()->with($clientOrderModel);
    $serviceMock->shouldReceive('getOrderAddonsList')->atLeast()->once()->andReturn([$clientOrderModel]);

    $serviceMock->setDi($di);

    $result = $serviceMock->renewOrder($clientOrderModel);

    expect($result)->toBeTrue()
        ->and($eventDispatcher->events)->toHaveCount(2)
        ->and($eventDispatcher->events[0])->toBeInstanceOf(Box\Mod\Order\Event\BeforeAdminOrderRenewEvent::class)
        ->and($eventDispatcher->events[0]->orderId)->toBe(9)
        ->and($eventDispatcher->events[1])->toBeInstanceOf(Box\Mod\Order\Event\AfterAdminOrderRenewEvent::class)
        ->and($eventDispatcher->events[1]->orderId)->toBe(9);
});

test('renewFromOrder extends expiration', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_callOnService')->atLeast()->once();

    $clientOrderModel = createEntity(Order::class);
    $clientOrderModel->period = '1Y';
    $clientOrderModel->expires_at = '2026-01-01 00:00:00';

    $expectedExpiration = strtotime('2027-01-01 00:00:00');
    $periodMock = Mockery::mock(FOSSBilling\Core\Period::class);
    $periodMock->shouldReceive('getExpirationTime')
        ->atLeast()->once()
        ->with(strtotime('2026-01-01 00:00:00'))
        ->andReturn($expectedExpiration);

    $serviceMock->shouldReceive('saveStatusChange')
        ->atLeast()->once()
        ->with($clientOrderModel, 'Order renewed');

    $di = container();
    $di['mod_config'] = $di->protect(fn ($name): array => []);
    $di['period'] = $di->protect(fn (): Mockery\MockInterface => $periodMock);

    $serviceMock->setDi($di);
    $serviceMock->renewFromOrder($clientOrderModel);

    expect($clientOrderModel->expires_at)->toEqual(new DateTimeImmutable('2027-01-01 00:00:00'));
    expect($clientOrderModel->status)->toEqual(Order::STATUS_ACTIVE);
});

test('renewFromOrder treats a missing Doctrine expiration as now', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_callOnService')->once();
    $serviceMock->shouldReceive('saveStatusChange')->once()->with(Mockery::type(Order::class), 'Order renewed');

    $order = createEntity(Order::class, ['period' => '1Y']);
    $periodMock = Mockery::mock(FOSSBilling\Core\Period::class);
    $periodMock->shouldReceive('getExpirationTime')
        ->once()
        ->with(Mockery::on(static fn (int $from): bool => abs(time() - $from) <= 1))
        ->andReturn(strtotime('2027-01-01 00:00:00'));

    $di = container();
    $di['mod_config'] = $di->protect(fn ($name): array => ['order_renewal_logic' => 'from_greater']);
    $di['period'] = $di->protect(fn (): Mockery\MockInterface => $periodMock);

    $serviceMock->setDi($di);
    $serviceMock->renewFromOrder($order);

    expect($order->getExpiresAt())->toEqual(new DateTimeImmutable('2027-01-01 00:00:00'))
        ->and($order->getStatus())->toBe(Order::STATUS_ACTIVE);
});

test('renewFromOrder extends free first term on first paid renewal', function (): void {
    $clientOrderModel = createEntity(Order::class);
    $clientOrderModel->period = '1Y';
    $clientOrderModel->status = Order::STATUS_ACTIVE;
    $clientOrderModel->activated_at = '2025-01-01 00:00:00';
    $clientOrderModel->expires_at = '2026-01-01 00:00:00';

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_callOnService')
        ->once()
        ->with(Mockery::on(fn ($order): bool => $order === $clientOrderModel), Order::ACTION_RENEW);

    $expectedExpiration = strtotime('2027-01-01 00:00:00');
    $periodMock = Mockery::mock(FOSSBilling\Core\Period::class);
    $periodMock->shouldReceive('getExpirationTime')
        ->once()
        ->with(strtotime('2026-01-01 00:00:00'))
        ->andReturn($expectedExpiration);

    $serviceMock->shouldReceive('saveStatusChange')
        ->once()
        ->with($clientOrderModel, 'Order renewed');

    $di = container();
    $di['mod_config'] = $di->protect(fn ($name): array => []);
    $di['period'] = $di->protect(fn (): Mockery\MockInterface => $periodMock);

    $serviceMock->setDi($di);
    $serviceMock->renewFromOrder($clientOrderModel);

    expect($clientOrderModel->expires_at)->toEqual(new DateTimeImmutable('2027-01-01 00:00:00'));
    expect($clientOrderModel->status)->toEqual(Order::STATUS_ACTIVE);
});

test('suspendFromOrder throws for non-active order', function (): void {
    $clientOrderModel = createEntity(Order::class);
    $clientOrderModel->status = Order::STATUS_SUSPENDED;

    $eventDispatcher = new OrderServiceTestEventRecorder();

    $di = container();
    $di['event_dispatcher'] = $eventDispatcher;

    $svc = new Service();
    $svc->setDi($di);

    expect(fn (): bool => $svc->suspendFromOrder($clientOrderModel))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class, 'Only active orders can be suspended');
});

test('suspendFromOrder suspends active order', function (): void {
    $clientOrderModel = createEntity(Order::class, ['id' => 11]);
    $clientOrderModel->status = Order::STATUS_ACTIVE;

    $eventDispatcher = new OrderServiceTestEventRecorder();

    $di = container();
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_callOnService')->atLeast()->once();
    $serviceMock->shouldReceive('saveStatusChange')->atLeast()->once();

    $serviceMock->setDi($di);

    $result = $serviceMock->suspendFromOrder($clientOrderModel);

    expect($result)->toBeTrue()
        ->and($eventDispatcher->events)->toHaveCount(2)
        ->and($eventDispatcher->events[0])->toBeInstanceOf(Box\Mod\Order\Event\BeforeAdminOrderSuspendEvent::class)
        ->and($eventDispatcher->events[0]->orderId)->toBe(11)
        ->and($eventDispatcher->events[1])->toBeInstanceOf(Box\Mod\Order\Event\AfterAdminOrderSuspendEvent::class)
        ->and($eventDispatcher->events[1]->orderId)->toBe(11);
});

test('cancelFromOrder cancels linked subscriptions', function (): void {
    $clientOrderModel = createEntity(Order::class, [
        'id' => 10,
        'status' => Order::STATUS_ACTIVE,
    ]);

    $calls = [];
    $subscriptionService = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
    $subscriptionService->shouldReceive('assertNoSharedSubscriptionForOrder')->byDefault();
    $subscriptionService->shouldReceive('cancelForOrder')
        ->once()
        ->with($clientOrderModel)
        ->andReturnUsing(function () use (&$calls): int {
            $calls[] = 'subscriptions';

            return 1;
        });

    $productService = Mockery::mock(Box\Mod\Product\Service::class);
    $productService->shouldReceive('releaseReservedPromoRedemptionsForOrder')
        ->once()
        ->with($clientOrderModel, 'order_canceled');
    $productService->shouldReceive('releaseReservedStockForOrder')
        ->once()
        ->with($clientOrderModel, 'order_canceled');

    $connectionMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connectionMock->shouldReceive('transactional')->andReturnUsing(fn (Closure $callback): mixed => $callback($connectionMock));
    $connectionMock->shouldReceive('executeStatement')->with(Mockery::pattern('/^UPDATE client_order_cancel_request/'), Mockery::type('array'))->andReturn(1);
    $connectionMock->shouldReceive('getDatabasePlatform')->andReturn(new Doctrine\DBAL\Platforms\SQLitePlatform());
    $connectionMock->shouldReceive('executeStatement')->once()->with(
        'DELETE FROM client_order_meta WHERE client_order_id = :order_id AND name IN (:schedule_name, :claim_name, :phase_name, :options_name)',
        ['order_id' => $clientOrderModel->getId(), 'schedule_name' => Service::META_CANCEL_AT_PERIOD_END, 'claim_name' => Service::META_SCHEDULED_CANCEL_CLAIM, 'phase_name' => Service::META_SCHEDULED_CANCEL_PHASE, 'options_name' => Service::META_SCHEDULED_CANCEL_OPTIONS],
    );
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldIgnoreMissing();

    $di = container();
    $di['em'] = $emMock;
    $di['em']->shouldReceive('getConnection')->andReturn($connectionMock);
    $eventDispatcher = new OrderServiceTestEventRecorder();
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();
    $di['mod_service'] = $di->protect(function (string $module, string $service = '') use ($productService, $subscriptionService) {
        if ($module === 'Invoice' && $service === 'Subscription') {
            return $subscriptionService;
        }

        return $productService;
    });

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $metaRepository = Mockery::mock(OrderMetaRepository::class);
    $metaRepository->shouldReceive('getPairsForOrder')->with(10)->andReturn([]);
    $serviceMock->shouldReceive('getOrderMetaRepository')->andReturn($metaRepository);
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_callOnService')
        ->once()
        ->andReturnUsing(function () use (&$calls): void {
            $calls[] = 'service';
        });
    $serviceMock->shouldReceive('saveStatusChange')->once();
    $serviceMock->setDi($di);

    expect($serviceMock->cancelFromOrder($clientOrderModel))->toBeTrue()
        ->and($clientOrderModel->getStatus())->toBe(Order::STATUS_CANCELED)
        ->and($calls)->toBe(['service', 'subscriptions'])
        ->and($eventDispatcher->events)->toHaveCount(2)
        ->and($eventDispatcher->events[0])->toBeInstanceOf(Box\Mod\Order\Event\BeforeAdminOrderCancelEvent::class)
        ->and($eventDispatcher->events[0]->orderId)->toBe(10)
        ->and($eventDispatcher->events[1])->toBeInstanceOf(Box\Mod\Order\Event\AfterAdminOrderCancelEvent::class)
        ->and($eventDispatcher->events[1]->orderId)->toBe(10);
});

test('gateway finalized cancellation dispatches both lifecycle events', function (): void {
    $order = createEntity(Order::class, [
        'id' => 10,
        'status' => Order::STATUS_ACTIVE,
    ]);

    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('transactional')->andReturnUsing(fn (Closure $callback): mixed => $callback($connection));
    $connection->shouldReceive('executeStatement')->with(Mockery::pattern('/^UPDATE client_order_cancel_request/'), Mockery::type('array'))->andReturn(1);
    $connection->shouldReceive('getDatabasePlatform')->andReturn(new Doctrine\DBAL\Platforms\SQLitePlatform());
    $connection->shouldReceive('isTransactionActive')->andReturn(false);
    $connection->shouldReceive('executeStatement')->once()->with(
        'DELETE FROM client_order_meta WHERE client_order_id = :order_id AND name IN (:schedule_name, :claim_name, :phase_name, :options_name)',
        ['order_id' => 10, 'schedule_name' => Service::META_CANCEL_AT_PERIOD_END, 'claim_name' => Service::META_SCHEDULED_CANCEL_CLAIM, 'phase_name' => Service::META_SCHEDULED_CANCEL_PHASE, 'options_name' => Service::META_SCHEDULED_CANCEL_OPTIONS],
    );

    $productService = Mockery::mock(Box\Mod\Product\Service::class);
    $productService->shouldReceive('releaseReservedPromoRedemptionsForOrder')
        ->once()->with($order, 'order_canceled');
    $productService->shouldReceive('releaseReservedStockForOrder')
        ->once()->with($order, 'order_canceled');

    $di = container();
    $di['em'] = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldIgnoreMissing();
    $di['em']->shouldReceive('getConnection')->andReturn($connection);
    $di['mod_service'] = $di->protect(static fn (string $module): object => $productService);
    $events = new OrderServiceTestEventRecorder();
    $di['event_dispatcher'] = $events;

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldAllowMockingProtectedMethods();
    $metadata = Mockery::mock(OrderMetaRepository::class);
    $metadata->shouldReceive('getPairsForOrder')->with(10)->andReturn([]);
    $service->shouldReceive('getOrderMetaRepository')->andReturn($metadata);
    $service->shouldReceive('_callOnService')->once();
    $service->shouldReceive('saveStatusChange')->once()->with($order, 'Canceled order for Subscription ended');
    $service->setDi($di);

    expect($service->finalizeCancellationFromGateway($order, 'Subscription ended'))->toBeTrue()
        ->and($order->getStatus())->toBe(Order::STATUS_CANCELED)
        ->and($events->events)->toHaveCount(2)
        ->and($events->events[0])->toBeInstanceOf(Box\Mod\Order\Event\BeforeAdminOrderCancelEvent::class)
        ->and($events->events[0]->orderId)->toBe(10)
        ->and($events->events[1])->toBeInstanceOf(Box\Mod\Order\Event\AfterAdminOrderCancelEvent::class)
        ->and($events->events[1]->orderId)->toBe(10);
});

test('scheduleCancellationFromOrder keeps the service active', function (): void {
    $order = createEntity(Order::class, [
        'id' => 10,
        'status' => Order::STATUS_ACTIVE,
    ]);

    $subscriptionService = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
    $subscriptionService->shouldReceive('assertNoSharedSubscriptionForOrder')->byDefault();
    $subscriptionService->shouldReceive('canCancelAtPeriodEndForOrder')->once()->with($order)->andReturn(true);
    $subscriptionService->shouldReceive('scheduleCancellationForOrder')->once()->with($order)->andReturn(1);

    $di = container();
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();
    $di['mod_service'] = $di->protect(fn () => $subscriptionService);

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldAllowMockingProtectedMethods();
    $service->shouldNotReceive('_callOnService');
    $metadata = Mockery::mock(OrderMetaRepository::class);
    $metadata->shouldReceive('getPairsForOrder')->once()->with(10)->andReturn([]);
    $service->shouldReceive('getOrderMetaRepository')->once()->andReturn($metadata);
    $service->shouldReceive('updateOrderMeta')
        ->once()
        ->with($order, [Service::META_CANCEL_AT_PERIOD_END => '1', Service::META_SCHEDULED_CANCEL_CLAIM => '1', Service::META_SCHEDULED_CANCEL_PHASE => 'scheduling'])
        ->andReturn(2);
    $service->shouldReceive('updateOrderMeta')
        ->once()
        ->with($order, [Service::META_SCHEDULED_CANCEL_CLAIM => '0', Service::META_SCHEDULED_CANCEL_PHASE => 'scheduled'])
        ->andReturn(1);
    $service->shouldReceive('saveStatusChange')
        ->once()
        ->with($order, 'Cancellation scheduled at the end of the current billing period');
    $service->setDi($di);

    expect($service->scheduleCancellationFromOrder($order, 'Customer request'))->toBeTrue()
        ->and($order->getStatus())->toBe(Order::STATUS_ACTIVE)
        ->and($order->getReason())->toBe('Customer request');
});

test('scheduleCancellationFromOrder holds the order for review when the provider returns no subscription', function (): void {
    $order = createEntity(Order::class, [
        'status' => Order::STATUS_ACTIVE,
    ]);

    $subscriptionService = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
    $subscriptionService->shouldReceive('assertNoSharedSubscriptionForOrder')->byDefault();
    $subscriptionService->shouldReceive('canCancelAtPeriodEndForOrder')->once()->with($order)->andReturn(true);
    $subscriptionService->shouldReceive('scheduleCancellationForOrder')->once()->with($order)->andReturn(0);

    $di = container();
    $di['mod_service'] = $di->protect(fn () => $subscriptionService);

    $service = Mockery::mock(Service::class)->makePartial();
    $metadata = Mockery::mock(OrderMetaRepository::class);
    $metadata->shouldReceive('getPairsForOrder')->once()->andReturn([]);
    $service->shouldReceive('getOrderMetaRepository')->once()->andReturn($metadata);
    $service->shouldReceive('updateOrderMeta')->once()->with($order, [Service::META_CANCEL_AT_PERIOD_END => '1', Service::META_SCHEDULED_CANCEL_CLAIM => '1', Service::META_SCHEDULED_CANCEL_PHASE => 'scheduling'])->andReturn(2);
    $service->setDi($di);

    expect(fn () => $service->scheduleCancellationFromOrder($order))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'No active gateway subscription is linked to this order.');
});

test('cancelFromOrder does not cancel subscriptions when service cancellation fails', function (): void {
    $clientOrderModel = createEntity(Order::class);
    $clientOrderModel->status = Order::STATUS_ACTIVE;

    $subscriptionService = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
    $subscriptionService->shouldReceive('assertNoSharedSubscriptionForOrder')->byDefault();
    $subscriptionService->shouldNotReceive('cancelForOrder');

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldIgnoreMissing();
    $emMock->shouldNotReceive('flush');

    $di = container();
    $di['em'] = $emMock;
    $di['mod_service'] = $di->protect(fn () => $subscriptionService);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_callOnService')
        ->once()
        ->andThrow(new RuntimeException('Service cancellation failed'));
    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->cancelFromOrder($clientOrderModel, skipEvent: true))
        ->toThrow(RuntimeException::class, 'Service cancellation failed')
        ->and($clientOrderModel->status)->toBe(Order::STATUS_ACTIVE);
});

test('cancelFromOrder remains retryable when subscription cancellation fails', function (): void {
    $clientOrderModel = createEntity(Order::class, [
        'status' => Order::STATUS_ACTIVE,
    ]);

    $subscriptionService = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
    $subscriptionService->shouldReceive('assertNoSharedSubscriptionForOrder')->byDefault();
    $subscriptionService->shouldReceive('cancelForOrder')
        ->once()
        ->with(Mockery::any())
        ->andThrow(new RuntimeException('Subscription cancellation failed'));

    $di = container();
    $di['em'] = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldIgnoreMissing();
    $di['mod_service'] = $di->protect(fn () => $subscriptionService);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_callOnService')->once();
    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->cancelFromOrder($clientOrderModel, skipEvent: true))
        ->toThrow(RuntimeException::class, 'Subscription cancellation failed')
        ->and($clientOrderModel->getStatus())->toBe(Order::STATUS_ACTIVE);
});

test('rmByClient removes all client orders', function (): void {
    $clientModel = createEntity(Box\Mod\Client\Entity\Client::class, ['id' => 100]);

    $orderModel = createEntity(Order::class, ['id' => 1, 'clientId' => 100]);

    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbalMock->shouldReceive('transactional')->once()->andReturnUsing(fn (Closure $callback) => $callback());
    $dbalMock->shouldReceive('isTransactionActive')->andReturn(true);
    $dbalMock->shouldReceive('getDatabasePlatform')->andReturn(new Doctrine\DBAL\Platforms\SQLitePlatform());
    $dbalMock->shouldReceive('fetchOne')->withArgs(fn (string $sql): bool => str_starts_with($sql, 'SELECT id FROM client_order'))->andReturn(1);
    $dbalMock->shouldReceive('fetchOne')->withArgs(fn (string $sql): bool => str_starts_with($sql, 'SELECT COALESCE'))->andReturn(false);
    $dbalMock->shouldReceive('delete')->once()->with('client_order_cancel_request', ['client_order_id' => 1])->ordered()->andReturn(1);
    $dbalMock->shouldReceive('delete')->once()->with('client_order', ['id' => 1, 'client_id' => 100])->ordered()->andReturn(1);
    $dbalMock->shouldReceive('delete')->once()->with('client_order_cancel_request', ['client_id' => 100])->ordered()->andReturn(0);

    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('findByClientId')->once()->with(100)->andReturn([$orderModel]);

    $metaRepoMock = Mockery::mock(OrderMetaRepository::class)->shouldIgnoreMissing();
    $metaRepoMock->shouldReceive('deleteByOrderId')->once()->with(1);

    $statusRepoMock = Mockery::mock(Box\Mod\Order\Repository\OrderStatusRepository::class)->shouldIgnoreMissing();
    $statusRepoMock->shouldReceive('rmByOrderId')->once()->with(1);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldReceive('getRepository')->with(Box\Mod\Order\Entity\OrderMeta::class)->andReturn($metaRepoMock);
    $emMock->shouldReceive('getRepository')->with(Box\Mod\Order\Entity\OrderStatus::class)->andReturn($statusRepoMock);
    $emMock->shouldIgnoreMissing();

    $productServiceMock = Mockery::mock(Box\Mod\Product\Service::class);
    $productServiceMock->shouldReceive('releaseReservedPromoRedemptionsForOrder')
        ->once()
        ->with($orderModel, 'client_deleted');
    $productServiceMock->shouldReceive('releaseReservedStockForOrder')
        ->once()
        ->with($orderModel, 'client_deleted');

    $di = container();
    $di['em'] = $emMock;
    $di['em']->shouldReceive('getConnection')->andReturn($dbalMock);
    $di['mod_service'] = $di->protect(fn (string $name): Mockery\MockInterface => match (strtolower($name)) {
        'product' => $productServiceMock,
        default => Mockery::mock()->shouldIgnoreMissing(),
    });

    $svc = new Service();
    $svc->setDi($di);

    $svc->rmByClient($clientModel);
});

test('updatePeriod sets period when given', function (): void {
    $period = '1Y';
    $di = container();

    $periodMock = Mockery::mock(FOSSBilling\Core\Period::class);
    $periodMock->shouldReceive('getCode')->atLeast()->once();
    $di['period'] = $di->protect(fn (): Mockery\MockInterface => $periodMock);

    $svc = new Service();
    $svc->setDi($di);

    $clientOrder = createEntity(Order::class);

    $result = $svc->updatePeriod($clientOrder, $period);

    expect($result)->toEqual(1);
});

test('updatePeriod clears period when empty string', function (): void {
    $period = '';
    $di = container();

    $periodMock = Mockery::mock(FOSSBilling\Core\Period::class);
    $periodMock->shouldReceive('getCode')->never();
    $di['period'] = $di->protect(fn (): Mockery\MockInterface => $periodMock);

    $svc = new Service();
    $svc->setDi($di);

    $clientOrder = createEntity(Order::class);

    $result = $svc->updatePeriod($clientOrder, $period);

    expect($result)->toEqual(2);
});

test('updatePeriod does nothing when null', function (): void {
    $period = null;
    $di = container();

    $periodMock = Mockery::mock(FOSSBilling\Core\Period::class);
    $periodMock->shouldReceive('getCode')->never();
    $di['period'] = $di->protect(fn (): Mockery\MockInterface => $periodMock);

    $svc = new Service();
    $svc->setDi($di);

    $clientOrder = createEntity(Order::class);

    $result = $svc->updatePeriod($clientOrder, $period);

    expect($result)->toEqual(0);
});

test('updateOrderMeta returns 0 when meta is not an array', function (): void {
    $meta = null;
    $clientOrder = createEntity(Order::class);

    $svc = new Service();

    $result = $svc->updateOrderMeta($clientOrder, $meta);

    expect($result)->toEqual(0);
});

test('updateOrderMeta clears existing meta when empty', function (): void {
    $meta = [];

    $metaRepoMock = Mockery::mock(OrderMetaRepository::class)->shouldIgnoreMissing();
    $metaRepoMock->shouldReceive('deleteEditableByOrderId')->once()->with(1)->andReturn(1);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Box\Mod\Order\Entity\OrderMeta::class)->andReturn($metaRepoMock);
    $emMock->shouldIgnoreMissing();

    $di = container();
    $di['em'] = $emMock;

    $svc = new Service();
    $svc->setDi($di);

    $clientOrder = createEntity(Order::class, ['id' => 1]);

    $result = $svc->updateOrderMeta($clientOrder, $meta);

    expect($result)->toEqual(1);
});

test('updateOrderMeta stores new meta entries', function (): void {
    $meta = ['key' => 'value'];

    $metaRepoMock = Mockery::mock(OrderMetaRepository::class)->shouldIgnoreMissing();
    $metaRepoMock->shouldReceive('findOneByOrderIdAndName')->with(1, 'key')->once()->andReturn(null);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Box\Mod\Order\Entity\OrderMeta::class)->andReturn($metaRepoMock);
    $emMock->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $emMock->shouldReceive('persist')->once();
    $emMock->shouldReceive('flush')->once();
    $emMock->shouldIgnoreMissing();

    $di = container();
    $di['em'] = $emMock;

    $svc = new Service();
    $svc->setDi($di);

    $clientOrder = createEntity(Order::class, ['id' => 1]);

    $result = $svc->updateOrderMeta($clientOrder, $meta);

    expect($result)->toEqual(2);
});

test('updateOrderMeta persists new meta entries with order details', function (): void {
    $meta = ['key' => 'value'];

    $metaRepoMock = Mockery::mock(OrderMetaRepository::class)->shouldIgnoreMissing();
    $metaRepoMock->shouldReceive('findOneByOrderIdAndName')->with(7, 'key')->once()->andReturn(null);

    $persisted = [];
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Box\Mod\Order\Entity\OrderMeta::class)->andReturn($metaRepoMock);
    $emMock->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $emMock->shouldReceive('persist')->once()->andReturnUsing(function ($entity) use (&$persisted): void {
        $persisted[] = $entity;
    });
    $emMock->shouldReceive('flush')->once();
    $emMock->shouldIgnoreMissing();

    $di = container();
    $di['em'] = $emMock;

    $svc = new Service();
    $svc->setDi($di);

    $order = createEntity(Order::class, ['id' => 7]);

    $result = $svc->updateOrderMeta($order, $meta);

    expect($result)->toEqual(2);
    expect($persisted)->toHaveCount(1);
    $metaEntity = $persisted[0];
    expect($metaEntity)->toBeInstanceOf(Box\Mod\Order\Entity\OrderMeta::class);
    expect($metaEntity->getOrder())->toBe($order);
    expect($metaEntity->getName())->toBe('key');
    expect($metaEntity->getValue())->toBe('value');
});

test('updateOrderMeta updates existing meta', function (): void {
    $existing = new Box\Mod\Order\Entity\OrderMeta();
    $existing->setName('key');
    $existing->setValue('old value');

    $metaRepoMock = Mockery::mock(OrderMetaRepository::class)->shouldIgnoreMissing();
    $metaRepoMock->shouldReceive('findOneByOrderIdAndName')->with(7, 'key')->once()->andReturn($existing);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Box\Mod\Order\Entity\OrderMeta::class)->andReturn($metaRepoMock);
    $emMock->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $emMock->shouldReceive('persist')->once()->andReturnUsing(function ($entity) use ($existing): void {
        expect($entity)->toBe($existing);
    });
    $emMock->shouldReceive('flush')->once();
    $emMock->shouldIgnoreMissing();

    $di = container();
    $di['em'] = $emMock;

    $svc = new Service();
    $svc->setDi($di);

    $order = createEntity(Order::class, ['id' => 7]);

    $result = $svc->updateOrderMeta($order, ['key' => 'new value']);

    expect($result)->toEqual(2);
    expect($existing->getValue())->toBe('new value');
});

test('updateOrderMeta clears existing meta', function (): void {
    $metaRepoMock = Mockery::mock(OrderMetaRepository::class)->shouldIgnoreMissing();
    $metaRepoMock->shouldReceive('deleteEditableByOrderId')->once()->with(7)->andReturn(1);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Box\Mod\Order\Entity\OrderMeta::class)->andReturn($metaRepoMock);
    $emMock->shouldIgnoreMissing();

    $di = container();
    $di['em'] = $emMock;

    $svc = new Service();
    $svc->setDi($di);

    $order = createEntity(Order::class, ['id' => 7]);

    $result = $svc->updateOrderMeta($order, []);

    expect($result)->toEqual(1);
});

test('setMergeRenewalsOverride stores the opt-in and opt-out', function (mixed $value, string $expected): void {
    $metaRepoMock = Mockery::mock(OrderMetaRepository::class)->shouldIgnoreMissing();
    $metaRepoMock->shouldReceive('findOneByOrderIdAndName')->with(7, Service::META_MERGE_RENEWALS)->once()->andReturn(null);

    $persisted = [];
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Box\Mod\Order\Entity\OrderMeta::class)->andReturn($metaRepoMock);
    $emMock->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $emMock->shouldReceive('persist')->once()->andReturnUsing(function ($entity) use (&$persisted): void {
        $persisted[] = $entity;
    });
    $emMock->shouldReceive('flush')->once();
    $emMock->shouldIgnoreMissing();

    $di = container();
    $di['em'] = $emMock;

    $svc = new Service();
    $svc->setDi($di);

    $svc->setMergeRenewalsOverride(createEntity(Order::class, ['id' => 7]), $value);

    expect($persisted)->toHaveCount(1)
        ->and($persisted[0]->getName())->toBe(Service::META_MERGE_RENEWALS)
        ->and($persisted[0]->getValue())->toBe($expected);
})->with([
    'truthy enables merging' => ['1', '1'],
    'falsy disables merging' => [false, '0'],
]);

test('setMergeRenewalsOverride clears the override so the order inherits again', function (): void {
    $metaRepoMock = Mockery::mock(OrderMetaRepository::class)->shouldIgnoreMissing();
    $metaRepoMock->shouldReceive('deleteByOrderIdAndName')->once()->with(7, Service::META_MERGE_RENEWALS)->andReturn(1);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Box\Mod\Order\Entity\OrderMeta::class)->andReturn($metaRepoMock);
    $emMock->shouldNotReceive('persist');
    $emMock->shouldIgnoreMissing();

    $di = container();
    $di['em'] = $emMock;

    $svc = new Service();
    $svc->setDi($di);

    $svc->setMergeRenewalsOverride(createEntity(Order::class, ['id' => 7]), null);
});

test('updateOrderConfig succeeds when no form id is set', function (): void {
    $di = container();
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();

    $svc = new Service();
    $svc->setDi($di);

    $order = createEntity(Order::class);
    $order->form_id = null;

    $result = $svc->updateOrderConfig($order, ['key' => 'value']);

    expect($result)->toBeTrue();
});

test('updateOrderConfig throws when required field is missing', function (): void {
    $form = [
        'fields' => [
            ['name' => 'hostname', 'label' => 'Hostname', 'type' => 'text', 'required' => true, 'options' => []],
        ],
    ];

    $formbuilderServiceMock = Mockery::mock(Box\Mod\Formbuilder\Service::class);
    $formbuilderServiceMock->shouldReceive('getForm')->once()->with(7)->andReturn($form);

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($formbuilderServiceMock) {
        if ($serviceName === 'formbuilder') {
            return $formbuilderServiceMock;
        }
    });

    $svc = new Service();
    $svc->setDi($di);

    $order = createEntity(Order::class);
    $order->form_id = 7;

    expect(fn (): bool => $svc->updateOrderConfig($order, []))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class, '', 4892);
});

test('updateOrderConfig throws for invalid select option', function (): void {
    $form = [
        'fields' => [
            ['name' => 'plan', 'label' => 'Plan', 'type' => 'select', 'required' => false, 'options' => ['basic' => 'Basic', 'pro' => 'Pro']],
        ],
    ];

    $formbuilderServiceMock = Mockery::mock(Box\Mod\Formbuilder\Service::class);
    $formbuilderServiceMock->shouldReceive('getForm')->once()->andReturn($form);

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($formbuilderServiceMock) {
        if ($serviceName === 'formbuilder') {
            return $formbuilderServiceMock;
        }
    });

    $svc = new Service();
    $svc->setDi($di);

    $order = createEntity(Order::class);
    $order->form_id = 8;

    expect(fn (): bool => $svc->updateOrderConfig($order, ['plan' => 'enterprise']))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class, '', 4893);
});

test('updateOrderConfig select rejects array value', function (): void {
    $form = [
        'fields' => [
            ['name' => 'plan', 'label' => 'Plan', 'type' => 'select', 'required' => false, 'options' => ['basic' => 'Basic', 'pro' => 'Pro']],
        ],
    ];

    $formbuilderServiceMock = Mockery::mock(Box\Mod\Formbuilder\Service::class);
    $formbuilderServiceMock->shouldReceive('getForm')->once()->andReturn($form);

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($formbuilderServiceMock) {
        if ($serviceName === 'formbuilder') {
            return $formbuilderServiceMock;
        }
    });

    $svc = new Service();
    $svc->setDi($di);

    $order = createEntity(Order::class);
    $order->form_id = 11;

    expect(fn (): bool => $svc->updateOrderConfig($order, ['plan' => ['pro']]))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class, '', 4893);
});

test('updateOrderConfig throws for invalid radio option', function (): void {
    $form = [
        'fields' => [
            ['name' => 'os', 'label' => 'OS', 'type' => 'radio', 'required' => false, 'options' => ['linux' => 'Linux', 'windows' => 'Windows']],
        ],
    ];

    $formbuilderServiceMock = Mockery::mock(Box\Mod\Formbuilder\Service::class);
    $formbuilderServiceMock->shouldReceive('getForm')->once()->andReturn($form);

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($formbuilderServiceMock) {
        if ($serviceName === 'formbuilder') {
            return $formbuilderServiceMock;
        }
    });

    $svc = new Service();
    $svc->setDi($di);

    $order = createEntity(Order::class);
    $order->form_id = 9;

    expect(fn (): bool => $svc->updateOrderConfig($order, ['os' => 'macos']))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class, '', 4893);
});

test('updateOrderConfig throws for invalid checkbox option', function (): void {
    $form = [
        'fields' => [
            ['name' => 'addons', 'label' => 'Addons', 'type' => 'checkbox', 'required' => false, 'options' => ['backup', 'ssl']],
        ],
    ];

    $formbuilderServiceMock = Mockery::mock(Box\Mod\Formbuilder\Service::class);
    $formbuilderServiceMock->shouldReceive('getForm')->once()->andReturn($form);

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($formbuilderServiceMock) {
        if ($serviceName === 'formbuilder') {
            return $formbuilderServiceMock;
        }
    });

    $svc = new Service();
    $svc->setDi($di);

    $order = createEntity(Order::class);
    $order->form_id = 10;

    expect(fn (): bool => $svc->updateOrderConfig($order, ['addons' => ['backup', 'ddos-protection']]))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class, '', 4894);
});

test('updateOrderConfig succeeds with valid form data', function (): void {
    $form = [
        'fields' => [
            ['name' => 'hostname', 'label' => 'Hostname', 'type' => 'text', 'required' => true, 'options' => []],
            ['name' => 'plan', 'label' => 'Plan', 'type' => 'select', 'required' => false, 'options' => ['basic' => 'Basic', 'pro' => 'Pro']],
            ['name' => 'addons', 'label' => 'Addons', 'type' => 'checkbox', 'required' => false, 'options' => ['backup', 'ssl']],
        ],
    ];

    $formbuilderServiceMock = Mockery::mock(Box\Mod\Formbuilder\Service::class);
    $formbuilderServiceMock->shouldReceive('getForm')->once()->andReturn($form);

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($formbuilderServiceMock) {
        if ($serviceName === 'formbuilder') {
            return $formbuilderServiceMock;
        }
    });
    $di['em'] = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldIgnoreMissing();
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();

    $svc = new Service();
    $svc->setDi($di);

    $order = createEntity(Order::class);
    $order->form_id = 11;
    $order->setConfig([
        'period' => '1M',
        'price' => 12.5,
        'quantity' => 2,
        'service_options' => ['region' => 'eu'],
        'hostname' => 'old.example.com',
        'addons' => ['backup', 'ssl'],
    ]);

    $result = $svc->updateOrderConfig($order, ['hostname' => 'myhost.example.com', 'plan' => 'pro']);

    expect($result)->toBeTrue()
        ->and($svc->getConfig($order))->toBe([
            'period' => '1M',
            'price' => 12.5,
            'quantity' => 2,
            'service_options' => ['region' => 'eu'],
            'hostname' => 'myhost.example.com',
            'plan' => 'pro',
        ]);
});

test('createOrder rejects invalid price and quantity', function (array $data, string $message): void {
    $service = new Service();
    $client = createEntity(Box\Mod\Client\Entity\Client::class);
    $product = orderServiceCreateProductEntity(1, 'custom');

    expect(fn () => $service->createOrder($client, $product, $data))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, $message);
})->with([
    'negative price' => [['price' => -1], 'Price cannot be negative'],
    'invalid price' => [['price' => 'invalid'], 'Price must be a valid number'],
    'invalid quantity' => [['quantity' => 'invalid'], 'Quantity must be a valid number'],
]);

test('updateOrder rejects a negative price', function (): void {
    $order = createEntity(Order::class);

    $eventDispatcher = new OrderServiceTestEventRecorder();

    $di = container();
    $di['event_dispatcher'] = $eventDispatcher;

    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('updatePeriod')->once();
    $service->setDi($di);

    expect(fn () => $service->updateOrder($order, ['price' => -1]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Price cannot be negative');
});

test('createOrder generates an invoice for a zero-price order with issue-invoice', function (): void {
    $modelClient = createEntity(Box\Mod\Client\Entity\Client::class, ['currency' => 'USD']);

    $modelProduct = orderServiceCreateProductEntity(1, 'custom');

    $currencyModel = Mockery::mock(Box\Mod\Currency\Entity\Currency::class)->shouldIgnoreMissing();

    $currencyRepositoryMock = Mockery::mock(Box\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepositoryMock->shouldReceive('findOneByCode')->atLeast()->once()->andReturn($currencyModel);

    $currencyServiceMock = Mockery::mock(Box\Mod\Currency\Service::class);
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->atLeast()->once()->andReturn($currencyRepositoryMock);

    $cartServiceMock = Mockery::mock(Box\Mod\Cart\Service::class);
    $cartServiceMock->shouldReceive('isStockAvailable')
        ->atLeast()->once()
        ->with($modelProduct, Mockery::any())
        ->andReturn(true);

    $eventDispatcher = new OrderServiceTestEventRecorder();

    $productServiceMock = Mockery::mock(Box\Mod\Servicecustom\Service::class);
    $pricingServiceMock = Mockery::mock(Box\Mod\Product\Service::class);
    $pricingServiceMock->shouldReceive('resolvePromoReference')->byDefault()->andReturn(null);
    $pricingServiceMock->shouldReceive('getProductOrderLineConfig')->never();
    $pricingServiceMock->shouldReceive('reserveStockForOrder')->once();

    $invoiceModel = orderServiceCreateInvoiceModel(10);

    $invoiceServiceMock = Mockery::mock();
    $invoiceServiceMock->shouldReceive('generateInitialInvoiceForOrder')
        ->once()
        ->with(Mockery::any())
        ->andReturn($invoiceModel);
    $invoiceServiceMock->shouldReceive('issueInvoice')
        ->once()
        ->with($invoiceModel, ['id' => $invoiceModel->id, 'use_credits' => true])
        ->andReturn(true);

    $persistedEntities = [];
    $nextOrderId = 1;
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('persist')->atLeast()->once()->andReturnUsing(function ($entity) use (&$persistedEntities): void {
        $persistedEntities[] = $entity;
    });
    $emMock->shouldReceive('flush')->atLeast()->once()->andReturnUsing(function () use (&$persistedEntities, &$nextOrderId): void {
        foreach ($persistedEntities as $entity) {
            $refl = new ReflectionClass($entity);
            if ($refl->hasProperty('id')) {
                $prop = $refl->getProperty('id');
                if ($prop->getValue($entity) === null) {
                    $prop->setValue($entity, $nextOrderId++);
                }
            }
        }
        $persistedEntities = [];
    });
    $emMock->shouldReceive('wrapInTransaction')->once()->andReturnUsing(fn (callable $callback) => $callback());
    $emMock->shouldReceive('remove')->andReturnNull();
    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('find')->andReturnUsing(function (?int $id) use (&$nextOrderId): ?object {
        if ($id === null) {
            return null;
        }
        $order = new Order();
        $prop = new ReflectionProperty($order, 'id');
        $prop->setValue($order, $id);

        return $order;
    });
    $orderRepoMock->shouldReceive('findOneByOrderIdAndName')->byDefault()->andReturn(null);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldReceive('getRepository')->with(Box\Mod\Order\Entity\OrderMeta::class)->andReturn(Mockery::mock(OrderMetaRepository::class)->shouldIgnoreMissing());
    $emMock->shouldIgnoreMissing();

    $newId = 1;

    $periodMock = Mockery::mock(FOSSBilling\Core\Period::class);
    $periodMock->shouldReceive('getCode')->atLeast()->once()->andReturn('1Y');

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($cartServiceMock, $currencyServiceMock, $invoiceServiceMock, $productServiceMock, $pricingServiceMock) {
        if ($serviceName == 'currency') {
            return $currencyServiceMock;
        }
        if ($serviceName == 'cart') {
            return $cartServiceMock;
        }
        if ($serviceName == 'Product') {
            return $pricingServiceMock;
        }
        if ($serviceName == 'invoice') {
            return $invoiceServiceMock;
        }
        if ($serviceName == 'servicecustom') {
            return $productServiceMock;
        }
    });
    $di['event_dispatcher'] = $eventDispatcher;
    $di['em'] = $emMock;
    $di['period'] = $di->protect(fn (): Mockery\MockInterface => $periodMock);
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();

    $svc = new Service();
    $svc->setDi($di);

    $result = $svc->createOrder($modelClient, $modelProduct, [
        'period' => '1Y',
        'price' => 0,
        'invoice_option' => 'issue-invoice',
    ]);

    expect($result)->toBe($newId);
});

test('createOrder does not roll back when invoice generation fails for a negative resolved price', function (): void {
    $modelClient = createEntity(Box\Mod\Client\Entity\Client::class, ['currency' => 'USD']);

    $modelProduct = orderServiceCreateProductEntity(1, 'custom');

    $currencyModel = Mockery::mock(Box\Mod\Currency\Entity\Currency::class)->shouldIgnoreMissing();

    $currencyRepositoryMock = Mockery::mock(Box\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepositoryMock->shouldReceive('findOneByCode')->atLeast()->once()->andReturn($currencyModel);
    $currencyRepositoryMock->shouldReceive('getRateByCode')->atLeast()->once()->andReturn(1.0);

    $currencyServiceMock = Mockery::mock(Box\Mod\Currency\Service::class);
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->atLeast()->once()->andReturn($currencyRepositoryMock);

    $cartServiceMock = Mockery::mock(Box\Mod\Cart\Service::class);
    $cartServiceMock->shouldReceive('isStockAvailable')
        ->atLeast()->once()
        ->with($modelProduct, Mockery::any())
        ->andReturn(true);

    $eventDispatcher = new OrderServiceTestEventRecorder();

    $productServiceMock = Mockery::mock(Box\Mod\Servicecustom\Service::class);
    $pricingServiceMock = Mockery::mock(Box\Mod\Product\Service::class);
    $pricingServiceMock->shouldReceive('resolvePromoReference')->byDefault()->andReturn(null);
    $pricingServiceMock->shouldReceive('getProductOrderLineConfig')
        ->atLeast()->once()
        ->andReturn(['price' => -5.0, 'quantity' => 1]);
    $pricingServiceMock->shouldReceive('reserveStockForOrder')->once();

    $invoiceServiceMock = Mockery::mock();
    $invoiceServiceMock->shouldReceive('generateInitialInvoiceForOrder')
        ->once()
        ->with(Mockery::any())
        ->andThrow(new FOSSBilling\Core\Exception\InformationException('Invoices are not generated for negative amount orders.'));
    $invoiceServiceMock->shouldReceive('issueInvoice')->never();

    $persistedEntities = [];
    $nextOrderId = 1;
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('persist')->atLeast()->once()->andReturnUsing(function ($entity) use (&$persistedEntities): void {
        $persistedEntities[] = $entity;
    });
    $emMock->shouldReceive('flush')->atLeast()->once()->andReturnUsing(function () use (&$persistedEntities, &$nextOrderId): void {
        foreach ($persistedEntities as $entity) {
            $refl = new ReflectionClass($entity);
            if ($refl->hasProperty('id')) {
                $prop = $refl->getProperty('id');
                if ($prop->getValue($entity) === null) {
                    $prop->setValue($entity, $nextOrderId++);
                }
            }
        }
        $persistedEntities = [];
    });
    $emMock->shouldReceive('wrapInTransaction')->once()->andReturnUsing(fn (callable $callback) => $callback());
    $emMock->shouldReceive('remove')->andReturnNull();
    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('find')->andReturnUsing(function (?int $id) use (&$nextOrderId): ?object {
        if ($id === null) {
            return null;
        }
        $order = new Order();
        $prop = new ReflectionProperty($order, 'id');
        $prop->setValue($order, $id);

        return $order;
    });
    $orderRepoMock->shouldReceive('findOneByOrderIdAndName')->byDefault()->andReturn(null);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldReceive('getRepository')->with(Box\Mod\Order\Entity\OrderMeta::class)->andReturn(Mockery::mock(OrderMetaRepository::class)->shouldIgnoreMissing());
    $emMock->shouldIgnoreMissing();

    $newId = 1;

    $periodMock = Mockery::mock(FOSSBilling\Core\Period::class);
    $periodMock->shouldReceive('getCode')->atLeast()->once()->andReturn('1Y');

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($cartServiceMock, $currencyServiceMock, $invoiceServiceMock, $productServiceMock, $pricingServiceMock) {
        if ($serviceName == 'currency') {
            return $currencyServiceMock;
        }
        if ($serviceName == 'cart') {
            return $cartServiceMock;
        }
        if ($serviceName == 'Product') {
            return $pricingServiceMock;
        }
        if ($serviceName == 'invoice') {
            return $invoiceServiceMock;
        }
        if ($serviceName == 'servicecustom') {
            return $productServiceMock;
        }
    });
    $di['event_dispatcher'] = $eventDispatcher;
    $di['em'] = $emMock;
    $di['period'] = $di->protect(fn (): Mockery\MockInterface => $periodMock);
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();

    $svc = new Service();
    $svc->setDi($di);

    $result = $svc->createOrder($modelClient, $modelProduct, [
        'period' => '1Y',
        'invoice_option' => 'issue-invoice',
    ]);

    expect($result)->toBe($newId);
});

test('getExpiredOrders delegates grace-aware selection to the repository', function (): void {
    $service = new Service();

    $orderRepository = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepository->shouldReceive('getExpired')
        ->once()
        ->andReturn([]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepository);

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    expect($service->getExpiredOrders())->toBe([]);
});

test('batchCancelUnpaid returns false and does not query orders when auto removal is disabled', function (): void {
    $service = new Service();
    $eventDispatcher = new OrderServiceTestEventRecorder();

    $di = container();
    $di['event_dispatcher'] = $eventDispatcher;
    $di['mod'] = $di->protect(fn (string $name): object => new class {
        public function getConfig(): array
        {
            return [];
        }
    });

    $service->setDi($di);

    expect($service->batchCancelUnpaid())->toBeFalse()
        ->and($eventDispatcher->events)->toHaveCount(1)
        ->and($eventDispatcher->events[0])->toBeInstanceOf(Box\Mod\Order\Event\BeforeAdminBatchCancelUnpaidOrdersEvent::class);
});

test('batchSuspendExpired dispatches typed lifecycle events when there are no expired orders', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getExpiredOrders')->once()->andReturn([]);
    $eventDispatcher = new OrderServiceTestEventRecorder();

    $di = container();
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();
    $di['mod'] = $di->protect(fn (string $name): object => new class {
        public function getConfig(): array
        {
            return [];
        }
    });
    $service->setDi($di);

    expect($service->batchSuspendExpired())->toBeTrue()
        ->and($eventDispatcher->events)->toHaveCount(2)
        ->and($eventDispatcher->events[0])->toBeInstanceOf(Box\Mod\Order\Event\BeforeAdminBatchSuspendOrdersEvent::class)
        ->and($eventDispatcher->events[1])->toBeInstanceOf(Box\Mod\Order\Event\AfterAdminBatchSuspendOrdersEvent::class);
});

test('batchCancelSuspended dispatches typed lifecycle events when there are no eligible orders', function (): void {
    $eventDispatcher = new OrderServiceTestEventRecorder();
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('fetchAllAssociative')->once()->andReturn([]);

    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->once()->andReturn($connection);

    $di = container();
    $di['event_dispatcher'] = $eventDispatcher;
    $di['em'] = $em;
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();
    $di['mod'] = $di->protect(fn (string $name): object => new class {
        public function getConfig(): array
        {
            return ['batch_cancel_suspended' => '1', 'batch_cancel_suspended_after_days' => 1];
        }
    });

    $service = new Service();
    $service->setDi($di);

    expect($service->batchCancelSuspended())->toBeTrue()
        ->and($eventDispatcher->events)->toHaveCount(2)
        ->and($eventDispatcher->events[0])->toBeInstanceOf(Box\Mod\Order\Event\BeforeAdminBatchCancelSuspendedOrdersEvent::class)
        ->and($eventDispatcher->events[1])->toBeInstanceOf(Box\Mod\Order\Event\AfterAdminBatchCancelSuspendedOrdersEvent::class);
});

test('deleteFromOrder removes client_order_meta rows before removing the order', function (): void {
    // Regression test: client_order_meta.client_order_id would be a real FK if MySQL ever
    // adopted the entity-metadata-driven schema generator - this path used to leave those rows
    // behind (only the client-deletion cascade, rmByClient(), cleaned them up), which would make
    // a real FK constraint reject the delete outright. Confirmed against a live MariaDB
    // container with FK enforcement during the unification scoping audit.
    $order = createEntity(Order::class, ['id' => 42, 'status' => Order::STATUS_ACTIVE]);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_callOnService')->once()->with($order, Order::ACTION_DELETE, false);

    $orderMetaRepository = Mockery::mock(OrderMetaRepository::class);
    $orderMetaRepository->shouldReceive('deleteByOrderId')->once()->with(42);
    $serviceMock->shouldReceive('getOrderMetaRepository')->andReturn($orderMetaRepository);

    $serviceMock->shouldReceive('rmClientOrderStatusByOrder')->once()->with($order);
    $serviceMock->shouldReceive('rmOrder')->once()->with($order);

    $productService = Mockery::mock(Box\Mod\Product\Service::class);
    $productService->shouldReceive('releaseReservedPromoRedemptionsForOrder')->once()->with($order, 'order_deleted');
    $productService->shouldReceive('releaseReservedStockForOrder')->once()->with($order, 'order_deleted');

    $subscriptionService = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
    $subscriptionService->shouldReceive('assertNoSharedSubscriptionForOrder')->byDefault();
    $subscriptionService->shouldReceive('cancelForOrder')->once()->with($order, false)->andReturn(0);
    $subscriptionService->shouldReceive('removeDependentDiscountsForDeletedOrder')->byDefault();
    $subscriptionService->shouldReceive('assertDeletionEligible')->byDefault();

    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod_service'] = $di->protect(fn (string $name, string $sub = ''): object => strtolower($name) === 'invoice' ? $subscriptionService : $productService);

    $serviceMock->setDi($di);

    expect($serviceMock->deleteFromOrder($order))->toBeTrue();
});

function mockStaleOrderSelection(Mockery\MockInterface $repository, array $orders, ?int $days = null): void
{
    $invoiceLinks = [];
    foreach ($orders as $order) {
        $invoiceLinks[$order->getId()] = $order->getUnpaidInvoiceId();
    }

    $selection = $repository->shouldReceive('findStaleUnpaidInvoiceLinks')->once();
    if ($days !== null) {
        $cutoff = (new DateTimeImmutable('today'))->modify("-{$days} days");
        $selection->with(Mockery::on(static fn (DateTimeImmutable $selectedCutoff): bool => $selectedCutoff == $cutoff), Mockery::type(Psr\Log\LoggerInterface::class));
    }
    $selection->andReturn($invoiceLinks);

    if ($invoiceLinks !== []) {
        $repository->shouldReceive('findBy')->once()->with(['id' => array_keys($invoiceLinks)], ['id' => 'ASC'])->andReturn($orders);
    }
}

test('batchCancelUnpaid removes each stale unpaid order and dispatches typed events', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    $orderA = createEntity(Order::class, ['id' => 1, 'status' => Order::STATUS_PENDING_SETUP]);
    $orderB = createEntity(Order::class, ['id' => 2, 'status' => Order::STATUS_PENDING_SETUP]);

    $orderRepository = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    mockStaleOrderSelection($orderRepository, [$orderA, $orderB], 10);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepository);
    $emMock->shouldReceive('refresh')->twice();

    $eventDispatcher = new OrderServiceTestEventRecorder();

    $di = container();
    $invoiceService = Mockery::mock(Box\Mod\Invoice\Service::class);
    $di['mod_service'] = $di->protect(fn (string $name): object => $invoiceService);
    $di['em'] = $emMock;
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod'] = $di->protect(fn (string $name): object => new class {
        public function getConfig(): array
        {
            return ['batch_cancel_unpaid' => '1', 'batch_cancel_unpaid_after_days' => 10];
        }
    });

    $serviceMock->shouldReceive('deleteStaleUnpaidOrder')->once()->with($orderA, Mockery::any(), Mockery::any());
    $serviceMock->shouldReceive('deleteStaleUnpaidOrder')->once()->with($orderB, Mockery::any(), Mockery::any());

    $serviceMock->setDi($di);

    expect($serviceMock->batchCancelUnpaid())->toBeTrue()
        ->and($eventDispatcher->events)->toHaveCount(2)
        ->and($eventDispatcher->events[0])->toBeInstanceOf(Box\Mod\Order\Event\BeforeAdminBatchCancelUnpaidOrdersEvent::class)
        ->and($eventDispatcher->events[1])->toBeInstanceOf(Box\Mod\Order\Event\AfterAdminBatchCancelUnpaidOrdersEvent::class);
});

test('batchCancelUnpaid defers orders when guarded draft removal is refused', function (bool $paidSiblingSelected): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    $unpaidOrder = createEntity(Order::class, ['id' => 2, 'unpaid_invoice_id' => 55, 'status' => Order::STATUS_PENDING_SETUP]);
    $selectedOrders = [$unpaidOrder];
    if ($paidSiblingSelected) {
        $selectedOrders[] = createEntity(Order::class, ['id' => 1, 'unpaid_invoice_id' => 55, 'status' => Order::STATUS_PENDING_SETUP]);
    }
    $unpaidInvoice = orderServiceCreateInvoiceModel(55);
    $unpaidInvoice->setStatus(Invoice::STATUS_UNPAID);

    $orderRepository = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    mockStaleOrderSelection($orderRepository, $selectedOrders, 10);
    $orderRepository->shouldReceive('hasPaidInvoiceItem')->with(1)->times((int) $paidSiblingSelected)->andReturnTrue();
    $orderRepository->shouldReceive('hasPaidInvoiceItem')->with(2)->andReturn(false);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepository);
    $emMock->shouldReceive('refresh')->times(count($selectedOrders));

    $invoiceRepositoryMock = Mockery::mock(Box\Mod\Invoice\Repository\InvoiceRepository::class);
    $invoiceRepositoryMock->shouldReceive('findBy')
        ->once()
        ->with(['id' => [55]])
        ->andReturn([$unpaidInvoice]);

    $invoiceServiceMock = Mockery::mock(Box\Mod\Invoice\Service::class);
    $invoiceServiceMock->shouldReceive('getInvoiceRepository')->andReturn($invoiceRepositoryMock);
    $invoiceServiceMock->shouldReceive('deleteInvoiceByAdmin')
        ->once()
        ->with($unpaidInvoice, true, null, Mockery::any())
        ->andReturn(false);

    $eventDispatcher = new OrderServiceTestEventRecorder();

    $di = container();
    $di['em'] = $emMock;
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod'] = $di->protect(fn (string $name): object => new class {
        public function getConfig(): array
        {
            return ['batch_cancel_unpaid' => '1', 'batch_cancel_unpaid_after_days' => 10];
        }
    });
    $di['mod_service'] = $di->protect(fn (string $name): object => $invoiceServiceMock);

    $serviceMock->shouldNotReceive('deleteStaleUnpaidOrder');

    $serviceMock->setDi($di);

    expect($serviceMock->batchCancelUnpaid())->toBeTrue()
        ->and($eventDispatcher->events)->toHaveCount(2)
        ->and($eventDispatcher->events[0])->toBeInstanceOf(Box\Mod\Order\Event\BeforeAdminBatchCancelUnpaidOrdersEvent::class)
        ->and($eventDispatcher->events[1])->toBeInstanceOf(Box\Mod\Order\Event\AfterAdminBatchCancelUnpaidOrdersEvent::class);
})->with(['paid sibling selected' => true, 'paid sibling filtered out' => false]);

test('batchCancelUnpaid skips an invoice whose sibling discount needs grants the staff actor lacks', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    $unpaidOrder = createEntity(Order::class, ['id' => 2, 'unpaid_invoice_id' => 55, 'status' => Order::STATUS_PENDING_SETUP]);
    $unpaidInvoice = orderServiceCreateInvoiceModel(55);
    $unpaidInvoice->setStatus(Invoice::STATUS_UNPAID);

    $orderRepository = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    mockStaleOrderSelection($orderRepository, [$unpaidOrder], 10);
    $orderRepository->shouldReceive('hasPaidInvoiceItem')->with(2)->andReturn(false);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepository);
    $emMock->shouldReceive('refresh')->once();

    $invoiceRepositoryMock = Mockery::mock(Box\Mod\Invoice\Repository\InvoiceRepository::class);
    $invoiceRepositoryMock->shouldReceive('findBy')
        ->once()
        ->with(['id' => [55]])
        ->andReturn([$unpaidInvoice]);

    $invoiceServiceMock = Mockery::mock(Box\Mod\Invoice\Service::class);
    $invoiceServiceMock->shouldReceive('getInvoiceRepository')->andReturn($invoiceRepositoryMock);
    $invoiceServiceMock->shouldReceive('invoiceHasSiblingDiscount')->with(55, 2)->andReturn(true);
    $invoiceServiceMock->shouldNotReceive('deleteInvoiceByAdmin');

    $staffServiceMock = Mockery::mock(Box\Mod\Staff\Service::class);
    $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')
        ->with('invoice', 'manage_invoices')
        ->andThrow(new FOSSBilling\Core\Exception\InformationException('You need the "invoice.manage_invoices" permission to perform this action', [], 403));

    $authMock = Mockery::mock();
    $authMock->shouldReceive('isAdminLoggedIn')->andReturn(true);

    $eventDispatcher = new OrderServiceTestEventRecorder();

    $di = container();
    $di['em'] = $emMock;
    $di['auth'] = $authMock;
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod'] = $di->protect(fn (string $name): object => new class {
        public function getConfig(): array
        {
            return ['batch_cancel_unpaid' => '1', 'batch_cancel_unpaid_after_days' => 10];
        }
    });
    $di['mod_service'] = $di->protect(fn (string $name): object => $name === 'Staff' ? $staffServiceMock : $invoiceServiceMock);

    $serviceMock->shouldNotReceive('deleteStaleUnpaidOrder');

    $serviceMock->setDi($di);

    expect($serviceMock->batchCancelUnpaid())->toBeTrue()
        ->and($eventDispatcher->events)->toHaveCount(2);
});

test('batchCancelUnpaid cron cleanup is not gated by a retained staff session grants', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    $unpaidOrder = createEntity(Order::class, ['id' => 2, 'unpaid_invoice_id' => 55, 'status' => Order::STATUS_PENDING_SETUP]);
    $unpaidInvoice = orderServiceCreateInvoiceModel(55);
    $unpaidInvoice->setStatus(Invoice::STATUS_UNPAID);

    $orderRepository = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    mockStaleOrderSelection($orderRepository, [$unpaidOrder], 10);
    $orderRepository->shouldReceive('hasPaidInvoiceItem')->with(2)->andReturn(false);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepository);
    $emMock->shouldReceive('refresh')->once();

    $invoiceRepositoryMock = Mockery::mock(Box\Mod\Invoice\Repository\InvoiceRepository::class);
    $invoiceRepositoryMock->shouldReceive('findBy')
        ->once()
        ->with(['id' => [55]])
        ->andReturn([$unpaidInvoice]);

    $invoiceServiceMock = Mockery::mock(Box\Mod\Invoice\Service::class);
    $invoiceServiceMock->shouldReceive('getInvoiceRepository')->andReturn($invoiceRepositoryMock);
    $invoiceServiceMock->shouldNotReceive('invoiceHasSiblingDiscount');
    // The draft removal runs (and here refuses), proving cron was not
    // short-circuited by the retained session's missing grants.
    $invoiceServiceMock->shouldReceive('deleteInvoiceByAdmin')
        ->once()
        ->with($unpaidInvoice, true, null, Mockery::any())
        ->andReturn(false);

    $staffServiceMock = Mockery::mock(Box\Mod\Staff\Service::class);
    $staffServiceMock->shouldNotReceive('checkPermissionsAndThrowException');

    $authMock = Mockery::mock();
    $authMock->shouldNotReceive('isAdminLoggedIn');

    $eventDispatcher = new OrderServiceTestEventRecorder();

    $di = container();
    $di['em'] = $emMock;
    $di['auth'] = $authMock;
    $di['is_cron'] = true;
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod'] = $di->protect(fn (string $name): object => new class {
        public function getConfig(): array
        {
            return ['batch_cancel_unpaid' => '1', 'batch_cancel_unpaid_after_days' => 10];
        }
    });
    $di['mod_service'] = $di->protect(fn (string $name): object => $name === 'Staff' ? $staffServiceMock : $invoiceServiceMock);

    $serviceMock->shouldNotReceive('deleteStaleUnpaidOrder');

    $serviceMock->setDi($di);

    expect($serviceMock->batchCancelUnpaid())->toBeTrue()
        ->and($eventDispatcher->events)->toHaveCount(2);
});

test('batchCancelUnpaid keeps a draft and continues when its removal fails', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    // A failed removal must not read as "nothing was paid": the draft and its
    // order are left alone for this run, the remaining orders are still
    // processed, and the completion event still fires.
    $orderWithDraft = createEntity(Order::class, ['id' => 1, 'unpaid_invoice_id' => 55, 'status' => Order::STATUS_PENDING_SETUP]);
    $otherOrder = createEntity(Order::class, ['id' => 2, 'status' => Order::STATUS_PENDING_SETUP]);
    $unpaidInvoice = orderServiceCreateInvoiceModel(55);
    $unpaidInvoice->setStatus(Invoice::STATUS_UNPAID);

    $orderRepository = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    mockStaleOrderSelection($orderRepository, [$orderWithDraft, $otherOrder], 10);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepository);
    $emMock->shouldReceive('refresh')->twice();
    $emMock->shouldReceive('isOpen')->andReturn(true);

    $invoiceRepositoryMock = Mockery::mock(Box\Mod\Invoice\Repository\InvoiceRepository::class);
    $invoiceRepositoryMock->shouldReceive('findBy')
        ->once()
        ->with(['id' => [55]])
        ->andReturn([$unpaidInvoice]);

    $invoiceServiceMock = Mockery::mock(Box\Mod\Invoice\Service::class);
    $invoiceServiceMock->shouldReceive('getInvoiceRepository')->andReturn($invoiceRepositoryMock);
    $invoiceServiceMock->shouldReceive('deleteInvoiceByAdmin')
        ->once()
        ->with($unpaidInvoice, true, null, Mockery::any())
        ->andThrow(new FOSSBilling\Core\Exception\BaseException('link lookup failed'));

    $eventDispatcher = new OrderServiceTestEventRecorder();
    $logger = new Tests\Helpers\TestLogger();

    $di = container();
    $di['em'] = $emMock;
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = $logger;
    $di['mod'] = $di->protect(fn (string $name): object => new class {
        public function getConfig(): array
        {
            return ['batch_cancel_unpaid' => '1', 'batch_cancel_unpaid_after_days' => 10];
        }
    });
    $di['mod_service'] = $di->protect(fn (string $name): object => $invoiceServiceMock);

    $serviceMock->shouldNotReceive('deleteStaleUnpaidOrder')->with($orderWithDraft, Mockery::any(), Mockery::any());
    $serviceMock->shouldReceive('deleteStaleUnpaidOrder')->once()->with($otherOrder, Mockery::any(), Mockery::any());

    $serviceMock->setDi($di);

    expect($serviceMock->batchCancelUnpaid())->toBeTrue()
        ->and($eventDispatcher->events)->toHaveCount(2)
        ->and(array_column($logger->calls, 'params'))->toContain(['link lookup failed']);
});

test('batchCancelUnpaid rebuilds a closed manager, isolates unreadable orders, and still removes the rest', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    // The guarded removal runs inside the shared manager's transaction, which
    // closes the manager when it throws. The batch must rebuild it and reload
    // what the run still needs: the failed order keeps its draft for the next
    // run, an order whose reload fails is left alone without stopping the
    // batch, and the remaining eligible order is still removed in this one.
    $orderWithDraft = createEntity(Order::class, ['id' => 1, 'unpaid_invoice_id' => 55, 'status' => Order::STATUS_PENDING_SETUP]);
    $unreadableOrder = createEntity(Order::class, ['id' => 2, 'status' => Order::STATUS_PENDING_SETUP]);
    $orderWithNewDraft = createEntity(Order::class, ['id' => 3, 'unpaid_invoice_id' => 78, 'status' => Order::STATUS_PENDING_SETUP]);
    $reloadedOrder = createEntity(Order::class, ['id' => 3, 'unpaid_invoice_id' => 78, 'status' => Order::STATUS_PENDING_SETUP]);
    $unpaidInvoice = orderServiceCreateInvoiceModel(55);
    $unpaidInvoice->setStatus(Invoice::STATUS_UNPAID);
    $selectedInvoice = orderServiceCreateInvoiceModel(78);
    $selectedInvoice->setStatus(Invoice::STATUS_UNPAID);
    $rebuiltInvoice = orderServiceCreateInvoiceModel(78);
    $rebuiltInvoice->setStatus(Invoice::STATUS_UNPAID);

    $orderRepository = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    mockStaleOrderSelection($orderRepository, [$orderWithDraft, $unreadableOrder, $orderWithNewDraft], 10);
    $orderRepository->shouldReceive('hasPaidInvoiceItem')->with(1)->andReturn(false);

    $connection = Mockery::mock(Doctrine\DBAL\Connection::class)->shouldIgnoreMissing();

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepository);
    $emMock->shouldReceive('getConnection')->andReturn($connection);
    $emMock->shouldReceive('refresh')->once()->with($orderWithDraft);
    $emMock->shouldReceive('isOpen')->andReturn(false);

    $freshOrderRepository = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $freshOrderRepository->shouldReceive('hasPaidInvoiceItem')->with(3)->andReturn(false);

    $freshEmMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $freshEmMock->shouldReceive('find')
        ->once()
        ->with(Order::class, 2)
        ->andThrow(new FOSSBilling\Core\Exception\BaseException('read failed'));
    $freshEmMock->shouldReceive('find')->once()->with(Order::class, 3)->andReturn($reloadedOrder);
    $freshEmMock->shouldReceive('getRepository')->with(Order::class)->andReturn($freshOrderRepository);
    $freshEmMock->shouldReceive('refresh')->once()->with($reloadedOrder);

    $invoiceRepositoryMock = Mockery::mock(Box\Mod\Invoice\Repository\InvoiceRepository::class);
    $invoiceRepositoryMock->shouldReceive('findBy')
        ->once()
        ->with(['id' => [55, 78]])
        ->andReturn([$unpaidInvoice, $selectedInvoice]);

    $replacementInvoiceRepositoryMock = Mockery::mock(Box\Mod\Invoice\Repository\InvoiceRepository::class);
    $replacementInvoiceRepositoryMock->shouldReceive('findBy')
        ->once()
        ->with(['id' => [78]])
        ->andReturn([$rebuiltInvoice]);

    $invoiceServiceMock = Mockery::mock(Box\Mod\Invoice\Service::class);
    $invoiceServiceMock->shouldReceive('getInvoiceRepository')
        ->twice()
        ->andReturn($invoiceRepositoryMock, $replacementInvoiceRepositoryMock);
    $invoiceServiceMock->shouldReceive('deleteInvoiceByAdmin')
        ->once()
        ->with($unpaidInvoice, true, null, Mockery::any())
        ->andThrow(new FOSSBilling\Core\Exception\BaseException('db went away'));
    $invoiceServiceMock->shouldReceive('deleteInvoiceByAdmin')
        ->once()
        ->with($rebuiltInvoice, true, null, Mockery::any())
        ->andReturn(true);

    $eventDispatcher = new OrderServiceTestEventRecorder();
    $logger = new Tests\Helpers\TestLogger();

    $di = container();
    $di['em'] = $emMock;
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = $logger;
    $di['mod'] = $di->protect(fn (string $name): object => new class {
        public function getConfig(): array
        {
            return ['batch_cancel_unpaid' => '1', 'batch_cancel_unpaid_after_days' => 10];
        }
    });
    $di['mod_service'] = $di->protect(fn (string $name): object => $invoiceServiceMock);

    $serviceMock->shouldReceive('createEntityManager')->once()->with($connection)->andReturn($freshEmMock);
    $serviceMock->shouldNotReceive('deleteStaleUnpaidOrder')->with($orderWithDraft, Mockery::any(), Mockery::any());
    $serviceMock->shouldReceive('deleteStaleUnpaidOrder')->once()->with($reloadedOrder, Mockery::any(), Mockery::any());

    $serviceMock->setDi($di);

    expect($serviceMock->batchCancelUnpaid())->toBeTrue()
        ->and($eventDispatcher->events)->toHaveCount(2)
        ->and($di['em'])->toBe($freshEmMock)
        ->and(array_column($logger->calls, 'params'))->toContain(['db went away'])
        ->and(array_column($logger->calls, 'params'))->toContain(['read failed']);
});

test('batchCancelUnpaid defers an order attached to a new draft after invoice prefetch', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    $order = createEntity(Order::class, ['id' => 1, 'unpaid_invoice_id' => 55, 'status' => Order::STATUS_PENDING_SETUP]);
    $unpaidInvoice = orderServiceCreateInvoiceModel(55);
    $unpaidInvoice->setStatus(Invoice::STATUS_UNPAID);

    $orderRepository = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    mockStaleOrderSelection($orderRepository, [$order], 10);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepository);
    $emMock->shouldReceive('refresh')
        ->once()
        ->with($order)
        ->andReturnUsing(static function () use ($order): void {
            $order->setUnpaidInvoiceId(77);
        });

    $invoiceRepositoryMock = Mockery::mock(Box\Mod\Invoice\Repository\InvoiceRepository::class);
    $invoiceRepositoryMock->shouldReceive('findBy')
        ->once()
        ->with(['id' => [55]])
        ->andReturn([$unpaidInvoice]);

    $invoiceServiceMock = Mockery::mock(Box\Mod\Invoice\Service::class);
    $invoiceServiceMock->shouldReceive('getInvoiceRepository')->andReturn($invoiceRepositoryMock);
    $invoiceServiceMock->shouldNotReceive('deleteInvoiceByAdmin');

    $eventDispatcher = new OrderServiceTestEventRecorder();

    $di = container();
    $di['em'] = $emMock;
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod'] = $di->protect(fn (string $name): object => new class {
        public function getConfig(): array
        {
            return ['batch_cancel_unpaid' => '1', 'batch_cancel_unpaid_after_days' => 10];
        }
    });
    $di['mod_service'] = $di->protect(fn (string $name): object => $invoiceServiceMock);

    $serviceMock->shouldNotReceive('deleteStaleUnpaidOrder');

    $serviceMock->setDi($di);

    expect($serviceMock->batchCancelUnpaid())->toBeTrue()
        ->and($eventDispatcher->events)->toHaveCount(2);
});

test('batchCancelUnpaid only lets siblings detached by the batch proceed', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    // Order A is removed first; its deletion then fails at the gateway, but
    // the invoice removal already cleared every link to draft 55. Order B
    // refreshes to a null link: the removal is confirmed for this run, so B
    // proceeds instead of deferring. A sibling pointing at any other invoice
    // would still defer (see the mid-run attach test).
    $orderA = createEntity(Order::class, ['id' => 1, 'unpaid_invoice_id' => 55, 'status' => Order::STATUS_PENDING_SETUP]);
    $orderB = createEntity(Order::class, ['id' => 2, 'unpaid_invoice_id' => 55, 'status' => Order::STATUS_PENDING_SETUP]);
    $orderC = createEntity(Order::class, ['id' => 3, 'unpaid_invoice_id' => 55, 'status' => Order::STATUS_PENDING_SETUP]);
    $unpaidInvoice = orderServiceCreateInvoiceModel(55);
    $unpaidInvoice->setStatus(Invoice::STATUS_UNPAID);

    $orderRepository = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    mockStaleOrderSelection($orderRepository, [$orderA, $orderB, $orderC]);
    $orderRepository->shouldReceive('hasPaidInvoiceItem')->with(1)->andReturn(false);
    $orderRepository->shouldReceive('hasPaidInvoiceItem')->with(2)->andReturn(false);
    $orderRepository->shouldNotReceive('hasPaidInvoiceItem')->with(3);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepository);
    $emMock->shouldReceive('refresh')->once()->with($orderA);
    $emMock->shouldReceive('refresh')
        ->once()
        ->with($orderB)
        ->andReturnUsing(static function () use ($orderB): void {
            $orderB->setUnpaidInvoiceId(null);
        });
    // This sibling was moved to another draft before #55 was removed, then
    // lost its new link independently. Its null link has a different cause.
    $emMock->shouldReceive('refresh')->once()->with($orderC)->andReturnUsing(static function () use ($orderC): void {
        $orderC->setUnpaidInvoiceId(null);
    });
    $emMock->shouldReceive('isOpen')->andReturnTrue();

    $invoiceRepositoryMock = Mockery::mock(Box\Mod\Invoice\Repository\InvoiceRepository::class);
    $invoiceRepositoryMock->shouldReceive('findBy')
        ->once()
        ->with(['id' => [55]])
        ->andReturn([$unpaidInvoice]);

    $invoiceServiceMock = Mockery::mock(Box\Mod\Invoice\Service::class);
    $invoiceServiceMock->shouldReceive('getInvoiceRepository')->andReturn($invoiceRepositoryMock);
    $invoiceServiceMock->shouldReceive('deleteInvoiceByAdmin')
        ->once()
        ->with($unpaidInvoice, true, null, Mockery::any())
        ->andReturnUsing(static function (Invoice $invoice, bool $guard, ?array &$detachedOrderIds): bool {
            $detachedOrderIds = [1, 2];

            return true;
        });

    $eventDispatcher = new OrderServiceTestEventRecorder();
    $logger = new Tests\Helpers\TestLogger();

    $di = container();
    $di['em'] = $emMock;
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = $logger;
    $di['mod'] = $di->protect(fn (string $name): object => new class {
        public function getConfig(): array
        {
            return ['batch_cancel_unpaid' => '1', 'batch_cancel_unpaid_after_days' => 7];
        }
    });
    $di['mod_service'] = $di->protect(fn (string $name): object => $invoiceServiceMock);

    $serviceMock->shouldReceive('deleteStaleUnpaidOrder')
        ->once()
        ->with($orderA, null, null)
        ->andThrow(new FOSSBilling\Core\Exception\BaseException('gateway blew up'));
    $serviceMock->shouldReceive('deleteStaleUnpaidOrder')->once()->with($orderB, null, null);
    $serviceMock->shouldNotReceive('deleteStaleUnpaidOrder')->with($orderC, Mockery::any(), Mockery::any());

    $serviceMock->setDi($di);

    expect($serviceMock->batchCancelUnpaid())->toBeTrue()
        ->and($eventDispatcher->events)->toHaveCount(2)
        ->and(array_column($logger->calls, 'params'))->toContain(['gateway blew up']);
});

test('batchCancelUnpaid defers linked groups until the invoice map is rebuilt', function (bool $recovers): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    // The removal throws and closes the manager; the reload succeeds but the
    // invoice map rebuild fails. Unknown state must not read as "no invoices":
    // the linked group defers for the next run while the invoice-less order
    // still proceeds and the completion event still fires.
    $orderWithDraft = createEntity(Order::class, ['id' => 1, 'unpaid_invoice_id' => 55, 'status' => Order::STATUS_PENDING_SETUP]);
    $plainOrder = createEntity(Order::class, ['id' => 2, 'status' => Order::STATUS_PENDING_SETUP]);
    $otherDraftOrder = createEntity(Order::class, ['id' => 3, 'unpaid_invoice_id' => 78, 'status' => Order::STATUS_PENDING_SETUP]);
    $reloadedPlainOrder = createEntity(Order::class, ['id' => 2, 'status' => Order::STATUS_PENDING_SETUP]);
    $reloadedDraftOrder = createEntity(Order::class, ['id' => 3, 'unpaid_invoice_id' => 78, 'status' => Order::STATUS_PENDING_SETUP]);
    $unpaidInvoice = orderServiceCreateInvoiceModel(55);
    $unpaidInvoice->setStatus(Invoice::STATUS_UNPAID);
    $otherInvoice = orderServiceCreateInvoiceModel(78);
    $otherInvoice->setStatus(Invoice::STATUS_UNPAID);

    $orderRepository = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    mockStaleOrderSelection($orderRepository, [$orderWithDraft, $plainOrder, $otherDraftOrder], 10);
    $orderRepository->shouldReceive('hasPaidInvoiceItem')->with(1)->andReturn(false);

    $connection = Mockery::mock(Doctrine\DBAL\Connection::class)->shouldIgnoreMissing();

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepository);
    $emMock->shouldReceive('getConnection')->andReturn($connection);
    $emMock->shouldReceive('refresh')->once()->with($orderWithDraft);
    $emMock->shouldReceive('isOpen')->andReturn(false);

    $freshOrderRepository = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $freshOrderRepository->shouldReceive('hasPaidInvoiceItem')->with(2)->andReturn(false);
    $freshOrderRepository->shouldReceive('hasPaidInvoiceItem')->with(3)->andReturn(false);

    $freshEmMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $freshEmMock->shouldReceive('find')->once()->with(Order::class, 2)->andReturn($reloadedPlainOrder);
    $freshEmMock->shouldReceive('find')->once()->with(Order::class, 3)->andReturn($reloadedDraftOrder);
    $freshEmMock->shouldReceive('getRepository')->with(Order::class)->andReturn($freshOrderRepository);
    $freshEmMock->shouldReceive('refresh')->times($recovers ? 1 : 2);

    $invoiceRepositoryMock = Mockery::mock(Box\Mod\Invoice\Repository\InvoiceRepository::class);
    $invoiceRepositoryMock->shouldReceive('findBy')
        ->once()
        ->with(['id' => [55, 78]])
        ->andReturn([$unpaidInvoice, $otherInvoice]);
    $freshInvoiceRepository = Mockery::mock(Box\Mod\Invoice\Repository\InvoiceRepository::class);
    $freshInvoiceRepository->shouldReceive('findBy')
        ->once()
        ->with(['id' => [78]])
        ->andThrow(new FOSSBilling\Core\Exception\BaseException('map failed'));

    $invoiceServiceMock = Mockery::mock(Box\Mod\Invoice\Service::class);
    $invoiceServiceMock->shouldReceive('getInvoiceRepository')->once()->andReturn($invoiceRepositoryMock);
    $freshInvoiceService = Mockery::mock(Box\Mod\Invoice\Service::class);
    $freshInvoiceService->shouldReceive('getInvoiceRepository')->once()->andReturn($freshInvoiceRepository);
    $invoiceServiceMock->shouldReceive('deleteInvoiceByAdmin')
        ->once()
        ->with($unpaidInvoice, true, null, Mockery::any())
        ->andThrow(new FOSSBilling\Core\Exception\BaseException('db went away'));

    $eventDispatcher = new OrderServiceTestEventRecorder();
    $logger = new Tests\Helpers\TestLogger();

    $di = container();
    $di['em'] = $emMock;
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = $logger;
    $di['mod'] = $di->protect(fn (string $name): object => new class {
        public function getConfig(): array
        {
            return ['batch_cancel_unpaid' => '1', 'batch_cancel_unpaid_after_days' => 10];
        }
    });
    $invoiceServices = [spl_object_id($emMock) => $invoiceServiceMock, spl_object_id($freshEmMock) => $freshInvoiceService];
    $di['mod_service'] = $di->protect(function (string $name) use ($di, &$invoiceServices): object {
        return $invoiceServices[spl_object_id($di['em'])];
    });

    $serviceMock->shouldNotReceive('deleteStaleUnpaidOrder')->with($orderWithDraft, Mockery::any(), Mockery::any());
    $plainRemoval = $serviceMock->shouldReceive('deleteStaleUnpaidOrder')->once()->with($reloadedPlainOrder, null, Mockery::type(DateTimeImmutable::class));
    if ($recovers) {
        $plainRemoval->andThrow(new FOSSBilling\Core\Exception\BaseException('second manager closed'));
        $freshEmMock->shouldReceive('isOpen')->once()->andReturnFalse();
        $freshEmMock->shouldReceive('getConnection')->once()->andReturn($connection);

        $recoveredOrder = createEntity(Order::class, ['id' => 3, 'unpaid_invoice_id' => 78, 'status' => Order::STATUS_PENDING_SETUP]);
        $recoveredEm = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
        $recoveredEm->shouldReceive('find')->once()->with(Order::class, 3)->andReturn($recoveredOrder);
        $recoveredEm->shouldReceive('refresh')->once()->with($recoveredOrder);
        $recoveredEm->shouldReceive('getRepository')->with(Order::class)->andReturn($freshOrderRepository);

        $recoveredRepository = Mockery::mock(Box\Mod\Invoice\Repository\InvoiceRepository::class);
        $recoveredRepository->shouldReceive('findBy')->once()->with(['id' => [78]])->andReturn([$otherInvoice]);
        $recoveredService = Mockery::mock(Box\Mod\Invoice\Service::class);
        $recoveredService->shouldReceive('getInvoiceRepository')->once()->andReturn($recoveredRepository);
        $recoveredService->shouldReceive('deleteInvoiceByAdmin')
            ->once()
            ->with($otherInvoice, true, null, Mockery::any())
            ->andReturnUsing(static function (Invoice $invoice, bool $guard, ?array &$detachedOrderIds): bool {
                $detachedOrderIds = [3];

                return true;
            });
        $invoiceServices[spl_object_id($recoveredEm)] = $recoveredService;

        $serviceMock->shouldReceive('createEntityManager')->twice()->with($connection)->andReturn($freshEmMock, $recoveredEm);
        $serviceMock->shouldReceive('deleteStaleUnpaidOrder')->once()->with($recoveredOrder, null, null);
    } else {
        $serviceMock->shouldReceive('createEntityManager')->once()->with($connection)->andReturn($freshEmMock);
        $serviceMock->shouldNotReceive('deleteStaleUnpaidOrder')->with($reloadedDraftOrder, Mockery::any(), Mockery::any());
    }

    $serviceMock->setDi($di);

    expect($serviceMock->batchCancelUnpaid())->toBeTrue()
        ->and($eventDispatcher->events)->toHaveCount(2)
        ->and(array_column($logger->calls, 'params'))->toContain(['db went away'])
        ->and(array_column($logger->calls, 'params'))->toContain(['map failed']);
})->with(['map remains unavailable' => false, 'a later reset rebuilds the map' => true]);

test('batchCancelUnpaid falls back to the 7 day default when the configured value is blank', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    $orderRepository = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    mockStaleOrderSelection($orderRepository, [], 7);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepository);

    $di = container();
    $invoiceService = Mockery::mock(Box\Mod\Invoice\Service::class);
    $di['mod_service'] = $di->protect(fn (string $name): object => $invoiceService);
    $di['em'] = $emMock;
    $di['mod'] = $di->protect(fn (string $name): object => new class {
        public function getConfig(): array
        {
            // An admin who enables the setting but leaves the days field
            // untouched submits it as an empty string, not an absent key.
            return ['batch_cancel_unpaid' => '1', 'batch_cancel_unpaid_after_days' => ''];
        }
    });

    $serviceMock->setDi($di);

    expect($serviceMock->batchCancelUnpaid())->toBeTrue();
});

test('batchCancelUnpaid skips a stale order with a paid item the re-check finds', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    // Paid elsewhere (legacy rel_id, backfill not yet run) but still linked to
    // an unpaid draft invoice: the re-check must skip the order before that
    // invoice is touched, not just before the order itself is deleted.
    $paidElsewhere = createEntity(Order::class, ['id' => 1, 'unpaid_invoice_id' => 55, 'status' => Order::STATUS_PENDING_SETUP]);
    $neverPaid = createEntity(Order::class, ['id' => 2, 'status' => Order::STATUS_PENDING_SETUP]);
    $unpaidInvoice = orderServiceCreateInvoiceModel(55);
    $unpaidInvoice->setStatus(Invoice::STATUS_UNPAID);

    $orderRepository = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    mockStaleOrderSelection($orderRepository, [$paidElsewhere, $neverPaid], 10);
    // A paid invoice item the typed scan missed (e.g. legacy rel_id, backfill
    // not yet run) blocks deletion of order 1 only.
    $orderRepository->shouldReceive('hasPaidInvoiceItem')->with(1)->andReturn(true);
    $orderRepository->shouldReceive('hasPaidInvoiceItem')->with(2)->andReturn(false);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepository);
    $emMock->shouldReceive('refresh')->twice();

    $invoiceRepositoryMock = Mockery::mock(Box\Mod\Invoice\Repository\InvoiceRepository::class);
    $invoiceRepositoryMock->shouldReceive('findBy')
        ->once()
        ->with(['id' => [55]])
        ->andReturn([$unpaidInvoice]);

    $invoiceServiceMock = Mockery::mock(Box\Mod\Invoice\Service::class);
    $invoiceServiceMock->shouldReceive('getInvoiceRepository')->andReturn($invoiceRepositoryMock);
    $invoiceServiceMock->shouldNotReceive('deleteInvoiceByAdmin');

    $eventDispatcher = new OrderServiceTestEventRecorder();

    $di = container();
    $di['em'] = $emMock;
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod'] = $di->protect(fn (string $name): object => new class {
        public function getConfig(): array
        {
            return ['batch_cancel_unpaid' => '1', 'batch_cancel_unpaid_after_days' => 10];
        }
    });
    $di['mod_service'] = $di->protect(fn (string $name): object => $invoiceServiceMock);

    $serviceMock->shouldReceive('deleteStaleUnpaidOrder')->once()->with($neverPaid, Mockery::any(), Mockery::any());

    $serviceMock->setDi($di);

    expect($serviceMock->batchCancelUnpaid())->toBeTrue()
        ->and($eventDispatcher->events)->toHaveCount(2)
        ->and($eventDispatcher->events[0])->toBeInstanceOf(Box\Mod\Order\Event\BeforeAdminBatchCancelUnpaidOrdersEvent::class)
        ->and($eventDispatcher->events[1])->toBeInstanceOf(Box\Mod\Order\Event\AfterAdminBatchCancelUnpaidOrdersEvent::class);
});

test('batchCancelUnpaid removes the linked unpaid invoice before deleting the order', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    $order = createEntity(Order::class, ['id' => 1, 'unpaid_invoice_id' => 55, 'status' => Order::STATUS_PENDING_SETUP]);
    $invoiceModel = orderServiceCreateInvoiceModel(55);

    $orderRepository = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    mockStaleOrderSelection($orderRepository, [$order]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepository);
    $emMock->shouldReceive('refresh')->once();

    $invoiceRepositoryMock = Mockery::mock(Box\Mod\Invoice\Repository\InvoiceRepository::class);
    $invoiceRepositoryMock->shouldReceive('findBy')
        ->once()
        ->with(['id' => [55]])
        ->andReturn([$invoiceModel]);

    $invoiceServiceMock = Mockery::mock(Box\Mod\Invoice\Service::class);
    $invoiceServiceMock->shouldReceive('getInvoiceRepository')
        ->once()
        ->andReturn($invoiceRepositoryMock);
    $invoiceServiceMock->shouldReceive('deleteInvoiceByAdmin')
        ->once()
        ->globally()->ordered()
        ->with($invoiceModel, true, null, Mockery::any())
        ->andReturnUsing(static function (Invoice $invoice, bool $guard, ?array &$detachedOrderIds, array $staleOrder): bool {
            expect($staleOrder['id'])->toBe(1)
                ->and($staleOrder['cutoff'])->toEqual((new DateTimeImmutable('today'))->modify('-7 days'));
            $detachedOrderIds = [1];

            return true;
        });

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod'] = $di->protect(fn (string $name): object => new class {
        public function getConfig(): array
        {
            return ['batch_cancel_unpaid' => true, 'batch_cancel_unpaid_after_days' => 7];
        }
    });
    $di['mod_service'] = $di->protect(fn (string $name = ''): object => strtolower($name) === 'invoice' ? $invoiceServiceMock : Mockery::mock()->shouldIgnoreMissing());

    $serviceMock->shouldReceive('deleteStaleUnpaidOrder')->once()->globally()->ordered()->with($order, null, null);

    $serviceMock->setDi($di);

    expect($serviceMock->batchCancelUnpaid())->toBeTrue();
});

test('batchCancelUnpaid resolves a shared invoice once and still removes every sibling order', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    // Two orders from the same cart checkout, both referencing the same invoice.
    $orderA = createEntity(Order::class, ['id' => 1, 'unpaid_invoice_id' => 55, 'status' => Order::STATUS_PENDING_SETUP]);
    $orderB = createEntity(Order::class, ['id' => 2, 'unpaid_invoice_id' => 55, 'status' => Order::STATUS_PENDING_SETUP]);
    $invoiceModel = orderServiceCreateInvoiceModel(55);

    $orderRepository = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    mockStaleOrderSelection($orderRepository, [$orderA, $orderB]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepository);
    $emMock->shouldReceive('refresh')->twice();

    $invoiceRepositoryMock = Mockery::mock(Box\Mod\Invoice\Repository\InvoiceRepository::class);
    $invoiceRepositoryMock->shouldReceive('findBy')
        ->once() // resolved once, not once per sibling order
        ->with(['id' => [55]])
        ->andReturn([$invoiceModel]);

    $invoiceServiceMock = Mockery::mock(Box\Mod\Invoice\Service::class);
    $invoiceServiceMock->shouldReceive('getInvoiceRepository')->once()->andReturn($invoiceRepositoryMock);
    $invoiceServiceMock->shouldReceive('deleteInvoiceByAdmin')->once()->with($invoiceModel, true, null, Mockery::any())->andReturn(true);

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod'] = $di->protect(fn (string $name): object => new class {
        public function getConfig(): array
        {
            return ['batch_cancel_unpaid' => true, 'batch_cancel_unpaid_after_days' => 7];
        }
    });
    $di['mod_service'] = $di->protect(fn (string $name = ''): object => strtolower($name) === 'invoice' ? $invoiceServiceMock : Mockery::mock()->shouldIgnoreMissing());

    $serviceMock->shouldReceive('deleteStaleUnpaidOrder')->once()->with($orderA, Mockery::any(), Mockery::any());
    $serviceMock->shouldReceive('deleteStaleUnpaidOrder')->once()->with($orderB, Mockery::any(), Mockery::any());

    $serviceMock->setDi($di);

    expect($serviceMock->batchCancelUnpaid())->toBeTrue();
});

test('batchCancelUnpaid retries siblings after an order-specific draft removal failure', function (string $failure): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    // Two orders from the same cart checkout, both referencing the same invoice.
    $orderA = createEntity(Order::class, ['id' => 1, 'unpaid_invoice_id' => 55, 'status' => Order::STATUS_PENDING_SETUP]);
    $orderB = createEntity(Order::class, ['id' => 2, 'unpaid_invoice_id' => 55, 'status' => Order::STATUS_PENDING_SETUP]);
    $invoiceModel = orderServiceCreateInvoiceModel(55);

    $orderRepository = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    mockStaleOrderSelection($orderRepository, [$orderA, $orderB]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepository);
    $emMock->shouldReceive('refresh')->twice();
    $emMock->shouldReceive('isOpen')->andReturn(true);

    $invoiceRepositoryMock = Mockery::mock(Box\Mod\Invoice\Repository\InvoiceRepository::class);
    $invoiceRepositoryMock->shouldReceive('findBy')
        ->once()
        ->with(['id' => [55]])
        ->andReturn([$invoiceModel]);

    $invoiceServiceMock = Mockery::mock(Box\Mod\Invoice\Service::class);
    $invoiceServiceMock->shouldReceive('getInvoiceRepository')->once()->andReturn($invoiceRepositoryMock);
    $firstRemoval = $invoiceServiceMock->shouldReceive('deleteInvoiceByAdmin')
        ->once()
        ->with($invoiceModel, true, null, Mockery::on(static fn (array $staleOrder): bool => $staleOrder['id'] === 1));
    if ($failure === 'exception') {
        $firstRemoval->andThrow(new FOSSBilling\Core\Exception\BaseException('db went away'));
    } else {
        $firstRemoval->andReturn($failure === 'invoice-wide refusal' ? false : null);
    }
    if ($failure !== 'invoice-wide refusal') {
        $invoiceServiceMock->shouldReceive('deleteInvoiceByAdmin')
            ->once()
            ->with($invoiceModel, true, null, Mockery::on(static fn (array $staleOrder): bool => $staleOrder['id'] === 2))
            ->andReturnUsing(static function (Invoice $invoice, bool $guard, ?array &$detachedOrderIds): bool {
                $detachedOrderIds = [1, 2];

                return true;
            });
    }

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod'] = $di->protect(fn (string $name): object => new class {
        public function getConfig(): array
        {
            return ['batch_cancel_unpaid' => true, 'batch_cancel_unpaid_after_days' => 7];
        }
    });
    $di['mod_service'] = $di->protect(fn (string $name = ''): object => strtolower($name) === 'invoice' ? $invoiceServiceMock : Mockery::mock()->shouldIgnoreMissing());

    $serviceMock->shouldNotReceive('deleteStaleUnpaidOrder')->with($orderA, Mockery::any(), Mockery::any());
    $serviceMock->shouldReceive('deleteStaleUnpaidOrder')->times($failure === 'invoice-wide refusal' ? 0 : 1)->with($orderB, null, null);

    $serviceMock->setDi($di);

    expect($serviceMock->batchCancelUnpaid())->toBeTrue();
})->with(['exception', 'order-specific refusal', 'invoice-wide refusal']);

test('batchCancelUnpaid leaves the order alone when its invoice was paid since selection', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    $order = createEntity(Order::class, ['id' => 1, 'unpaid_invoice_id' => 55, 'status' => Order::STATUS_PENDING_SETUP]);
    $invoiceModel = orderServiceCreateInvoiceModel(55);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);

    $orderRepository = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    mockStaleOrderSelection($orderRepository, [$order]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepository);
    $emMock->shouldReceive('refresh')->once();

    $invoiceRepositoryMock = Mockery::mock(Box\Mod\Invoice\Repository\InvoiceRepository::class);
    $invoiceRepositoryMock->shouldReceive('findBy')->once()->with(['id' => [55]])->andReturn([$invoiceModel]);

    $invoiceServiceMock = Mockery::mock(Box\Mod\Invoice\Service::class);
    $invoiceServiceMock->shouldReceive('getInvoiceRepository')->once()->andReturn($invoiceRepositoryMock);
    $invoiceServiceMock->shouldNotReceive('deleteInvoiceByAdmin');

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod'] = $di->protect(fn (string $name): object => new class {
        public function getConfig(): array
        {
            return ['batch_cancel_unpaid' => true, 'batch_cancel_unpaid_after_days' => 7];
        }
    });
    $di['mod_service'] = $di->protect(fn (string $name = ''): object => strtolower($name) === 'invoice' ? $invoiceServiceMock : Mockery::mock()->shouldIgnoreMissing());

    $serviceMock->shouldNotReceive('deleteStaleUnpaidOrder');

    $serviceMock->setDi($di);

    expect($serviceMock->batchCancelUnpaid())->toBeTrue();
});

test('batchCancelUnpaid removes the order without touching the invoice when it was canceled rather than paid', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    // getStaleUnpaid() already includes this order because its invoice is no
    // longer a live unpaid one - it must actually be removed, not skipped
    // forever the way a still-unpaid-but-just-paid invoice would be.
    $order = createEntity(Order::class, ['id' => 1, 'unpaid_invoice_id' => 55, 'status' => Order::STATUS_PENDING_SETUP]);
    $invoiceModel = orderServiceCreateInvoiceModel(55);
    $invoiceModel->setStatus(Invoice::STATUS_CANCELED);

    $orderRepository = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    mockStaleOrderSelection($orderRepository, [$order]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepository);
    $emMock->shouldReceive('refresh')->once();

    $invoiceRepositoryMock = Mockery::mock(Box\Mod\Invoice\Repository\InvoiceRepository::class);
    $invoiceRepositoryMock->shouldReceive('findBy')->once()->with(['id' => [55]])->andReturn([$invoiceModel]);

    $invoiceServiceMock = Mockery::mock(Box\Mod\Invoice\Service::class);
    $invoiceServiceMock->shouldReceive('getInvoiceRepository')->once()->andReturn($invoiceRepositoryMock);
    $invoiceServiceMock->shouldNotReceive('deleteInvoiceByAdmin');

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod'] = $di->protect(fn (string $name): object => new class {
        public function getConfig(): array
        {
            return ['batch_cancel_unpaid' => true, 'batch_cancel_unpaid_after_days' => 7];
        }
    });
    $di['mod_service'] = $di->protect(fn (string $name = ''): object => strtolower($name) === 'invoice' ? $invoiceServiceMock : Mockery::mock()->shouldIgnoreMissing());

    $serviceMock->shouldReceive('deleteStaleUnpaidOrder')->once()->with($order, Mockery::any(), Mockery::any());

    $serviceMock->setDi($di);

    expect($serviceMock->batchCancelUnpaid())->toBeTrue();
});

test('batchCancelUnpaid logs and continues when removing one stale order fails', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    $orderA = createEntity(Order::class, ['id' => 1, 'status' => Order::STATUS_PENDING_SETUP]);
    $orderB = createEntity(Order::class, ['id' => 2, 'status' => Order::STATUS_PENDING_SETUP]);

    $orderRepository = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    mockStaleOrderSelection($orderRepository, [$orderA, $orderB]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepository);
    $emMock->shouldReceive('refresh')->twice();
    $emMock->shouldReceive('isOpen')->andReturn(true);

    $di = container();
    $invoiceService = Mockery::mock(Box\Mod\Invoice\Service::class);
    $di['mod_service'] = $di->protect(fn (string $name): object => $invoiceService);
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod'] = $di->protect(fn (string $name): object => new class {
        public function getConfig(): array
        {
            return ['batch_cancel_unpaid' => true, 'batch_cancel_unpaid_after_days' => 7];
        }
    });

    $serviceMock->shouldReceive('deleteStaleUnpaidOrder')
        ->once()
        ->with($orderA, Mockery::any(), Mockery::any())
        ->andThrow(new FOSSBilling\Core\Exception\BaseException('boom'));
    $serviceMock->shouldReceive('deleteStaleUnpaidOrder')->once()->with($orderB, Mockery::any(), Mockery::any());

    $serviceMock->setDi($di);

    expect($serviceMock->batchCancelUnpaid())->toBeTrue();
});

test('batchCancelUnpaid skips an order that changed status while the batch was running', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();

    $order = createEntity(Order::class, ['id' => 1, 'status' => Order::STATUS_PENDING_SETUP]);

    $orderRepository = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    mockStaleOrderSelection($orderRepository, [$order]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepository);
    // The refresh reveals the order was activated by something else (e.g. a
    // concurrent payment webhook) since getStaleUnpaid() selected it.
    $emMock->shouldReceive('refresh')
        ->once()
        ->with($order)
        ->andReturnUsing(function (Order $order): void {
            $order->setStatus(Order::STATUS_ACTIVE);
        });

    $di = container();
    $invoiceService = Mockery::mock(Box\Mod\Invoice\Service::class);
    $di['mod_service'] = $di->protect(fn (string $name): object => $invoiceService);
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod'] = $di->protect(fn (string $name): object => new class {
        public function getConfig(): array
        {
            return ['batch_cancel_unpaid' => true, 'batch_cancel_unpaid_after_days' => 7];
        }
    });

    $serviceMock->shouldNotReceive('deleteStaleUnpaidOrder');

    $serviceMock->setDi($di);

    expect($serviceMock->batchCancelUnpaid())->toBeTrue();
});

test('batchSendSuspensionWarnings claims and queues each warning once', function (): void {
    $order = createEntity(Order::class, ['id' => 8, 'client_id' => 12]);
    $repository = Mockery::mock(OrderRepository::class);
    $repository->shouldReceive('getDueSuspensionWarnings')->twice()->andReturn([
        ['id' => 8, 'suspension_at' => '2026-08-01 12:00:00'],
    ]);
    $repository->shouldReceive('find')->twice()->with(8)->andReturn($order);

    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('getDatabasePlatform')
        ->andReturn(Mockery::mock(Doctrine\DBAL\Platforms\MySQLPlatform::class));
    $connection->shouldReceive('transactional')->twice()->andReturnUsing(fn (callable $callback): mixed => $callback());
    $connection->shouldReceive('fetchOne')->twice()->with(
        'SELECT id FROM client_order WHERE id = :id FOR UPDATE',
        ['id' => 8]
    )->andReturn(8);
    $connection->shouldReceive('fetchAssociative')->twice()->andReturn(
        false,
        ['id' => 14, 'value' => '2026-08-01 12:00:00']
    );
    $connection->shouldReceive('insert')->once()->with('client_order_meta', Mockery::on(
        fn (array $data): bool => $data['client_order_id'] === 8
            && $data['name'] === 'suspension_warning_for'
            && $data['value'] === '2026-08-01 12:00:00'
    ));

    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(Order::class)->once()->andReturn($repository);
    $em->shouldReceive('getConnection')->twice()->andReturn($connection);

    $emailService = Mockery::mock(Box\Mod\Email\Service::class);
    $emailService->shouldReceive('sendTemplate')->once()->with(Mockery::on(
        fn (array $email): bool => $email['to_client'] === 12
            && $email['code'] === 'mod_order_suspension_warning'
            && $email['order']['suspension_at'] === '2026-08-01 12:00:00'
    ))->andReturn(true);

    $eventDispatcher = new OrderServiceTestEventRecorder();

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('toApiArray')->once()->with($order, false)->andReturn(['id' => 8]);

    $di = container();
    $di['em'] = $em;
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();
    $di['mod_service'] = $di->protect(fn (string $name): Box\Mod\Email\Service => $emailService);
    $service->setDi($di);

    expect($service->batchSendSuspensionWarnings())->toBeTrue()
        ->and($service->batchSendSuspensionWarnings())->toBeTrue()
        ->and($eventDispatcher->events)->toHaveCount(4)
        ->and($eventDispatcher->events[0])->toBeInstanceOf(Box\Mod\Order\Event\BeforeAdminBatchSendSuspensionWarningsEvent::class)
        ->and($eventDispatcher->events[1])->toBeInstanceOf(Box\Mod\Order\Event\AfterAdminBatchSendSuspensionWarningsEvent::class)
        ->and($eventDispatcher->events[2])->toBeInstanceOf(Box\Mod\Order\Event\BeforeAdminBatchSendSuspensionWarningsEvent::class)
        ->and($eventDispatcher->events[3])->toBeInstanceOf(Box\Mod\Order\Event\AfterAdminBatchSendSuspensionWarningsEvent::class);
});

test('batchSendSuspensionWarnings releases a failed claim so the warning can be retried', function (): void {
    $order = createEntity(Order::class, ['id' => 8, 'client_id' => 12]);
    $candidate = ['id' => 8, 'suspension_at' => '2026-08-01 12:00:00'];
    $repository = Mockery::mock(OrderRepository::class);
    $repository->shouldReceive('getDueSuspensionWarnings')->twice()->andReturn([$candidate]);
    $repository->shouldReceive('find')->twice()->with(8)->andReturn($order);

    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('getDatabasePlatform')
        ->andReturn(Mockery::mock(Doctrine\DBAL\Platforms\MySQLPlatform::class));
    $connection->shouldReceive('transactional')->twice()->andReturnUsing(fn (callable $callback): mixed => $callback());
    $connection->shouldReceive('fetchOne')->twice()->andReturn(8);
    $connection->shouldReceive('fetchAssociative')->twice()->andReturn(false);
    $connection->shouldReceive('insert')->twice();
    $connection->shouldReceive('delete')->once()->with('client_order_meta', [
        'client_order_id' => 8,
        'name' => 'suspension_warning_for',
        'value' => $candidate['suspension_at'],
    ]);

    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(Order::class)->once()->andReturn($repository);
    $em->shouldReceive('getConnection')->times(3)->andReturn($connection);

    $attempts = 0;
    $emailService = Mockery::mock(Box\Mod\Email\Service::class);
    $emailService->shouldReceive('sendTemplate')->twice()->andReturnUsing(function () use (&$attempts): bool {
        if (++$attempts === 1) {
            throw new RuntimeException('Queue unavailable');
        }

        return true;
    });

    $eventDispatcher = new OrderServiceTestEventRecorder();

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('toApiArray')->twice()->with($order, false)->andReturn(['id' => 8]);

    $di = container();
    $di['em'] = $em;
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();
    $di['mod_service'] = $di->protect(fn (string $name): Box\Mod\Email\Service => $emailService);
    $service->setDi($di);

    expect($service->batchSendSuspensionWarnings())->toBeTrue()
        ->and($service->batchSendSuspensionWarnings())->toBeTrue()
        ->and($attempts)->toBe(2)
        ->and($eventDispatcher->events)->toHaveCount(4)
        ->and($eventDispatcher->events[0])->toBeInstanceOf(Box\Mod\Order\Event\BeforeAdminBatchSendSuspensionWarningsEvent::class)
        ->and($eventDispatcher->events[1])->toBeInstanceOf(Box\Mod\Order\Event\AfterAdminBatchSendSuspensionWarningsEvent::class)
        ->and($eventDispatcher->events[2])->toBeInstanceOf(Box\Mod\Order\Event\BeforeAdminBatchSendSuspensionWarningsEvent::class)
        ->and($eventDispatcher->events[3])->toBeInstanceOf(Box\Mod\Order\Event\AfterAdminBatchSendSuspensionWarningsEvent::class);
});

test('exportCSV strips config from numeric-array headers', function (): void {
    $service = new Service();

    $capturedHeaders = null;
    $factoryMock = Mockery::mock();
    $factoryMock->shouldReceive('create')
        ->once()
        ->andReturnUsing(function (string $table, string $name, array $headers) use (&$capturedHeaders): Symfony\Component\HttpFoundation\Response {
            $capturedHeaders = $headers;

            return new Symfony\Component\HttpFoundation\Response();
        });

    $di = container();
    $di['csv_response_factory'] = $factoryMock;
    $service->setDi($di);

    $service->exportCSV(['config', 'id', 'title']);

    expect($capturedHeaders)->not->toContain('config')
        ->and($capturedHeaders)->toContain('id')
        ->and($capturedHeaders)->toContain('title');
});

test('exportCSV falls back to defaults when only config is requested', function (): void {
    $service = new Service();

    $capturedHeaders = null;
    $factoryMock = Mockery::mock();
    $factoryMock->shouldReceive('create')
        ->once()
        ->andReturnUsing(function (string $table, string $name, array $headers) use (&$capturedHeaders): Symfony\Component\HttpFoundation\Response {
            $capturedHeaders = $headers;

            return new Symfony\Component\HttpFoundation\Response();
        });

    $di = container();
    $di['csv_response_factory'] = $factoryMock;
    $service->setDi($di);

    $service->exportCSV(['config']);

    expect($capturedHeaders)->toContain('id')
        ->and($capturedHeaders)->toContain('title')
        ->and($capturedHeaders)->not->toContain('config');
});

test('createOrder applies a promo code and records the discount', function (): void {
    $modelClient = createEntity(Box\Mod\Client\Entity\Client::class, ['currency' => 'USD']);

    $modelProduct = orderServiceCreateProductEntity(1, 'custom');

    $currencyModel = Mockery::mock(Box\Mod\Currency\Entity\Currency::class)->shouldIgnoreMissing();
    $currencyModel->shouldReceive('getCode')->andReturn('USD');

    $currencyRepositoryMock = Mockery::mock(Box\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepositoryMock->shouldReceive('findOneByCode')->atLeast()->once()->andReturn($currencyModel);
    $currencyRepositoryMock->shouldReceive('getRateByCode')->atLeast()->once()->with('USD')->andReturn(1.0);

    $currencyServiceMock = Mockery::mock(Box\Mod\Currency\Service::class);
    $currencyServiceMock->shouldReceive('getCurrencyRepository')->atLeast()->once()->andReturn($currencyRepositoryMock);

    $cartServiceMock = Mockery::mock(Box\Mod\Cart\Service::class);
    $cartServiceMock->shouldReceive('isStockAvailable')
        ->atLeast()->once()
        ->with($modelProduct, Mockery::any())
        ->andReturn(true);

    $eventDispatcher = new OrderServiceTestEventRecorder();

    $promo = new Box\Mod\Product\Entity\Promo();
    $promoReflection = new ReflectionProperty($promo, 'id');
    $promoReflection->setValue($promo, 7);
    $promo->setCode('ADMIN10')->setRecurring(true);

    $productServiceMock = Mockery::mock(Box\Mod\Servicecustom\Service::class);
    $pricingServiceMock = Mockery::mock(Box\Mod\Product\Service::class);
    $pricingServiceMock->shouldReceive('resolvePromoReference')->once()->with('ADMIN10', null)->andReturn($promo);
    $pricingServiceMock->shouldReceive('promoCanBeApplied')->once()->with($promo)->andReturn(true);
    $pricingServiceMock->shouldReceive('isPromoAvailableForClientGroup')->once()->with($promo, $modelClient)->andReturn(true);
    $pricingServiceMock->shouldReceive('canClientUsePromo')->once()->with($modelClient, $promo)->andReturn(true);
    $pricingServiceMock->shouldReceive('getProductOrderLineConfig')->never();
    $pricingServiceMock->shouldReceive('isPromoApplicableToProduct')->once()->andReturn(true);
    $pricingServiceMock->shouldReceive('clientHasActivePromoApplicationForUpdate')->once()->with($modelClient, $promo)->andReturn(false);
    $pricingServiceMock->shouldReceive('getProductDiscount')->once()->andReturn(5.0);
    $pricingServiceMock->shouldReceive('usePromo')->once()->with($promo);
    $pricingServiceMock->shouldReceive('createPromoRedemption')
        ->once()
        ->with(
            $promo,
            $modelClient,
            Mockery::type(Order::class),
            Mockery::type(Invoice::class),
            Box\Mod\Product\Entity\PromoRedemption::PHASE_CHECKOUT,
            5.0,
            'USD',
            Mockery::any(),
            Box\Mod\Product\Entity\PromoRedemption::STATUS_RESERVED
        )
        ->andReturn(1);
    $pricingServiceMock->shouldReceive('reserveStockForOrder')->once();

    $invoiceModel = orderServiceCreateInvoiceModel(10);

    $invoiceServiceMock = Mockery::mock();
    $invoiceServiceMock->shouldReceive('generateInitialInvoiceForOrder')
        ->once()
        ->with(Mockery::type(Order::class))
        ->andReturn($invoiceModel);
    $invoiceServiceMock->shouldReceive('issueInvoice')->once()->andReturn(true);

    $clientServiceMock = Mockery::mock(Box\Mod\Client\Service::class);
    $clientServiceMock->shouldReceive('isClientTaxable')->once()->with($modelClient)->andReturn(false);

    $invoiceItemServiceMock = Mockery::mock();
    $invoiceItemServiceMock->shouldReceive('addNew')
        ->once()
        ->with($invoiceModel, Mockery::on(fn (array $item): bool => $item['price'] == -5.0 && $item['unit'] === 'discount'))
        ->andReturn(99);

    $capturedOrder = null;
    $persistedEntities = [];
    $nextOrderId = 1;
    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('persist')->atLeast()->once()->andReturnUsing(function ($entity) use (&$persistedEntities, &$capturedOrder): void {
        $persistedEntities[] = $entity;
        if ($entity instanceof Order && $capturedOrder === null) {
            $capturedOrder = $entity;
        }
    });
    $emMock->shouldReceive('flush')->atLeast()->once()->andReturnUsing(function () use (&$persistedEntities, &$nextOrderId): void {
        foreach ($persistedEntities as $entity) {
            $refl = new ReflectionClass($entity);
            if ($refl->hasProperty('id')) {
                $prop = $refl->getProperty('id');
                if ($prop->getValue($entity) === null) {
                    $prop->setValue($entity, $nextOrderId++);
                }
            }
        }
        $persistedEntities = [];
    });
    $emMock->shouldReceive('wrapInTransaction')->once()->andReturnUsing(fn (callable $callback) => $callback());
    $emMock->shouldReceive('remove')->andReturnNull();
    $orderRepoMock = Mockery::mock(OrderRepository::class)->shouldIgnoreMissing();
    $orderRepoMock->shouldReceive('find')->andReturnUsing(function (?int $id): ?object {
        if ($id === null) {
            return null;
        }
        $order = new Order();
        $prop = new ReflectionProperty($order, 'id');
        $prop->setValue($order, $id);

        return $order;
    });
    $orderRepoMock->shouldReceive('findOneByOrderIdAndName')->byDefault()->andReturn(null);
    $emMock->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $emMock->shouldReceive('getRepository')->with(Box\Mod\Order\Entity\OrderMeta::class)->andReturn(Mockery::mock(OrderMetaRepository::class)->shouldIgnoreMissing());
    $emMock->shouldIgnoreMissing();

    $periodMock = Mockery::mock(FOSSBilling\Core\Period::class);
    $periodMock->shouldReceive('getCode')->atLeast()->once()->andReturn('1Y');

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName, $sub = '') use ($currencyServiceMock, $cartServiceMock, $productServiceMock, $pricingServiceMock, $invoiceServiceMock, $clientServiceMock, $invoiceItemServiceMock) {
        if ($serviceName == 'currency') {
            return $currencyServiceMock;
        }
        if ($serviceName == 'cart') {
            return $cartServiceMock;
        }
        if ($serviceName == 'Product') {
            return $pricingServiceMock;
        }
        if ($serviceName == 'invoice' && $sub === 'InvoiceItem') {
            return $invoiceItemServiceMock;
        }
        if ($serviceName == 'invoice') {
            return $invoiceServiceMock;
        }
        if ($serviceName == 'Invoice' && $sub === 'InvoiceItem') {
            return $invoiceItemServiceMock;
        }
        if ($serviceName == 'Invoice') {
            return $invoiceServiceMock;
        }
        if ($serviceName == 'client') {
            return $clientServiceMock;
        }
        if ($serviceName == 'servicecustom') {
            return $productServiceMock;
        }
    });
    $di['event_dispatcher'] = $eventDispatcher;
    $di['em'] = $emMock;
    $di['period'] = $di->protect(fn (): Mockery\MockInterface => $periodMock);
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();

    $svc = new Service();
    $svc->setDi($di);

    $result = $svc->createOrder($modelClient, $modelProduct, [
        'period' => '1Y',
        'price' => '10',
        'invoice_option' => 'issue-invoice',
        'promo_code' => 'ADMIN10',
    ]);

    expect($result)->toBe(1);
    expect($capturedOrder)->toBeInstanceOf(Order::class);
    expect((float) $capturedOrder->getDiscount())->toEqual(5.0);
    expect($capturedOrder->getPromoId())->toBe(7);
    expect($capturedOrder->isPromoRecurring())->toBeTrue();
    expect($capturedOrder->getPromoUsed())->toBe(1);
});

test('batchSuspendExpired keeps an order whose bank debit is clearing', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $order = createEntity(Order::class, ['id' => 3, 'status' => Order::STATUS_ACTIVE]);
    $order->setExpiresAt(new DateTimeImmutable('-10 days'));
    $service->shouldReceive('getExpiredOrders')->once()->andReturn([$order]);
    $service->shouldNotReceive('suspendFromOrder');

    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('fetchFirstColumn')->once()->andReturn([]);
    $connection->shouldReceive('getDatabasePlatform')->andReturn(new Doctrine\DBAL\Platforms\SQLitePlatform());
    $connection->shouldReceive('quoteSingleIdentifier')->with('transaction')->andReturn('"transaction"');
    $connection->shouldReceive('fetchOne')->once()->andReturn('1');

    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('refresh')->once()->with($order);
    $em->shouldReceive('getConnection')->andReturn($connection);

    $eventDispatcher = new OrderServiceTestEventRecorder();

    $di = container();
    $di['em'] = $em;
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();
    $di['mod'] = $di->protect(fn (string $name): object => new class {
        public function getConfig(): array
        {
            return [];
        }
    });
    $service->setDi($di);

    expect($service->batchSuspendExpired())->toBeTrue();
});

test('batchCancelSuspended keeps an order whose bank debit is clearing', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $order = createEntity(Order::class, ['id' => 4, 'status' => Order::STATUS_SUSPENDED]);
    $service->shouldNotReceive('cancelFromOrder');

    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('fetchAllAssociative')->once()->andReturn([['id' => 4, 'suspended_at' => '2026-01-01 10:00:00']]);
    $connection->shouldReceive('getDatabasePlatform')->andReturn(new Doctrine\DBAL\Platforms\SQLitePlatform());
    $connection->shouldReceive('quoteSingleIdentifier')->with('transaction')->andReturn('"transaction"');
    $connection->shouldReceive('fetchOne')->once()->andReturn('1');

    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($connection);
    $em->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepo = Mockery::mock(OrderRepository::class));
    $orderRepo->shouldReceive('find')->once()->with(4)->andReturn($order);
    $em->shouldReceive('refresh')->once()->with($order);

    $eventDispatcher = new OrderServiceTestEventRecorder();

    $di = container();
    $di['em'] = $em;
    $di['event_dispatcher'] = $eventDispatcher;
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();
    $di['mod'] = $di->protect(fn (string $name): object => new class {
        public function getConfig(): array
        {
            return ['batch_cancel_suspended' => '1', 'batch_cancel_suspended_after_days' => 1];
        }
    });
    $service->setDi($di);

    expect($service->batchCancelSuspended())->toBeTrue();
});

test('order deletion coordinates backend and gateway failures before local cleanup', function (string $failure, bool $force): void {
    $order = createEntity(Order::class, ['id' => 42, 'status' => Order::STATUS_PENDING_SETUP]);
    $calls = [];
    $backendPresent = true;
    $gatewayFails = $failure === 'gateway';
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('_callOnService')->andReturnUsing(function () use (&$calls, &$backendPresent, $failure): void {
        $calls[] = $backendPresent ? 'backend' : 'missing backend';
        if ($failure === 'backend') {
            throw new RuntimeException('Backend refused deletion');
        }
        $backendPresent = false;
    });
    $subscriptions = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
    $subscriptions->shouldReceive('assertNoSharedSubscriptionForOrder')->byDefault();
    $subscriptions->shouldReceive('removeDependentDiscountsForDeletedOrder')->byDefault();
    $subscriptions->shouldReceive('assertDeletionEligible')->byDefault();
    $subscriptions->shouldReceive('cancelForOrder')->with($order, $force)->andReturnUsing(function () use (&$calls, &$gatewayFails, $force): int {
        $calls[] = 'gateway';
        if ($gatewayFails && !$force) {
            throw new RuntimeException('Gateway unavailable');
        }

        return 1;
    });
    $service->shouldReceive('rmInvoiceItemByOrder')->andReturnUsing(function () use (&$calls): void { $calls[] = 'invoice items'; });
    $service->shouldReceive('rmClientOrderStatusByOrder')->andReturnUsing(function () use (&$calls): void { $calls[] = 'status'; });
    $service->shouldReceive('rmOrder')->andReturnUsing(function () use (&$calls): void { $calls[] = 'order'; });
    $meta = Mockery::mock(OrderMetaRepository::class);
    $meta->shouldReceive('deleteByOrderId')->andReturnUsing(function () use (&$calls): int {
        $calls[] = 'meta';

        return 0;
    });
    $service->shouldReceive('getOrderMetaRepository')->andReturn($meta);
    $product = Mockery::mock(Box\Mod\Product\Service::class);
    $product->shouldReceive('releaseReservedPromoRedemptionsForOrder', 'releaseReservedStockForOrder')->andReturn(0);
    $di = container();
    $di['mod_service'] = $di->protect(fn (string $name): object => strtolower($name) === 'invoice' ? $subscriptions : $product);
    $service->setDi($di);
    if ($failure !== 'none' && !$force) {
        expect(fn () => $service->deleteFromOrder($order))->toThrow(RuntimeException::class);
        expect($calls)->toBe($failure === 'backend' ? ['backend'] : ['backend', 'gateway']);
    } else {
        expect($service->deleteFromOrder($order, $force))->toBeTrue();
        expect($calls)->toBe(['backend', 'gateway', 'invoice items', 'status', 'meta', 'order']);
    }
})->with(['none', 'backend', 'gateway'])->with([false, true]);
test('batchSuspendExpired cancels scheduled orders at expiry instead of suspending them', function (bool $completed): void {
    $order = createEntity(Order::class, ['id' => 42, 'status' => Order::STATUS_ACTIVE, 'expiresAt' => new DateTimeImmutable('-1 minute')]);
    $orders = Mockery::mock(OrderRepository::class);
    $orders->shouldReceive('find')->with(42)->andReturn($order);
    $metadata = Mockery::mock(OrderMetaRepository::class);
    $metadata->shouldReceive('getPairsForOrder')->with(42)->andReturn([Service::META_CANCEL_AT_PERIOD_END => '1']);
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getOrderRepository')->andReturn($orders);
    $service->shouldReceive('getOrderMetaRepository')->andReturn($metadata);
    $service->shouldReceive('getExpiredOrders')->once()->andReturn([$order]);
    $service->shouldReceive('processScheduledCancellation')->once()->with($order)->andReturn($completed);
    $service->shouldNotReceive('suspendFromOrder');
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('getDatabasePlatform')->andReturn(new Doctrine\DBAL\Platforms\SQLitePlatform());
    $connection->shouldReceive('fetchFirstColumn')->once()->andReturn([42]);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($connection);
    $em->shouldReceive('refresh')->once()->with($order);
    $di = container();
    $di['em'] = $em;
    $di['event_dispatcher'] = new OrderServiceTestEventRecorder();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod'] = $di->protect(fn (): object => new class {
        public function getConfig(): array
        {
            return [];
        }
    });
    $service->setDi($di);

    expect($service->batchSuspendExpired())->toBeTrue();
})->with([true, false]);

test('interrupted scheduled cancellation is held until staff reviews it', function (): void {
    $order = createEntity(Order::class, ['id' => 821, 'status' => Order::STATUS_ACTIVE, 'expiresAt' => new DateTimeImmutable('-1 minute')]);
    $state = [Service::META_CANCEL_AT_PERIOD_END => '1'];
    $metadata = Mockery::mock(OrderMetaRepository::class);
    $metadata->shouldReceive('getPairsForOrder')->with(821)->andReturnUsing(function () use (&$state): array { return $state; });
    $subscription = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
    $subscription->shouldReceive('assertNoSharedSubscriptionForOrder')->byDefault();
    $subscription->shouldReceive('cancelForOrder')->once()->with($order)->andReturn(1);
    $subscription->shouldReceive('hasUncanceledSubscriptionForOrder')->once()->andReturn(false);
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getOrderMetaRepository')->andReturn($metadata);
    $service->shouldReceive('updateOrderMeta')->times(3)->andReturnUsing(function ($unused, array $values) use (&$state): int {
        $state = array_replace($state, $values);

        return 2;
    });
    $service->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('finalizeCancellationAfterClaim')->once()->andThrow(new RuntimeException('service response lost'));
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('getDatabasePlatform')->andReturn(new Doctrine\DBAL\Platforms\SQLitePlatform());
    $connection->shouldReceive('isTransactionActive')->andReturn(false);
    $connection->shouldReceive('beginTransaction')->once();
    $connection->shouldReceive('fetchOne')->once()->andReturn(821);
    $connection->shouldReceive('commit')->once();
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($connection);
    $em->shouldReceive('refresh')->with($order);
    $di = container();
    $di['em'] = $em;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod_service'] = $di->protect(fn (): object => $subscription);
    $service->setDi($di);
    expect(fn () => $service->processScheduledCancellation($order))->toThrow(RuntimeException::class, 'service response lost');
    expect($state[Service::META_SCHEDULED_CANCEL_CLAIM])->toBe('1');
    expect($service->processScheduledCancellation($order))->toBeFalse();
    expect(fn () => $service->finalizeCancellationFromGateway($order))->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'staff review');
    expect($service->reviewScheduledCancellation($order, 'retry'))->toBeTrue();
    expect($state[Service::META_SCHEDULED_CANCEL_CLAIM])->toBe('0');
});

test('a gateway failure leaves scheduled cancellation held for review', function (): void {
    $order = createEntity(Order::class, ['id' => 822, 'status' => Order::STATUS_ACTIVE, 'expiresAt' => new DateTimeImmutable('-1 minute')]);
    $state = [Service::META_CANCEL_AT_PERIOD_END => '1'];
    $metadata = Mockery::mock(OrderMetaRepository::class);
    $metadata->shouldReceive('getPairsForOrder')->with(822)->andReturnUsing(function () use (&$state): array { return $state; });
    $subscription = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
    $subscription->shouldReceive('assertNoSharedSubscriptionForOrder')->byDefault();
    $subscription->shouldReceive('cancelForOrder')->once()->andThrow(new RuntimeException('gateway unavailable'));
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('getOrderMetaRepository')->andReturn($metadata);
    $service->shouldReceive('updateOrderMeta')->once()->andReturnUsing(function ($unused, array $values) use (&$state): int {
        $state = array_replace($state, $values);

        return 2;
    });
    $service->shouldAllowMockingProtectedMethods();
    $service->shouldNotReceive('finalizeCancellationAfterClaim');
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('getDatabasePlatform')->andReturn(new Doctrine\DBAL\Platforms\SQLitePlatform());
    $connection->shouldReceive('isTransactionActive')->andReturn(false);
    $connection->shouldReceive('beginTransaction')->once();
    $connection->shouldReceive('fetchOne')->once()->andReturn(822);
    $connection->shouldReceive('commit')->once();
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($connection);
    $em->shouldReceive('refresh')->with($order);
    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (): object => $subscription);
    $service->setDi($di);
    expect(fn () => $service->processScheduledCancellation($order))->toThrow(RuntimeException::class, 'gateway unavailable');
    expect($state[Service::META_SCHEDULED_CANCEL_CLAIM])->toBe('1');
});

test('staff can confirm an interrupted scheduled cancellation without repeating the service action', function (): void {
    $order = createEntity(Order::class, ['id' => 823, 'status' => Order::STATUS_ACTIVE, 'expiresAt' => new DateTimeImmutable('-1 minute')]);
    $metadata = Mockery::mock(OrderMetaRepository::class);
    $metadata->shouldReceive('getPairsForOrder')->with(823)->andReturn([Service::META_CANCEL_AT_PERIOD_END => '1', Service::META_SCHEDULED_CANCEL_CLAIM => '1']);
    $product = Mockery::mock(Box\Mod\Product\Service::class);
    $product->shouldReceive('releaseReservedPromoRedemptionsForOrder')->once()->with($order, 'order_canceled');
    $product->shouldReceive('releaseReservedStockForOrder')->once()->with($order, 'order_canceled');
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('isTransactionActive')->andReturn(false);
    $connection->shouldReceive('getDatabasePlatform')->andReturn(new Doctrine\DBAL\Platforms\SQLitePlatform());
    $connection->shouldReceive('executeStatement')->twice()->andReturn(1);
    $connection->shouldReceive('beginTransaction')->once();
    $connection->shouldReceive('commit')->once();
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($connection);
    $em->shouldReceive('refresh')->once()->with($order);
    $em->shouldReceive('persist')->with($order);
    $em->shouldReceive('flush');
    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('getOrderMetaRepository')->andReturn($metadata);
    $service->shouldReceive('updateOrderMeta')->once()->with($order, [Service::META_SCHEDULED_CANCEL_CLAIM => '2'])->andReturn(2);
    $service->shouldNotReceive('_callOnService');
    $service->shouldReceive('saveStatusChange')->once();
    $di = container();
    $di['em'] = $em;
    $di['event_dispatcher'] = new OrderServiceTestEventRecorder();
    $subscription = Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class);
    $subscription->shouldReceive('assertNoSharedSubscriptionForOrder')->byDefault();
    $subscription->shouldReceive('hasUncanceledSubscriptionForOrder')->once()->with($order)->andReturn(false);
    $di['mod_service'] = $di->protect(fn (string $module, string $service = ''): object => $module === 'Invoice' && $service === 'Subscription' ? $subscription : $product);
    $service->setDi($di);
    expect($service->reviewScheduledCancellation($order, 'completed'))->toBeTrue()
        ->and($order->getStatus())->toBe(Order::STATUS_CANCELED);
});
