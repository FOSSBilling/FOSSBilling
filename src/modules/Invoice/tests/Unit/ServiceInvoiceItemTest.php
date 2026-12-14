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
use Box\Mod\Invoice\Entity\InvoiceItem;
use Box\Mod\Invoice\Repository\InvoiceItemRepository;
use Box\Mod\Invoice\Service as InvoiceService;
use Box\Mod\Invoice\ServiceInvoiceItem;
use Box\Mod\Order\Entity\Order;
use Box\Mod\Order\Repository\OrderRepository;
use Box\Mod\Order\Service as OrderService;
use Doctrine\ORM\EntityManagerInterface;

use function Tests\Helpers\container;
use function Tests\Helpers\createEntity;
use function Tests\Helpers\moduleService;
use function Tests\Helpers\setEntityId;

function invoiceItemService(?InvoiceItemRepository $repo = null, ?EntityManagerInterface $em = null): ServiceInvoiceItem
{
    $service = new ServiceInvoiceItem();
    $di = container();
    $em ??= Mockery::mock(EntityManagerInterface::class);
    $repo ??= Mockery::mock(InvoiceItemRepository::class);
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($repo);
    $di['em'] = $em;
    $service->setDi($di);

    return $service;
}

test('gets dependency injection container', function (): void {
    $repo = Mockery::mock(InvoiceItemRepository::class);
    $service = invoiceItemService($repo);

    expect($service->getDi())->toBeInstanceOf(Pimple\Container::class)
        ->and($service->getInvoiceItemRepository())->toBe($repo);
});

test('marks item as paid', function (): void {
    $invoiceModel = createEntity(Invoice::class);
    $item = createEntity(InvoiceItem::class, ['invoice' => $invoiceModel]);

    $serviceMock = Mockery::mock(ServiceInvoiceItem::class)->makePartial();
    $serviceMock->shouldReceive('getTotalWithTax')
        ->atLeast()
        ->once()
        ->andReturn(11.2);
    $serviceMock->shouldReceive('getOrderId')
        ->atLeast()
        ->once()
        ->andReturn(1);

    $clientModel = createEntity(Box\Mod\Client\Entity\Client::class);
    $clientOrder = createEntity(Order::class);

    $orderRepoMock = Mockery::mock(OrderRepository::class);
    $orderRepoMock->shouldReceive('find')
        ->atLeast()
        ->once()
        ->andReturn($clientOrder);

    $orderServiceMock = Mockery::mock(OrderService::class);
    $orderServiceMock->shouldReceive('unsetUnpaidInvoice')
        ->with($clientOrder);

    $invoiceServiceMock = Mockery::mock(InvoiceService::class);
    $invoiceServiceMock->shouldReceive('addNote')
        ->atLeast()
        ->once();

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('wrapInTransaction')
        ->atLeast()
        ->once()
        ->andReturnUsing(fn (callable $func): mixed => $func($em));
    $em->shouldReceive('persist')
        ->atLeast()
        ->once();
    $repo = Mockery::mock(InvoiceItemRepository::class);
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($repo);
    $em->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);
    $clientRepo = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
    $clientRepo->shouldReceive('find')->byDefault()->andReturn($clientModel);
    $em->shouldReceive('getRepository')->with(Box\Mod\Client\Entity\Client::class)->andReturn($clientRepo);

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (string $module): Mockery\MockInterface => $module === 'Order' ? $orderServiceMock : $invoiceServiceMock);
    $serviceMock->setDi($di);

    $serviceMock->markAsPaid($item);
});

test('returns true when executing task on already executed item', function (): void {
    $service = new ServiceInvoiceItem();
    $item = createEntity(InvoiceItem::class, ['status' => InvoiceItem::STATUS_EXECUTED]);

    $di = container();
    $em = Mockery::mock(EntityManagerInterface::class);
    $repo = Mockery::mock(InvoiceItemRepository::class);
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($repo);
    $di['em'] = $em;
    $service->setDi($di);

    $result = $service->executeTask($item);
    expect($result)->toBeTrue();
});

test('recovers from a duplicate credit by reloading the item and invoice', function (): void {
    $invoiceModel = createEntity(Invoice::class);
    setEntityId($invoiceModel, 42);
    $item = createEntity(InvoiceItem::class, ['invoice' => $invoiceModel]);
    setEntityId($item, 7);

    $driverException = new class extends Exception implements Doctrine\DBAL\Driver\Exception {
        public function getSQLState(): ?string
        {
            return '23000';
        }
    };
    $duplicateKey = new Doctrine\DBAL\Exception\UniqueConstraintViolationException($driverException, null);

    $initialEm = Mockery::mock(EntityManagerInterface::class);
    $initialEm->shouldReceive('wrapInTransaction')->once()->andThrow($duplicateKey);
    $initialEm->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn(Mockery::mock(InvoiceItemRepository::class));

    $reloadedItem = createEntity(InvoiceItem::class);
    setEntityId($reloadedItem, 7);
    $reloadedInvoice = createEntity(Invoice::class);
    setEntityId($reloadedInvoice, 42);

    $replacementEm = Mockery::mock(EntityManagerInterface::class);
    $replacementEm->shouldReceive('find')->with(InvoiceItem::class, 7)->andReturn($reloadedItem);
    $replacementEm->shouldReceive('find')->with(Invoice::class, 42)->andReturn($reloadedInvoice);
    $replacementEm->shouldReceive('persist')->once()->with($reloadedItem);
    $replacementEm->shouldReceive('flush')->once();

    $orderRepo = Mockery::mock(OrderRepository::class);
    $orderRepo->shouldReceive('find')->with(0)->andReturn(null);
    $replacementEm->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepo);

    $invoiceServiceMock = Mockery::mock(InvoiceService::class);
    $invoiceServiceMock->shouldReceive('addNote')->once()->with($reloadedInvoice, Mockery::any());

    $serviceMock = Mockery::mock(ServiceInvoiceItem::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getTotalWithTax')->once()->andReturn(11.2);

    $di = container();
    $di['em'] = $initialEm;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $invoiceServiceMock);

    $serviceMock->shouldReceive('resetEntityManager')->once()->andReturnUsing(function () use ($di, $replacementEm): void {
        $di['em'] = $replacementEm;
    });

    $serviceMock->setDi($di);

    $serviceMock->markAsPaid($item);

    expect($reloadedItem->getCharged())->toBeTrue();
});

test('records failure when executing task for order type with client order not found', function (): void {
    $item = createEntity(InvoiceItem::class, ['type' => InvoiceItem::TYPE_ORDER, 'status' => InvoiceItem::STATUS_PENDING_SETUP]);

    $serviceMock = Mockery::mock(ServiceInvoiceItem::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderId')
        ->atLeast()->once()
        ->andReturn(22);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('persist')->once();
    $em->shouldReceive('flush')->once();
    $repo = Mockery::mock(InvoiceItemRepository::class);
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($repo);
    $orderRepoMock = Mockery::mock(OrderRepository::class);
    $orderRepoMock->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn(null);
    $em->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);

    $di = container();
    $di['em'] = $em;
    $serviceMock->setDi($di);

    $serviceMock->executeTask($item);

    expect($item->getAttempts())->toBe(1)
        ->and($item->getStatus())->toBe(InvoiceItem::STATUS_PENDING_SETUP);
});

