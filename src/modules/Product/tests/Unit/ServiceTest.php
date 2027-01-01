<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use Box\Mod\Client\Entity\Client;
use Box\Mod\Client\Entity\ClientGroup;
use Box\Mod\Client\Entity\ClientGroupMembership;
use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Order\Entity\Order;
use Box\Mod\Order\Repository\OrderRepository;
use Box\Mod\Product\Entity\Product;
use Box\Mod\Product\Entity\ProductCategory;
use Box\Mod\Product\Entity\ProductPayment;
use Box\Mod\Product\Entity\ProductPaymentPeriod;
use Box\Mod\Product\Entity\Promo;
use Box\Mod\Product\Entity\PromoRedemption;
use Box\Mod\Product\Repository\ProductCategoryRepository;
use Box\Mod\Product\Repository\ProductPaymentRepository;
use Box\Mod\Product\Repository\ProductRepository;
use Box\Mod\Product\Repository\PromoRedemptionRepository;
use Box\Mod\Product\Repository\PromoRepository;
use Box\Mod\Product\Service;
use Box\Mod\Servicedomain\Entity\Tld;
use Box\Mod\Servicedomain\Repository\TldRepository;
use Doctrine\Common\Collections\ArrayCollection;

use function Tests\Helpers\container;
use function Tests\Helpers\createEntity;
use function Tests\Helpers\moduleService;

function productTestCreateProductEntity(int $id): Product
{
    $product = new Product();
    $reflection = new ReflectionProperty($product, 'id');
    $reflection->setValue($product, $id);

    return $product;
}

function productTestCreatePromoEntity(int $id): Promo
{
    $promo = new Promo();
    $reflection = new ReflectionProperty($promo, 'id');
    $reflection->setValue($promo, $id);

    return $promo;
}

function productTestClientWithGroups(int ...$groupIds): Client
{
    $memberships = [];
    foreach ($groupIds as $groupId) {
        $memberships[] = createEntity(ClientGroupMembership::class, [
            'clientGroup' => createEntity(ClientGroup::class, ['id' => $groupId]),
        ]);
    }

    return createEntity(Client::class, [
        'groupMemberships' => new ArrayCollection($memberships),
    ]);
}

function productTestCreateProductCategoryEntity(int $id): ProductCategory
{
    $category = new ProductCategory();
    $reflection = new ReflectionProperty($category, 'id');
    $reflection->setValue($category, $id);

    return $category;
}

function productTestCreateProductPaymentEntity(int $id): ProductPayment
{
    $productPayment = new ProductPayment();
    $reflection = new ReflectionProperty($productPayment, 'id');
    $reflection->setValue($productPayment, $id);

    return $productPayment;
}

function productTestAddPeriod(ProductPayment $productPayment, string $code, float $price, float $setup, bool $enabled = true): ProductPayment
{
    $period = new ProductPaymentPeriod();
    $period->setCode($code)->setPrice($price)->setSetupPrice($setup)->setEnabled($enabled);
    $productPayment->addPeriod($period);

    return $productPayment;
}

function productTestCreateTldModel(array $properties = []): Tld
{
    return createEntity(Tld::class, $properties);
}

function productTestCreateInvoiceModel(int $id): Invoice
{
    $invoice = createEntity(Invoice::class);

    $invoice->id = $id;

    return $invoice;
}

function productTestCreateEntityManagerWithRepositories(
    ?ProductRepository $productRepo = null,
    ?ProductPaymentRepository $paymentRepo = null,
    ?Product $persistedProduct = null,
    ?ProductPayment $persistedPayment = null,
    ?ProductCategoryRepository $categoryRepo = null,
    ?ProductCategory $persistedCategory = null,
): object {
    return new class($productRepo, $paymentRepo, $persistedProduct, $persistedPayment, $categoryRepo, $persistedCategory) {
        public int $flushCalls = 0;

        public function __construct(
            private readonly ?ProductRepository $productRepo,
            private readonly ?ProductPaymentRepository $paymentRepo,
            private readonly ?Product $persistedProduct,
            private readonly ?ProductPayment $persistedPayment,
            private readonly ?ProductCategoryRepository $categoryRepo,
            private readonly ?ProductCategory $persistedCategory,
        ) {
        }

        public function getRepository(string $class): object
        {
            return match ($class) {
                Product::class => $this->productRepo ?? throw new RuntimeException('Product repository not configured'),
                ProductPayment::class => $this->paymentRepo ?? throw new RuntimeException('ProductPayment repository not configured'),
                ProductCategory::class => $this->categoryRepo ?? throw new RuntimeException('ProductCategory repository not configured'),
                default => throw new RuntimeException('Unexpected repository ' . $class),
            };
        }

        public function persist(object $entity): void
        {
            if ($entity instanceof Product && $this->persistedProduct instanceof Product) {
                $reflection = new ReflectionProperty($entity, 'id');
                $reflection->setValue($entity, $this->persistedProduct->getId());
            }

            if ($entity instanceof ProductPayment && $this->persistedPayment instanceof ProductPayment) {
                $reflection = new ReflectionProperty($entity, 'id');
                $reflection->setValue($entity, $this->persistedPayment->getId());
            }

            if ($entity instanceof ProductCategory && $this->persistedCategory instanceof ProductCategory) {
                $reflection = new ReflectionProperty($entity, 'id');
                $reflection->setValue($entity, $this->persistedCategory->getId());
            }
        }

        public function remove(object $entity): void
        {
        }

        public function flush(): void
        {
            ++$this->flushCalls;
        }

        public function refresh(object $entity): void
        {
            // Stock is decremented with a direct UPDATE, so nothing to re-read in the stub.
        }

        public function wrapInTransaction(callable $callback): mixed
        {
            return $callback();
        }
    };
}

function productTestCreateProductPaymentEntityManager(ProductPaymentRepository $paymentRepo): object
{
    return new class($paymentRepo) {
        public int $flushCalls = 0;

        public function __construct(private readonly ProductPaymentRepository $paymentRepo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->paymentRepo;
        }

        public function persist(object $entity): void
        {
        }

        public function flush(): void
        {
            ++$this->flushCalls;
        }
    };
}

function productTestCreateEntityManagerReturning(object $repository): object
{
    return new readonly class($repository) {
        public function __construct(private object $repository)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->repository;
        }
    };
}

function productTestCreateDomainTldServiceMock(Tld $tld): Mockery\MockInterface
{
    $tldService = Mockery::mock(Box\Mod\Servicedomain\ServiceTld::class);
    $tldService->shouldReceive('findOneByTld')->atLeast()->once()->with('.com')->andReturn($tld);

    return $tldService;
}

test('get pairs', function (): void {
    $service = new Service();
    $data = [
        'type' => 'domain',
        'products_only' => true,
        'active_only' => true,
    ];

    $execArray = [
        [
            'id' => 1,
            'title' => 'title4test',
        ],
    ];

    $expectArray = [
        '1' => 'title4test',
    ];

    $productRepo = Mockery::mock(ProductRepository::class);
    $productRepo->shouldReceive('getPairs')->once()->with($data)->andReturn($expectArray);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepo);

    $service->setDi($di);

    $result = $service->getPairs($data);
    expect($result)->toBeArray();
    expect($result)->toEqual($expectArray);
});

test('to api array', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getStartingFromPrice')->atLeast()->once();
    $serviceMock->shouldReceive('getUpgradablePairs')->atLeast()->once();
    $productPaymentArray = [
        'type' => 'free',
        ProductPayment::FREE => ['price' => 0, 'setup' => 0],
        ProductPayment::ONCE => ['price' => 1, 'setup' => 10],
        ProductPayment::RECURRENT => [],
    ];
    $serviceMock->shouldReceive('toProductPaymentApiArray')->atLeast()->once()->andReturn($productPaymentArray);

    $modelProductCategory = productTestCreateProductCategoryEntity(1)->setTitle('Category');
    $modelProductPayment = new ProductPayment();

    $model = productTestCreateProductEntity(1)
        ->setProductCategory($modelProductCategory)
        ->setProductPayment($modelProductPayment)
        ->setConfig([]);

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $serviceMock);

    $serviceMock->setDi($di);

    $result = $serviceMock->toApiArray($model, true, createEntity(Box\Mod\Staff\Entity\Admin::class));
    expect($result)->toBeArray();
});

test('get types', function (): void {
    $service = new Service();
    $modArray = [
        'servicecustomtest',
    ];

    $expectedArray = [
        'custom' => 'Custom',
        'license' => 'License',
        'downloadable' => 'Downloadable',
        'hosting' => 'Hosting',
        'domain' => 'Domain',
    ];

    $expectedArray['customtest'] = 'Customtest';

    $extensionServiceMock = Mockery::mock(Box\Mod\Extension\Service::class);
    $extensionServiceMock->shouldReceive('getInstalledMods')->atLeast()->once()->andReturn($modArray);

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $extensionServiceMock);

    $service->setDi($di);
    $result = $service->getTypes();
    expect($result)->toBeArray();
    expect($result)->toEqual($expectedArray);
});

test('get main domain product', function (): void {
    $service = new Service();
    $model = productTestCreateProductEntity(1);
    $model->setType(Service::DOMAIN);

    $productRepository = Mockery::mock(ProductRepository::class);
    $productRepository->shouldReceive('findMainDomainProduct')->once()->andReturn($model);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepository);

    $service->setDi($di);

    $result = $service->getMainDomainProduct();
    expect($result)->toBeInstanceOf(Product::class);
});

test('get cart product title uses product service specific title', function (): void {
    $service = new Service();
    $productService = new class {
        public function getCartProductTitle(Product $product, array $config): string
        {
            return $product->getTitle() . ' ' . ($config['suffix'] ?? '');
        }
    };

    $product = productTestCreateProductEntity(1)->setType(Service::CUSTOM)->setTitle('Example');

    $di = container();
    $di['mod_service'] = $di->protect(fn (string $serviceName): object => match ($serviceName) {
        'servicecustom' => $productService,
        default => throw new RuntimeException('Unexpected service request ' . $serviceName),
    });

    $service->setDi($di);
    expect($service->getCartProductTitle($product, ['suffix' => 'Title']))->toBe('Example Title');
});

test('get cart product title falls back to product title', function (): void {
    $service = new Service();
    $productService = new stdClass();
    $product = productTestCreateProductEntity(1)->setType(Service::CUSTOM)->setTitle('Example');

    $di = container();
    $di['mod_service'] = $di->protect(fn (string $serviceName): object => match ($serviceName) {
        'servicecustom' => $productService,
        default => throw new RuntimeException('Unexpected service request ' . $serviceName),
    });

    $service->setDi($di);
    expect($service->getCartProductTitle($product, []))->toBe('Example');
});

test('get related product discount returns zero for non domain products', function (): void {
    $service = new Service();
    $product = productTestCreateProductEntity(1)->setType(Service::CUSTOM);

    $service->setDi(container());
    expect($service->getRelatedProductDiscount($product, [['id' => 1]], ['period' => '1Y']))->toBe(0.0);
});

test('get selected addons for cart returns prepared addon items', function (): void {
    $parentProduct = productTestCreateProductEntity(10);
    $addon = productTestCreateProductEntity(20)->setStatus('enabled')->setType(Service::CUSTOM)->setIsAddon(true);

    $validator = Mockery::mock(FOSSBilling\Core\Validation\Validator::class);
    $validator->shouldNotReceive('checkRequiredParamsForArray');

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getAddonById')->once()->with(20)->andReturn($addon);
    $serviceMock->shouldReceive('isRecurrentProductPricing')->once()->with($addon)->andReturn(false);

    $di = container();
    $di['validator'] = $validator;
    $serviceMock->setDi($di);

    $result = $serviceMock->getSelectedAddonsForCart($parentProduct, [
        20 => ['selected' => true],
    ]);

    expect($result)->toHaveCount(1);
    expect($result[0]['product'])->toBe($addon);
    expect($result[0]['config']['parent_id'])->toBe(10);
});

test('get selected addons for cart keeps quantity when addon allows it', function (): void {
    $parentProduct = productTestCreateProductEntity(10);
    $addon = productTestCreateProductEntity(20)->setStatus('enabled')->setType(Service::CUSTOM)->setIsAddon(true)->setAllowQuantitySelect(true);

    $validator = Mockery::mock(FOSSBilling\Core\Validation\Validator::class);
    $validator->shouldNotReceive('checkRequiredParamsForArray');

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getAddonById')->once()->with(20)->andReturn($addon);
    $serviceMock->shouldReceive('isRecurrentProductPricing')->once()->with($addon)->andReturn(false);

    $di = container();
    $di['validator'] = $validator;
    $serviceMock->setDi($di);

    $result = $serviceMock->getSelectedAddonsForCart($parentProduct, [
        20 => ['selected' => true, 'quantity' => 3],
    ]);

    expect($result)->toHaveCount(1);
    expect($result[0]['config']['quantity'])->toBe(3);
    expect($result[0]['config']['parent_id'])->toBe(10);
});

test('get selected addons for cart coerces quantity to one when addon disallows it', function (): void {
    $parentProduct = productTestCreateProductEntity(10);
    $addon = productTestCreateProductEntity(20)->setStatus('enabled')->setType(Service::CUSTOM)->setIsAddon(true)->setAllowQuantitySelect(false);

    $validator = Mockery::mock(FOSSBilling\Core\Validation\Validator::class);
    $validator->shouldNotReceive('checkRequiredParamsForArray');

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getAddonById')->once()->with(20)->andReturn($addon);
    $serviceMock->shouldReceive('isRecurrentProductPricing')->once()->with($addon)->andReturn(false);

    $di = container();
    $di['validator'] = $validator;
    $serviceMock->setDi($di);

    $result = $serviceMock->getSelectedAddonsForCart($parentProduct, [
        20 => ['selected' => true, 'quantity' => 5],
    ]);

    expect($result)->toHaveCount(1);
    expect($result[0]['config']['quantity'])->toBe(1);
});

test('validate selected addons rejects quantity for addons without quantity selection', function (): void {
    $parentProduct = productTestCreateProductEntity(10)->setAddons([20]);
    $addon = productTestCreateProductEntity(20)->setStatus('enabled')->setIsAddon(true)->setAllowQuantitySelect(false);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getAddonById')->once()->with(20)->andReturn($addon);

    expect(fn () => $serviceMock->validateSelectedAddonsForProduct($parentProduct, [
        20 => ['selected' => true, 'quantity' => 3],
    ]))->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'invalid for the associated product');
});

test('validate selected addons allows quantity for addons with quantity selection', function (): void {
    $parentProduct = productTestCreateProductEntity(10)->setAddons([20]);
    $addon = productTestCreateProductEntity(20)->setStatus('enabled')->setIsAddon(true)->setAllowQuantitySelect(true);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getAddonById')->once()->with(20)->andReturn($addon);

    expect(fn () => $serviceMock->validateSelectedAddonsForProduct($parentProduct, [
        20 => ['selected' => true, 'quantity' => 3],
    ]))->not->toThrow(Throwable::class);
});

test('reduce stock decrements atomically rather than writing back a read value', function (): void {
    $service = new Service();
    $product = productTestCreateProductEntity(1)
        ->setStockControl(true)
        ->setQuantityInStock(5);

    $productRepo = Mockery::mock(ProductRepository::class);
    $productRepo->shouldReceive('decrementStockIfAvailable')
        ->once()
        ->with(1, 2, Mockery::type(DateTimeInterface::class))
        ->andReturnUsing(function () use ($product): int {
            // Stand in for the UPDATE ... WHERE quantity_in_stock >= ? applying to the row.
            $product->setQuantityInStock(3);

            return 1;
        });

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepo);
    $service->setDi($di);

    $result = $service->reduceStock($product, 2);

    expect($result)->toBeTrue();
    expect($product->getQuantityInStock())->toBe(3);
});

test('reduce stock ignores non-positive quantities rather than inflating stock', function (): void {
    $service = new Service();
    $product = productTestCreateProductEntity(1)
        ->setStockControl(true)
        ->setQuantityInStock(5);

    $productRepo = Mockery::mock(ProductRepository::class);
    // Subtracting a negative would increase stock, so the decrement must not be reached.
    $productRepo->shouldNotReceive('decrementStockIfAvailable');

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepo);
    $service->setDi($di);

    expect($service->reduceStock($product, -5))->toBeTrue();
    expect($service->reduceStock($product, 0))->toBeTrue();
    expect($product->getQuantityInStock())->toBe(5);
});

test('reduce stock throws when the atomic decrement finds insufficient stock', function (): void {
    $service = new Service();
    $product = productTestCreateProductEntity(1)
        ->setStockControl(true)
        ->setQuantityInStock(1);

    $productRepo = Mockery::mock(ProductRepository::class);
    // Zero rows updated: another order took the remaining stock first.
    $productRepo->shouldReceive('decrementStockIfAvailable')
        ->once()
        ->with(1, 2, Mockery::type(DateTimeInterface::class))
        ->andReturn(0);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepo);
    $service->setDi($di);

    expect(fn (): bool => $service->reduceStock($product, 2))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class);
});

test('is stock available uses doctrine product state', function (): void {
    $service = new Service();
    $product = productTestCreateProductEntity(1)
        ->setStockControl(true)
        ->setQuantityInStock(1);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories();
    $service->setDi($di);

    expect($service->isStockAvailable($product, 2))->toBeFalse();
});

test('reserveStockForOrder reserves stock atomically and records the reservation', function (): void {
    $service = new Service();
    $product = productTestCreateProductEntity(1)
        ->setStockControl(true)
        ->setQuantityInStock(5);

    $order = createEntity(Order::class, [
        'id' => 99,
        'product_id' => 1,
        'quantity' => 2,
    ]);

    $productRepo = Mockery::mock(ProductRepository::class);
    $productRepo->shouldReceive('find')->once()->with(1)->andReturn($product);
    $productRepo->shouldReceive('decrementStockIfAvailable')
        ->once()
        ->with(1, 2, Mockery::type(DateTimeInterface::class))
        ->andReturn(1);

    $orderServiceMock = Mockery::mock(Box\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('updateOrderMeta')
        ->once()
        ->with($order, [Box\Mod\Order\Service::META_STOCK_RESERVED_QTY => '2']);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepo);
    $di['mod_service'] = $di->protect(fn (string $module): Mockery\MockInterface => match ($module) {
        'Order' => $orderServiceMock,
        default => throw new RuntimeException("Unexpected module service {$module}"),
    });
    $service->setDi($di);

    $service->reserveStockForOrder($order);
});

test('reserveStockForOrder does not touch stock or write reservation meta for a non stock-controlled product', function (): void {
    $service = new Service();
    $product = productTestCreateProductEntity(1)->setStockControl(false);

    $order = createEntity(Order::class, [
        'id' => 99,
        'product_id' => 1,
        'quantity' => 2,
    ]);

    $productRepo = Mockery::mock(ProductRepository::class);
    $productRepo->shouldReceive('find')->once()->with(1)->andReturn($product);
    $productRepo->shouldNotReceive('decrementStockIfAvailable');

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepo);
    $di['mod_service'] = $di->protect(fn (): never => throw new RuntimeException('mod_service should not be called'));
    $service->setDi($di);

    $service->reserveStockForOrder($order);
});

test('reserveStockForOrder is a no-op for an order without a product', function (): void {
    $service = new Service();
    $order = createEntity(Order::class, ['id' => 99]);

    // Neither 'em' nor 'mod_service' is registered: if the code tried to touch either one it
    // would hit Pimple's "identifier is not defined" error rather than return quietly.
    $service->setDi(container());

    expect(fn () => $service->reserveStockForOrder($order))->not->toThrow(Throwable::class);
});

