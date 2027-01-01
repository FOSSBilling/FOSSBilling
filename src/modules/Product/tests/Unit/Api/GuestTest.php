<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use Box\Mod\Product\Api\Guest;
use Box\Mod\Product\Entity\Product;
use Box\Mod\Product\Entity\ProductPayment;
use Box\Mod\Product\Service;

use function Tests\Helpers\container;

test('gets dependency injection container', function (): void {
    $api = apiEndpoint(new Guest());
    $di = container();
    $api->setDi($di);
    $getDi = $api->getDi();
    expect($getDi)->toBe($di);
});

test('gets product with id', function (): void {
    $api = apiEndpoint(new Guest());
    $data = ['id' => 1];

    $model = new Product();

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('findOneActiveById')->atLeast()->once()->andReturn($model);
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn([]);

    $di = container();
    $api->setDi($di);
    $api->setService($serviceMock);
    $result = $api->get($data);
    expect($result)->toBeArray();
});

test('gets product with id zero without falling back to slug', function (): void {
    $api = apiEndpoint(new Guest());
    $model = new Product();

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('findOneActiveById')->once()->with(0)->andReturn($model);
    $serviceMock->shouldReceive('toApiArray')->once()->andReturn([]);

    $di = container();
    $api->setDi($di);
    $api->setService($serviceMock);
    $result = $api->get(['id' => 0, 'slug' => 'fallback']);
    expect($result)->toBeArray();
});

test('gets product with slug', function (): void {
    $api = apiEndpoint(new Guest());
    $data = ['slug' => 'product/1'];

    $model = new Product();

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('findOneActiveBySlug')->atLeast()->once()->andReturn($model);
    $serviceMock->shouldReceive('toApiArray')->atLeast()->once()->andReturn([]);

    $di = container();
    $api->setDi($di);
    $api->setService($serviceMock);
    $result = $api->get($data);
    expect($result)->toBeArray();
});

test('throws exception when product not found', function (): void {
    $api = apiEndpoint(new Guest());
    $data = ['slug' => 'product/1'];

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('findOneActiveBySlug')->atLeast()->once()->andReturn(null);

    $di = container();
    $api->setDi($di);
    $api->setService($serviceMock);

    expect(fn () => $api->get($data))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Product not found');
});

test('gets paginated product list', function (): void {
    $api = apiEndpoint(new Guest());
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('getPaginatedProducts')
        ->once()
        ->with(['status' => 'enabled', 'show_hidden' => false])
        ->andReturn(['list' => []]);

    $api->setService($serviceMock);
    $result = $api->get_list([]);
    expect($result)->toBeArray();
});

test('gets product pairs', function (): void {
    $api = apiEndpoint(new Guest());
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('getPairs')
        ->once()
        ->with(['products_only' => true, 'active_only' => true, 'status' => 'enabled', 'show_hidden' => false])
        ->andReturn([]);

    $api->setService($serviceMock);
    $result = $api->get_pairs([]);
    expect($result)->toBeArray();
});

test('gets category list', function (): void {
    $api = apiEndpoint(new Guest());
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('getPaginatedProductCategories')
        ->once()
        ->with(['status' => 'enabled'])
        ->andReturn(['list' => []]);

    $api->setService($serviceMock);
    $result = $api->category_get_list([]);
    expect($result)->toBeArray();
});

test('gets category pairs', function (): void {
    $api = apiEndpoint(new Guest());
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('getEnabledVisibleProductCategoryPairs')->atLeast()->once()->andReturn([]);

    $api->setService($serviceMock);
    $result = $api->category_get_pairs([]);
    expect($result)->toBeArray();
});

test('returns legacy timestamps from the guest product serializer', function (): void {
    $product = new Product();
    $product->setProductPayment(new ProductPayment());
    $product->setCreatedAt(new DateTimeImmutable('2026-07-19T10:00:00+05:30'));
    $product->setUpdatedAt(null);

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('findOneActiveById')->once()->with(1)->andReturn($product);

    $api = apiEndpoint(new Guest());
    $api->setService($service);

    expect($api->get(['id' => 1]))->toMatchArray([
        'created_at' => '2026-07-19 10:00:00',
        'updated_at' => null,
    ]);
});