test('executes task for deposit type', function (): void {
    $item = createEntity(InvoiceItem::class, ['type' => InvoiceItem::TYPE_DEPOSIT]);

    $serviceMock = Mockery::mock(ServiceInvoiceItem::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('markAsExecuted')
        ->atLeast()->once();

    $em = Mockery::mock(EntityManagerInterface::class);
    $repo = Mockery::mock(InvoiceItemRepository::class);
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($repo);

    $di = container();
    $di['em'] = $em;
    $serviceMock->setDi($di);

    $serviceMock->executeTask($item);
});

test('executes task for custom type', function (): void {
    $item = createEntity(InvoiceItem::class, ['type' => InvoiceItem::TYPE_CUSTOM]);

    $serviceMock = Mockery::mock(ServiceInvoiceItem::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('markAsExecuted')
        ->atLeast()->once();

    $em = Mockery::mock(EntityManagerInterface::class);
    $repo = Mockery::mock(InvoiceItemRepository::class);
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($repo);

    $di = container();
    $di['em'] = $em;
    $serviceMock->setDi($di);

    $serviceMock->executeTask($item);
});

test('adds new item', function (): void {
    $data = [
        'title' => 'Discount',
        'price' => -10,
    ];
    $newId = 1;

    $em = Mockery::mock(EntityManagerInterface::class);
    $persistedItem = null;
    $em->shouldReceive('persist')
        ->once()
        ->withArgs(function (InvoiceItem $pi) use ($newId, &$persistedItem): bool {
            setEntityId($pi, $newId);
            $persistedItem = $pi;

            return true;
        });
    $em->shouldReceive('flush')->once();
    $repo = Mockery::mock(InvoiceItemRepository::class);
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($repo);

    $service = new ServiceInvoiceItem();
    $di = container();
    $di['em'] = $em;
    $invoiceServiceMock = Mockery::mock(InvoiceService::class);
    $invoiceServiceMock->shouldReceive('isInvoiceEditable')->andReturn(true);
    $di['mod_service'] = $di->protect(moduleService(['invoice' => $invoiceServiceMock]));
    $service->setDi($di);

    $invoiceModel = createEntity(Invoice::class);

    $result = $service->addNew($invoiceModel, $data);
    expect($result)->toBeInt()->toBe($newId);
    expect($persistedItem->getRelId())->toBeNull();
});

test('adds new item casts a numeric rel_id to string', function (): void {
    $data = [
        'title' => 'Discount',
        'price' => -10,
        'rel_id' => 82,
    ];

    $em = Mockery::mock(EntityManagerInterface::class);
    $persistedItem = null;
    $em->shouldReceive('persist')
        ->once()
        ->withArgs(function (InvoiceItem $pi) use (&$persistedItem): bool {
            $persistedItem = $pi;

            return true;
        });
    $em->shouldReceive('flush')->once();
    $repo = Mockery::mock(InvoiceItemRepository::class);
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($repo);

    $service = new ServiceInvoiceItem();
    $di = container();
    $di['em'] = $em;
    $invoiceServiceMock = Mockery::mock(InvoiceService::class);
    $invoiceServiceMock->shouldReceive('isInvoiceEditable')->andReturn(true);
    $di['mod_service'] = $di->protect(moduleService(['invoice' => $invoiceServiceMock]));
    $service->setDi($di);

    $invoiceModel = createEntity(Invoice::class);

    $service->addNew($invoiceModel, $data);
    expect($persistedItem->getRelId())->toBe('82');
});

test('adds new item derives the typed order linkage from rel_id', function (): void {
    $cases = [
        'order line names its order' => [
            ['title' => 'Hosting', 'price' => 10, 'type' => InvoiceItem::TYPE_ORDER, 'rel_id' => '82'],
            82,
        ],
        'discount line names its order' => [
            ['title' => 'Discount', 'price' => -10, 'unit' => 'discount', 'rel_id' => '82'],
            82,
        ],
        'custom line keeps a generic reference untyped' => [
            ['title' => 'Setup', 'price' => 5, 'rel_id' => '19'],
            null,
        ],
        'order line with a non-numeric reference stays untyped' => [
            ['title' => 'Hosting', 'price' => 10, 'type' => InvoiceItem::TYPE_ORDER, 'rel_id' => '{"hook":"call"}'],
            null,
        ],
        'order line with a non-canonical reference stays untyped' => [
            ['title' => 'Hosting', 'price' => 10, 'type' => InvoiceItem::TYPE_ORDER, 'rel_id' => '7.5'],
            null,
        ],
        'order line without a reference stays untyped' => [
            ['title' => 'Hosting', 'price' => 10, 'type' => InvoiceItem::TYPE_ORDER],
            null,
        ],
    ];

    foreach ($cases as $name => [$data, $expectedOrderId]) {
        $em = Mockery::mock(EntityManagerInterface::class);
        $persistedItem = null;
        $em->shouldReceive('persist')
            ->once()
            ->withArgs(function (InvoiceItem $pi) use (&$persistedItem): bool {
                $persistedItem = $pi;

                return true;
            });
        $em->shouldReceive('flush')->once();
        $repo = Mockery::mock(InvoiceItemRepository::class);
        $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($repo);

        $service = new ServiceInvoiceItem();
        $di = container();
        $di['em'] = $em;
        $invoiceServiceMock = Mockery::mock(InvoiceService::class);
        $invoiceServiceMock->shouldReceive('isInvoiceEditable')->andReturn(true);
        $di['mod_service'] = $di->protect(moduleService(['invoice' => $invoiceServiceMock]));
        $service->setDi($di);

        $service->addNew(createEntity(Invoice::class), $data);

        expect($persistedItem->getOrderId())->toBe($expectedOrderId, "order_id for case: {$name}");
    }
});

test('resolves the typed order reference only for order shapes', function (): void {
    expect(ServiceInvoiceItem::resolveOrderReference(InvoiceItem::TYPE_ORDER, null, '82'))->toBe(82)
        ->and(ServiceInvoiceItem::resolveOrderReference(InvoiceItem::TYPE_CUSTOM, 'discount', '82'))->toBe(82)
        ->and(ServiceInvoiceItem::resolveOrderReference(InvoiceItem::TYPE_CUSTOM, null, '19'))->toBeNull()
        ->and(ServiceInvoiceItem::resolveOrderReference(InvoiceItem::TYPE_ORDER, null, '{"hook":"call"}'))->toBeNull()
        ->and(ServiceInvoiceItem::resolveOrderReference(InvoiceItem::TYPE_ORDER, null, ''))->toBeNull()
        ->and(ServiceInvoiceItem::resolveOrderReference(InvoiceItem::TYPE_ORDER, null, '7.5'))->toBeNull()
        ->and(ServiceInvoiceItem::resolveOrderReference(InvoiceItem::TYPE_ORDER, null, '07'))->toBe(7)
        ->and(ServiceInvoiceItem::resolveOrderReference(InvoiceItem::TYPE_ORDER, null, '00'))->toBeNull()
        ->and(ServiceInvoiceItem::resolveOrderReference(InvoiceItem::TYPE_ORDER, null, ' 7'))->toBeNull()
        ->and(ServiceInvoiceItem::resolveOrderReference(InvoiceItem::TYPE_ORDER, null, '0'))->toBeNull()
        ->and(ServiceInvoiceItem::resolveOrderReference(InvoiceItem::TYPE_ORDER, null, (string) PHP_INT_MAX))->toBe(PHP_INT_MAX)
        ->and(ServiceInvoiceItem::resolveOrderReference(InvoiceItem::TYPE_ORDER, null, '99999999999999999999'))->toBeNull()
        ->and(ServiceInvoiceItem::resolveOrderReference(null, null, null))->toBeNull();
});

test('getOrderId prefers the typed linkage with a rel_id fallback', function (): void {
    $typed = createEntity(InvoiceItem::class, ['type' => InvoiceItem::TYPE_ORDER, 'rel_id' => '7']);
    $typed->setOrderId(42);
    $legacy = createEntity(InvoiceItem::class, ['type' => InvoiceItem::TYPE_ORDER, 'rel_id' => '7']);
    $custom = createEntity(InvoiceItem::class, ['type' => InvoiceItem::TYPE_CUSTOM, 'rel_id' => '7']);

    $service = invoiceItemService();

    expect($service->getOrderId($typed))->toBe(42)
        ->and($service->getOrderId($legacy))->toBe(7)
        ->and($service->getOrderId($custom))->toBe(0);
});

test('getOrderId accepts trailing spaces only for paid renewal references', function (): void {
    $invoice = createEntity(Invoice::class, ['status' => Invoice::STATUS_UNPAID]);
    $item = createEntity(InvoiceItem::class, ['invoice' => $invoice, 'type' => InvoiceItem::TYPE_ORDER, 'task' => InvoiceItem::TASK_RENEW, 'relId' => '004 ']);
    $service = invoiceItemService();

    expect($service->getOrderId($item))->toBe(0);

    $invoice->setStatus(Invoice::STATUS_PAID);
    expect($service->getOrderId($item))->toBe(4);

    $item->setRelId('4.5 ');
    expect($service->getOrderId($item))->toBe(0);

    $item->setRelId("4\t");
    expect($service->getOrderId($item))->toBe(0);

    $item->setTask(InvoiceItem::TASK_ACTIVATE);
    $item->setRelId('004 ');
    expect($service->getOrderId($item))->toBe(0);
});

test('addNew refuses locked invoices unless bypassed for internal flows', function (): void {
    $invoiceModel = createEntity(Invoice::class);
    $invoiceModel->setIssued(true);
    $invoiceModel->setStatus(Invoice::STATUS_UNPAID);

    $invoiceServiceMock = Mockery::mock(InvoiceService::class);
    $invoiceServiceMock->shouldReceive('isInvoiceEditable')->with($invoiceModel)->andReturn(false);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldNotReceive('persist', 'flush');
    $repo = Mockery::mock(InvoiceItemRepository::class);
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($repo);

    $service = new ServiceInvoiceItem();
    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['invoice' => $invoiceServiceMock]));
    $service->setDi($di);

    expect(fn () => $service->addNew($invoiceModel, ['title' => 'Late fee', 'price' => 5]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'can no longer be edited');

    $bypassEm = Mockery::mock(EntityManagerInterface::class);
    $bypassEm->shouldReceive('persist')->once();
    $bypassEm->shouldReceive('flush')->once();
    $bypassEm->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($repo);
    $di['em'] = $bypassEm;

    expect($service->addNew($invoiceModel, ['title' => 'Discount', 'price' => -5], true))->toBeInt();
});

test('addNew rejects deposit line types', function (): void {
    $invoiceModel = createEntity(Invoice::class);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldNotReceive('persist', 'flush');
    $repo = Mockery::mock(InvoiceItemRepository::class);
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($repo);

    $service = new ServiceInvoiceItem();
    $di = container();
    $di['em'] = $em;
    $service->setDi($di);

    expect(fn () => $service->addNew($invoiceModel, ['title' => 'Add funds', 'price' => 10, 'type' => InvoiceItem::TYPE_DEPOSIT]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Add Funds flow');

    // Order lines stay allowed: cart checkout builds them through prepareInvoice.
    $orderEm = Mockery::mock(EntityManagerInterface::class);
    $orderEm->shouldReceive('persist')->once();
    $orderEm->shouldReceive('flush')->once();
    $orderEm->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($repo);
    $invoiceServiceMock = Mockery::mock(InvoiceService::class);
    $invoiceServiceMock->shouldReceive('isInvoiceEditable')->andReturn(true);
    $di['mod_service'] = $di->protect(moduleService(['invoice' => $invoiceServiceMock]));
    $di['em'] = $orderEm;

    expect($service->addNew($invoiceModel, ['title' => 'Hosting', 'price' => 10, 'type' => InvoiceItem::TYPE_ORDER]))->toBeInt();
});

test('update and remove refuse locked invoices', function (): void {
    $invoiceModel = createEntity(Invoice::class);
    $invoiceModel->setIssued(true);
    $invoiceModel->setStatus(Invoice::STATUS_PAID);

    $invoiceServiceMock = Mockery::mock(InvoiceService::class);
    $invoiceServiceMock->shouldReceive('isInvoiceEditable')->with($invoiceModel)->andReturn(false);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldNotReceive('persist', 'flush', 'remove');
    $repo = Mockery::mock(InvoiceItemRepository::class);
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($repo);

    $service = new ServiceInvoiceItem();
    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(moduleService(['invoice' => $invoiceServiceMock]));
    $service->setDi($di);

    $item = createEntity(InvoiceItem::class);
    $item->setInvoice($invoiceModel);

    expect(fn () => $service->update($item, ['title' => 'Changed']))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'can no longer be edited');
    expect(fn () => $service->remove($item))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'can no longer be edited');
});

test('generates invoice items from order with a recurring promo and casts rel_id to string', function (): void {
    $orderId = 55;
    $order = createEntity(Order::class, [
        'id' => $orderId,
        'clientId' => 3,
        'title' => 'Hosting plan',
        'quantity' => 1,
        'unit' => null,
        'period' => null,
        'promoRecurring' => true,
        'promoId' => 9,
    ]);

    $invoiceModel = createEntity(Invoice::class, ['id' => 42]);
    $clientModel = createEntity(Box\Mod\Client\Entity\Client::class, ['id' => 3]);
    $promo = createEntity(Box\Mod\Product\Entity\Promo::class, ['id' => 9]);

    $em = Mockery::mock(EntityManagerInterface::class);
    $persistedItems = [];
    $em->shouldReceive('persist')
        ->twice()
        ->withArgs(function (InvoiceItem $pi) use (&$persistedItems): bool {
            $persistedItems[] = $pi;

            return true;
        });
    $em->shouldReceive('flush')->twice();
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('isTransactionActive')->andReturnFalse();
    $em->shouldReceive('getConnection')->andReturn($connection);
    $em->shouldReceive('wrapInTransaction')->andReturnUsing(fn (callable $callback): mixed => $callback());
    $repo = Mockery::mock(InvoiceItemRepository::class);
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($repo);
    $clientRepo = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
    $clientRepo->shouldReceive('find')->with(3)->andReturn($clientModel);
    $em->shouldReceive('getRepository')->with(Box\Mod\Client\Entity\Client::class)->andReturn($clientRepo);

    $orderServiceMock = Mockery::mock(OrderService::class);
    $orderServiceMock->shouldReceive('setUnpaidInvoice')->with($order, $invoiceModel)->once();

    $clientServiceMock = Mockery::mock(Box\Mod\Client\Service::class);
    $clientServiceMock->shouldReceive('isClientTaxable')->with($clientModel)->andReturn(false);

    $productServiceMock = Mockery::mock(Box\Mod\Product\Service::class);
    $productServiceMock->shouldReceive('getRenewalPromoAdjustments')
        ->andReturn([
            [
                'promo' => $promo,
                'discount_amount' => 5.0,
                'title' => 'Recurring discount',
                'currency' => 'USD',
            ],
        ]);
    $productServiceMock->shouldReceive('createPromoRedemption')->once()->andReturn(1);

    $invoiceServiceMock = Mockery::mock(InvoiceService::class);
    $invoiceServiceMock->shouldReceive('isInvoiceEditable')->andReturn(true);
    $invoiceServiceMock->shouldReceive('lockInvoiceState')
        ->andReturn(['status' => Invoice::STATUS_UNPAID, 'issued' => false]);
    $invoiceServiceMock->shouldReceive('isInvoiceStateEditable')->andReturn(true);
    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (string $module): Mockery\MockInterface => match ($module) {
        'Order' => $orderServiceMock,
        'client' => $clientServiceMock,
        'Product' => $productServiceMock,
        'Invoice' => $invoiceServiceMock,
    });

    $service = new ServiceInvoiceItem();
    $service->setDi($di);

    $service->generateFromOrder($invoiceModel, $order, InvoiceItem::TASK_RENEW, 10.0);

    expect($persistedItems)->toHaveCount(2);
    foreach ($persistedItems as $item) {
        expect($item->getRelId())->toBe((string) $orderId);
    }
});