test('releaseReservedStockForOrder restores stock and clears the reservation', function (): void {
    $service = new Service();
    $product = productTestCreateProductEntity(1)->setStockControl(true)->setQuantityInStock(0);

    $order = createEntity(Order::class, [
        'id' => 99,
        'product_id' => 1,
    ]);

    $meta = createEntity(Box\Mod\Order\Entity\OrderMeta::class, [
        'client_order_id' => 99,
        'name' => Box\Mod\Order\Service::META_STOCK_RESERVED_QTY,
        'value' => '3',
    ]);

    $metaRepo = Mockery::mock(Box\Mod\Order\Repository\OrderMetaRepository::class);
    $metaRepo->shouldReceive('findOneByOrderIdAndName')
        ->once()
        ->with(99, Box\Mod\Order\Service::META_STOCK_RESERVED_QTY)
        ->andReturn($meta);
    $metaRepo->shouldReceive('deleteByOrderIdAndName')
        ->once()
        ->with(99, Box\Mod\Order\Service::META_STOCK_RESERVED_QTY)
        ->andReturn(1);

    $orderServiceMock = Mockery::mock(Box\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getOrderMetaRepository')->once()->andReturn($metaRepo);

    $productRepo = Mockery::mock(ProductRepository::class);
    $productRepo->shouldReceive('incrementStock')
        ->once()
        ->with(1, 3, Mockery::type(DateTimeInterface::class))
        ->andReturn(1);
    $productRepo->shouldReceive('find')->once()->with(1)->andReturn($product);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepo);
    $di['mod_service'] = $di->protect(fn (string $module): Mockery\MockInterface => match ($module) {
        'Order' => $orderServiceMock,
        default => throw new RuntimeException("Unexpected module service {$module}"),
    });
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();
    $service->setDi($di);

    $service->releaseReservedStockForOrder($order, 'order_canceled');
});

test('releaseReservedStockForOrder is idempotent once the reservation is already released', function (): void {
    $service = new Service();

    $order = createEntity(Order::class, [
        'id' => 99,
        'product_id' => 1,
    ]);

    $metaRepo = Mockery::mock(Box\Mod\Order\Repository\OrderMetaRepository::class);
    $metaRepo->shouldReceive('findOneByOrderIdAndName')
        ->once()
        ->with(99, Box\Mod\Order\Service::META_STOCK_RESERVED_QTY)
        ->andReturn(null);
    $metaRepo->shouldNotReceive('deleteByOrderIdAndName');

    $orderServiceMock = Mockery::mock(Box\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getOrderMetaRepository')->once()->andReturn($metaRepo);

    $productRepo = Mockery::mock(ProductRepository::class);
    $productRepo->shouldNotReceive('incrementStock');

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepo);
    $di['mod_service'] = $di->protect(fn (string $module): Mockery\MockInterface => match ($module) {
        'Order' => $orderServiceMock,
        default => throw new RuntimeException("Unexpected module service {$module}"),
    });
    $service->setDi($di);

    $service->releaseReservedStockForOrder($order, 'order_canceled');
});

test('releaseReservedStockForOrder does not double-restock when a concurrent release already claimed it', function (): void {
    // The delete's affected-row count is the atomicity gate: a concurrent release could have
    // read the same meta row and deleted it first, in which case this call must not restock.
    $service = new Service();

    $order = createEntity(Order::class, [
        'id' => 99,
        'product_id' => 1,
    ]);

    $meta = createEntity(Box\Mod\Order\Entity\OrderMeta::class, [
        'client_order_id' => 99,
        'name' => Box\Mod\Order\Service::META_STOCK_RESERVED_QTY,
        'value' => '3',
    ]);

    $metaRepo = Mockery::mock(Box\Mod\Order\Repository\OrderMetaRepository::class);
    $metaRepo->shouldReceive('findOneByOrderIdAndName')->once()->andReturn($meta);
    $metaRepo->shouldReceive('deleteByOrderIdAndName')->once()->andReturn(0);

    $orderServiceMock = Mockery::mock(Box\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getOrderMetaRepository')->once()->andReturn($metaRepo);

    $productRepo = Mockery::mock(ProductRepository::class);
    $productRepo->shouldNotReceive('incrementStock');

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepo);
    $di['mod_service'] = $di->protect(fn (string $module): Mockery\MockInterface => match ($module) {
        'Order' => $orderServiceMock,
        default => throw new RuntimeException("Unexpected module service {$module}"),
    });
    $service->setDi($di);

    $service->releaseReservedStockForOrder($order, 'order_canceled');
});

test('releaseReservedStockForInvoice releases every order still linked to the invoice', function (): void {
    $invoice = productTestCreateInvoiceModel(55);

    $firstOrder = createEntity(Order::class, ['id' => 1]);
    $secondOrder = createEntity(Order::class, ['id' => 2]);

    $orderRepo = Mockery::mock(OrderRepository::class);
    $orderRepo->shouldReceive('findByUnpaidInvoiceId')->once()->with(55)->andReturn([$firstOrder, $secondOrder]);

    $orderServiceMock = Mockery::mock(Box\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('getOrderRepository')->once()->andReturn($orderRepo);

    $di = container();
    $di['mod_service'] = $di->protect(fn (string $module): Mockery\MockInterface => match ($module) {
        'Order' => $orderServiceMock,
        default => throw new RuntimeException("Unexpected module service {$module}"),
    });

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('releaseReservedStockForOrder')->once()->with($firstOrder, 'invoice_canceled');
    $serviceMock->shouldReceive('releaseReservedStockForOrder')->once()->with($secondOrder, 'invoice_canceled');
    $serviceMock->setDi($di);

    $serviceMock->releaseReservedStockForInvoice($invoice, 'invoice_canceled');
});

test('get product pricing array uses product payment implementation', function (): void {
    $service = new Service();
    $productPayment = productTestCreateProductPaymentEntity(15)
        ->setType(ProductPayment::ONCE)
        ->setOncePrice(20.0)
        ->setOnceSetupPrice(5.0);

    $product = productTestCreateProductEntity(1)
        ->setType(Service::CUSTOM)
        ->setProductPayment($productPayment);

    $service->setDi(container());

    $pricing = $service->getProductPricingArray($product);

    expect($pricing['type'])->toBe(ProductPayment::ONCE);
    expect($pricing[ProductPayment::ONCE]['price'])->toBe(20.0);
    expect($pricing[ProductPayment::ONCE]['setup'])->toBe(5.0);
});

test('get product unit returns configured unit for non domain products', function (): void {
    $service = new Service();
    $product = productTestCreateProductEntity(1)
        ->setType(Service::CUSTOM)
        ->setUnit('license');

    $service->setDi(container());

    expect($service->getProductUnit($product))->toBe('license');
});

test('get product order line config uses product payment pricing for recurring products', function (): void {
    $service = new Service();
    $productPayment = productTestCreateProductPaymentEntity(15)
        ->setType(ProductPayment::RECURRENT);
    productTestAddPeriod($productPayment, '1Y', 20.0, 5.0, true);

    $product = productTestCreateProductEntity(9)
        ->setType(Service::CUSTOM)
        ->setProductPayment($productPayment);

    $service->setDi(container());

    $line = $service->getProductOrderLineConfig($product, ['period' => '1Y', 'quantity' => 2]);

    expect($line)->toBe(['price' => 20.0, 'quantity' => 2, 'setup_price' => 5.0]);
});

test('get product renewal line config uses generic pricing implementation', function (): void {
    $service = new Service();
    $productPayment = productTestCreateProductPaymentEntity(15)
        ->setType(ProductPayment::RECURRENT);
    productTestAddPeriod($productPayment, '1Y', 20.0, 5.0, true);

    $product = productTestCreateProductEntity(9)
        ->setType(Service::CUSTOM)
        ->setProductPayment($productPayment);

    $service->setDi(container());

    $line = $service->getProductRenewalLineConfig($product, ['period' => '1Y', 'quantity' => 2]);

    expect($line)->toBe(['price' => 20.0, 'quantity' => 2, 'setup_price' => 5.0]);
});

test('get product order line config only honors an explicitly trusted staff price override', function (): void {
    $service = new Service();
    $productPayment = productTestCreateProductPaymentEntity(15)
        ->setType(ProductPayment::RECURRENT);
    productTestAddPeriod($productPayment, '1Y', 20.0, 5.0, true);

    $product = productTestCreateProductEntity(9)
        ->setType(Service::CUSTOM)
        ->setProductPayment($productPayment);

    $service->setDi(container());

    $config = ['period' => '1Y', 'quantity' => 2, Service::PRICE_OVERRIDE_KEY => 7.5];

    expect($service->getProductOrderLineConfig($product, $config))
        ->toBe(['price' => 20.0, 'quantity' => 2, 'setup_price' => 5.0]);
    expect($service->getProductOrderLineConfig($product, $config, true))
        ->toBe(['price' => 7.5, 'quantity' => 2, 'setup_price' => 5.0]);
});

test('get product order line config ignores invalid price overrides', function (): void {
    $service = new Service();
    $productPayment = productTestCreateProductPaymentEntity(15)
        ->setType(ProductPayment::RECURRENT);
    productTestAddPeriod($productPayment, '1Y', 20.0, 5.0, true);

    $product = productTestCreateProductEntity(9)
        ->setType(Service::CUSTOM)
        ->setProductPayment($productPayment);

    $service->setDi(container());

    foreach (['free', -3.0, null] as $override) {
        $line = $service->getProductOrderLineConfig($product, ['period' => '1Y', Service::PRICE_OVERRIDE_KEY => $override], true);

        expect($line['price'])->toBe(20.0);
    }
});

test('get related product discount uses domain pricing implementation', function (): void {
    $service = new Service();
    $tld = productTestCreateTldModel([
        'tld' => '.com',
        'price_registration' => 13,
        'price_renew' => 20,
        'price_transfer' => 15,
    ]);

    $tldService = productTestCreateDomainTldServiceMock($tld);

    $offerProduct = productTestCreateProductEntity(2)
        ->setType(Service::HOSTING)
        ->setConfig(['free_domain' => true, 'free_domain_periods' => ['2Y'], 'free_tlds' => []]);

    $productRepo = Mockery::mock(ProductRepository::class);
    $productRepo->shouldReceive('find')->with(2)->andReturn($offerProduct);

    $di = container();
    $di['period'] = $di->protect(fn (string $period): FOSSBilling\Core\Period => new FOSSBilling\Core\Period($period));
    $di['em'] = productTestCreateEntityManagerReturning($productRepo);
    $di['mod_service'] = $di->protect(function (string $serviceName, ?string $sub = null) use ($tldService) {
        if ($serviceName === 'servicedomain' && $sub === 'Tld') {
            return $tldService;
        }

        throw new RuntimeException('Unexpected service request');
    });
    $service->setDi($di);

    $product = productTestCreateProductEntity(1)->setType(Service::DOMAIN);

    $discount = $service->getRelatedProductDiscount($product, [[
        'product_id' => 2,
        'config' => [
            'action' => 'register',
            'domain' => [
                'action' => 'register',
                'register_sld' => 'example',
                'register_tld' => '.com',
            ],
            'period' => '2Y',
        ],
    ]], [
        'action' => 'register',
        'register_sld' => 'example',
        'register_tld' => '.com',
        'period' => '2Y',
    ]);

    expect($discount)->toBe(33.0);
});

test('get related product discount ignores injected cart-item free domain keys', function (): void {
    $service = new Service();
    $tld = productTestCreateTldModel([
        'tld' => '.com',
        'price_registration' => 13,
        'price_renew' => 20,
        'price_transfer' => 15,
    ]);

    // Hosting product offers no free domain; cart item smuggles the offer.
    $offerProduct = productTestCreateProductEntity(2)
        ->setType(Service::HOSTING)
        ->setConfig([]);

    $productRepo = Mockery::mock(ProductRepository::class);
    $productRepo->shouldReceive('find')->with(2)->andReturn($offerProduct);

    $tldService = Mockery::mock(Box\Mod\Servicedomain\ServiceTld::class);
    $tldService->shouldReceive('findOneByTld')->with('.com')->andReturn($tld)->byDefault();

    $di = container();
    $di['period'] = $di->protect(fn (string $period): FOSSBilling\Core\Period => new FOSSBilling\Core\Period($period));
    $di['em'] = productTestCreateEntityManagerReturning($productRepo);
    $di['mod_service'] = $di->protect(function (string $serviceName, ?string $sub = null) use ($tldService) {
        if ($serviceName === 'servicedomain' && $sub === 'Tld') {
            return $tldService;
        }

        throw new RuntimeException('Unexpected service request');
    });
    $service->setDi($di);

    $product = productTestCreateProductEntity(1)->setType(Service::DOMAIN);

    $discount = $service->getRelatedProductDiscount($product, [[
        'product_id' => 2,
        'config' => [
            'action' => 'register',
            'domain' => [
                'action' => 'register',
                'register_sld' => 'example',
                'register_tld' => '.com',
            ],
            'free_domain' => true,
            'free_domain_periods' => ['2Y'],
            'free_tlds' => [],
            'period' => '2Y',
        ],
    ]], [
        'action' => 'register',
        'register_sld' => 'example',
        'register_tld' => '.com',
        'period' => '2Y',
    ]);

    expect($discount)->toBe(0.0);
});

test('get related product discount denies self-discount from a domain row', function (): void {
    $service = new Service();
    $tld = productTestCreateTldModel([
        'tld' => '.com',
        'price_registration' => 13,
        'price_renew' => 20,
        'price_transfer' => 15,
    ]);

    $tldService = Mockery::mock(Box\Mod\Servicedomain\ServiceTld::class);
    $tldService->shouldReceive('findOneByTld')->with('.com')->andReturn($tld)->byDefault();

    $domainProduct = productTestCreateProductEntity(1)->setType(Service::DOMAIN);

    $productRepo = Mockery::mock(ProductRepository::class);
    $productRepo->shouldReceive('find')->with(1)->andReturn($domainProduct);

    $di = container();
    $di['period'] = $di->protect(fn (string $period): FOSSBilling\Core\Period => new FOSSBilling\Core\Period($period));
    $di['em'] = productTestCreateEntityManagerReturning($productRepo);
    $di['mod_service'] = $di->protect(function (string $serviceName, ?string $sub = null) use ($tldService) {
        if ($serviceName === 'servicedomain' && $sub === 'Tld') {
            return $tldService;
        }

        throw new RuntimeException('Unexpected service request');
    });
    $service->setDi($di);

    $discount = $service->getRelatedProductDiscount($domainProduct, [[
        'product_id' => 1,
        'config' => [
            'free_domain' => true,
            'free_domain_periods' => ['1Y'],
            'free_tlds' => [],
            'period' => '1Y',
            'tld' => '.com',
            'domain' => [
                'action' => 'register',
                'register_sld' => 'example',
                'register_tld' => '.com',
            ],
            'action' => 'register',
            'register_sld' => 'example',
            'register_tld' => '.com',
        ],
    ]], [
        'action' => 'register',
        'register_sld' => 'example',
        'register_tld' => '.com',
        'period' => '1Y',
    ]);

    expect($discount)->toBe(0.0);
});

test('get domain pricing array uses the tld repository', function (): void {
    $service = new Service();
    $pricing = [
        '.com' => ['tld' => '.com', 'price_registration' => '10.00'],
    ];

    $tldRepo = Mockery::mock(TldRepository::class);
    $tldRepo->shouldReceive('getActivePricing')->once()->andReturn($pricing);

    $di = container();
    $di['em'] = productTestCreateEntityManagerReturning($tldRepo);
    $service->setDi($di);

    expect($service->getDomainPricingArray())->toBe($pricing);
});

test('get product pricing array uses domain pricing implementation', function (): void {
    $service = new Service();
    $pricing = ['.com' => ['price_registration' => '10.00']];

    $tldRepo = Mockery::mock(TldRepository::class);
    $tldRepo->shouldReceive('getActivePricing')->once()->andReturn($pricing);

    $product = productTestCreateProductEntity(1)->setType(Service::DOMAIN);

    $di = container();
    $di['em'] = productTestCreateEntityManagerReturning($tldRepo);
    $service->setDi($di);

    expect($service->getProductPricingArray($product))->toBe($pricing);
});

test('get product unit uses domain unit', function (): void {
    $service = new Service();
    $product = productTestCreateProductEntity(1)->setType(Service::DOMAIN);

    $service->setDi(container());

    expect($service->getProductUnit($product))->toBe('year');
});

test('get product order line config uses domain pricing implementation', function (): void {
    $service = new Service();
    $tld = productTestCreateTldModel([
        'tld' => '.com',
        'price_registration' => 13,
        'price_renew' => 20,
        'price_transfer' => 15,
    ]);

    $tldService = productTestCreateDomainTldServiceMock($tld);

    $di = container();
    $di['period'] = $di->protect(fn (string $period): FOSSBilling\Core\Period => new FOSSBilling\Core\Period($period));
    $di['mod_service'] = $di->protect(function (string $serviceName, ?string $sub = null) use ($tldService) {
        if ($serviceName === 'servicedomain' && $sub === 'Tld') {
            return $tldService;
        }

        throw new RuntimeException('Unexpected service request');
    });
    $service->setDi($di);

    $product = productTestCreateProductEntity(1)->setType(Service::DOMAIN);

    $line = $service->getProductOrderLineConfig($product, [
        'action' => 'register',
        'register_tld' => '.com',
        'register_years' => 2,
        'period' => '2Y',
    ]);

    expect($line)->toBe(['price' => 33.0, 'quantity' => 1, 'setup_price' => 0.0]);
});

test('get product renewal line config uses domain pricing implementation', function (): void {
    $service = new Service();
    $tld = productTestCreateTldModel([
        'tld' => '.com',
        'price_registration' => 13,
        'price_renew' => 20,
        'price_transfer' => 15,
    ]);

    $tldService = productTestCreateDomainTldServiceMock($tld);

    $di = container();
    $di['period'] = $di->protect(fn (string $period): FOSSBilling\Core\Period => new FOSSBilling\Core\Period($period));
    $di['mod_service'] = $di->protect(function (string $serviceName, ?string $sub = null) use ($tldService) {
        if ($serviceName === 'servicedomain' && $sub === 'Tld') {
            return $tldService;
        }

        throw new RuntimeException('Unexpected service request');
    });
    $service->setDi($di);

    $product = productTestCreateProductEntity(1)->setType(Service::DOMAIN);

    $line = $service->getProductRenewalLineConfig($product, [
        'action' => 'register',
        'register_tld' => '.com',
        'register_years' => 2,
        'period' => '2Y',
    ]);

    expect($line)->toBe(['price' => 20.0, 'quantity' => 2]);
});

test('get orders for product returns orders via the order repository', function (): void {
    $service = new Service();
    $order = new Order();

    $orderRepo = Mockery::mock(OrderRepository::class);
    $orderRepo->shouldReceive('findByProductId')->once()->with(7)->andReturn([$order]);

    $di = container();
    $di['em'] = productTestCreateEntityManagerReturning($orderRepo);
    $service->setDi($di);

    $product = productTestCreateProductEntity(7);

    expect($service->getOrdersForProduct($product))->toBe([$order]);
});

test('get payment types', function (): void {
    $service = new Service();
    $expected = [
        'free' => 'Free',
        'once' => 'One time',
        'recurrent' => 'Recurrent',
    ];

    $result = $service->getPaymentTypes();
    expect($result)->toBeArray();
    expect($result)->toEqual($expected);
});

test('create product', function (): void {
    $service = new Service();

    $newProductId = 1;

    $productRepo = Mockery::mock(ProductRepository::class);
    $productRepo->shouldReceive('getMaxPriority')->once()->andReturn(0);
    $productRepo->shouldReceive('findOneBy')->once()->with(['slug' => 'title'])->andReturn(null);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepo, null, productTestCreateProductEntity($newProductId), productTestCreateProductPaymentEntity(1));
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();

    $service->setDi($di);
    $result = $service->createProduct('title', 'domain');
    expect($result)->toBeInt();
    expect($result)->toEqual($newProductId);
});

test('product slug collisions reserve room for the suffix', function (): void {
    $baseSlug = str_repeat('a', 255);

    $productRepo = Mockery::mock(ProductRepository::class);
    $productRepo->shouldReceive('findOneBy')
        ->once()
        ->with(['slug' => $baseSlug])
        ->andReturn(productTestCreateProductEntity(1));
    $productRepo->shouldReceive('findOneBy')
        ->once()
        ->with(Mockery::type('array'))
        ->andReturn(null);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepo);
    $service = new Service();
    $service->setDi($di);

    $slug = (new ReflectionMethod($service, 'generateUniqueProductSlug'))->invoke($service, str_repeat('a', 300));

    expect($slug)->toMatch('/^a+-\d{1,4}$/')
        ->and(strlen($slug))->toBe(255)
        ->and($slug)->not->toContain('--');
});