test('generates invoice item from order with an explicit line title override', function (): void {
    $order = createEntity(Order::class, [
        'clientId' => 3,
        'title' => 'Domain registration (example.com)',
        'quantity' => 1,
        'unit' => null,
        'period' => null,
    ]);

    $invoiceModel = createEntity(Invoice::class, ['id' => 42]);
    $clientModel = createEntity(Box\Mod\Client\Entity\Client::class, ['id' => 3]);

    $em = Mockery::mock(EntityManagerInterface::class);
    $persistedItems = [];
    $em->shouldReceive('persist')
        ->once()
        ->withArgs(function (InvoiceItem $pi) use (&$persistedItems): bool {
            $persistedItems[] = $pi;

            return true;
        });
    $em->shouldReceive('flush')->once();
    $repo = Mockery::mock(InvoiceItemRepository::class);
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($repo);
    $clientRepo = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
    $clientRepo->shouldReceive('find')->with(3)->andReturn($clientModel);
    $em->shouldReceive('getRepository')->with(Box\Mod\Client\Entity\Client::class)->andReturn($clientRepo);

    $orderServiceMock = Mockery::mock(OrderService::class);
    $orderServiceMock->shouldReceive('setUnpaidInvoice')->with($order, $invoiceModel)->once();

    $clientServiceMock = Mockery::mock(Box\Mod\Client\Service::class);
    $clientServiceMock->shouldReceive('isClientTaxable')->with($clientModel)->andReturn(false);

    $productServiceMock = Mockery::mock(Box\Mod\Product\Service::class);
    $productServiceMock->shouldReceive('getRenewalPromoAdjustments')->andReturn([]);

    $invoiceServiceMock = Mockery::mock(InvoiceService::class);
    $invoiceServiceMock->shouldReceive('isInvoiceEditable')->andReturn(true);
    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (string $module): Mockery\MockInterface => match ($module) {
        'Order' => $orderServiceMock,
        'client' => $clientServiceMock,
        'Product' => $productServiceMock,
        'Invoice' => $invoiceServiceMock,
    });

    $service = new ServiceInvoiceItem();
    $service->setDi($di);

    $service->generateFromOrder($invoiceModel, $order, InvoiceItem::TASK_RENEW, 10.0, ['title' => 'Domain renewal (example.com)']);

    expect($persistedItems)->toHaveCount(1);
    expect($persistedItems[0]->getTitle())->toBe('Domain renewal (example.com)');
});