test('update product missing pricing type', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();

    $typesArr = [
        'free' => 'Free',
        'once' => 'One time',
        'recurrent' => 'Recurrent',
    ];
    $serviceMock->shouldReceive('getPaymentTypes')->atLeast()->once()->andReturn($typesArr);

    $data = [
        'pricing' => [],
    ];

    $modelProduct = productTestCreateProductEntity(1);

    expect(fn () => $serviceMock->updateProduct($modelProduct, $data))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class, 'Pricing type is required');
});

test('update product', function (): void {
    $productPayment = productTestCreateProductPaymentEntity(1);
    $modelProduct = productTestCreateProductEntity(1)->setProductPayment($productPayment);

    $serviceMock = Mockery::mock(Service::class)->makePartial();

    $typesArr = [
        'free' => 'Free',
        'once' => 'One time',
        'recurrent' => 'Recurrent',
    ];
    $serviceMock->shouldReceive('getPaymentTypes')->atLeast()->once()->andReturn($typesArr);

    $data = [
        'pricing' => [
            'type' => ProductPayment::RECURRENT,
            ProductPayment::RECURRENT => [
                '1W' => [
                    'setup' => '',
                    'price' => '',
                    'enabled' => true,
                ],
            ],
        ],
        'config' => [],
        'product_category_id' => 1,
        'form_id' => 10,
        'icon_url' => 'http://www.google.com',
        'status' => false,
        'hidden' => 0,
        'slug' => 'product/0',
        'setup' => 'test',
        'upgrades' => [],
        'addons' => [],
        'title' => 'new Title',
        'stock_control' => false,
        'allow_quantity_select' => false,
        'quantity_in_stock' => 0,
        'suspension_grace_days' => 5,
        'description' => 'Product description',
        'plugin' => 'plug in',
    ];

    $modelProductCategory = productTestCreateProductCategoryEntity(1);
    $categoryRepo = Mockery::mock(ProductCategoryRepository::class);
    $categoryRepo->shouldReceive('findById')->once()->with(1)->andReturn($modelProductCategory);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories(null, null, null, null, $categoryRepo);
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();

    $serviceMock->setDi($di);

    $result = $serviceMock->updateProduct($modelProduct, $data);
    expect($result)->toBeTrue()
        ->and($modelProduct->getSuspensionGraceDays())->toBe(5);
});

test('update product rejects invalid suspension grace days', function (mixed $invalidGraceDays): void {
    $service = new Service();
    $product = productTestCreateProductEntity(1);

    expect(fn (): bool => $service->updateProduct($product, ['suspension_grace_days' => $invalidGraceDays]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Suspension grace days must be a non-negative integer.');
})->with([-1, '-1', '1.5', '01', PHP_INT_MAX . '0']);

test('update priority', function (): void {
    $service = new Service();
    $data = [
        'priority' => [
            1 => 10,
            5 => 1,
        ],
    ];

    $productA = productTestCreateProductEntity(1);
    $productB = productTestCreateProductEntity(5);

    $productRepo = Mockery::mock(ProductRepository::class);
    $productRepo->shouldReceive('find')->twice()->andReturnUsing(fn ($id): Product => match ($id) {
        1 => $productA,
        5 => $productB,
    });

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepo);
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();

    $service->setDi($di);

    $result = $service->updatePriority($data);
    expect($result)->toBeTrue();
});

test('update config', function (): void {
    $service = new Service();
    $modelProduct = productTestCreateProductEntity(1)->setConfig(['settings' => 5, 'max' => '10']);

    $data = [
        'config' => [
            'settings' => 3,
            'max' => '',
        ],
        'new_config_name' => 'newParam',
        'new_config_value' => 'newValue',
    ];

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories();
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();

    $service->setDi($di);

    $result = $service->updateConfig($modelProduct, $data);
    expect($result)->toBeTrue();
});

test('get addons', function (): void {
    $service = new Service();
    $expected = [
        1 => 'testTitle',
    ];

    $productRepo = Mockery::mock(ProductRepository::class);
    $productRepo->shouldReceive('getAddonPairs')->once()->andReturn($expected);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepo);
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();

    $service->setDi($di);

    $result = $service->getAddons();
    expect($result)->toBeArray();
    expect($result)->toEqual($expected);
});

test('create addon', function (): void {
    $service = new Service();
    $newProductId = 1;

    $productRepo = Mockery::mock(ProductRepository::class);
    $productRepo->shouldReceive('findOneBy')->once()->with(['slug' => 'title'])->andReturn(null);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepo, null, productTestCreateProductEntity($newProductId), productTestCreateProductPaymentEntity(1));
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();

    $service->setDi($di);

    $result = $service->createAddon('title');
    expect($result)->toBeInt();
    expect($result)->toEqual($newProductId);
});

test('delete product active order exception', function (): void {
    $service = new Service();
    $model = productTestCreateProductEntity(1);

    $orderServiceMock = Mockery::mock(Box\Mod\Order\Service::class);
    $orderServiceMock->shouldReceive('productHasOrders')->atLeast()->once()->andReturn(true);

    $di = container();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $orderServiceMock);

    $service->setDi($di);

    expect(fn (): bool => $service->deleteProduct($model))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class, 'Cannot remove product which has active orders.');
});

test('get product category pairs', function (): void {
    $service = new Service();
    $expectArray = [
        '1' => 'title4test',
    ];

    $categoryRepo = Mockery::mock(ProductCategoryRepository::class);
    $categoryRepo->shouldReceive('getPairs')->once()->andReturn($expectArray);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories(null, null, null, null, $categoryRepo);

    $service->setDi($di);
    $result = $service->getProductCategoryPairs();
    expect($result)->toBeArray();
    expect($result)->toEqual($expectArray);
});

test('get enabled visible product category pairs', function (): void {
    $service = new Service();
    $expectArray = [
        '1' => 'title4test',
    ];

    $categoryRepo = Mockery::mock(ProductCategoryRepository::class);
    $categoryRepo->shouldReceive('getEnabledVisiblePairs')->once()->andReturn($expectArray);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories(null, null, null, null, $categoryRepo);

    $service->setDi($di);
    $result = $service->getEnabledVisibleProductCategoryPairs();
    expect($result)->toEqual($expectArray);
});

test('update category', function (): void {
    $service = new Service();
    $model = productTestCreateProductCategoryEntity(1);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories();
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();

    $service->setDi($di);

    $result = $service->updateCategory($model, 'title', 'description', 'http://urltoimg.com/img.jpg');
    expect($result)->toBeBool();
    expect($result)->toBeTrue();
});

test('create category', function (): void {
    $service = new Service();
    $newCategoryId = 1;

    $categoryRepo = Mockery::mock(ProductCategoryRepository::class);
    $categoryRepo->shouldReceive('getMaxPriority')->once()->andReturn(0);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories(null, null, null, null, $categoryRepo, productTestCreateProductCategoryEntity($newCategoryId));
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();

    $service->setDi($di);

    $result = $service->createCategory('title');

    expect($result)->toBeInt();
    expect($result)->toEqual($newCategoryId);
});

test('create category with explicit priority', function (): void {
    $service = new Service();
    $newCategoryId = 2;

    $categoryRepo = Mockery::mock(ProductCategoryRepository::class);
    $categoryRepo->shouldReceive('getMaxPriority')->never();

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories(null, null, null, null, $categoryRepo, productTestCreateProductCategoryEntity($newCategoryId));
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();

    $service->setDi($di);

    $result = $service->createCategory('title', null, null, 30);

    expect($result)->toEqual($newCategoryId);
});

test('update category priority', function (): void {
    $service = new Service();
    $model = productTestCreateProductCategoryEntity(1);

    $categoryRepo = Mockery::mock(ProductCategoryRepository::class);
    $categoryRepo->shouldReceive('find')->once()->with(1)->andReturn($model);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories(null, null, null, null, $categoryRepo);
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();

    $service->setDi($di);

    $result = $service->updateCategoryPriority(['priority' => [1 => 20]]);

    expect($result)->toBeTrue();
    expect($model->getPriority())->toEqual(20);
});

test('update category preserves omitted fields on a priority-only update', function (): void {
    $service = new Service();
    $model = productTestCreateProductCategoryEntity(1)
        ->setTitle('Original')
        ->setDescription('Original description')
        ->setIconUrl('http://urltoimg.com/original.jpg');

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories();
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();

    $service->setDi($di);

    $result = $service->updateCategory($model, null, null, null, 30);

    expect($result)->toBeTrue();
    expect($model->getTitle())->toBe('Original')
        ->and($model->getDescription())->toBe('Original description')
        ->and($model->getIconUrl())->toBe('http://urltoimg.com/original.jpg')
        ->and($model->getPriority())->toEqual(30);
});

test('update category priority rejects non-integer values without changing anything', function (mixed $badValue): void {
    $service = new Service();
    $model = productTestCreateProductCategoryEntity(1);
    $model->setPriority(10);

    $categoryRepo = Mockery::mock(ProductCategoryRepository::class);
    $categoryRepo->shouldReceive('find')->never();

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories(null, null, null, null, $categoryRepo);
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();

    $service->setDi($di);

    expect(fn (): bool => $service->updateCategoryPriority(['priority' => [1 => 20, 2 => $badValue]]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Priority must be an integer.');
    expect($model->getPriority())->toEqual(10);
})->with([
    'non-numeric string' => ['high'],
    'boolean' => [true],
    'float' => [1.0],
    'empty string' => [''],
]);

test('admin category list returns lean rows without loading products', function (): void {
    $service = new Service();
    $category = productTestCreateProductCategoryEntity(1)
        ->setTitle('Category')
        ->setPriority(10);

    $query = Mockery::mock(Doctrine\ORM\Query::class);
    $query->shouldReceive('getResult')->once()->andReturn([$category]);

    $qb = Mockery::mock(Doctrine\ORM\QueryBuilder::class);
    $qb->shouldReceive('getQuery')->once()->andReturn($query);

    $categoryRepo = Mockery::mock(ProductCategoryRepository::class);
    $categoryRepo->shouldReceive('getAdminSearchQueryBuilder')->once()->with([])->andReturn($qb);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories(null, null, null, null, $categoryRepo);

    $service->setDi($di);

    expect($service->getAdminCategoryList([]))->toEqual([
        ['id' => 1, 'title' => 'Category', 'priority' => 10],
    ]);
});

test('remove product category category has products exception', function (): void {
    $service = new Service();
    $modelProductCategory = productTestCreateProductCategoryEntity(1);
    $productRepository = Mockery::mock(ProductRepository::class);
    $productRepository->shouldReceive('hasProductsInCategory')->once()->with((int) $modelProductCategory->getId())->andReturn(true);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepository);

    $service->setDi($di);

    expect(fn (): bool => $service->removeProductCategory($modelProductCategory))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class, 'Cannot remove product category with products');
});

test('remove product category', function (): void {
    $service = new Service();
    $modelProductCategory = productTestCreateProductCategoryEntity(1);
    $productRepository = Mockery::mock(ProductRepository::class);
    $productRepository->shouldReceive('hasProductsInCategory')->once()->with((int) $modelProductCategory->getId())->andReturn(false);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepository);
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();

    $service->setDi($di);

    $result = $service->removeProductCategory($modelProductCategory);
    expect($result)->toBeBool();
    expect($result)->toBeTrue();
});

test('create promo', function (): void {
    $service = new Service();

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldReceive('findOneBy')->once()->with(['code' => 'code'])->andReturn(null);

    $emMock = new readonly class($promoRepo) {
        public function __construct(private object $promoRepo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->promoRepo;
        }

        public function persist(object $entity): void
        {
            $reflection = new ReflectionProperty($entity, 'id');
            $reflection->setValue($entity, 1);
        }

        public function flush(): void
        {
        }
    };

    $di = container();
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();
    $di['em'] = $emMock;

    $service->setDi($di);
    $result = $service->createPromo('code', 'percentage', 50, [], [], [], [], []);
    expect($result)->toBeInt();
    expect($result)->toEqual(1);
});

test('duplicate promo', function (): void {
    $service = new Service();

    $promoEntity = productTestCreatePromoEntity(1)
        ->setCode('PROMO')
        ->setDescription('desc')
        ->setType('percentage')
        ->setValue(50)
        ->setActive(true)
        ->setFreeSetup(true)
        ->setOncePerClient(true)
        ->setRecurring(true)
        ->setUsed(5)
        ->setMaxUses(10)
        ->setProducts([1])
        ->setPeriods(['1M'])
        ->setClientGroups([2])
        ->setRequiresProducts([5])
        ->setStartAt(new DateTimeImmutable('2012-01-01'))
        ->setEndAt(new DateTimeImmutable('2012-01-02'));

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldReceive('findOneBy')->once()->with(['code' => 'PROMO-COPY'])->andReturn(null);

    $emMock = new class($promoRepo) {
        public ?Promo $captured = null;

        public function __construct(private readonly object $promoRepo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->promoRepo;
        }

        public function persist(object $entity): void
        {
            $reflection = new ReflectionProperty($entity, 'id');
            $reflection->setValue($entity, 2);
            $this->captured = $entity;
        }

        public function flush(): void
        {
        }
    };

    $di = container();
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();
    $di['em'] = $emMock;

    $service->setDi($di);
    $result = $service->duplicatePromo($promoEntity);

    expect($result)->toBeInt();
    expect($result)->toEqual(2);
    expect($emMock->captured)->not->toBeNull();
    expect($emMock->captured->getCode())->toBe('PROMO-COPY');
    expect($emMock->captured->getDescription())->toBe('desc');
    expect($emMock->captured->isActive())->toBeFalse();
    expect($emMock->captured->getUsed())->toBe(0);
    expect($emMock->captured->getMaxUses())->toBe(10);
    expect($emMock->captured->isFreeSetup())->toBeTrue();
    expect($emMock->captured->isOncePerClient())->toBeTrue();
    expect($emMock->captured->isRecurring())->toBeTrue();
    expect($emMock->captured->getProducts())->toBe([1]);
    expect($emMock->captured->getPeriods())->toBe(['1M']);
    expect($emMock->captured->getClientGroups())->toBe([2]);
    expect($emMock->captured->getRequiresProducts())->toBe([5]);
});

test('createPromoRedemption snapshots free setup as false for price-only redemptions', function (): void {
    $service = new Service();

    $promoEntity = productTestCreatePromoEntity(1)->setFreeSetup(true)->setRequiresProducts([5]);
    $client = createEntity(Client::class, ['id' => 7]);
    $order = createEntity(Order::class, ['id' => 5, 'client_id' => 7]);

    $emMock = new class {
        public ?PromoRedemption $captured = null;

        public function persist(object $entity): void
        {
            $reflection = new ReflectionProperty($entity, 'id');
            $reflection->setValue($entity, 11);
            $this->captured = $entity;
        }

        public function flush(): void
        {
        }
    };

    $di = container();
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();
    $di['em'] = $emMock;

    $service->setDi($di);
    $result = $service->createPromoRedemption($promoEntity, $client, $order, null, PromoRedemption::PHASE_CHECKOUT, 10.0, 'USD');

    expect($result)->toBe(11)
        ->and($emMock->captured)->not->toBeNull()
        ->and($emMock->captured->getFreeSetup())->toBeFalse()
        ->and($emMock->captured->getRequiredProductIds())->toBe([5]);
});

test('duplicate promo generates alternate code when copy code already exists', function (): void {
    $service = new Service();

    $promoEntity = productTestCreatePromoEntity(1)->setCode('PROMO');
    $existingCopy = productTestCreatePromoEntity(2)->setCode('PROMO-COPY');

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldReceive('findOneBy')->once()->with(['code' => 'PROMO-COPY'])->andReturn($existingCopy);
    $promoRepo->shouldReceive('findOneBy')->once()->with(['code' => 'PROMO-COPY-2'])->andReturn(null);

    $emMock = new class($promoRepo) {
        public ?Promo $captured = null;

        public function __construct(private readonly object $promoRepo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->promoRepo;
        }

        public function persist(object $entity): void
        {
            $reflection = new ReflectionProperty($entity, 'id');
            $reflection->setValue($entity, 3);
            $this->captured = $entity;
        }

        public function flush(): void
        {
        }
    };

    $di = container();
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();
    $di['em'] = $emMock;

    $service->setDi($di);
    $result = $service->duplicatePromo($promoEntity);

    expect($result)->toEqual(3);
    expect($emMock->captured->getCode())->toBe('PROMO-COPY-2');
});

test('to promo api array', function (): void {
    $service = new Service();
    $model = productTestCreatePromoEntity(1)
        ->setProducts([])
        ->setPeriods([]);

    $repoMock = Mockery::mock(PromoRedemptionRepository::class);
    $repoMock->shouldReceive('countByPromoId')->once()->with(1)->andReturn(0);

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldReceive('countLinkedOrdersByPromoId')->once()->with(1)->andReturn(0);

    $emMock = new readonly class($promoRepo, $repoMock) {
        public function __construct(private object $promoRepo, private object $redemptionRepo)
        {
        }

        public function getRepository(string $class): object
        {
            return $class === Promo::class ? $this->promoRepo : $this->redemptionRepo;
        }
    };

    $di = container();
    $di['em'] = $emMock;

    $service->setDi($di);

    $result = $service->toPromoApiArray($model);
    expect($result)->toBeArray();
});

test('to promo api array resolves group-restricted client groups', function (): void {
    $service = new Service();
    $model = productTestCreatePromoEntity(1)
        ->setProducts([])
        ->setPeriods([])
        ->setClientGroups([1]);

    $connection = new class {
        public function fetchAllAssociative(string $sql, array $params = []): array
        {
            // Portable across drivers: the table name is validated, never quoted.
            expect($sql)->toBe('SELECT id, title FROM client_group WHERE id in (?)')
                ->and($params)->toBe([1]);

            return [['id' => 1, 'title' => 'VIP']];
        }
    };

    $repoMock = Mockery::mock(PromoRedemptionRepository::class);
    $repoMock->shouldReceive('countByPromoId')->once()->with(1)->andReturn(0);

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldReceive('countLinkedOrdersByPromoId')->once()->with(1)->andReturn(0);

    $emMock = new readonly class($promoRepo, $repoMock, $connection) {
        public function __construct(private object $promoRepo, private object $redemptionRepo, private object $connection)
        {
        }

        public function getRepository(string $class): object
        {
            return $class === Promo::class ? $this->promoRepo : $this->redemptionRepo;
        }

        public function getConnection(): object
        {
            return $this->connection;
        }
    };

    $di = container();
    $di['em'] = $emMock;

    $service->setDi($di);

    // Regression test: resolving cgroups must use the service container rather
    // than an uninitialized helper, or group-restricted promos fatal here.
    $result = $service->toPromoApiArray($model);
    expect($result['cgroups'])->toBe([1 => 'VIP'])
        ->and($result['client_groups'])->toBe([1]);
});

test('to promo api array includes usage stats for deep requests', function (): void {
    $service = new Service();
    $model = productTestCreatePromoEntity(1)
        ->setUsed(5)
        ->setMaxUses(10)
        ->setProducts([])
        ->setPeriods([]);

    $repoMock = Mockery::mock(PromoRedemptionRepository::class);
    $repoMock->shouldReceive('getUsageStatsByPromoId')->once()->with(1)->andReturn([
        'recorded_applications' => 7,
        'checkout_applications' => 5,
        'renewal_applications' => 2,
        'active_checkout_applications' => 4,
        'reserved_applications' => 1,
        'committed_applications' => 5,
        'released_applications' => 1,
        'distinct_clients' => 3,
        'orders_using_promo' => 4,
    ]);

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldNotReceive('countLinkedOrdersByPromoId');

    $emMock = new readonly class($promoRepo, $repoMock) {
        public function __construct(private object $promoRepo, private object $redemptionRepo)
        {
        }

        public function getRepository(string $class): object
        {
            return $class === Promo::class ? $this->promoRepo : $this->redemptionRepo;
        }
    };

    $di = container();
    $di['em'] = $emMock;

    $service->setDi($di);

    $result = $service->toPromoApiArray($model, true);
    expect($result['redemption_count'])->toBe(7);
    expect($result['usage_stats']['operational_use_count'])->toBe(5);
    expect($result['usage_stats']['max_uses'])->toBe(10);
    expect($result['usage_stats']['remaining_operational_uses'])->toBe(5);
    expect($result['usage_stats']['checkout_applications'])->toBe(5);
    expect($result['usage_stats']['renewal_applications'])->toBe(2);
    expect($result['usage_stats']['active_checkout_applications'])->toBe(4);
    expect($result['usage_stats']['reserved_applications'])->toBe(1);
    expect($result['usage_stats']['committed_applications'])->toBe(5);
    expect($result['usage_stats']['released_applications'])->toBe(1);
    expect($result['usage_stats']['distinct_clients'])->toBe(3);
    expect($result['usage_stats']['orders_using_promo'])->toBe(4);
});