test('gets total', function (): void {
    $service = invoiceItemService();
    $price = 5;
    $quantity = 3;
    $item = createEntity(InvoiceItem::class, ['price' => $price, 'quantity' => $quantity]);

    $expected = $price * $quantity;

    $result = $service->getTotal($item);
    expect($result)->toBeFloat();
    expect($result)->toEqual($expected);
});

test('gets tax', function (): void {
    $rate = 0.21;
    $price = 12;
    $item = createEntity(InvoiceItem::class, ['invoice_id' => 2, 'taxed' => true, 'price' => $price]);

    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('fetchOne')
        ->atLeast()->once()
        ->andReturn($rate);

    $service = invoiceItemService();
    $service->getDi()['em']->shouldReceive('getConnection')->andReturn($connection);

    $result = $service->getTax($item);
    $expected = round($price * $rate / 100, 2);
    expect($result)->toBeFloat();
    expect($result)->toBe($expected);
});

test('returns zero tax when the price is not numeric', function (): void {
    $item = createEntity(InvoiceItem::class, ['invoice_id' => 2, 'taxed' => true, 'price' => 'not-a-number']);

    $service = invoiceItemService();

    $result = $service->getTax($item);
    expect($result)->toBe(0);
});

test('returns zero tax when the tax rate is not numeric', function (): void {
    $item = createEntity(InvoiceItem::class, ['invoice_id' => 2, 'taxed' => true, 'price' => 12]);

    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('fetchOne')
        ->atLeast()->once()
        ->andReturn('not-a-number');

    $service = invoiceItemService();
    $service->getDi()['em']->shouldReceive('getConnection')->andReturn($connection);

    $result = $service->getTax($item);
    expect($result)->toBe(0);
});

test('updates an item', function (): void {
    $item = createEntity(InvoiceItem::class, ['quantity' => 3]);

    $data = [
        'title' => 'New Engine',
        'price' => 12,
        'taxed' => true,
    ];

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('persist')
        ->atLeast()->once();
    $em->shouldReceive('flush')
        ->atLeast()->once();
    $repo = Mockery::mock(InvoiceItemRepository::class);
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($repo);

    $service = new ServiceInvoiceItem();
    $di = container();
    $di['em'] = $em;
    $service->setDi($di);

    $service->update($item, $data);

    expect($item->getQuantity())->toBe(3);
});

test('removes an item', function (): void {
    $item = createEntity(InvoiceItem::class, ['id' => 7]);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('remove')->with($item)->once();
    $em->shouldReceive('flush')->once();
    $repo = Mockery::mock(InvoiceItemRepository::class);
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($repo);

    $service = new ServiceInvoiceItem();
    $di = container();
    $di['em'] = $em;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $result = $service->remove($item);
    expect($result)->toBeTrue();
});

test('generates for add funds', function (): void {
    $invoiceModel = createEntity(Invoice::class);

    $amount = 11;

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('persist')
        ->atLeast()->once();
    $em->shouldReceive('flush')
        ->atLeast()->once();
    $repo = Mockery::mock(InvoiceItemRepository::class);
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($repo);

    $service = new ServiceInvoiceItem();
    $di = container();
    $di['em'] = $em;
    $service->setDi($di);

    $service->generateForAddFunds($invoiceModel, $amount);
});

test('credits invoice item', function (): void {
    $serviceMock = Mockery::mock(ServiceInvoiceItem::class)->makePartial();
    $serviceMock->shouldReceive('getTotalWithTax')
        ->atLeast()->once()
        ->andReturn(11.2);

    $invoiceModel = createEntity(Invoice::class);
    $item = createEntity(InvoiceItem::class, ['invoice' => $invoiceModel]);

    $clientModel = createEntity(Box\Mod\Client\Entity\Client::class);

    $em = Mockery::mock(EntityManagerInterface::class);
    $repo = Mockery::mock(InvoiceItemRepository::class);
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($repo);
    $clientRepo = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
    $clientRepo->shouldReceive('find')->atLeast()->once()->andReturn($clientModel);
    $em->shouldReceive('getRepository')->with(Box\Mod\Client\Entity\Client::class)->andReturn($clientRepo);
    $em->shouldReceive('persist')->atLeast()->once();
    $em->shouldReceive('flush')->atLeast()->once();

    $invoiceServiceMock = Mockery::mock(InvoiceService::class);
    $invoiceServiceMock->shouldReceive('addNote')
        ->atLeast()->once();

    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $invoiceServiceMock);

    $serviceMock->setDi($di);
    $serviceMock->creditInvoiceItem($item);
});

test('gets total with tax', function (): void {
    $total = 5.0;
    $tax = 0.5;
    $quantity = 3;
    $item = createEntity(InvoiceItem::class, ['quantity' => $quantity]);

    $serviceMock = Mockery::mock(ServiceInvoiceItem::class)->makePartial();
    $serviceMock->shouldReceive('getTotal')
        ->atLeast()->once()
        ->andReturn($total);
    $serviceMock->shouldReceive('getTax')
        ->atLeast()->once()
        ->andReturn($tax);

    $em = Mockery::mock(EntityManagerInterface::class);
    $repo = Mockery::mock(InvoiceItemRepository::class);
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($repo);

    $di = container();
    $di['em'] = $em;
    $serviceMock->setDi($di);

    $result = $serviceMock->getTotalWithTax($item);
    expect($result)->toBeFloat();
    $expected = $total + $tax * $quantity;
    expect($result)->toBe($expected);
});

test('gets order id', function (): void {
    $service = invoiceItemService();
    $orderId = 2;
    $item = createEntity(InvoiceItem::class, ['type' => InvoiceItem::TYPE_ORDER, 'rel_id' => $orderId]);

    $result = $service->getOrderId($item);
    expect($result)->toBeInt()->toBe($orderId);
});

test('returns zero when invoice item type is not order', function (): void {
    $service = invoiceItemService();
    $item = createEntity(InvoiceItem::class, []);

    $result = $service->getOrderId($item);
    expect($result)->toBeInt()->toBe(0);
});

test('gets unexecuted paid items excluding executed, failed and queued items', function (): void {
    $service = invoiceItemService();

    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('fetchAllAssociative')
        ->withArgs(fn (string $sql, array $bindings): bool => str_contains($sql, 'NOT IN (:status_executed, :status_failed, :status_queued)')
            && $bindings['status_executed'] === InvoiceItem::STATUS_EXECUTED
            && $bindings['status_failed'] === InvoiceItem::STATUS_FAILED
            && $bindings['status_queued'] === InvoiceItem::STATUS_QUEUED)
        ->atLeast()
        ->once()
        ->andReturn([]);

    $service->getDi()['em']->shouldReceive('getConnection')->andReturn($connection);

    $result = $service->getAllNotExecutePaidItems();
    expect($result)->toBeArray();
});

test('increments attempts on order task failure and keeps pending setup under the cap', function (): void {
    $item = createEntity(InvoiceItem::class, [
        'type' => InvoiceItem::TYPE_ORDER,
        'status' => InvoiceItem::STATUS_PENDING_SETUP,
        'attempts' => 0,
    ]);

    $serviceMock = Mockery::mock(ServiceInvoiceItem::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderId')
        ->atLeast()->once()
        ->andReturn(22);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('persist')->once();
    $em->shouldReceive('flush')->once();
    $repo = Mockery::mock(InvoiceItemRepository::class);
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($repo);
    $orderRepoMock = Mockery::mock(OrderRepository::class);
    $orderRepoMock->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn(null);
    $em->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);

    $di = container();
    $di['em'] = $em;
    $serviceMock->setDi($di);

    $serviceMock->executeTask($item);

    expect($item->getAttempts())->toBe(1)
        ->and($item->getStatus())->toBe(InvoiceItem::STATUS_PENDING_SETUP);
});

test('marks item as failed when order task failure reaches the attempt cap', function (): void {
    $item = createEntity(InvoiceItem::class, [
        'type' => InvoiceItem::TYPE_ORDER,
        'status' => InvoiceItem::STATUS_PENDING_SETUP,
        'attempts' => ServiceInvoiceItem::MAX_TASK_ATTEMPTS - 1,
    ]);

    $serviceMock = Mockery::mock(ServiceInvoiceItem::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getOrderId')
        ->atLeast()->once()
        ->andReturn(22);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('persist')->once();
    $em->shouldReceive('flush')->once();
    $repo = Mockery::mock(InvoiceItemRepository::class);
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($repo);
    $orderRepoMock = Mockery::mock(OrderRepository::class);
    $orderRepoMock->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn(null);
    $em->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepoMock);

    $di = container();
    $di['em'] = $em;
    $serviceMock->setDi($di);

    $serviceMock->executeTask($item);

    expect($item->getAttempts())->toBe(ServiceInvoiceItem::MAX_TASK_ATTEMPTS)
        ->and($item->getStatus())->toBe(InvoiceItem::STATUS_FAILED);
});

test('gets failed items via repository', function (): void {
    $failedItem = createEntity(InvoiceItem::class, ['id' => 1, 'status' => InvoiceItem::STATUS_FAILED]);
    $repo = Mockery::mock(InvoiceItemRepository::class);
    $repo->shouldReceive('findFailed')
        ->once()
        ->andReturn([$failedItem]);

    $service = invoiceItemService($repo);

    expect($service->getFailedItems())->toBe([$failedItem]);
});

test('requeues a failed item resetting status and attempts', function (): void {
    $item = createEntity(InvoiceItem::class, [
        'id' => 7,
        'status' => InvoiceItem::STATUS_FAILED,
        'attempts' => ServiceInvoiceItem::MAX_TASK_ATTEMPTS,
    ]);

    $repo = Mockery::mock(InvoiceItemRepository::class);
    $repo->shouldReceive('find')->with(7)->andReturn($item);

    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($repo);
    $em->shouldReceive('persist')->once()->with($item);
    $em->shouldReceive('flush')->once();

    $service = new ServiceInvoiceItem();
    $di = container();
    $di['em'] = $em;
    $service->setDi($di);

    $result = $service->requeueItem(7);

    expect($result)->toBe($item)
        ->and($item->getStatus())->toBe(InvoiceItem::STATUS_PENDING_SETUP)
        ->and($item->getAttempts())->toBe(0);
});

test('requeue throws when item is not found', function (): void {
    $repo = Mockery::mock(InvoiceItemRepository::class);
    $repo->shouldReceive('find')->with(99)->andReturn(null);

    $service = invoiceItemService($repo);

    expect(fn (): InvoiceItem => $service->requeueItem(99))->toThrow(FOSSBilling\Core\Exception\InformationException::class);
});

test('requeue throws when item is not in a failed state', function (): void {
    $item = createEntity(InvoiceItem::class, [
        'id' => 7,
        'status' => InvoiceItem::STATUS_EXECUTED,
        'attempts' => 0,
    ]);

    $repo = Mockery::mock(InvoiceItemRepository::class);
    $repo->shouldReceive('find')->with(7)->andReturn($item);

    $service = invoiceItemService($repo);

    expect(fn (): InvoiceItem => $service->requeueItem(7))->toThrow(FOSSBilling\Core\Exception\InformationException::class);
});

test('legacy zero-priced domain renewal is held for staff review', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 10]);
    $item = createEntity(InvoiceItem::class, ['id' => 11, 'invoice' => $invoice, 'type' => InvoiceItem::TYPE_ORDER, 'task' => InvoiceItem::TASK_RENEW, 'status' => InvoiceItem::STATUS_PENDING_SETUP, 'relId' => '20', 'price' => '0.00']);
    $order = createEntity(Order::class, ['id' => 20, 'productId' => 5, 'status' => Order::STATUS_ACTIVE]);
    $orderRepo = Mockery::mock(OrderRepository::class);
    $orderRepo->shouldReceive('find')->with(20)->andReturn($order);
    $meta = Mockery::mock(Box\Mod\Order\Repository\OrderMetaRepository::class);
    $meta->shouldReceive('getPairsForOrder')->with(20)->andReturn([]);
    $orders = Mockery::mock(OrderService::class);
    $orders->shouldReceive('getOrderMetaRepository')->andReturn($meta);
    $orders->shouldReceive('saveStatusChange')->once();
    $orders->shouldNotReceive('renewOrder');
    $orders->shouldNotReceive('renewInvoiceItem');
    $orders->shouldNotReceive('renewFreeDomainInvoiceItem');
    $product = createEntity(Box\Mod\Product\Entity\Product::class, ['id' => 5, 'type' => Box\Mod\Product\Service::DOMAIN]);
    $products = Mockery::mock(Box\Mod\Product\Service::class);
    $products->shouldReceive('findProductById')->with(5)->andReturn($product);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn(Mockery::mock(Doctrine\DBAL\Connection::class)->shouldIgnoreMissing());
    $em->shouldReceive('refresh')->atLeast()->once()->with($item);
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn(Mockery::mock(InvoiceItemRepository::class));
    $em->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepo);
    $em->shouldReceive('persist')->once()->with($item);
    $em->shouldReceive('flush')->once();
    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (string $name): object => $name === 'Order' ? $orders : $products);
    $service = new ServiceInvoiceItem();
    $service->setDi($di);

    $service->executeTask($item);
    expect($item->getStatus())->toBe(InvoiceItem::STATUS_FAILED);
});