test('client has active promo application', function (): void {
    $service = new Service();
    $promo = productTestCreatePromoEntity(5);

    $client = createEntity(Client::class, ['id' => 9]);

    $repoMock = Mockery::mock(PromoRedemptionRepository::class);
    $repoMock->shouldReceive('clientHasActiveCheckoutApplication')->once()->with(5, 9)->andReturn(true);

    $emMock = new class($repoMock) {
        public function __construct(private $repo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->repo;
        }
    };

    $di = container();
    $di['em'] = $emMock;

    $service->setDi($di);

    expect($service->clientHasActivePromoApplication($client, $promo))->toBeTrue();
});

test('client has active promo application for update skips the lock when promo is not once per client', function (): void {
    $service = new Service();
    $promo = productTestCreatePromoEntity(5)->setOncePerClient(false);

    $client = createEntity(Client::class, ['id' => 9]);

    $repoMock = Mockery::mock(PromoRedemptionRepository::class);
    $repoMock->shouldNotReceive('clientHasActiveCheckoutApplicationForUpdate');

    $emMock = new class($repoMock) {
        public function __construct(private $repo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->repo;
        }
    };

    $di = container();
    $di['em'] = $emMock;

    $service->setDi($di);

    expect($service->clientHasActivePromoApplicationForUpdate($client, $promo))->toBeFalse();
});

test('client has active promo application for update delegates to the locking repository method', function (): void {
    $service = new Service();
    $promo = productTestCreatePromoEntity(5)->setOncePerClient(true);

    $client = createEntity(Client::class, ['id' => 9]);

    $repoMock = Mockery::mock(PromoRedemptionRepository::class);
    $repoMock->shouldReceive('clientHasActiveCheckoutApplicationForUpdate')->once()->with(5, 9)->andReturn(true);

    $emMock = new class($repoMock) {
        public function __construct(private $repo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->repo;
        }
    };

    $di = container();
    $di['em'] = $emMock;

    $service->setDi($di);

    expect($service->clientHasActivePromoApplicationForUpdate($client, $promo))->toBeTrue();
});

test('promo can be applied', function (Promo $promo, bool $expectedResult): void {
    $service = new Service();
    expect($service->promoCanBeApplied($promo))->toBe($expectedResult);
})->with([
    'inactive' => [fn (): Promo => productTestCreatePromoEntity(1)->setActive(false), false],
    'max uses reached' => [fn (): Promo => productTestCreatePromoEntity(2)->setActive(true)->setMaxUses(5)->setUsed(5), false],
    'not yet started' => [fn (): Promo => productTestCreatePromoEntity(3)->setActive(true)->setMaxUses(10)->setUsed(5)->setStartAt(new DateTimeImmutable('tomorrow')), false],
    'already ended' => [fn (): Promo => productTestCreatePromoEntity(4)->setActive(true)->setMaxUses(10)->setUsed(5)->setStartAt(new DateTimeImmutable('yesterday'))->setEndAt(new DateTimeImmutable('yesterday')), false],
    'within window' => [fn (): Promo => productTestCreatePromoEntity(5)->setActive(true)->setMaxUses(10)->setUsed(5)->setStartAt(new DateTimeImmutable('yesterday'))->setEndAt(new DateTimeImmutable('tomorrow')), true],
]);

test('can client use promo returns false when promo cannot be applied', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('promoCanBeApplied')->once()->andReturn(false);

    $promo = productTestCreatePromoEntity(1);

    $client = createEntity(Client::class);

    expect($serviceMock->canClientUsePromo($client, $promo))->toBeFalse();
});

test('can client use promo returns true when promo is not once per client', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('promoCanBeApplied')->once()->andReturn(true);
    $serviceMock->shouldNotReceive('clientHasActivePromoApplication');

    $promo = productTestCreatePromoEntity(1)
        ->setOncePerClient(false);

    $client = createEntity(Client::class);

    expect($serviceMock->canClientUsePromo($client, $promo))->toBeTrue();
});

test('can client use promo returns false when client already has active promo application', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('promoCanBeApplied')->once()->andReturn(true);

    $promo = productTestCreatePromoEntity(1)
        ->setOncePerClient(true);

    $client = createEntity(Client::class);

    $serviceMock->shouldReceive('clientHasActivePromoApplication')->once()->with($client, $promo)->andReturn(true);

    expect($serviceMock->canClientUsePromo($client, $promo))->toBeFalse();
});

test('use promo', function (): void {
    $service = new Service();
    $promo = productTestCreatePromoEntity(12);

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldReceive('incrementUsageIfAvailable')->once()->with(12, Mockery::type(DateTimeInterface::class))->andReturn(1);

    $emMock = new readonly class($promoRepo) {
        public function __construct(private object $promoRepo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->promoRepo;
        }
    };

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    $service->usePromo($promo);
    expect(true)->toBeTrue();
});

test('use promo limit reached', function (): void {
    $service = new Service();
    $promo = productTestCreatePromoEntity(12);

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldReceive('incrementUsageIfAvailable')->once()->andReturn(0);

    $emMock = new readonly class($promoRepo) {
        public function __construct(private object $promoRepo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->promoRepo;
        }
    };

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    expect(fn () => $service->usePromo($promo))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'This promo code has reached its maximum number of uses.');
});

test('reserve promo for order', function (): void {
    $service = new Service();
    $promo = productTestCreatePromoEntity(1)
        ->setRecurring(true);

    $order = createEntity(Order::class);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('usePromo')->once()->with($promo);

    $di = container();
    $di['em'] = new readonly class {
        public function persist(object $entity): void
        {
        }

        public function flush(): void
        {
        }
    };
    $serviceMock->setDi($di);

    $serviceMock->reservePromoForOrder($promo, $order);

    expect($order->isPromoRecurring())->toBeTrue();
    expect($order->getPromoUsed())->toBe(1);
});

test('create checkout promo redemptions persists each order and flushes once', function (): void {
    $service = new Service();
    $promo = productTestCreatePromoEntity(4);

    $client = createEntity(Client::class, ['id' => 8]);

    $invoice = productTestCreateInvoiceModel(16);

    $firstOrder = createEntity(Order::class, [
        'id' => 11,
        'discount' => 5.0,
        'currency' => 'USD',
        'created_at' => '2026-01-01 12:00:00',
    ]);

    $secondOrder = createEntity(Order::class, [
        'id' => 12,
        'discount' => 7.0,
        'currency' => 'USD',
        'created_at' => '2026-01-01 12:05:00',
    ]);

    $emMock = new class {
        public array $persisted = [];
        public int $flushCalls = 0;

        public function persist(object $entity): void
        {
            $this->persisted[] = $entity;
        }

        public function flush(): void
        {
            ++$this->flushCalls;
        }
    };

    $di = container();
    $di['em'] = $emMock;

    $service->setDi($di);
    $service->createCheckoutPromoRedemptions(
        $promo,
        $client,
        [$firstOrder, $secondOrder],
        $invoice,
        PromoRedemption::STATUS_RESERVED,
    );

    expect($emMock->persisted)->toHaveCount(2);
    expect($emMock->flushCalls)->toBe(1);
    expect($emMock->persisted[0]->getClientOrderId())->toBe(11);
    expect($emMock->persisted[1]->getClientOrderId())->toBe(12);
});

test('find active promo by code', function (): void {
    $service = new Service();
    $promoEntity = new Promo();
    $promoEntity->setCode('CODE');
    $reflection = new ReflectionProperty($promoEntity, 'id');
    $reflection->setValue($promoEntity, 14);

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldReceive('findActiveByCode')->once()->with('CODE')->andReturn($promoEntity);

    $emMock = new readonly class($promoRepo) {
        public function __construct(private object $promoRepo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->promoRepo;
        }
    };

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    expect($service->findActivePromoByCode('CODE'))->toBe($promoEntity);
});

test('get promo discount title', function (): void {
    $service = new Service();
    $promo = productTestCreatePromoEntity(1)
        ->setCode('PROMO')
        ->setType(Promo::ABSOLUTE)
        ->setValue(5.0);

    $apiGuest = new class {
        public function currency_format(array $data): string
        {
            return $data['code'] . ' ' . $data['price'];
        }
    };

    $di = container();
    $di['api_guest'] = $apiGuest;
    $service->setDi($di);

    expect($service->getPromoDiscountTitle($promo, 'USD'))
        ->toBe('Promotional Code: PROMO - USD 5 Discount');
});

test('get renewal promo adjustment for domain order', function (): void {
    $service = new Service();
    $order = createEntity(Order::class, [
        'promo_id' => 15,
        'promo_recurring' => true,
        'product_id' => 17,
        'discount' => 2.0,
        'currency' => 'EUR',
        'config' => ['period' => '1Y'],
    ]);

    // The Order entity uses isPromoRecurring() but production code accesses ->promo_recurring.
    // The proxy __get can't find getPromoRecurring(), so set the _extra fallback.
    $ref = new ReflectionProperty($order, '_extra');
    $extra = $ref->getValue($order);
    $extra['promo_recurring'] = true;
    $ref->setValue($order, $extra);

    $product = productTestCreateProductEntity(17)->setType(Service::DOMAIN);

    $promoEntity = productTestCreatePromoEntity(15)
        ->setCode('PROMO')
        ->setType(Promo::ABSOLUTE)
        ->setValue(5.0);

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldNotReceive('find');

    $redemptionRepo = Mockery::mock(PromoRedemptionRepository::class);
    $redemptionRepo->shouldReceive('findBy')->once()->andReturn([]);

    $currencyRepository = Mockery::mock(Box\Mod\Currency\Repository\CurrencyRepository::class);
    $currencyRepository->shouldReceive('getRateByCode')->once()->with('EUR')->andReturn(2.0);

    $currencyService = Mockery::mock(Box\Mod\Currency\Service::class);
    $currencyService->shouldReceive('getCurrencyRepository')->once()->andReturn($currencyRepository);

    $apiGuest = new class {
        public function currency_format(array $data): string
        {
            return $data['code'] . ' ' . $data['price'];
        }
    };

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('findPromoById')->once()->with(15)->andReturn($promoEntity);
    $serviceMock->shouldReceive('findProductById')->once()->with((int) $order->product_id)->andReturn($product);
    $serviceMock->shouldReceive('getRenewalProductDiscount')->once()->with($product, $promoEntity, ['period' => '1Y'])->andReturn(5.0);

    $di = container();
    $di['api_guest'] = $apiGuest;
    $di['em'] = new readonly class($promoRepo, $redemptionRepo) {
        public function __construct(private object $promoRepo, private object $redemptionRepo)
        {
        }

        public function getRepository(string $class): object
        {
            return match ($class) {
                Promo::class => $this->promoRepo,
                PromoRedemption::class => $this->redemptionRepo,
                default => throw new RuntimeException('Unexpected repository ' . $class),
            };
        }
    };
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $currencyService);
    $serviceMock->setDi($di);

    $result = $serviceMock->getRenewalPromoAdjustment($order, 20.0, 1.0);

    expect($result['promo'])->toBe($promoEntity);
    expect($result['discount_amount'])->toBe(10.0);
    expect($result['title'])->toBe('Promotional Code: PROMO - EUR 5 Discount');
    expect($result['currency'])->toBe('EUR');
});

test('get renewal promo adjustment ignores missing promo for non-domain order', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $order = createEntity(Order::class, [
        'promo_id' => 15,
        'promo_recurring' => true,
        'product_id' => 17,
        'discount' => 2.0,
        'currency' => 'EUR',
    ]);
    $product = productTestCreateProductEntity(17)->setType('service');

    $serviceMock->shouldReceive('findProductById')->once()->with(17)->andReturn($product);
    $serviceMock->shouldReceive('findPromoById')
        ->once()
        ->with(15)
        ->andThrow(new FOSSBilling\Core\Exception\InformationException('Promo not found'));

    $redemptionRepo = Mockery::mock(PromoRedemptionRepository::class);
    $redemptionRepo->shouldReceive('findBy')->once()->andReturn([]);
    $serviceMock->shouldReceive('getPromoRedemptionRepository')->once()->andReturn($redemptionRepo);

    expect($serviceMock->getRenewalPromoAdjustment($order, 20.0, 1.0))->toBeNull();
});

test('get product discount uses product order line config', function (): void {
    $service = new Service();
    $promo = new Promo();
    $promo->setType(Promo::PERCENTAGE);
    $promo->setValue(10);

    $product = productTestCreateProductEntity(5)->setIsAddon(false);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getProductOrderLineConfig')
        ->once()
        ->with($product, ['period' => '1Y'], false)
        ->andReturn(['price' => 100.0, 'quantity' => 2]);
    $serviceMock->shouldReceive('getProductOrderLineConfig')
        ->once()
        ->with($product, ['period' => '1Y'], true)
        ->andReturn(['price' => 40.0, 'quantity' => 2]);

    expect($serviceMock->getProductDiscount($product, $promo, ['period' => '1Y']))->toBe(20.0);
    expect($serviceMock->getProductDiscount($product, $promo, ['period' => '1Y'], true))->toBe(8.0);
});

test('get product discount by id forwards the price override flag', function (): void {
    $product = productTestCreateProductEntity(5);
    $promo = productTestCreatePromoEntity(7);
    $config = ['period' => '1Y', Service::PRICE_OVERRIDE_KEY => 40.0];

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('findProductById')->once()->with(5)->andReturn($product);
    $serviceMock->shouldReceive('getProductDiscount')
        ->once()
        ->with($product, $promo, $config, true)
        ->andReturn(8.0);

    expect($serviceMock->getProductDiscountById(5, $promo, $config, true))->toBe(8.0);
});

test('get renewal product discount uses product renewal line config', function (): void {
    $service = new Service();
    $promo = new Promo();
    $promo->setType(Promo::PERCENTAGE);
    $promo->setValue(25);

    $product = productTestCreateProductEntity(5)->setIsAddon(false);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getProductRenewalLineConfig')->once()->with($product, ['period' => '1Y'])->andReturn([
        'price' => 40.0,
        'quantity' => 2,
    ]);

    expect($serviceMock->getRenewalProductDiscount($product, $promo, ['period' => '1Y']))->toBe(20.0);
});

test('is promo available for client group', function (Promo $promo, ?Client $client, bool $expectedResult): void {
    $service = new Service();
    $di = container();
    $di['loggedin_client'] = $client;
    $service->setDi($di);

    expect($service->isPromoAvailableForClientGroup($promo))->toBe($expectedResult);
})->with([
    'no restrictions' => [fn (): Promo => productTestCreatePromoEntity(1)->setClientGroups([]), fn (): Client => createEntity(Client::class), true],
    'restricted and no client group' => [fn (): Promo => productTestCreatePromoEntity(2)->setClientGroups([1, 2]), fn (): object => productTestClientWithGroups(), false],
    'restricted and wrong client group' => [fn (): Promo => productTestCreatePromoEntity(3)->setClientGroups([1, 2]), fn (): object => productTestClientWithGroups(3), false],
    'restricted and matching client group' => [fn (): Promo => productTestCreatePromoEntity(4)->setClientGroups([1, 2]), fn (): object => productTestClientWithGroups(2), true],
    'restricted and matching one of several client groups' => [fn (): Promo => productTestCreatePromoEntity(7)->setClientGroups([1, 2]), fn (): object => productTestClientWithGroups(3, 2), true],
    'restricted and none of several client groups match' => [fn (): Promo => productTestCreatePromoEntity(8)->setClientGroups([1, 2]), fn (): object => productTestClientWithGroups(3, 4), false],
    'no restrictions and no client' => [fn (): Promo => productTestCreatePromoEntity(5)->setClientGroups([]), null, true],
    'restricted and no client' => [fn (): Promo => productTestCreatePromoEntity(6)->setClientGroups([1, 2]), null, false],
]);

test('release reserved promo redemptions for invoice releases reservations and decrements operational counter', function (): void {
    $service = new Service();
    $invoice = productTestCreateInvoiceModel(11);

    $promo = productTestCreatePromoEntity(7);

    $checkoutRedemption = (new PromoRedemption())
        ->setPromo($promo)
        ->setPhase(PromoRedemption::PHASE_CHECKOUT)
        ->setStatus(PromoRedemption::STATUS_RESERVED);
    $secondCheckoutRedemption = (new PromoRedemption())
        ->setPromo($promo)
        ->setPhase(PromoRedemption::PHASE_CHECKOUT)
        ->setStatus(PromoRedemption::STATUS_RESERVED);
    $renewalRedemption = (new PromoRedemption())
        ->setPromo($promo)
        ->setPhase(PromoRedemption::PHASE_RENEWAL)
        ->setStatus(PromoRedemption::STATUS_RESERVED);

    $repoMock = Mockery::mock(PromoRedemptionRepository::class);
    $repoMock->shouldReceive('findBy')->once()->with([
        'invoiceId' => 11,
        'status' => PromoRedemption::STATUS_RESERVED,
    ])->andReturn([$checkoutRedemption, $secondCheckoutRedemption, $renewalRedemption]);

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldReceive('decrementUsage')->once()->with(7, 2, Mockery::type(DateTimeInterface::class));

    $di = container();
    $di['em'] = new class($promoRepo, $repoMock) {
        public int $flushCalls = 0;

        public function __construct(private readonly object $promoRepo, private readonly object $redemptionRepo)
        {
        }

        public function getRepository(string $class): object
        {
            return $class === Promo::class ? $this->promoRepo : $this->redemptionRepo;
        }

        public function flush(): void
        {
            ++$this->flushCalls;
        }
    };

    $service->setDi($di);
    $service->releaseReservedPromoRedemptionsForInvoice($invoice, 'invoice_deleted');

    expect($checkoutRedemption->getStatus())->toBe(PromoRedemption::STATUS_RELEASED);
    expect($renewalRedemption->getStatus())->toBe(PromoRedemption::STATUS_RELEASED);
    expect($checkoutRedemption->getReleaseReason())->toBe('invoice_deleted');
    expect($di['em']->flushCalls)->toBe(1);
});

test('failed checkout compensation removes only active checkout reservations atomically', function (): void {
    $service = new Service();
    $promo = productTestCreatePromoEntity(7);
    $activeRedemption = (new PromoRedemption())
        ->setPromo($promo)
        ->setPhase(PromoRedemption::PHASE_CHECKOUT)
        ->setStatus(PromoRedemption::STATUS_RESERVED);

    $redemptionRepository = Mockery::mock(PromoRedemptionRepository::class);
    $redemptionRepository->shouldReceive('findBy')->once()->with([
        'promo' => $promo,
        'clientOrderId' => [11, 12],
        'phase' => PromoRedemption::PHASE_CHECKOUT,
        'status' => PromoRedemption::STATUS_RESERVED,
    ])->andReturn([$activeRedemption]);

    $promoRepository = Mockery::mock(PromoRepository::class);
    $promoRepository->shouldReceive('decrementUsage')
        ->once()
        ->with(7, 1, Mockery::type(DateTimeInterface::class));

    $entityManager = new class($promoRepository, $redemptionRepository) {
        public array $removed = [];
        public int $flushCalls = 0;
        public int $transactionCalls = 0;

        public function __construct(
            private readonly object $promoRepository,
            private readonly object $redemptionRepository,
        ) {
        }

        public function getRepository(string $class): object
        {
            return $class === Promo::class ? $this->promoRepository : $this->redemptionRepository;
        }

        public function remove(object $entity): void
        {
            $this->removed[] = $entity;
        }

        public function flush(): void
        {
            ++$this->flushCalls;
        }

        public function wrapInTransaction(callable $callback): mixed
        {
            ++$this->transactionCalls;

            return $callback();
        }
    };

    $di = container();
    $di['em'] = $entityManager;
    $service->setDi($di);

    $service->compensateCheckoutPromoFailure($promo, [11, 12], 1);

    expect($entityManager->removed)->toBe([$activeRedemption])
        ->and($entityManager->flushCalls)->toBe(1)
        ->and($entityManager->transactionCalls)->toBe(1);
});

test('failed checkout compensation does nothing when no active reservation remains', function (): void {
    $service = new Service();
    $promo = productTestCreatePromoEntity(7);
    $redemptionRepository = Mockery::mock(PromoRedemptionRepository::class);
    $redemptionRepository->shouldReceive('findBy')->once()->with([
        'promo' => $promo,
        'clientOrderId' => [11],
        'phase' => PromoRedemption::PHASE_CHECKOUT,
        'status' => PromoRedemption::STATUS_RESERVED,
    ])->andReturn([]);

    $promoRepository = Mockery::mock(PromoRepository::class);
    $promoRepository->shouldNotReceive('decrementUsage');

    $entityManager = new class($promoRepository, $redemptionRepository) {
        public int $removeCalls = 0;
        public int $transactionCalls = 0;

        public function __construct(
            private readonly object $promoRepository,
            private readonly object $redemptionRepository,
        ) {
        }

        public function getRepository(string $class): object
        {
            return $class === Promo::class ? $this->promoRepository : $this->redemptionRepository;
        }

        public function remove(object $entity): void
        {
            ++$this->removeCalls;
        }

        public function wrapInTransaction(callable $callback): mixed
        {
            ++$this->transactionCalls;

            return $callback();
        }
    };

    $di = container();
    $di['em'] = $entityManager;
    $service->setDi($di);

    $service->compensateCheckoutPromoFailure($promo, [11], 1);

    expect($entityManager->removeCalls)->toBe(0)
        ->and($entityManager->transactionCalls)->toBe(1);
});

test('update promo', function (): void {
    $service = new Service();
    $data = [
        'code' => 'GO',
        'type' => 'absolute',
        'value' => 10,
        'active' => true,
        'freesetup' => true,
        'once_per_client' => true,
        'recurring' => false,
        'maxuses' => '1',
        'used' => '0',
        'start_at' => '2012-01-01',
        'end_at' => '2012-01-02',
        'products' => 'domain',
        'periods' => [],
    ];

    $promoEntity = new Promo();
    $promoEntity->setCode('OLD');
    $reflection = new ReflectionProperty($promoEntity, 'id');
    $reflection->setValue($promoEntity, 1);

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldReceive('findOneBy')->once()->with(['code' => 'GO'])->andReturn(null);

    $emMock = new readonly class($promoRepo) {
        public function __construct(private object $promoRepo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->promoRepo;
        }

        public function flush(): void
        {
        }
    };

    $di = container();
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();
    $di['em'] = $emMock;

    $service->setDi($di);
    $result = $service->updatePromo($promoEntity, $data);
    expect($result)->toBeBool();
    expect($result)->toBeTrue();
});

test('delete promo', function (): void {
    $service = new Service();
    $promoEntity = productTestCreatePromoEntity(1)
        ->setCode('PROMO');

    $redemptionRepo = Mockery::mock(PromoRedemptionRepository::class);
    $redemptionRepo->shouldReceive('countByPromoId')->once()->with(1)->andReturn(0);

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldReceive('countLinkedOrdersByPromoId')->once()->with(1)->andReturn(0);

    $emMock = new readonly class($promoRepo, $redemptionRepo) {
        public function __construct(private object $promoRepo, private object $redemptionRepo)
        {
        }

        public function getRepository(string $class): object
        {
            return $class === Promo::class ? $this->promoRepo : $this->redemptionRepo;
        }

        public function remove(object $entity): void
        {
            assert($entity instanceof Promo);
        }

        public function flush(): void
        {
        }
    };

    $di = container();
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();
    $di['em'] = $emMock;

    $service->setDi($di);
    $result = $service->deletePromo($promoEntity);
    expect($result)->toBeBool();
    expect($result)->toBeTrue();
});

test('delete promo blocks deletion when redemption history exists', function (): void {
    $service = new Service();
    $promoEntity = productTestCreatePromoEntity(1);

    $redemptionRepo = Mockery::mock(PromoRedemptionRepository::class);
    $redemptionRepo->shouldReceive('countByPromoId')->once()->with(1)->andReturn(1);

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldNotReceive('countLinkedOrdersByPromoId');

    $emMock = new readonly class($promoRepo, $redemptionRepo) {
        public function __construct(private object $promoRepo, private object $redemptionRepo)
        {
        }

        public function getRepository(string $class): object
        {
            return $class === Promo::class ? $this->promoRepo : $this->redemptionRepo;
        }
    };

    $di = container();
    $di['em'] = $emMock;

    $service->setDi($di);

    expect(fn (): bool => $service->deletePromo($promoEntity))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Promotions with redemption history cannot be deleted. Disable the promotion instead.');
});

test('delete promo blocks deletion when linked orders exist without ledger history', function (): void {
    $service = new Service();
    $promoEntity = productTestCreatePromoEntity(1);

    $redemptionRepo = Mockery::mock(PromoRedemptionRepository::class);
    $redemptionRepo->shouldReceive('countByPromoId')->once()->with(1)->andReturn(0);

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldReceive('countLinkedOrdersByPromoId')->once()->with(1)->andReturn(1);

    $emMock = new readonly class($promoRepo, $redemptionRepo) {
        public function __construct(private object $promoRepo, private object $redemptionRepo)
        {
        }

        public function getRepository(string $class): object
        {
            return $class === Promo::class ? $this->promoRepo : $this->redemptionRepo;
        }
    };

    $di = container();
    $di['em'] = $emMock;

    $service->setDi($di);

    expect(fn (): bool => $service->deletePromo($promoEntity))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Promotions with redemption history cannot be deleted. Disable the promotion instead.');
});

test('is promo linked to tld returns true when promo has no product restrictions', function (): void {
    $service = new Service();
    $promo = new Promo();

    $tld = productTestCreateTldModel(['id' => 1]);

    expect($service->isPromoLinkedToTld($promo, $tld))->toBeTrue();
});

test('is promo linked to tld uses main domain product linkage', function (): void {
    $service = new Service();
    $promo = new Promo();
    $promo->setProducts([10]);

    $domainProduct = productTestCreateProductEntity(10)
        ->setIsAddon(false);

    $tld = productTestCreateTldModel(['id' => 1]);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getMainDomainProduct')->once()->andReturn($domainProduct);

    expect($serviceMock->isPromoLinkedToTld($promo, $tld))->toBeTrue();
});

test('is promo linked to tld returns false when domain product is not linked', function (): void {
    $service = new Service();
    $promo = new Promo();
    $promo->setProducts([25]);

    $domainProduct = productTestCreateProductEntity(10)
        ->setIsAddon(false);

    $tld = productTestCreateTldModel(['id' => 1]);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getMainDomainProduct')->once()->andReturn($domainProduct);

    expect($serviceMock->isPromoLinkedToTld($promo, $tld))->toBeFalse();
});

test('get product search query', function (): void {
    $service = new Service();
    $data = [
        'search' => 'keyword',
        'type' => 'domain',
        'status' => 'active',
        'show_hidden' => true,
    ];

    $di = container();

    $service->setDi($di);

    $repo = Mockery::mock(ProductRepository::class);
    $qb = Mockery::mock(Doctrine\ORM\QueryBuilder::class)->shouldIgnoreMissing();
    $repo->shouldReceive('getSearchQueryBuilder')->once()->with($data)->andReturn($qb);

    $di = container();
    $di['em'] = new readonly class($repo) {
        public function __construct(private ProductRepository $repo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->repo;
        }
    };

    $service->setDi($di);

    $result = $service->getProductSearchQueryBuilder($data);

    expect($result)->toBe($qb);
});

test('to product category api array', function (): void {
    $service = new Service();
    $model = productTestCreateProductCategoryEntity(1)
        ->setTitle('Category')
        ->setDescription('Description')
        ->setIconUrl('http://urltoimg.com/img.jpg');

    $modelProduct = productTestCreateProductEntity(1)->setType('custom');
    $categoryProductsArr = [
        $modelProduct,
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial();

    $serviceMock->shouldReceive('getCategoryProducts')->atLeast()->once()->andReturn($categoryProductsArr);

    $apiArrayResult = [
        'price_starting_from' => 1,
    ];
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn($apiArrayResult);

    $serviceMock->setDi(container());
    $result = $serviceMock->toProductCategoryApiArray($model);
    expect($result)->toBeArray();
});

test('to product category api array starting from value not zero', function (): void {
    $service = new Service();
    $model = productTestCreateProductCategoryEntity(1);

    $modelProduct = productTestCreateProductEntity(1)->setType('custom');
    $categoryProductsArr = [
        $modelProduct,
        $modelProduct,
        $modelProduct,
        $modelProduct,
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial();

    $serviceMock->shouldReceive('getCategoryProducts')->atLeast()->once()->andReturn($categoryProductsArr);

    $min = 1;

    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn(
        ['price_starting_from' => 4],
        ['price_starting_from' => 5],
        ['price_starting_from' => 2],
        ['price_starting_from' => $min],
    );

    $serviceMock->setDi(container());
    $result = $serviceMock->toProductCategoryApiArray($model);
    expect($result)->toBeArray();
    expect($result['price_starting_from'])->toEqual($min);
});

test('find one active by id', function (): void {
    $service = new Service();
    $model = productTestCreateProductEntity(1);

    $repo = Mockery::mock(ProductRepository::class);
    $repo->shouldReceive('findActiveById')->once()->with(1)->andReturn($model);

    $di = container();
    $di['em'] = new readonly class($repo) {
        public function __construct(private ProductRepository $repo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->repo;
        }
    };

    $service->setDi($di);
    $result = $service->findOneActiveById(1);
    expect($result)->toBeInstanceOf(Product::class);
});

test('find one active by slug', function (): void {
    $service = new Service();
    $model = productTestCreateProductEntity(1);

    $repo = Mockery::mock(ProductRepository::class);
    $repo->shouldReceive('findActiveBySlug')->once()->with('product/1')->andReturn($model);

    $di = container();
    $di['em'] = new readonly class($repo) {
        public function __construct(private ProductRepository $repo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->repo;
        }
    };

    $service->setDi($di);
    $result = $service->findOneActiveBySlug('product/1');
    expect($result)->toBeInstanceOf(Product::class);
});

test('get product category search query builder', function (): void {
    $service = new Service();
    $qb = Mockery::mock(Doctrine\ORM\QueryBuilder::class)->shouldIgnoreMissing();
    $categoryRepo = Mockery::mock(ProductCategoryRepository::class);
    $categoryRepo->shouldReceive('getEnabledVisibleSearchQueryBuilder')->once()->andReturn($qb);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories(null, null, null, null, $categoryRepo);

    $service->setDi($di);
    $result = $service->getProductCategorySearchQueryBuilder([]);
    expect($result)->toBe($qb);
});

test('get starting from price type free', function (): void {
    $service = new Service();
    $productPaymentModel = productTestCreateProductPaymentEntity(1)->setType(ProductPayment::FREE);
    $productModel = productTestCreateProductEntity(1)->setProductPayment($productPaymentModel);

    $service->setDi(container());
    $result = $service->getStartingFromPrice($productModel);

    expect($result)->toBeInt();
    expect($result)->toEqual('0');
});

test('get starting from price payment not defined', function (): void {
    $service = new Service();
    $productModel = productTestCreateProductEntity(1);

    $result = $service->getStartingFromPrice($productModel);

    expect($result)->toBeNull();
});

test('get starting from price domain type', function (): void {
    $service = new Service();
    $productModel = productTestCreateProductEntity(1)
        ->setType(Service::DOMAIN);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getStartingDomainPrice')->atLeast()->once()->andReturn(10.00);
    $serviceMock->shouldNotReceive('getStartingPrice');

    $result = $serviceMock->getStartingFromPrice($productModel);
    expect($result)->not->toBeNull();
});

test('get upgradable pairs', function (): void {
    $service = new Service();
    $productModel = productTestCreateProductEntity(1)->setUpgrades([]);

    $expected = [];

    $result = $service->getUpgradablePairs($productModel);
    expect($result)->toBeArray();
    expect($result)->toEqual($expected);
});

test('get product titles by ids', function (): void {
    $service = new Service();
    $ids = ['1', '2'];
    $expected = [
        1 => 'test',
        2 => 'Another',
    ];
    $productRepository = Mockery::mock(ProductRepository::class);
    $productRepository->shouldReceive('findByIds')->once()->with([1, 2])->andReturn([
        productTestCreateProductEntity(1)->setTitle('test'),
        productTestCreateProductEntity(2)->setTitle('Another'),
    ]);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepository);

    $service->setDi($di);

    $result = $service->getProductTitlesByIds($ids);
    expect($result)->toBeArray();
    expect($result)->toBe($expected);
});

test('get category products', function (): void {
    $service = new Service();
    $productCategoryModel = productTestCreateProductCategoryEntity(1);

    $productModel = productTestCreateProductEntity(1);
    $productRepository = Mockery::mock(ProductRepository::class);
    $productRepository->shouldReceive('findEnabledVisibleByCategoryId')->once()->with((int) $productCategoryModel->getId())->andReturn([$productModel]);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepository);

    $service->setDi($di);
    $result = $service->getCategoryProducts($productCategoryModel);
    expect($result)->toBeArray();
});

test('to product payment api array', function (): void {
    $service = new Service();
    $productPaymentModel = productTestCreateProductPaymentEntity(1);

    $result = $service->toProductPaymentApiArray($productPaymentModel);
    expect($result)->toBeArray();
});

test('get starting price', function (): void {
    $service = new Service();
    $productPaymentModel = productTestCreateProductPaymentEntity(1)
        ->setType(ProductPayment::RECURRENT);

    $minPrice = 1;

    productTestAddPeriod($productPaymentModel, '1W', 2, 0, true);
    productTestAddPeriod($productPaymentModel, '1M', 4, 0, true);
    productTestAddPeriod($productPaymentModel, '3M', 8, 0, true);
    productTestAddPeriod($productPaymentModel, '6M', $minPrice, 0, true);
    productTestAddPeriod($productPaymentModel, '1Y', 10, 0, true);
    productTestAddPeriod($productPaymentModel, '2Y', 12, 0, true);
    productTestAddPeriod($productPaymentModel, '3Y', 14, 0, true);

    $result = $service->getStartingPrice($productPaymentModel);
    expect($result)->toBeNumeric();
    expect($result)->toEqual($minPrice);
});

test('to product payment api array includes custom periods with a computed title', function (): void {
    $service = new Service();
    $productPaymentModel = productTestCreateProductPaymentEntity(1)
        ->setType(ProductPayment::RECURRENT);

    productTestAddPeriod($productPaymentModel, '45D', 7.5, 1, true);
    productTestAddPeriod($productPaymentModel, '4Y', 100, 0, false);

    $result = $service->toProductPaymentApiArray($productPaymentModel);

    expect($result[ProductPayment::RECURRENT])->toHaveKeys(['45D', '4Y']);
    expect($result[ProductPayment::RECURRENT]['45D'])->toEqual([
        'price' => 7.5,
        'setup' => 1.0,
        'enabled' => true,
        // The test bootstrap's __pluralTrans stub always substitutes into the singular
        // form, so this deliberately does not assert "days"/"years" pluralization.
        'title' => 'Every 45 day',
    ]);
    expect($result[ProductPayment::RECURRENT]['4Y']['enabled'])->toBeFalse();
    expect($result[ProductPayment::RECURRENT]['4Y']['title'])->toBe('Every 4 year');
});

test('get product price resolves a custom period by exact code', function (): void {
    $service = new Service();
    $productPayment = productTestCreateProductPaymentEntity(15)
        ->setType(ProductPayment::RECURRENT);
    productTestAddPeriod($productPayment, '45D', 7.5, 1, true);

    $product = productTestCreateProductEntity(9)
        ->setType(Service::CUSTOM)
        ->setProductPayment($productPayment);

    $service->setDi(container());

    expect($service->getProductPrice($product, ['period' => '45D']))->toBe(7.5);
});

test('product pricing reports invalid stored payment types as configuration errors', function (?string $type): void {
    $service = new Service();
    $payment = productTestCreateProductPaymentEntity(15)->setType($type);
    $product = productTestCreateProductEntity(9)
        ->setType(Service::CUSTOM)
        ->setProductPayment($payment);

    expect(fn (): float|int|string => $service->getProductPrice($product, ['period' => '1M']))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Product 9 has an invalid pricing type. Please contact the administrator.');
    expect(fn (): float => $service->getProductSetupPrice($product, ['period' => '1M']))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Product 9 has an invalid pricing type. Please contact the administrator.');

    expect($payment->getType())->toBe($type);
})->with([
    'missing type' => [null],
    'empty type' => [''],
    'unknown type' => ['invalid'],
]);

test('get product price rejects a period that is not configured for the product', function (): void {
    $service = new Service();
    $productPayment = productTestCreateProductPaymentEntity(15)
        ->setType(ProductPayment::RECURRENT);
    productTestAddPeriod($productPayment, '1M', 5, 0, true);

    $product = productTestCreateProductEntity(9)
        ->setType(Service::CUSTOM)
        ->setProductPayment($productPayment);

    $service->setDi(container());

    expect(fn (): float|int|string => $service->getProductPrice($product, ['period' => '3Y']))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Selected billing period is not available for this product');
});

test('update product accepts a custom recurring period and drops periods no longer submitted', function (): void {
    $productPayment = productTestCreateProductPaymentEntity(1)
        ->setType(ProductPayment::RECURRENT);
    productTestAddPeriod($productPayment, '1M', 5, 0, true);
    productTestAddPeriod($productPayment, '1Y', 40, 0, true);

    $modelProduct = productTestCreateProductEntity(1)->setProductPayment($productPayment);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getPaymentTypes')->atLeast()->once()->andReturn([
        'free' => 'Free',
        'once' => 'One time',
        'recurrent' => 'Recurrent',
    ]);

    $di = container();
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();
    $serviceMock->setDi($di);

    $data = [
        'pricing' => [
            'type' => ProductPayment::RECURRENT,
            'recurrent' => [
                // '1M' is intentionally omitted, so it should be removed.
                '1Y' => ['price' => 45, 'setup' => 0, 'enabled' => true],
                '18M' => ['price' => 60, 'setup' => 5, 'enabled' => true],
            ],
        ],
    ];

    $result = $serviceMock->updateProduct($modelProduct, $data);

    expect($result)->toBeTrue();
    expect($productPayment->getPeriod('1M'))->toBeNull();
    expect($productPayment->getPeriod('1Y')->getPrice())->toBe(45.0);
    expect($productPayment->getPeriod('18M')->getPrice())->toBe(60.0);
});

test('update product rejects an invalid custom period code', function (): void {
    $productPayment = productTestCreateProductPaymentEntity(1)->setType(ProductPayment::RECURRENT);
    $modelProduct = productTestCreateProductEntity(1)->setProductPayment($productPayment);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getPaymentTypes')->atLeast()->once()->andReturn([
        'free' => 'Free',
        'once' => 'One time',
        'recurrent' => 'Recurrent',
    ]);

    $di = container();
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();
    $serviceMock->setDi($di);

    $data = [
        'pricing' => [
            'type' => ProductPayment::RECURRENT,
            'recurrent' => [
                '10Y' => ['price' => 5, 'setup' => 0, 'enabled' => true],
            ],
        ],
    ];

    expect(fn () => $serviceMock->updateProduct($modelProduct, $data))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Invalid billing period 10Y');
});