test('a previously attempted free renewal is not sent to the registrar again', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 10]);
    $item = createEntity(InvoiceItem::class, ['id' => 11, 'invoice' => $invoice, 'type' => InvoiceItem::TYPE_ORDER, 'task' => InvoiceItem::TASK_RENEW, 'status' => InvoiceItem::STATUS_PENDING_SETUP, 'relId' => '20', 'price' => '0.00']);
    $order = createEntity(Order::class, ['id' => 20, 'productId' => 5, 'status' => Order::STATUS_ACTIVE]);
    $orderRepo = Mockery::mock(OrderRepository::class);
    $orderRepo->shouldReceive('find')->with(20)->andReturn($order);
    $meta = Mockery::mock(Box\Mod\Order\Repository\OrderMetaRepository::class);
    $meta->shouldReceive('getPairsForOrder')->with(20)->andReturn(['free_domain_renewal_invoice_10' => '1', 'free_domain_renewal_claim_11' => '1']);
    $orders = Mockery::mock(OrderService::class);
    $orders->shouldReceive('getOrderMetaRepository')->andReturn($meta);
    $orders->shouldReceive('saveStatusChange')->once();
    $orders->shouldNotReceive('renewOrder');
    $orders->shouldNotReceive('renewInvoiceItem');
    $orders->shouldReceive('renewFreeDomainInvoiceItem')->once()->andReturnUsing(fn (Order $order, int $id, callable $prepare): bool => $prepare());
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class)->shouldIgnoreMissing();
    $connection->shouldReceive('isTransactionActive')->andReturn(false);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($connection);
    $em->shouldReceive('refresh')->atLeast()->once();
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn(Mockery::mock(InvoiceItemRepository::class));
    $em->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepo);
    $em->shouldReceive('persist')->once()->with($item);
    $em->shouldReceive('flush')->once();
    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (): object => $orders);
    $service = new ServiceInvoiceItem();
    $service->setDi($di);

    $service->executeTask($item);
    expect($item->getStatus())->toBe(InvoiceItem::STATUS_FAILED);
});

test('a free domain renewal records its claim before contacting the registrar', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 10]);
    $item = createEntity(InvoiceItem::class, ['id' => 11, 'invoice' => $invoice, 'type' => InvoiceItem::TYPE_ORDER, 'task' => InvoiceItem::TASK_RENEW, 'status' => InvoiceItem::STATUS_PENDING_SETUP, 'relId' => '20', 'price' => '0.00']);
    $order = createEntity(Order::class, ['id' => 20, 'productId' => 5, 'status' => Order::STATUS_ACTIVE]);
    $orderRepo = Mockery::mock(OrderRepository::class);
    $orderRepo->shouldReceive('find')->with(20)->andReturn($order);
    $meta = Mockery::mock(Box\Mod\Order\Repository\OrderMetaRepository::class);
    $meta->shouldReceive('getPairsForOrder')->with(20)->andReturn(['free_domain_renewal_invoice_10' => '1']);
    $orders = Mockery::mock(OrderService::class);
    $orders->shouldReceive('getOrderMetaRepository')->andReturn($meta);
    $orders->shouldReceive('updateOrderMeta')->once()->globally()->ordered()->with($order, ['free_domain_paid_through' => '1900000000', 'free_domain_renewal_claim_11' => '1'])->andReturn(2);
    $orders->shouldReceive('renewFreeDomainInvoiceItem')->once()->with($order, 11, Mockery::type('callable'))->andReturnUsing(fn (Order $order, int $id, callable $prepare): bool => $prepare());
    $products = Mockery::mock(Box\Mod\Product\Service::class);
    $products->shouldReceive('freeDomainRenewalState')->with(20)->andReturn(['until' => 1900000000, 'pending' => false]);
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class)->shouldIgnoreMissing();
    $connection->shouldReceive('isTransactionActive')->andReturn(false);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($connection);
    $em->shouldReceive('refresh')->atLeast()->once();
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn(Mockery::mock(InvoiceItemRepository::class));
    $em->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepo);
    $em->shouldReceive('persist')->once()->with($item);
    $em->shouldReceive('flush')->once();
    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (string $name): object => $name === 'Order' ? $orders : $products);
    $service = new ServiceInvoiceItem();
    $service->setDi($di);

    $service->executeTask($item);
    expect($item->getStatus())->toBe(InvoiceItem::STATUS_EXECUTED);
});

test('a known zero-priced domain renewal proceeds without a free hosting claim', function (string $reference): void {
    $invoice = createEntity(Invoice::class, ['id' => 10, 'status' => Invoice::STATUS_PAID]);
    $item = createEntity(InvoiceItem::class, ['id' => 11, 'invoice' => $invoice, 'type' => InvoiceItem::TYPE_ORDER, 'task' => InvoiceItem::TASK_RENEW, 'status' => InvoiceItem::STATUS_PENDING_SETUP, 'relId' => $reference, 'price' => '0.00']);
    $order = createEntity(Order::class, ['id' => 20, 'productId' => 5, 'status' => Order::STATUS_ACTIVE]);
    $orderRepo = Mockery::mock(OrderRepository::class);
    $orderRepo->shouldReceive('find')->with(20)->andReturn($order);
    $meta = Mockery::mock(Box\Mod\Order\Repository\OrderMetaRepository::class);
    $meta->shouldReceive('getPairsForOrder')->with(20)->andReturn(['domain_renewal_zero_price_invoice_10' => '1']);
    $orders = Mockery::mock(OrderService::class);
    $orders->shouldReceive('getOrderMetaRepository')->andReturn($meta);
    $orders->shouldReceive('updateOrderMeta')->once()->globally()->ordered()->with($order, ['free_domain_renewal_claim_11' => '1']);
    $orders->shouldReceive('renewFreeDomainInvoiceItem')->once()->with($order, 11, Mockery::type('callable'))->andReturnUsing(fn (Order $order, int $id, callable $prepare): bool => $prepare());
    $product = createEntity(Box\Mod\Product\Entity\Product::class, ['id' => 5, 'type' => Box\Mod\Product\Service::DOMAIN]);
    $products = Mockery::mock(Box\Mod\Product\Service::class);
    $products->shouldReceive('findProductById')->with(5)->andReturn($product);
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class)->shouldIgnoreMissing();
    $connection->shouldReceive('isTransactionActive')->andReturn(false);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($connection);
    $em->shouldReceive('refresh')->atLeast()->once();
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn(Mockery::mock(InvoiceItemRepository::class));
    $em->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepo);
    $em->shouldReceive('persist')->once()->with($item);
    $em->shouldReceive('flush')->once();
    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (string $name): object => $name === 'Order' ? $orders : $products);
    $service = new ServiceInvoiceItem();
    $service->setDi($di);

    $service->executeTask($item);
    expect($item->getStatus())->toBe(InvoiceItem::STATUS_EXECUTED);
})->with(['canonical reference' => '20', 'legacy reference' => '020 ']);