test('can upgrade to returns true', function (): void {
    $service = new Service();
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getUpgradablePairs')->atLeast()->once()->andReturn(['2' => 'Hosting']);

    $productModel = productTestCreateProductEntity(1);
    $newProductModel = productTestCreateProductEntity(2);

    $result = $serviceMock->canUpgradeTo($productModel, $newProductModel);
    expect($result)->toBeTrue();
});

test('can upgrade to upgrade is impossible', function (): void {
    $service = new Service();
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getUpgradablePairs')->atLeast()->once()->andReturn(['4' => 'Domain']);

    $productModel = productTestCreateProductEntity(1);
    $newProductModel = productTestCreateProductEntity(2);

    $result = $serviceMock->canUpgradeTo($productModel, $newProductModel);
    expect($result)->toBeFalse();
});

test('can upgrade to same products', function (): void {
    $service = new Service();
    $productModel = productTestCreateProductEntity(1);
    $newProductModel = productTestCreateProductEntity(1);

    $result = $service->canUpgradeTo($productModel, $newProductModel);
    expect($result)->toBeFalse();
});

test('assert upgrade allowed by ids throws helpful exception', function (): void {
    $service = new Service();
    $currentProduct = productTestCreateProductEntity(1)
        ->setTitle('Starter');
    $upgradeProduct = productTestCreateProductEntity(2)
        ->setTitle('Pro');

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getUpgradablePairsByProductId')->once()->with(1)->andReturn([]);
    $serviceMock->shouldReceive('findProductById')->twice()->andReturnUsing(fn ($id): Product => match ($id) {
        1 => $currentProduct,
        2 => $upgradeProduct,
    });

    expect(fn () => $serviceMock->assertUpgradeAllowedByIds(1, 2))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Sorry, but "Starter" is not allowed to be upgraded to "Pro"');
});

test('prepareCartProductConfig strips client-supplied admin-controlled keys', function (): void {
    $service = new Service();

    $product = productTestCreateProductEntity(1)
        ->setType('hosting')
        ->setConfig(['hosting_plan_id' => 1, 'server_id' => 2, 'allow_domain_register' => true]);

    // Real class implementing the contract. Using stdClass + a closure property
    // would NOT satisfy method_exists(), which is how the central filter detects
    // the allowlist. An anonymous class is the smallest vehicle that does.
    $hostingService = new class {
        public function clientSettableConfigKeys(): array
        {
            return ['period', 'domain', 'quantity'];
        }
    };

    $di = container();
    $di['mod_service'] = $di->protect(fn (string $serviceName): object => match ($serviceName) {
        'servicehosting' => $hostingService,
        default => throw new RuntimeException('Unexpected service request ' . $serviceName),
    });

    $service->setDi($di);

    $clientConfig = [
        'period' => '1M',
        'domain' => ['action' => 'owndomain', 'owndomain_sld' => 'example', 'owndomain_tld' => '.com'],
        'quantity' => 1,
        'hosting_plan_id' => 999,   // injected - should be stripped
        'server_id' => 999,         // injected - should be stripped
        'reseller' => true,         // injected - should be stripped
    ];

    $result = $service->prepareCartProductConfig($product, $clientConfig);

    // Allowlisted client fields pass through.
    expect($result)->toHaveKey('period');
    expect($result)->toHaveKey('domain');
    expect($result)->toHaveKey('quantity');

    // Client-injected admin-controlled fields are stripped. Any values for
    // those fields present in the result must come from attachOrderConfig's
    // own merge with the product config, not from the client input. Since
    // our stub here has no attachOrderConfig, no merge happens - so the
    // injected keys must be absent entirely.
    expect($result)->not->toHaveKey('hosting_plan_id');
    expect($result)->not->toHaveKey('server_id');
    expect($result)->not->toHaveKey('reseller');
});

test('prepareCartProductConfig preserves all allowlisted client keys', function (): void {
    $service = new Service();

    $product = productTestCreateProductEntity(1)
        ->setType('hosting')
        ->setConfig(['hosting_plan_id' => 1]);

    $hostingService = new class {
        public function clientSettableConfigKeys(): array
        {
            return ['period', 'domain', 'quantity', 'multiple'];
        }
    };

    $di = container();
    $di['mod_service'] = $di->protect(fn (string $serviceName): object => match ($serviceName) {
        'servicehosting' => $hostingService,
        default => throw new RuntimeException('Unexpected service request ' . $serviceName),
    });

    $service->setDi($di);

    $clientConfig = [
        'period' => '1Y',
        'domain' => ['action' => 'owndomain', 'owndomain_sld' => 'example', 'owndomain_tld' => '.com'],
        'quantity' => 2,
        'multiple' => 1,
    ];

    $result = $service->prepareCartProductConfig($product, $clientConfig);

    expect($result['period'])->toBe('1Y');
    expect($result['quantity'])->toBe(2);
    expect($result['multiple'])->toBe(1);
    expect($result['domain'])->toHaveKey('action', 'owndomain');
});

test('prepareCartProductConfig does not filter when service has no clientSettableConfigKeys', function (): void {
    $service = new Service();

    // A custom service that does NOT implement the contract.
    $product = productTestCreateProductEntity(1)
        ->setType('custom')
        ->setConfig(['some_admin_field' => 'admin_value']);

    $customService = new stdClass();

    $di = container();
    $di['mod_service'] = $di->protect(fn (string $serviceName): object => match ($serviceName) {
        'servicecustom' => $customService,
        default => throw new RuntimeException('Unexpected service request ' . $serviceName),
    });

    $service->setDi($di);

    $clientConfig = [
        'period' => '1M',
        'arbitrary_field' => 'attacker_value',
        'another_field' => 12345,
    ];

    $result = $service->prepareCartProductConfig($product, $clientConfig);

    // Backward-compat: nothing is stripped when the contract is unimplemented.
    expect($result)->toHaveKey('arbitrary_field', 'attacker_value');
    expect($result)->toHaveKey('another_field', 12345);
    expect($result)->toHaveKey('period', '1M');
});

test('prepareCartProductConfig keeps the fields of the order form attached to the product', function (): void {
    $service = new Service();

    $product = productTestCreateProductEntity(1)
        ->setType('license')
        ->setFormId(5)
        ->setConfig(['plugin' => 'Simple']);

    $licenseService = new class {
        public function clientSettableConfigKeys(): array
        {
            return ['period', 'quantity'];
        }
    };

    $formbuilderService = new class {
        public function getForm(int $formId): array
        {
            return ['id' => $formId, 'fields' => [['name' => 'end_user', 'required' => 1]]];
        }
    };

    $di = container();
    $di['mod_service'] = $di->protect(fn (string $serviceName): object => match ($serviceName) {
        'servicelicense' => $licenseService,
        'formbuilder' => $formbuilderService,
        default => throw new RuntimeException('Unexpected service request ' . $serviceName),
    });

    $service->setDi($di);

    $result = $service->prepareCartProductConfig($product, [
        'period' => '1Y',
        'end_user' => 'ACME Ltd',
        'plugin' => 'Injected', // not a form field - should be stripped
    ]);

    expect($result)->toHaveKey('period', '1Y');
    expect($result)->toHaveKey('end_user', 'ACME Ltd');
    expect($result)->not->toHaveKey('plugin');
});

test('prepareCartProductConfig tolerates a missing order form', function (): void {
    $service = new Service();

    $product = productTestCreateProductEntity(1)
        ->setType('license')
        ->setFormId(5)
        ->setConfig(['plugin' => 'Simple']);

    $licenseService = new class {
        public function clientSettableConfigKeys(): array
        {
            return ['period', 'quantity'];
        }
    };

    $formbuilderService = new class {
        public function getForm(int $formId): array
        {
            throw new FOSSBilling\Core\Exception\InformationException('Form was not found');
        }
    };

    $di = container();
    $di['mod_service'] = $di->protect(fn (string $serviceName): object => match ($serviceName) {
        'servicelicense' => $licenseService,
        'formbuilder' => $formbuilderService,
        default => throw new RuntimeException('Unexpected service request ' . $serviceName),
    });

    $service->setDi($di);

    $result = $service->prepareCartProductConfig($product, [
        'period' => '1Y',
        'end_user' => 'ACME Ltd',
    ]);

    expect($result)->toHaveKey('period', '1Y');
    expect($result)->not->toHaveKey('end_user');
});

test('prepareCartProductConfig does not let form fields override admin-controlled product config', function (): void {
    $service = new Service();

    $product = productTestCreateProductEntity(1)
        ->setType('license')
        ->setFormId(5)
        ->setConfig(['plugin' => 'Simple', 'length' => 24]);

    $licenseService = new Box\Mod\Servicelicense\Service();

    $formbuilderService = new class {
        public function getForm(int $formId): array
        {
            return [
                'id' => $formId,
                'fields' => [
                    ['name' => 'end_user', 'required' => 1],
                    ['name' => 'plugin', 'required' => 0],
                    ['name' => 'length', 'required' => 0],
                    // Service-read admin key absent from the stored product config.
                    ['name' => 'validate_ip', 'required' => 0],
                ],
            ];
        }
    };

    $di = container();
    $di['mod_service'] = $di->protect(fn (string $serviceName): object => match ($serviceName) {
        'servicelicense' => $licenseService,
        'formbuilder' => $formbuilderService,
        default => throw new RuntimeException('Unexpected service request ' . $serviceName),
    });

    $service->setDi($di);

    $result = $service->prepareCartProductConfig($product, [
        'period' => '1Y',
        'end_user' => 'ACME Ltd',
        'plugin' => 'Injected',
        'length' => 999,
        'validate_ip' => 1,
    ]);

    expect($result)->toHaveKey('period', '1Y')
        ->and($result)->toHaveKey('end_user', 'ACME Ltd')
        ->and($result['plugin'])->toBe('Simple')
        ->and($result['length'])->toBe(24)
        ->and($result)->not->toHaveKey('validate_ip');
});

test('assertOrderFormFieldsCompatible rejects an order form with conflicting field names', function (): void {
    $service = new Service();
    $product = productTestCreateProductEntity(1)
        ->setType('license')
        ->setFormId(5)
        ->setConfig(['plugin' => 'Simple']);

    $formbuilderService = new class {
        public function getForm(int $formId): array
        {
            return [
                'id' => $formId,
                'fields' => [
                    ['name' => 'end_user'],
                    ['name' => 'validate_ip'],
                ],
            ];
        }
    };

    $di = container();
    $di['mod_service'] = $di->protect(fn (string $serviceName): object => match ($serviceName) {
        'servicelicense' => new Box\Mod\Servicelicense\Service(),
        'formbuilder' => $formbuilderService,
        default => throw new RuntimeException('Unexpected service request ' . $serviceName),
    });
    $service->setDi($di);

    expect(fn () => $service->assertOrderFormFieldsCompatible($product))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Order form fields conflict with product configuration keys: validate_ip');
});

test('assertOrderFormFieldsCompatible accepts an order form with client-settable fields', function (): void {
    $service = new Service();
    $product = productTestCreateProductEntity(1)
        ->setType('license')
        ->setFormId(5)
        ->setConfig(['plugin' => 'Simple']);

    $formbuilderService = new class {
        public function getForm(int $formId): array
        {
            return ['id' => $formId, 'fields' => [['name' => 'end_user']]];
        }
    };

    $di = container();
    $di['mod_service'] = $di->protect(fn (string $serviceName): object => match ($serviceName) {
        'servicelicense' => new Box\Mod\Servicelicense\Service(),
        'formbuilder' => $formbuilderService,
        default => throw new RuntimeException('Unexpected service request ' . $serviceName),
    });
    $service->setDi($di);

    expect(fn () => $service->assertOrderFormFieldsCompatible($product))
        ->not->toThrow(Throwable::class);
});

test('assertFormFieldNameCompatible rejects a field colliding with an attached product config', function (): void {
    $service = new Service();
    $product = productTestCreateProductEntity(1)
        ->setTitle('License Product')
        ->setType('license')
        ->setFormId(5)
        ->setConfig(['plugin' => 'Simple']);

    $productRepo = Mockery::mock(ProductRepository::class);
    $productRepo->shouldReceive('findBy')->once()->with(['formId' => 5])->andReturn([$product]);

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories($productRepo);
    $di['mod_service'] = $di->protect(fn (string $serviceName): object => match ($serviceName) {
        'servicelicense' => new Box\Mod\Servicelicense\Service(),
        default => throw new RuntimeException('Unexpected service request ' . $serviceName),
    });
    $service->setDi($di);

    expect(fn () => $service->assertFormFieldNameCompatible(5, 'validate_ip'))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Field name "validate_ip" conflicts with a configuration key of product "License Product".');
});

test('updateProduct rejects attaching a form with conflicting field names', function (): void {
    $service = new Service();
    $product = productTestCreateProductEntity(1)
        ->setType('license')
        ->setConfig(['plugin' => 'Simple']);

    $formbuilderService = new class {
        public function getForm(int $formId): array
        {
            return ['id' => $formId, 'fields' => [['name' => 'validate_ip']]];
        }
    };

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories();
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();
    $di['mod_service'] = $di->protect(fn (string $serviceName): object => match ($serviceName) {
        'servicelicense' => new Box\Mod\Servicelicense\Service(),
        'formbuilder' => $formbuilderService,
        default => throw new RuntimeException('Unexpected service request ' . $serviceName),
    });
    $service->setDi($di);

    expect(fn () => $service->updateProduct($product, ['form_id' => 5]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Order form fields conflict with product configuration keys: validate_ip');
});

test('updateConfig rejects adding a config key that conflicts with an attached form field', function (): void {
    $service = new Service();
    $product = productTestCreateProductEntity(1)
        ->setType('license')
        ->setFormId(5)
        ->setConfig([]);

    $formbuilderService = new class {
        public function getForm(int $formId): array
        {
            return ['id' => $formId, 'fields' => [['name' => 'end_user']]];
        }
    };

    $di = container();
    $di['em'] = productTestCreateEntityManagerWithRepositories();
    $di['logger'] = new FOSSBilling\Core\Logging\Logger();
    $di['mod_service'] = $di->protect(fn (string $serviceName): object => match ($serviceName) {
        'servicelicense' => new Box\Mod\Servicelicense\Service(),
        'formbuilder' => $formbuilderService,
        default => throw new RuntimeException('Unexpected service request ' . $serviceName),
    });
    $service->setDi($di);

    expect(fn () => $service->updateConfig($product, ['new_config_name' => 'end_user', 'new_config_value' => 'ACME']))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Order form fields conflict with product configuration keys: end_user');
});

test('enrich promo redemption builds invoice serie_nr from serie and nr', function (): void {
    $service = new Service();

    $repoMock = Mockery::mock(PromoRedemptionRepository::class);
    $repoMock->shouldReceive('findInvoiceSummary')->once()->with(10)->andReturn([
        'id' => 10,
        'serie' => 'INV-',
        'nr' => '42',
        'status' => 'paid',
        'created_at' => '2026-09-01 00:00:00',
    ]);

    $emMock = new class($repoMock) {
        public function __construct(private $repo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->repo;
        }
    };

    $systemService = Mockery::mock(Box\Mod\System\Service::class);
    $systemService->shouldReceive('getParamValue')->once()->with('invoice_number_padding')->andReturn('5');

    $di = container();
    $di['em'] = $emMock;
    $di['mod_service'] = $di->protect(moduleService(['system' => $systemService]));
    $service->setDi($di);

    $result = $service->enrichPromoRedemptionApiArray(['id' => 1, 'invoice_id' => 10]);

    expect($result['invoice'])->toMatchArray([
        'id' => 10,
        'serie_nr' => 'INV-00042',
        'status' => 'paid',
    ]);
});

test('enrich promo redemption falls back to invoice id for non-numeric nr', function (): void {
    $service = new Service();

    $repoMock = Mockery::mock(PromoRedemptionRepository::class);
    $repoMock->shouldReceive('findInvoiceSummary')->once()->with(10)->andReturn([
        'id' => 10,
        'serie' => 'INV-',
        'nr' => '0042-A',
        'status' => 'unpaid',
        'created_at' => '2026-09-01 00:00:00',
    ]);

    $emMock = new class($repoMock) {
        public function __construct(private $repo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->repo;
        }
    };

    $systemService = Mockery::mock(Box\Mod\System\Service::class);
    $systemService->shouldReceive('getParamValue')->once()->with('invoice_number_padding')->andReturn('5');

    $di = container();
    $di['em'] = $emMock;
    $di['mod_service'] = $di->protect(moduleService(['system' => $systemService]));
    $service->setDi($di);

    $result = $service->enrichPromoRedemptionApiArray(['id' => 1, 'invoice_id' => 10]);

    expect($result['invoice']['serie_nr'])->toBe('INV-00010');
});

test('enrich promo redemption leaves invoice serie_nr null when invoice is missing', function (): void {
    $service = new Service();

    $repoMock = Mockery::mock(PromoRedemptionRepository::class);
    $repoMock->shouldReceive('findInvoiceSummary')->once()->with(10)->andReturn(null);

    $emMock = new class($repoMock) {
        public function __construct(private $repo)
        {
        }

        public function getRepository(string $class): object
        {
            return $this->repo;
        }
    };

    $systemService = Mockery::mock(Box\Mod\System\Service::class);
    $systemService->shouldNotReceive('getParamValue');

    $di = container();
    $di['em'] = $emMock;
    $di['mod_service'] = $di->protect(moduleService(['system' => $systemService]));
    $service->setDi($di);

    $result = $service->enrichPromoRedemptionApiArray(['id' => 1, 'invoice_id' => 10]);

    expect($result['invoice'])->toMatchArray([
        'id' => 10,
        'serie_nr' => null,
        'status' => null,
    ]);
});

test('promo entity exposes automatic application fields', function (): void {
    $promo = productTestCreatePromoEntity(1);

    expect($promo->isAutoApply())->toBeFalse();
    expect($promo->getPriority())->toBe(0);
    expect($promo->isStackable())->toBeFalse();

    $promo->setAutoApply(true)->setPriority(5)->setStackable(true);

    expect($promo->isAutoApply())->toBeTrue();
    expect($promo->getPriority())->toBe(5);
    expect($promo->isStackable())->toBeTrue();

    $array = $promo->toApiArray();
    expect($array['auto_apply'])->toBeTrue();
    expect($array['priority'])->toBe(5);
    expect($array['stackable'])->toBeTrue();
});

test('getPromoStackingMode returns the configured mode', function (): void {
    $systemService = Mockery::mock(Box\Mod\System\Service::class);
    $systemService->shouldReceive('getParamValue')
        ->once()
        ->with('promo_stacking_mode', Service::STACKING_BEST_SINGLE)
        ->andReturn(Service::STACKING_STACK_ALL);

    $service = new Service();
    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['system' => $systemService]));
    $service->setDi($di);

    expect($service->getPromoStackingMode())->toBe(Service::STACKING_STACK_ALL);
});

test('getPromoStackingMode falls back to best_single for unknown values', function (): void {
    $systemService = Mockery::mock(Box\Mod\System\Service::class);
    $systemService->shouldReceive('getParamValue')->once()->andReturn('stack-everything');

    $service = new Service();
    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['system' => $systemService]));
    $service->setDi($di);

    expect($service->getPromoStackingMode())->toBe(Service::STACKING_BEST_SINGLE);
});

test('resolvePromosToApply picks the highest-value promo in best_single mode', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getPromoStackingMode')->once()->andReturn(Service::STACKING_BEST_SINGLE);

    $low = productTestCreatePromoEntity(1)->setPriority(10);
    $high = productTestCreatePromoEntity(2)->setPriority(0);

    $result = $serviceMock->resolvePromosToApply([
        ['promo' => $low, 'discount' => 5.0],
        ['promo' => $high, 'discount' => 20.0],
    ]);

    expect($result)->toHaveCount(1);
    expect($result[0]->getId())->toBe(2);
});

test('resolvePromosToApply picks the highest-priority promo in priority_first mode', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getPromoStackingMode')->once()->andReturn(Service::STACKING_PRIORITY_FIRST);

    $priority = productTestCreatePromoEntity(1)->setPriority(10);
    $valuable = productTestCreatePromoEntity(2)->setPriority(0);

    $result = $serviceMock->resolvePromosToApply([
        ['promo' => $priority, 'discount' => 5.0],
        ['promo' => $valuable, 'discount' => 20.0],
    ]);

    expect($result)->toHaveCount(1);
    expect($result[0]->getId())->toBe(1);
});

test('resolvePromosToApply stacks stackable promos with the best non-stackable one', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getPromoStackingMode')->once()->andReturn(Service::STACKING_STACK_ALL);

    $stackableSmall = productTestCreatePromoEntity(1)->setStackable(true);
    $stackableBig = productTestCreatePromoEntity(2)->setStackable(true);
    $exclusiveSmall = productTestCreatePromoEntity(3);
    $exclusiveBig = productTestCreatePromoEntity(4);

    $result = $serviceMock->resolvePromosToApply([
        ['promo' => $stackableSmall, 'discount' => 5.0],
        ['promo' => $stackableBig, 'discount' => 15.0],
        ['promo' => $exclusiveSmall, 'discount' => 3.0],
        ['promo' => $exclusiveBig, 'discount' => 8.0],
    ]);

    $ids = array_map(fn (Promo $promo): int => (int) $promo->getId(), $result);
    sort($ids);
    expect($ids)->toBe([1, 2, 4]);
    // Highest-value promo first so it becomes the order's primary promo.
    expect($result[0]->getId())->toBe(2);
});

test('resolvePromosToApply returns an empty list when nothing is eligible', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldNotReceive('getPromoStackingMode');

    expect($serviceMock->resolvePromosToApply([]))->toBe([]);
});

test('findEligibleAutoPromos returns matching promos with total discounts', function (): void {
    $client = createEntity(Client::class, ['id' => 9]);
    $product = productTestCreateProductEntity(5);
    $promo = productTestCreatePromoEntity(7)->setAutoApply(true);

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldReceive('findAutoApplyPromos')->once()->andReturn([$promo]);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getPromoRepository')->once()->andReturn($promoRepo);
    $serviceMock->shouldReceive('promoCanBeApplied')->once()->with($promo)->andReturn(true);
    $serviceMock->shouldReceive('isPromoAvailableForClientGroup')->once()->with($promo, $client)->andReturn(true);
    $serviceMock->shouldReceive('canClientUsePromo')->once()->with($client, $promo)->andReturn(true);
    $serviceMock->shouldReceive('isPromoApplicableToProduct')->once()->andReturn(true);
    $serviceMock->shouldReceive('getProductDiscount')->once()->with($product, $promo, [], true)->andReturn(12.5);

    $result = $serviceMock->findEligibleAutoPromos($client, [['product' => $product, 'config' => []]], true);

    expect($result)->toHaveCount(1);
    expect($result[0]['promo'])->toBe($promo);
    expect($result[0]['discount'])->toBe(12.5);
});

test('findEligibleAutoPromos skips promos with no applicable lines', function (): void {
    $client = createEntity(Client::class, ['id' => 9]);
    $product = productTestCreateProductEntity(5);
    $promo = productTestCreatePromoEntity(7)->setAutoApply(true);

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldReceive('findAutoApplyPromos')->once()->andReturn([$promo]);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getPromoRepository')->once()->andReturn($promoRepo);
    $serviceMock->shouldReceive('promoCanBeApplied')->once()->andReturn(true);
    $serviceMock->shouldReceive('isPromoAvailableForClientGroup')->once()->andReturn(true);
    $serviceMock->shouldReceive('canClientUsePromo')->once()->andReturn(true);
    $serviceMock->shouldReceive('isPromoApplicableToProduct')->once()->andReturn(false);
    $serviceMock->shouldNotReceive('getProductDiscount');

    expect($serviceMock->findEligibleAutoPromos($client, [['product' => $product, 'config' => []]]))->toBe([]);
});

test('getPromoRequiredProducts decodes and normalizes the bundle condition', function (): void {
    $service = new Service();

    expect($service->getPromoRequiredProducts(productTestCreatePromoEntity(1)))->toBe([]);
    expect($service->getPromoRequiredProducts(productTestCreatePromoEntity(2)->setRequiresProducts([5, '7', 0, -2, 5])))->toBe([5, 7]);
});

test('findMissingRequiredProductIds reports only the absent products', function (): void {
    $service = new Service();
    $promo = productTestCreatePromoEntity(7)->setRequiresProducts([5, 9]);

    expect($service->findMissingRequiredProductIds($promo, [5, 9, 12]))->toBe([]);
    expect($service->findMissingRequiredProductIds($promo, [5]))->toBe([9]);
    expect($service->findMissingRequiredProductIds(productTestCreatePromoEntity(8), [5]))->toBe([]);
});

test('isPromoCartConditionMet checks line products against the bundle condition', function (): void {
    $service = new Service();
    $promo = productTestCreatePromoEntity(7)->setRequiresProducts([5, 9]);

    $lines = [
        ['product' => productTestCreateProductEntity(5), 'config' => []],
        ['product' => productTestCreateProductEntity(9), 'config' => []],
    ];

    expect($service->isPromoCartConditionMet($promo, $lines))->toBeTrue();
    expect($service->isPromoCartConditionMet($promo, [$lines[0]]))->toBeFalse();
    expect($service->isPromoCartConditionMet(productTestCreatePromoEntity(8), []))->toBeTrue();
});

test('findEligibleAutoPromos skips promos whose bundle condition is unmet', function (): void {
    $client = createEntity(Client::class, ['id' => 9]);
    $product = productTestCreateProductEntity(5);
    $promo = productTestCreatePromoEntity(7)->setAutoApply(true)->setRequiresProducts([5, 9]);

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldReceive('findAutoApplyPromos')->once()->andReturn([$promo]);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getPromoRepository')->once()->andReturn($promoRepo);
    $serviceMock->shouldReceive('promoCanBeApplied')->once()->andReturn(true);
    $serviceMock->shouldReceive('isPromoAvailableForClientGroup')->once()->andReturn(true);
    $serviceMock->shouldReceive('canClientUsePromo')->once()->andReturn(true);
    $serviceMock->shouldNotReceive('getProductDiscount');

    expect($serviceMock->findEligibleAutoPromos($client, [['product' => $product, 'config' => []]]))->toBe([]);
});

test('resolvePromoReference prefers code over id and returns null when empty', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $promo = productTestCreatePromoEntity(7);

    $serviceMock->shouldReceive('findActivePromoByCode')->once()->with('CODE')->andReturn($promo);
    $serviceMock->shouldNotReceive('findPromoById');

    expect($serviceMock->resolvePromoReference('CODE', 8))->toBe($promo);
    expect($serviceMock->resolvePromoReference(null, null))->toBeNull();
    expect($serviceMock->resolvePromoReference('  ', 0))->toBeNull();
});

test('resolvePromoReference throws for unknown codes', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('findActivePromoByCode')->once()->with('NOPE')->andReturn(null);

    expect(fn () => $serviceMock->resolvePromoReference('NOPE', null))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'The promo code has expired or does not exist');
});

test('reservePromosForOrder reserves every promo and records the primary', function (): void {
    $first = productTestCreatePromoEntity(7)->setRecurring(true);
    $second = productTestCreatePromoEntity(8)->setRecurring(true);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('usePromo')->once()->with($first);
    $serviceMock->shouldReceive('usePromo')->once()->with($second);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('persist')->once();

    $di = container();
    $di['em'] = $emMock;
    $serviceMock->setDi($di);

    $order = createEntity(Order::class, ['id' => 3]);
    $serviceMock->reservePromosForOrder([$first, $second], $order);

    expect($order->getPromoId())->toBe(7);
    expect($order->isPromoRecurring())->toBeTrue();
    expect($order->getPromoUsed())->toBe(1);
});

test('reservePromosForOrder keeps a one-time primary from renewing', function (): void {
    $first = productTestCreatePromoEntity(7)->setRecurring(false);
    $second = productTestCreatePromoEntity(8)->setRecurring(true);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('usePromo')->twice();

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('persist')->once();

    $di = container();
    $di['em'] = $emMock;
    $serviceMock->setDi($di);

    $order = createEntity(Order::class, ['id' => 3]);
    $serviceMock->reservePromosForOrder([$first, $second], $order);

    expect($order->getPromoId())->toBe(7);
    expect($order->isPromoRecurring())->toBeFalse();
});

test('releaseCheckoutPromoRedemptions releases reserved rows and reports the count', function (): void {
    $promo = productTestCreatePromoEntity(7);
    $order = createEntity(Order::class, ['id' => 3]);

    $redemption = new PromoRedemption();
    $redemption->setPromo($promo)->setStatus(PromoRedemption::STATUS_RESERVED)->setPhase(PromoRedemption::PHASE_CHECKOUT);

    $redemptionRepo = Mockery::mock(PromoRedemptionRepository::class);
    $redemptionRepo->shouldReceive('findBy')->once()->andReturn([$redemption]);

    $promoRepo = Mockery::mock(PromoRepository::class);
    $promoRepo->shouldReceive('decrementUsage')->once()->with(7, 1, Mockery::type(DateTimeInterface::class));

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('flush')->once();

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getPromoRedemptionRepository')->andReturn($redemptionRepo);
    $serviceMock->shouldReceive('getPromoRepository')->andReturn($promoRepo);

    $di = container();
    $di['em'] = $emMock;
    $serviceMock->setDi($di);

    expect($serviceMock->releaseCheckoutPromoRedemptions($order, $promo, 'admin_removed'))->toBe(1);
    expect($redemption->getStatus())->toBe(PromoRedemption::STATUS_RELEASED);
});

test('releaseCheckoutPromoRedemptions returns zero when nothing is reserved', function (): void {
    $promo = productTestCreatePromoEntity(7);
    $order = createEntity(Order::class, ['id' => 3]);

    $redemptionRepo = Mockery::mock(PromoRedemptionRepository::class);
    $redemptionRepo->shouldReceive('findBy')->once()->andReturn([]);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getPromoRedemptionRepository')->once()->andReturn($redemptionRepo);
    $serviceMock->shouldNotReceive('getPromoRepository');

    $di = container();
    $serviceMock->setDi($di);

    expect($serviceMock->releaseCheckoutPromoRedemptions($order, $promo, 'admin_removed'))->toBe(0);
});

test('renewal skips a one-time primary but keeps stacked recurring promos', function (): void {
    $order = createEntity(Order::class, [
        'id' => 21,
        'promo_id' => 15,
        'promo_recurring' => false,
        'product_id' => 17,
        'discount' => 30.0,
        'currency' => 'USD',
    ]);
    $product = productTestCreateProductEntity(17)->setType('service');

    $stackedPromo = productTestCreatePromoEntity(16)->setCode('STACK')->setRecurring(true);
    $stackedRedemption = new PromoRedemption();
    $stackedRedemption->setPromo($stackedPromo)
        ->setPhase(PromoRedemption::PHASE_CHECKOUT)
        ->setStatus(PromoRedemption::STATUS_COMMITTED)
        ->setDiscountAmount(10.0);

    $redemptionRepo = Mockery::mock(PromoRedemptionRepository::class);
    $redemptionRepo->shouldReceive('findBy')
        ->once()
        ->with([
            'clientOrderId' => 21,
            'phase' => PromoRedemption::PHASE_CHECKOUT,
            'status' => PromoRedemption::STATUS_COMMITTED,
        ])
        ->andReturn([$stackedRedemption]);
    $redemptionRepo->shouldReceive('findBy')
        ->once()
        ->with([
            'clientOrderId' => 21,
            'promo' => $stackedPromo,
            'phase' => PromoRedemption::PHASE_CHECKOUT,
            'status' => PromoRedemption::STATUS_COMMITTED,
        ])
        ->andReturn([$stackedRedemption]);

    $apiGuest = new class {
        public function currency_format(array $data): string
        {
            return $data['code'] . ' ' . $data['price'];
        }
    };

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('findProductById')->andReturn($product);
    $serviceMock->shouldReceive('getPromoRedemptionRepository')->andReturn($redemptionRepo);

    $di = container();
    $di['api_guest'] = $apiGuest;
    $serviceMock->setDi($di);

    $result = $serviceMock->getRenewalPromoAdjustments($order, 100.0, 1.0);

    // The one-time primary must not repeat; only the stacked promo applies.
    expect($result)->toHaveCount(1);
    expect($result[0]['promo'])->toBe($stackedPromo);
    expect($result[0]['discount_amount'])->toEqual(10.0);
});

test('renewal splits the historical discount between primary and stacked promos', function (): void {
    $order = createEntity(Order::class, [
        'id' => 22,
        'promo_id' => 15,
        'promo_recurring' => true,
        'product_id' => 17,
        'discount' => 30.0,
        'currency' => 'USD',
    ]);
    $product = productTestCreateProductEntity(17)->setType('service');
    $primaryPromo = productTestCreatePromoEntity(15)->setCode('PRIMARY')->setRecurring(true);

    $stackedPromo = productTestCreatePromoEntity(16)->setCode('STACK')->setRecurring(true);
    $stackedRedemption = new PromoRedemption();
    $stackedRedemption->setPromo($stackedPromo)
        ->setPhase(PromoRedemption::PHASE_CHECKOUT)
        ->setStatus(PromoRedemption::STATUS_COMMITTED)
        ->setDiscountAmount(10.0);

    $redemptionRepo = Mockery::mock(PromoRedemptionRepository::class);
    $redemptionRepo->shouldReceive('findBy')
        ->once()
        ->with([
            'clientOrderId' => 22,
            'phase' => PromoRedemption::PHASE_CHECKOUT,
            'status' => PromoRedemption::STATUS_COMMITTED,
        ])
        ->andReturn([$stackedRedemption]);
    $redemptionRepo->shouldReceive('findBy')
        ->once()
        ->with([
            'clientOrderId' => 22,
            'promo' => $primaryPromo,
            'phase' => PromoRedemption::PHASE_CHECKOUT,
            'status' => PromoRedemption::STATUS_COMMITTED,
        ])
        ->andReturn([]);
    $redemptionRepo->shouldReceive('findBy')
        ->once()
        ->with([
            'clientOrderId' => 22,
            'promo' => $stackedPromo,
            'phase' => PromoRedemption::PHASE_CHECKOUT,
            'status' => PromoRedemption::STATUS_COMMITTED,
        ])
        ->andReturn([$stackedRedemption]);

    $apiGuest = new class {
        public function currency_format(array $data): string
        {
            return $data['code'] . ' ' . $data['price'];
        }
    };

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('findProductById')->andReturn($product);
    $serviceMock->shouldReceive('findPromoById')->once()->with(15)->andReturn($primaryPromo);
    $serviceMock->shouldReceive('getPromoRedemptionRepository')->andReturn($redemptionRepo);

    $di = container();
    $di['api_guest'] = $apiGuest;
    $serviceMock->setDi($di);

    $result = $serviceMock->getRenewalPromoAdjustments($order, 100.0, 1.0);

    // Primary owns the remainder (30 - 10), stacked keeps its share.
    expect($result)->toHaveCount(2);
    expect($result[0]['promo'])->toBe($primaryPromo);
    expect($result[0]['discount_amount'])->toEqual(20.0);
    expect($result[1]['promo'])->toBe($stackedPromo);
    expect($result[1]['discount_amount'])->toEqual(10.0);
});

test('renewal excludes a stacked one-time discount from a recurring primary', function (): void {
    $order = createEntity(Order::class, [
        'id' => 23,
        'promo_id' => 15,
        'promo_recurring' => true,
        'product_id' => 17,
        'discount' => 100.0,
        'currency' => 'USD',
    ]);
    $product = productTestCreateProductEntity(17)->setType('service');
    $primaryPromo = productTestCreatePromoEntity(15)->setCode('RECURRING')->setRecurring(true);
    $primaryRedemption = new PromoRedemption();
    $primaryRedemption->setPromo($primaryPromo)
        ->setPhase(PromoRedemption::PHASE_CHECKOUT)
        ->setStatus(PromoRedemption::STATUS_COMMITTED)
        ->setDiscountAmount(60.0);

    $oneTimePromo = productTestCreatePromoEntity(16)->setCode('ONETIME')->setRecurring(false);
    $oneTimeRedemption = new PromoRedemption();
    $oneTimeRedemption->setPromo($oneTimePromo)
        ->setPhase(PromoRedemption::PHASE_CHECKOUT)
        ->setStatus(PromoRedemption::STATUS_COMMITTED)
        ->setDiscountAmount(40.0);

    $redemptionRepo = Mockery::mock(PromoRedemptionRepository::class);
    $redemptionRepo->shouldReceive('findBy')
        ->once()
        ->with([
            'clientOrderId' => 23,
            'phase' => PromoRedemption::PHASE_CHECKOUT,
            'status' => PromoRedemption::STATUS_COMMITTED,
        ])
        ->andReturn([$primaryRedemption, $oneTimeRedemption]);
    $redemptionRepo->shouldReceive('findBy')
        ->once()
        ->with([
            'clientOrderId' => 23,
            'promo' => $primaryPromo,
            'phase' => PromoRedemption::PHASE_CHECKOUT,
            'status' => PromoRedemption::STATUS_COMMITTED,
        ])
        ->andReturn([$primaryRedemption]);

    $apiGuest = new class {
        public function currency_format(array $data): string
        {
            return $data['code'] . ' ' . $data['price'];
        }
    };

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('findProductById')->andReturn($product);
    $serviceMock->shouldReceive('findPromoById')->once()->with(15)->andReturn($primaryPromo);
    $serviceMock->shouldReceive('getPromoRedemptionRepository')->andReturn($redemptionRepo);

    $di = container();
    $di['api_guest'] = $apiGuest;
    $serviceMock->setDi($di);

    $result = $serviceMock->getRenewalPromoAdjustments($order, 100.0, 1.0);

    expect($result)->toHaveCount(1);
    expect($result[0]['promo'])->toBe($primaryPromo);
    expect($result[0]['discount_amount'])->toEqual(60.0);
});

test('renewal treats a recorded zero primary discount as available', function (): void {
    $order = createEntity(Order::class, [
        'id' => 24,
        'promo_id' => 15,
        'promo_recurring' => true,
        'product_id' => 17,
        'discount' => 40.0,
        'currency' => 'USD',
    ]);
    $product = productTestCreateProductEntity(17)->setType('service');
    $primaryPromo = productTestCreatePromoEntity(15)->setCode('RECURRING')->setRecurring(true);
    $primaryRedemption = new PromoRedemption();
    $primaryRedemption->setPromo($primaryPromo)
        ->setPhase(PromoRedemption::PHASE_CHECKOUT)
        ->setStatus(PromoRedemption::STATUS_COMMITTED)
        ->setDiscountAmount(0.0);

    $oneTimePromo = productTestCreatePromoEntity(16)->setCode('ONETIME')->setRecurring(false);
    $oneTimeRedemption = new PromoRedemption();
    $oneTimeRedemption->setPromo($oneTimePromo)
        ->setPhase(PromoRedemption::PHASE_CHECKOUT)
        ->setStatus(PromoRedemption::STATUS_COMMITTED)
        ->setDiscountAmount(40.0);

    $redemptionRepo = Mockery::mock(PromoRedemptionRepository::class);
    $redemptionRepo->shouldReceive('findBy')
        ->once()
        ->with([
            'clientOrderId' => 24,
            'phase' => PromoRedemption::PHASE_CHECKOUT,
            'status' => PromoRedemption::STATUS_COMMITTED,
        ])
        ->andReturn([$primaryRedemption, $oneTimeRedemption]);
    $redemptionRepo->shouldReceive('findBy')
        ->once()
        ->with([
            'clientOrderId' => 24,
            'promo' => $primaryPromo,
            'phase' => PromoRedemption::PHASE_CHECKOUT,
            'status' => PromoRedemption::STATUS_COMMITTED,
        ])
        ->andReturn([$primaryRedemption]);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('findProductById')->andReturn($product);
    $serviceMock->shouldReceive('findPromoById')->once()->with(15)->andReturn($primaryPromo);
    $serviceMock->shouldReceive('getPromoRedemptionRepository')->andReturn($redemptionRepo);

    $result = $serviceMock->getRenewalPromoAdjustments($order, 100.0, 1.0);

    expect($result)->toBe([]);
});