test('a newly quoted zero domain price records its provenance', function (): void {
    $order = createEntity(Order::class, ['id' => 20, 'clientId' => 3, 'quantity' => 1, 'title' => 'Domain']);
    $invoice = createEntity(Invoice::class, ['id' => 10]);
    $client = createEntity(Box\Mod\Client\Entity\Client::class, ['id' => 3]);
    $clientRepo = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
    $clientRepo->shouldReceive('find')->with(3)->andReturn($client);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn(Mockery::mock(InvoiceItemRepository::class));
    $em->shouldReceive('getRepository')->with(Box\Mod\Client\Entity\Client::class)->andReturn($clientRepo);
    $em->shouldReceive('persist')->once()->with(Mockery::type(InvoiceItem::class));
    $em->shouldReceive('flush')->once();
    $orders = Mockery::mock(OrderService::class);
    $orders->shouldReceive('setUnpaidInvoice')->once()->with($order, $invoice);
    $orders->shouldReceive('updateOrderMeta')->once()->with($order, ['domain_renewal_zero_price_invoice_10' => '1']);
    $clients = Mockery::mock(Box\Mod\Client\Service::class);
    $clients->shouldReceive('isClientTaxable')->with($client)->andReturn(false);
    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (string $name): object => $name === 'Order' ? $orders : $clients);
    $service = new ServiceInvoiceItem();
    $service->setDi($di);

    $service->generateFromOrder($invoice, $order, InvoiceItem::TASK_RENEW, 0.0, ['free_domain_renewal' => false], false);
});

test('a reviewed retry consumes its approval before contacting the registrar', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 10]);
    $item = createEntity(InvoiceItem::class, ['id' => 11, 'invoice' => $invoice, 'type' => InvoiceItem::TYPE_ORDER, 'task' => InvoiceItem::TASK_RENEW, 'status' => InvoiceItem::STATUS_PENDING_SETUP, 'relId' => '20', 'price' => '0.00']);
    $order = createEntity(Order::class, ['id' => 20, 'productId' => 5, 'status' => Order::STATUS_ACTIVE]);
    $orderRepo = Mockery::mock(OrderRepository::class);
    $orderRepo->shouldReceive('find')->with(20)->andReturn($order);
    $meta = Mockery::mock(Box\Mod\Order\Repository\OrderMetaRepository::class);
    $meta->shouldReceive('getPairsForOrder')->with(20)->andReturn(['free_domain_renewal_invoice_10' => '1', 'free_domain_renewal_claim_11' => '1', 'free_domain_renewal_retry_11' => '1']);
    $orders = Mockery::mock(OrderService::class);
    $orders->shouldReceive('getOrderMetaRepository')->andReturn($meta);
    $orders->shouldReceive('updateOrderMeta')->once()->globally()->ordered()->with($order, ['free_domain_renewal_retry_11' => '0']);
    $orders->shouldReceive('renewFreeDomainInvoiceItem')->once()->andReturnUsing(function (Order $order, int $id, callable $prepare): bool {
        $prepare();

        throw new RuntimeException('Registrar timeout');
    });
    $orders->shouldReceive('saveStatusChange')->once();
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class)->shouldIgnoreMissing();
    $connection->shouldReceive('isTransactionActive')->andReturn(false);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($connection);
    $em->shouldReceive('refresh')->atLeast()->once();
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn(Mockery::mock(InvoiceItemRepository::class));
    $em->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepo);
    $em->shouldReceive('persist')->once()->with($item);
    $em->shouldReceive('flush')->once();
    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (): object => $orders);
    $service = new ServiceInvoiceItem();
    $service->setDi($di);

    $service->executeTask($item);
    expect($item->getAttempts())->toBe(1);
});

test('staff can approve one retry of a held legacy renewal', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 10, 'status' => Invoice::STATUS_PAID]);
    $item = createEntity(InvoiceItem::class, ['id' => 11, 'invoice' => $invoice, 'type' => InvoiceItem::TYPE_ORDER, 'task' => InvoiceItem::TASK_RENEW, 'status' => InvoiceItem::STATUS_FAILED, 'relId' => '20', 'price' => '0.00']);
    $order = createEntity(Order::class, ['id' => 20, 'productId' => 5]);
    $product = createEntity(Box\Mod\Product\Entity\Product::class, ['id' => 5, 'type' => Box\Mod\Product\Service::DOMAIN]);
    $itemRepo = Mockery::mock(InvoiceItemRepository::class);
    $itemRepo->shouldReceive('find')->with(11)->andReturn($item);
    $orderRepo = Mockery::mock(OrderRepository::class);
    $orderRepo->shouldReceive('find')->with(20)->andReturn($order);
    $products = Mockery::mock(Box\Mod\Product\Service::class);
    $products->shouldReceive('findProductById')->with(5)->andReturn($product);
    $orders = Mockery::mock(OrderService::class);
    $orders->shouldReceive('updateOrderMeta')->once()->with($order, ['free_domain_renewal_invoice_10' => '1', 'free_domain_renewal_retry_11' => '1', 'domain_renewal_reviewed_zero_11' => '1']);
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class)->shouldIgnoreMissing();
    $connection->shouldReceive('isTransactionActive')->andReturn(false);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn($itemRepo);
    $em->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepo);
    $em->shouldReceive('getConnection')->andReturn($connection);
    $em->shouldReceive('refresh')->atLeast()->once();
    $em->shouldReceive('wrapInTransaction')->once()->andReturnUsing(fn (Closure $callback) => $callback());
    $em->shouldReceive('persist')->once()->with($item);
    $em->shouldReceive('flush')->once();
    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (string $name): object => $name === 'Order' ? $orders : $products);
    $service = new ServiceInvoiceItem();
    $service->setDi($di);

    $service->reviewDomainRenewal(11, 'retry_zero');
    expect($item->getStatus())->toBe(InvoiceItem::STATUS_PENDING_SETUP)->and($item->getAttempts())->toBe(0);
});

test('free domain renewal decides from the observed hosting work and term', function (bool $hostingPending, ?int $committedTerm, string $expectedStatus, int $expectedAttempts): void {
    $invoice = createEntity(Invoice::class, ['id' => 10]);
    $item = createEntity(InvoiceItem::class, ['id' => 11, 'invoice' => $invoice, 'type' => InvoiceItem::TYPE_ORDER, 'task' => InvoiceItem::TASK_RENEW, 'status' => InvoiceItem::STATUS_PENDING_SETUP, 'relId' => '20', 'price' => '0.00']);
    $order = createEntity(Order::class, ['id' => 20, 'productId' => 5, 'status' => Order::STATUS_ACTIVE]);
    $orderRepo = Mockery::mock(OrderRepository::class);
    $orderRepo->shouldReceive('find')->with(20)->andReturn($order);
    $meta = Mockery::mock(Box\Mod\Order\Repository\OrderMetaRepository::class);
    $meta->shouldReceive('getPairsForOrder')->with(20)->andReturn(['free_domain_renewal_invoice_10' => '1']);
    $orders = Mockery::mock(OrderService::class);
    $orders->shouldReceive('getOrderMetaRepository')->andReturn($meta);
    $orders->shouldNotReceive('renewOrder');
    $orders->shouldNotReceive('renewInvoiceItem');
    $orders->shouldReceive('renewFreeDomainInvoiceItem')->once()->andReturnUsing(fn (Order $order, int $id, callable $prepare): bool => $prepare());
    $orders->shouldReceive('updateOrderMeta')->times($committedTerm === null ? 0 : 1)
        ->with($order, ['free_domain_paid_through' => (string) $committedTerm, 'free_domain_renewal_claim_11' => '1']);
    $orders->shouldReceive('saveStatusChange')->times($expectedAttempts);
    $products = Mockery::mock(Box\Mod\Product\Service::class);
    $products->shouldReceive('freeDomainRenewalState')->once()->with(20)->andReturn(['until' => $committedTerm, 'pending' => $hostingPending]);
    $products->shouldReceive('isFreeDomainRenewalOffered')->with(20)->andReturnTrue();
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class)->shouldIgnoreMissing();
    $connection->shouldReceive('isTransactionActive')->andReturn(false);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($connection);
    $em->shouldReceive('refresh')->atLeast()->once();
    $em->shouldReceive('persist')->times($hostingPending ? 0 : 1)->with($item);
    $em->shouldReceive('flush')->times($hostingPending ? 0 : 1);
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn(Mockery::mock(InvoiceItemRepository::class));
    $em->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepo);
    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (string $name): object => $name === 'Order' ? $orders : $products);
    $service = new ServiceInvoiceItem();
    $service->setDi($di);

    $service->executeTask($item);
    expect($item->getAttempts())->toBe($expectedAttempts)->and($item->getStatus())->toBe($expectedStatus);
})->with([
    'hosting still pending' => [true, null, InvoiceItem::STATUS_PENDING_SETUP, 0],
    'hosting committed but still insufficient' => [false, null, InvoiceItem::STATUS_FAILED, 1],
    'hosting committed sufficient expiry' => [false, 1900000000, InvoiceItem::STATUS_EXECUTED, 0],
]);