test('transferReservedPromoRedemptionsForOrders moves reservations to the new invoice', function (): void {
    $replacement = createEntity(Invoice::class, ['id' => 11]);

    $carried = new PromoRedemption();
    $carried->setClientOrderId(42)
        ->setInvoiceId(10)
        ->setStatus(PromoRedemption::STATUS_RESERVED);

    $redemptionRepo = Mockery::mock(PromoRedemptionRepository::class);
    $redemptionRepo->shouldReceive('findBy')
        ->once()
        ->with([
            'clientOrderId' => [42],
            'status' => PromoRedemption::STATUS_RESERVED,
        ])
        ->andReturn([$carried]);

    $emMock = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $emMock->shouldReceive('flush')->once();

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('getPromoRedemptionRepository')->andReturn($redemptionRepo);

    $di = container();
    $di['em'] = $emMock;
    $serviceMock->setDi($di);

    expect($serviceMock->transferReservedPromoRedemptionsForOrders([42, 42], $replacement))->toBe(1);
    expect($carried->getInvoiceId())->toBe(11);
});

test('transferReservedPromoRedemptionsForOrders does nothing without orders', function (): void {
    $replacement = createEntity(Invoice::class, ['id' => 11]);

    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldNotReceive('getPromoRedemptionRepository');

    $serviceMock->setDi(container());

    expect($serviceMock->transferReservedPromoRedemptionsForOrders([], $replacement))->toBe(0);
});

/**
 * @return array{0: Service, 1: Order}
 */
function freeDomainRenewalService(array $domainConfig, array $hostingOrders, array $productsById, ?int $paidThrough = null): array
{
    $domainOrder = createEntity(Order::class, array_merge([
        'id' => 20,
        'clientId' => 7,
        'productId' => 3,
        'groupId' => 'group-1',
        'status' => Order::STATUS_ACTIVE,
        'period' => '1Y',
        'expiresAt' => new DateTimeImmutable('2030-01-01 00:00:00'),
        'config' => $domainConfig,
    ]));

    $orderRepo = Mockery::mock(OrderRepository::class);
    $orderRepo->shouldReceive('find')->with(20)->andReturn($domainOrder);
    $orderRepo->shouldReceive('findBy')->withAnyArgs()->andReturnUsing(
        fn (array $criteria): array => array_values(array_filter(
            $hostingOrders,
            fn (Order $candidate): bool => in_array($candidate->getStatus(), (array) ($criteria['status'] ?? []), true)
                && $candidate->getGroupId() === ($criteria['groupId'] ?? null)
                && (int) $candidate->getClientId() === (int) ($criteria['clientId'] ?? 0)
        ))
    );

    $productRepo = Mockery::mock(ProductRepository::class);
    $productRepo->shouldReceive('find')->withAnyArgs()->andReturnUsing(fn (int $id): ?Product => $productsById[$id] ?? null);

    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('contains')->andReturn(false);
    $em->shouldReceive('getRepository')->with(Order::class)->andReturn($orderRepo);
    $em->shouldReceive('getRepository')->with(Product::class)->andReturn($productRepo);

    $di = container();
    $di['em'] = $em;
    $di['period'] = $di->protect(fn (string $code): FOSSBilling\Core\Period => new FOSSBilling\Core\Period($code));
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('fetchOne')->andReturn($paidThrough === null ? false : (string) $paidThrough);
    $em->shouldReceive('getConnection')->byDefault()->andReturn($connection);

    $service = new Service();
    $service->setDi($di);

    return [$service, $domainOrder];
}

function freeRenewalHostingProduct(array $settings): Product
{
    return createEntity(Product::class, [
        'id' => 5,
        'type' => Service::HOSTING,
        'config' => $settings,
    ]);
}

function freeRenewalHostingOrder(array $overrides = []): Order
{
    return createEntity(Order::class, array_merge([
        'id' => 21,
        'clientId' => 7,
        'productId' => 5,
        'groupId' => 'group-1',
        'status' => Order::STATUS_ACTIVE,
        'period' => '1Y',
        'expiresAt' => new DateTimeImmutable('2031-01-01 00:00:00'),
        'config' => ['domain' => ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com']],
    ], $overrides));
}

test('a registered domain renews free while its hosting is active', function (): void {
    [$service] = freeDomainRenewalService(
        ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com'],
        [freeRenewalHostingOrder()],
        [5 => freeRenewalHostingProduct(['free_domain_renewals' => true, 'free_domain' => true, 'free_tlds' => ['.com'], 'free_domain_periods' => ['1Y']])],
    );

    expect($service->hasFreeDomainRenewal(20))->toBeTrue();
});

test('a transferred domain renews free while its hosting is active', function (): void {
    [$service] = freeDomainRenewalService(
        ['action' => 'transfer', 'transfer_sld' => 'example', 'transfer_tld' => '.com'],
        [freeRenewalHostingOrder(['config' => ['domain' => ['action' => 'transfer', 'transfer_sld' => 'example', 'transfer_tld' => '.com']]])],
        [5 => freeRenewalHostingProduct(['free_domain_renewals' => true, 'free_transfer' => true])],
    );

    expect($service->hasFreeDomainRenewal(20))->toBeTrue();
});

test('a domain renews free while its hosting is suspended', function (): void {
    [$service] = freeDomainRenewalService(
        ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com'],
        [freeRenewalHostingOrder(['status' => Order::STATUS_SUSPENDED])],
        [5 => freeRenewalHostingProduct(['free_domain_renewals' => true, 'free_domain' => true, 'free_tlds' => [], 'free_domain_periods' => ['1Y']])],
    );

    expect($service->hasFreeDomainRenewal(20))->toBeTrue();
});

test('a domain pays the TLD price once its hosting ends', function (): void {
    [$service] = freeDomainRenewalService(
        ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com'],
        [freeRenewalHostingOrder(['status' => Order::STATUS_CANCELED])],
        [5 => freeRenewalHostingProduct(['free_domain_renewals' => true, 'free_domain' => true, 'free_tlds' => [], 'free_domain_periods' => ['1Y']])],
    );

    expect($service->hasFreeDomainRenewal(20))->toBeFalse();
});

test('a domain pays the TLD price when renewals are not enabled', function (): void {
    [$service] = freeDomainRenewalService(
        ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com'],
        [freeRenewalHostingOrder()],
        [5 => freeRenewalHostingProduct(['free_domain' => true, 'free_tlds' => [], 'free_domain_periods' => ['1Y']])],
    );

    expect($service->hasFreeDomainRenewal(20))->toBeFalse();
});

test('a domain pays the TLD price for a TLD outside the free list', function (): void {
    [$service] = freeDomainRenewalService(
        ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.net'],
        [freeRenewalHostingOrder(['config' => ['domain' => ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.net']]])],
        [5 => freeRenewalHostingProduct(['free_domain_renewals' => true, 'free_domain' => true, 'free_tlds' => ['.com'], 'free_domain_periods' => ['1Y']])],
    );

    expect($service->hasFreeDomainRenewal(20))->toBeFalse();
});

test('a transfer pays the TLD price without free transfers', function (): void {
    [$service] = freeDomainRenewalService(
        ['action' => 'transfer', 'transfer_sld' => 'example', 'transfer_tld' => '.com'],
        [freeRenewalHostingOrder(['config' => ['domain' => ['action' => 'transfer', 'transfer_sld' => 'example', 'transfer_tld' => '.com']]])],
        [5 => freeRenewalHostingProduct(['free_domain_renewals' => true])],
    );

    expect($service->hasFreeDomainRenewal(20))->toBeFalse();
});

test('a domain pays the TLD price when the hosting period does not qualify', function (): void {
    [$service] = freeDomainRenewalService(
        ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com'],
        [freeRenewalHostingOrder(['period' => '1M'])],
        [5 => freeRenewalHostingProduct(['free_domain_renewals' => true, 'free_domain' => true, 'free_tlds' => [], 'free_domain_periods' => ['1Y']])],
    );

    expect($service->hasFreeDomainRenewal(20))->toBeFalse();
});

test('a domain without a hosting order in its group pays the TLD price', function (): void {
    [$service] = freeDomainRenewalService(
        ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com'],
        [],
        [],
    );

    expect($service->hasFreeDomainRenewal(20))->toBeFalse();
});

test('a non-domain order never renews free', function (): void {
    [$service] = freeDomainRenewalService(
        ['action' => 'owndomain', 'owndomain_sld' => 'example', 'owndomain_tld' => '.com'],
        [freeRenewalHostingOrder()],
        [5 => freeRenewalHostingProduct(['free_domain_renewals' => true, 'free_domain' => true, 'free_tlds' => [], 'free_domain_periods' => ['1Y']])],
    );

    expect($service->hasFreeDomainRenewal(20))->toBeFalse();
});

test('free domain renewal is bounded by the paid hosting term', function (): void {
    [$service, $domain] = freeDomainRenewalService(
        ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com'],
        [freeRenewalHostingOrder()],
        [5 => freeRenewalHostingProduct(['free_domain_renewals' => true, 'free_domain' => true, 'free_tlds' => ['.com'], 'free_domain_periods' => ['1Y']])],
    );

    expect($service->hasFreeDomainRenewal(20))->toBeTrue();
    $domain->setExpiresAt(new DateTimeImmutable('2031-01-01 00:00:00'));
    expect($service->hasFreeDomainRenewal(20))->toBeFalse();
    $domain->setExpiresAt(new DateTimeImmutable('2030-01-01 00:00:00'));
    $domain->setPeriod('2Y');
    expect($service->hasFreeDomainRenewal(20))->toBeFalse();
});

test('free domain renewals consume hosting terms even when renewal dates reset to today', function (): void {
    $config = ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com'];
    $hosting = [freeRenewalHostingOrder(['expiresAt' => new DateTimeImmutable('2032-01-01 00:00:00')])];
    $products = [5 => freeRenewalHostingProduct(['free_domain_renewals' => true, 'free_domain' => true, 'free_tlds' => ['.com'], 'free_domain_periods' => ['1Y']])];
    [$service] = freeDomainRenewalService($config, $hosting, $products, (new DateTimeImmutable('2032-01-01 00:00:00'))->getTimestamp());
    $service->getDi()['mod_config'] = $service->getDi()->protect(fn (): array => ['order_renewal_logic' => 'from_today']);

    expect($service->hasFreeDomainRenewal(20))->toBeFalse();
});

test('free renewal offer exists before hosting payment and is consumed only after payment', function (): void {
    $hosting = freeRenewalHostingOrder(['expiresAt' => new DateTimeImmutable('2030-01-01 00:00:00')]);
    [$service] = freeDomainRenewalService(
        ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com'],
        [$hosting],
        [5 => freeRenewalHostingProduct(['free_domain_renewals' => true, 'free_domain' => true, 'free_tlds' => ['.com'], 'free_domain_periods' => ['1Y']])],
    );
    expect($service->isFreeDomainRenewalOffered(20))->toBeTrue()->and($service->hasFreeDomainRenewal(20))->toBeFalse();
    $hosting->setExpiresAt(new DateTimeImmutable('2031-01-01 00:00:00'));
    expect($service->hasFreeDomainRenewal(20))->toBeTrue();
});

test('hosting renewed moments before an overdue domain covers the same calendar term', function (string $logic): void {
    $hosting = freeRenewalHostingOrder(['expiresAt' => (new DateTimeImmutable('today noon'))->modify('+1 year -1 minute')]);
    [$service, $domain] = freeDomainRenewalService(
        ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com'],
        [$hosting],
        [5 => freeRenewalHostingProduct(['free_domain_renewals' => true, 'free_domain' => true, 'free_tlds' => ['.com'], 'free_domain_periods' => ['1Y']])],
    );
    $domain->setExpiresAt((new DateTimeImmutable())->modify('-1 day'));
    $service->getDi()['mod_config'] = $service->getDi()->protect(fn (): array => ['order_renewal_logic' => $logic]);
    expect($service->hasFreeDomainRenewal(20))->toBeTrue();
})->with(['from_today', 'from_greater']);

test('renewal draft pruning releases promo reservations only for that order and invoice', function (): void {
    $redemption = (new PromoRedemption())->setPhase(PromoRedemption::PHASE_RENEWAL)->setStatus(PromoRedemption::STATUS_RESERVED);
    $repo = Mockery::mock(PromoRedemptionRepository::class);
    $repo->shouldReceive('findBy')->once()->with(['clientOrderId' => 10, 'status' => PromoRedemption::STATUS_RESERVED, 'invoiceId' => 11])->andReturn([$redemption]);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getRepository')->with(PromoRedemption::class)->andReturn($repo);
    $em->shouldReceive('flush')->once();
    $service = new Service();
    $di = container();
    $di['em'] = $em;
    $service->setDi($di);
    $service->releaseReservedPromoRedemptionsForOrder(createEntity(Order::class, ['id' => 10]), 'renewal_cancellation_hold', 11);
    expect($redemption->getStatus())->toBe(PromoRedemption::STATUS_RELEASED)
        ->and($redemption->getReleaseReason())->toBe('renewal_cancellation_hold');
});

test('domain waits for eligible paid hosting setup across invoices without granting the term', function (string $invoiceStatus, string $taskStatus, bool $matchingDomain, int $invoiceOwner, bool $pending, string $paidPeriod = '1Y'): void {
    $hosting = freeRenewalHostingOrder([
        'status' => Order::STATUS_FAILED_RENEW,
        'config' => ['domain' => ['action' => 'register', 'register_sld' => $matchingDomain ? 'example' : 'other', 'register_tld' => '.com']],
    ]);
    [$service] = freeDomainRenewalService(
        ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com'], [$hosting],
        [5 => freeRenewalHostingProduct(['free_domain_renewals' => true, 'free_domain' => true, 'free_tlds' => ['.com'], 'free_domain_periods' => ['1Y']])]
    );
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE client_order_meta (client_order_id INTEGER, name TEXT, value TEXT)');
    $db->executeStatement('CREATE TABLE client_order (id INTEGER PRIMARY KEY, client_id INTEGER, group_id TEXT, expires_at TEXT, status TEXT, period TEXT, product_id INTEGER, config TEXT)');
    $db->insert('client_order', ['id' => 21, 'client_id' => 7, 'group_id' => 'group-1', 'expires_at' => '2030-01-01', 'status' => 'failed_renew', 'period' => '1Y', 'product_id' => 5, 'config' => json_encode($hosting->getConfig(), JSON_THROW_ON_ERROR)]);
    $db->executeStatement('CREATE TABLE product (id INTEGER PRIMARY KEY, type TEXT, config TEXT)');
    $offer = ['free_domain_renewals' => true, 'free_domain' => true, 'free_tlds' => ['.com'], 'free_domain_periods' => ['1Y']];
    $db->insert('product', ['id' => 5, 'type' => 'hosting', 'config' => json_encode($offer, JSON_THROW_ON_ERROR)]);
    $db->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, client_id INTEGER, status TEXT)');
    $db->executeStatement('CREATE TABLE invoice_item (id INTEGER PRIMARY KEY, invoice_id INTEGER, type TEXT, task TEXT, rel_id TEXT, order_id INTEGER, status TEXT, period TEXT)');
    $db->insert('invoice', ['id' => 10, 'client_id' => 7, 'status' => 'paid']);
    $db->insert('invoice_item', ['invoice_id' => 10, 'type' => 'order', 'task' => 'renew', 'rel_id' => '20', 'status' => 'pending_setup']);
    $db->insert('invoice', ['id' => 99, 'client_id' => $invoiceOwner, 'status' => $invoiceStatus]);
    $db->insert('invoice_item', ['id' => 99, 'invoice_id' => 99, 'type' => 'order', 'task' => 'renew', 'rel_id' => $pending ? '20' : '21', 'order_id' => $pending ? 21 : null, 'status' => $taskStatus, 'period' => $paidPeriod]);
    $service->getDi()['em']->shouldReceive('getConnection')->byDefault()->andReturn($db);
    expect($service->freeDomainRenewalState(20))->toBe(['until' => null, 'pending' => $pending]);
    if ($invoiceStatus === 'unpaid' && $matchingDomain && $invoiceOwner === 7) {
        $db->update('invoice', ['status' => 'paid'], ['id' => 99]);
        expect($service->freeDomainRenewalState(20))->toBe(['until' => null, 'pending' => true]);
    }
    if ($pending) {
        $outcome = ['client_order_id' => 21, 'name' => 'paid_renewal_outcome_99'];
        $db->insert('client_order_meta', $outcome + ['value' => 'pending']);
        expect($service->freeDomainRenewalState(20))->toBe(['until' => null, 'pending' => false]);
        $db->update('client_order_meta', ['value' => 'retry'], $outcome);
        expect($service->freeDomainRenewalState(20))->toBe(['until' => null, 'pending' => true]);
        $db->update('client_order_meta', ['value' => 'completed'], $outcome);
        expect($service->freeDomainRenewalState(20))->toBe(['until' => null, 'pending' => false]);
        $db->update('invoice_item', ['status' => 'executed'], ['invoice_id' => 99]);
        $db->update('client_order', ['status' => 'active', 'expires_at' => '2031-01-01'], ['id' => 21]);
        expect($service->freeDomainRenewalState(20))->toBe(['until' => (new DateTimeImmutable('2031-01-01'))->getTimestamp(), 'pending' => false]);
        $db->update('product', ['config' => json_encode(['free_domain_renewals' => false] + $offer, JSON_THROW_ON_ERROR)], ['id' => 5]);
        expect($service->freeDomainRenewalState(20))->toBe(['until' => null, 'pending' => false]);
        $db->update('product', ['config' => json_encode($offer, JSON_THROW_ON_ERROR)], ['id' => 5]);
        // The managed hosting order still has its original billing period and domain.
        $db->update('client_order', ['period' => '1M'], ['id' => 21]);
        expect($hosting->getPeriod())->toBe('1Y')
            ->and($service->freeDomainRenewalState(20))->toBe(['until' => null, 'pending' => false]);
        $db->update('client_order', ['period' => '1Y', 'config' => '{}'], ['id' => 21]);
        expect($service->freeDomainRenewalState(20))->toBe(['until' => null, 'pending' => false]);
    }
})->with([
    'linked hosting on another paid invoice' => ['paid', 'pending_setup', true, 7, true],
    'newly paid hosting awaiting activation' => ['paid', 'pending_payment', true, 7, true],
    'paid hosting item that is too short' => ['paid', 'pending_setup', true, 7, false, '1M'],
    'unpaid hosting invoice' => ['unpaid', 'pending_setup', true, 7, false],
    'executed hosting item' => ['paid', 'executed', true, 7, false],
    'failed hosting item' => ['paid', 'failed', true, 7, false],
    'unrelated domain' => ['paid', 'pending_setup', false, 7, false],
    'another client invoice' => ['paid', 'pending_setup', true, 8, false],
]);

test('a domain order renews for the years of its period', function (?string $period, ?int $years): void {
    $service = new Service();
    $di = container();
    $di['period'] = $di->protect(fn (string $code): FOSSBilling\Core\Period => new FOSSBilling\Core\Period($code));
    $service->setDi($di);

    $order = createEntity(Order::class, ['period' => $period]);

    expect($service->getDomainRenewalYears($order))->toBe($years);
})->with([
    'years' => ['2Y', 2],
    'one year' => ['1Y', 1],
    'whole years in months' => ['24M', 2],
    'part of a year' => ['6M', null],
    'weeks' => ['2W', null],
    'no period' => [null, null],
    'empty' => ['', null],
    'invalid' => ['XY', null],
]);

test('a domain renewal config uses the years of the order period', function (?string $period, string $expectedPeriod): void {
    $service = new Service();
    $di = container();
    $di['period'] = $di->protect(fn (string $code): FOSSBilling\Core\Period => new FOSSBilling\Core\Period($code));
    $service->setDi($di);

    $order = createEntity(Order::class, [
        'period' => $period,
        'config' => ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com', 'period' => '1Y'],
    ]);

    $config = $service->getDomainRenewalConfig($order);

    expect($config['period'])->toBe($expectedPeriod)
        ->and($config['register_sld'])->toBe('example');
})->with([
    'two years' => ['2Y', '2Y'],
    'one year' => ['1Y', '1Y'],
    'whole years in months' => ['24M', '2Y'],
    'part of a year keeps config' => ['6M', '1Y'],
    'no period keeps config' => [null, '1Y'],
]);