test('a stale worker does not retry a failed renewal after acquiring the lock', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 10]);
    $item = createEntity(InvoiceItem::class, ['id' => 11, 'invoice' => $invoice, 'type' => InvoiceItem::TYPE_ORDER, 'task' => InvoiceItem::TASK_RENEW, 'status' => InvoiceItem::STATUS_FAILED, 'relId' => '20', 'price' => '0.00']);
    $order = createEntity(Order::class, ['id' => 20, 'productId' => 5, 'status' => Order::STATUS_ACTIVE]);
    $orderRepo = Mockery::mock(OrderRepository::class);
    $orderRepo->shouldReceive('find')->with(20)->andReturn($order);
    $meta = Mockery::mock(Box\Mod\Order\Repository\OrderMetaRepository::class);
    $meta->shouldReceive('getPairsForOrder')->with(20)->andReturn(['free_domain_renewal_invoice_10' => '1', 'free_domain_renewal_claim_11' => '1']);
    $orders = Mockery::mock(OrderService::class);
    $orders->shouldReceive('getOrderMetaRepository')->andReturn($meta);
    $orders->shouldNotReceive('renewOrder');
    $orders->shouldNotReceive('renewInvoiceItem');
    $orders->shouldNotReceive('renewFreeDomainInvoiceItem');
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class)->shouldIgnoreMissing();
    $connection->shouldReceive('isTransactionActive')->andReturn(false);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($connection);
    $em->shouldReceive('refresh')->atLeast()->once();
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn(Mockery::mock(InvoiceItemRepository::class));
    $em->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepo);
    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (): object => $orders);
    $service = new ServiceInvoiceItem();
    $service->setDi($di);

    expect($service->executeTask($item))->toBeFalse()->and($item->getStatus())->toBe(InvoiceItem::STATUS_FAILED);
});

test('a zero TLD renewal is not retried automatically after an interrupted registrar call', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 10]);
    $item = createEntity(InvoiceItem::class, ['id' => 11, 'invoice' => $invoice, 'type' => InvoiceItem::TYPE_ORDER, 'task' => InvoiceItem::TASK_RENEW, 'status' => InvoiceItem::STATUS_PENDING_SETUP, 'relId' => '20', 'price' => '0.00']);
    $order = createEntity(Order::class, ['id' => 20, 'productId' => 5, 'status' => Order::STATUS_ACTIVE]);
    $orderRepo = Mockery::mock(OrderRepository::class);
    $orderRepo->shouldReceive('find')->with(20)->andReturn($order);
    $values = ['domain_renewal_zero_price_invoice_10' => '1'];
    $meta = Mockery::mock(Box\Mod\Order\Repository\OrderMetaRepository::class);
    $meta->shouldReceive('getPairsForOrder')->with(20)->andReturnUsing(function () use (&$values): array { return $values; });
    $orders = Mockery::mock(OrderService::class);
    $orders->shouldReceive('getOrderMetaRepository')->andReturn($meta);
    $orders->shouldReceive('updateOrderMeta')->once()->with($order, ['free_domain_renewal_claim_11' => '1'])->andReturnUsing(function ($order, array $new) use (&$values): int {
        $values = array_merge($values, $new);

        return 2;
    });
    $providerCalls = 0;
    $orders->shouldReceive('renewFreeDomainInvoiceItem')->twice()->andReturnUsing(function (Order $order, int $id, callable $prepare) use (&$providerCalls): bool {
        $prepare();
        ++$providerCalls;

        throw new RuntimeException('Connection interrupted');
    });
    $orders->shouldReceive('saveStatusChange')->twice();
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class)->shouldIgnoreMissing();
    $connection->shouldReceive('isTransactionActive')->andReturn(false);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($connection);
    $em->shouldReceive('refresh')->atLeast()->once();
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn(Mockery::mock(InvoiceItemRepository::class));
    $em->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepo);
    $em->shouldReceive('persist')->twice()->with($item);
    $em->shouldReceive('flush')->twice();
    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (): object => $orders);
    $service = new ServiceInvoiceItem();
    $service->setDi($di);

    $service->executeTask($item);
    $service->executeTask($item);
    expect($item->getStatus())->toBe(InvoiceItem::STATUS_FAILED)->and($values['free_domain_renewal_claim_11'])->toBe('1')->and($providerCalls)->toBe(1);
});

test('a renewal is held for staff when the hosting offer ends', function (): void {
    $invoice = createEntity(Invoice::class, ['id' => 10]);
    $item = createEntity(InvoiceItem::class, ['id' => 11, 'invoice' => $invoice, 'type' => InvoiceItem::TYPE_ORDER, 'task' => InvoiceItem::TASK_RENEW, 'status' => InvoiceItem::STATUS_PENDING_SETUP, 'relId' => '20', 'price' => '0.00']);
    $order = createEntity(Order::class, ['id' => 20, 'productId' => 5, 'status' => Order::STATUS_ACTIVE]);
    $orderRepo = Mockery::mock(OrderRepository::class);
    $orderRepo->shouldReceive('find')->with(20)->andReturn($order);
    $meta = Mockery::mock(Box\Mod\Order\Repository\OrderMetaRepository::class);
    $meta->shouldReceive('getPairsForOrder')->with(20)->andReturn(['free_domain_renewal_invoice_10' => '1']);
    $orders = Mockery::mock(OrderService::class);
    $orders->shouldReceive('getOrderMetaRepository')->andReturn($meta);
    $orders->shouldNotReceive('renewOrder');
    $orders->shouldNotReceive('renewInvoiceItem');
    $orders->shouldReceive('renewFreeDomainInvoiceItem')->once()->andReturnUsing(fn (Order $order, int $id, callable $prepare): bool => $prepare());
    $orders->shouldReceive('saveStatusChange')->once();
    $orders->shouldNotReceive('updateOrderMeta');
    $products = Mockery::mock(Box\Mod\Product\Service::class);
    $products->shouldReceive('freeDomainRenewalState')->with(20)->andReturn(['until' => null, 'pending' => false]);
    $products->shouldReceive('isFreeDomainRenewalOffered')->with(20)->andReturnFalse();
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class)->shouldIgnoreMissing();
    $connection->shouldReceive('isTransactionActive')->andReturn(false);
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($connection);
    $em->shouldReceive('refresh')->atLeast()->once();
    $em->shouldReceive('persist')->once()->with($item);
    $em->shouldReceive('flush')->once();
    $em->shouldReceive('getRepository')->with(InvoiceItem::class)->andReturn(Mockery::mock(InvoiceItemRepository::class));
    $em->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepo);
    $di = container();
    $di['em'] = $em;
    $di['mod_service'] = $di->protect(fn (string $name): object => $name === 'Order' ? $orders : $products);
    $service = new ServiceInvoiceItem();
    $service->setDi($di);

    $service->executeTask($item);
    expect($item->getStatus())->toBe(InvoiceItem::STATUS_FAILED);
});
