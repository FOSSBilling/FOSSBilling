<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use Box\Mod\Servicedomain\Api\Guest;
use Box\Mod\Servicedomain\Service;
use FOSSBilling\Http\ApiResponseFactory;
use Symfony\Component\HttpFoundation\Response;

use function Tests\Helpers\container;

test('gets tlds', function (): void {
    $guestApi = apiEndpoint(new Guest());
    $api = apiEndpoint(new Guest());
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('tldToApiArray')
        ->atLeast()->once()
        ->andReturn([]);

    $guestApi->setService($serviceMock);

    $dbMock = Mockery::mock('\Box_Database');
    $dbMock->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn([new Model_Tld()]);

    $di = container();
    $di['db'] = $dbMock;

    $guestApi->setDi($di);

    $result = $guestApi->tlds([]);
    expect($result)->toBeArray();
    expect($result[0])->toBeArray();
});

test('gets pricing', function (): void {
    $guestApi = apiEndpoint(new Guest());
    $api = apiEndpoint(new Guest());
    $tld = new Model_Tld();
    $tld->loadBean(new Tests\Helpers\DummyBean());
    $tld->active = true;
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('tldFindOneByTld')
        ->atLeast()->once()
        ->andReturn($tld);
    $serviceMock->shouldReceive('tldToApiArray')
        ->atLeast()->once()
        ->andReturn([]);

    $di = container();
    $guestApi->setDi($di);
    $guestApi->setService($serviceMock);

    $data = [
        'tld' => '.com',
    ];

    $result = $guestApi->pricing($data);
    expect($result)->toBeArray();
});

test('throws exception when getting pricing for tld not found', function (): void {
    $guestApi = apiEndpoint(new Guest());
    $api = apiEndpoint(new Guest());
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('tldFindOneByTld')
        ->atLeast()->once()
        ->andReturn(null);
    $serviceMock->shouldReceive('tldToApiArray')
        ->never();

    $validatorMock = Mockery::mock(FOSSBilling\Validate::class);

    $di = container();
    $di['validator'] = $validatorMock;
    $guestApi->setDi($di);
    $guestApi->setService($serviceMock);

    $data = [
        'tld' => '.com',
    ];

    expect(fn () => $guestApi->pricing($data))
        ->toThrow(FOSSBilling\InformationException::class);
});

test('throws exception when getting pricing for inactive tld', function (): void {
    $guestApi = apiEndpoint(new Guest());
    $tld = new Model_Tld();
    $tld->loadBean(new Tests\Helpers\DummyBean());
    $tld->active = false;
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('tldFindOneByTld')
        ->once()
        ->andReturn($tld);
    $serviceMock->shouldReceive('tldToApiArray')
        ->never();

    $di = container();
    $guestApi->setDi($di);
    $guestApi->setService($serviceMock);

    $data = [
        'tld' => '.com',
    ];

    expect(fn () => $guestApi->pricing($data))
        ->toThrow(FOSSBilling\InformationException::class, 'TLD is not active.');
});

test('checks domain availability', function (): void {
    $guestApi = apiEndpoint(new Guest());
    $api = apiEndpoint(new Guest());
    $tld = new Model_Tld();
    $tld->loadBean(new Tests\Helpers\DummyBean());
    $tld->active = true;
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('tldFindOneByTld')
        ->atLeast()->once()
        ->andReturn($tld);
    $serviceMock->shouldReceive('isDomainAvailable')
        ->atLeast()->once()
        ->andReturn(true);

    $guestApi->setService($serviceMock);

    $validatorMock = Mockery::mock(FOSSBilling\Validate::class);
    $validatorMock->shouldReceive('isSldValid')
        ->atLeast()->once()
        ->andReturn(true);

    $di = container();
    $di['validator'] = $validatorMock;
    $guestApi->setDi($di);

    $data = [
        'tld' => '.com',
        'sld' => 'example',
    ];

    $result = $guestApi->check($data);
    expect($result)->toBeTrue();
});

test('invalid sld error carries the raw domain value', function (): void {
    $guestApi = apiEndpoint(new Guest());
    $validatorMock = Mockery::mock(FOSSBilling\Validate::class);
    $validatorMock->shouldReceive('isSldValid')
        ->atLeast()->once()
        ->andReturn(false);

    $di = container();
    $di['validator'] = $validatorMock;
    $guestApi->setDi($di);

    expect(fn (): bool => $guestApi->check(['tld' => '.com', 'sld' => 'ex&ample']))
        ->toThrow(FOSSBilling\InformationException::class, 'Domain ex&ample is invalid');
});

test('throws exception when checking sld not valid', function (): void {
    $guestApi = apiEndpoint(new Guest());
    $api = apiEndpoint(new Guest());
    $validatorMock = Mockery::mock(FOSSBilling\Validate::class);
    $validatorMock->shouldReceive('isSldValid')
        ->atLeast()->once()
        ->andReturn(false);

    $di = container();
    $di['validator'] = $validatorMock;
    $guestApi->setDi($di);

    $data = [
        'tld' => '.com',
        'sld' => 'example',
    ];

    expect(fn (): bool => $guestApi->check($data))
        ->toThrow(function (FOSSBilling\InformationException $e): void {
            expect($e->getCode())->toBe(0);
        });
});

test('throws exception when checking tld not found', function (): void {
    $guestApi = apiEndpoint(new Guest());
    $api = apiEndpoint(new Guest());
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('tldFindOneByTld')
        ->atLeast()->once()
        ->andReturn(null);
    $serviceMock->shouldReceive('isDomainAvailable')
        ->never();

    $guestApi->setService($serviceMock);

    $validatorMock = Mockery::mock(FOSSBilling\Validate::class);
    $validatorMock->shouldReceive('isSldValid')
        ->atLeast()->once()
        ->andReturn(true);

    $di = container();
    $di['validator'] = $validatorMock;
    $guestApi->setDi($di);

    $data = [
        'tld' => '.com',
        'sld' => 'example',
    ];

    expect(fn (): bool => $guestApi->check($data))
        ->toThrow(function (FOSSBilling\InformationException $e): void {
            expect($e->getCode())->toBe(0);
        });
});

test('reports a taken domain with its own error code', function (): void {
    $guestApi = apiEndpoint(new Guest());
    $api = apiEndpoint(new Guest());
    $tld = new Model_Tld();
    $tld->loadBean(new Tests\Helpers\DummyBean());
    $tld->active = true;
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('tldFindOneByTld')
        ->atLeast()->once()
        ->andReturn($tld);
    $serviceMock->shouldReceive('isDomainAvailable')
        ->atLeast()->once()
        ->andReturn(false);

    $guestApi->setService($serviceMock);

    $validatorMock = Mockery::mock(FOSSBilling\Validate::class);
    $validatorMock->shouldReceive('isSldValid')
        ->atLeast()->once()
        ->andReturn(true);

    $di = container();
    $di['validator'] = $validatorMock;
    $guestApi->setDi($di);

    $data = [
        'tld' => '.com',
        'sld' => 'example',
    ];

    try {
        $guestApi->check($data);
        $this->fail('Expected exception was not thrown');
    } catch (FOSSBilling\InformationException $exception) {
        expect($exception->getMessage())->toBe('Domain is not available.')
            ->and($exception->getCode())->toBe(708);

        $response = (new ApiResponseFactory())->create(null, $exception);
        expect($response->getStatusCode())->toBe(Response::HTTP_OK)
            ->and(json_decode((string) $response->getContent(), true))->toBe([
                'result' => null,
                'error' => ['message' => 'Domain is not available.', 'code' => 708],
            ]);
    }
});

test('throws exception when checking an inactive tld', function (): void {
    $guestApi = apiEndpoint(new Guest());
    $tld = new Model_Tld();
    $tld->loadBean(new Tests\Helpers\DummyBean());
    $tld->active = false;

    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('tldFindOneByTld')
        ->once()
        ->andReturn($tld);
    $serviceMock->shouldReceive('isDomainAvailable')
        ->never();

    $validatorMock = Mockery::mock(FOSSBilling\Validate::class);
    $validatorMock->shouldReceive('isSldValid')
        ->once()
        ->andReturn(true);

    $di = container();
    $di['validator'] = $validatorMock;
    $guestApi->setDi($di);
    $guestApi->setService($serviceMock);

    expect(fn (): bool => $guestApi->check(['tld' => '.com', 'sld' => 'example']))
        ->toThrow(function (FOSSBilling\InformationException $e): void {
            expect($e->getCode())->toBe(0);
            expect($e->getMessage())->toBe('Domain availability could not be determined. TLD is not active.');
        });
});

test('checks if domain can be transferred', function (): void {
    $guestApi = apiEndpoint(new Guest());
    $api = apiEndpoint(new Guest());
    $tld = new Model_Tld();
    $tld->loadBean(new Tests\Helpers\DummyBean());
    $tld->active = true;
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('tldFindOneByTld')
        ->atLeast()->once()
        ->andReturn($tld);
    $serviceMock->shouldReceive('canBeTransferred')
        ->atLeast()->once()
        ->andReturn(true);

    $validatorMock = Mockery::mock(FOSSBilling\Validate::class);

    $di = container();
    $di['validator'] = $validatorMock;
    $guestApi->setDi($di);

    $guestApi->setService($serviceMock);

    $data = [
        'tld' => '.com',
        'sld' => 'example',
    ];

    $result = $guestApi->can_be_transferred($data);
    expect($result)->toBeTrue();
});

test('throws exception when checking transfer for tld not found', function (): void {
    $guestApi = apiEndpoint(new Guest());
    $api = apiEndpoint(new Guest());
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('tldFindOneByTld')
        ->atLeast()->once()
        ->andReturn(null);
    $serviceMock->shouldReceive('canBeTransferred')
        ->never();

    $validatorMock = Mockery::mock(FOSSBilling\Validate::class);

    $di = container();
    $di['validator'] = $validatorMock;
    $guestApi->setDi($di);
    $guestApi->setService($serviceMock);

    $data = [
        'tld' => '.com',
        'sld' => 'example',
    ];

    expect(fn (): bool => $guestApi->can_be_transferred($data))
        ->toThrow(function (FOSSBilling\InformationException $e): void {
            expect($e->getCode())->toBe(0);
        });
});

test('reports a refused transfer with its own error code', function (): void {
    $guestApi = apiEndpoint(new Guest());
    $api = apiEndpoint(new Guest());
    $tld = new Model_Tld();
    $tld->loadBean(new Tests\Helpers\DummyBean());
    $tld->active = true;
    $serviceMock = Mockery::mock(Service::class);
    $serviceMock->shouldReceive('tldFindOneByTld')
        ->atLeast()->once()
        ->andReturn($tld);
    $serviceMock->shouldReceive('canBeTransferred')
        ->atLeast()->once()
        ->andReturn(false);

    $validatorMock = Mockery::mock(FOSSBilling\Validate::class);

    $di = container();
    $di['validator'] = $validatorMock;
    $guestApi->setDi($di);
    $guestApi->setService($serviceMock);

    $data = [
        'tld' => '.com',
        'sld' => 'example',
    ];

    try {
        $guestApi->can_be_transferred($data);
        $this->fail('Expected exception was not thrown');
    } catch (FOSSBilling\InformationException $exception) {
        expect($exception->getMessage())->toBe('Domain cannot be transferred.')
            ->and($exception->getCode())->toBe(711);

        $response = (new ApiResponseFactory())->create(null, $exception);
        expect($response->getStatusCode())->toBe(Response::HTTP_OK)
            ->and(json_decode((string) $response->getContent(), true))->toBe([
                'result' => null,
                'error' => ['message' => 'Domain cannot be transferred.', 'code' => 711],
            ]);
    }
});

test('omits timestamps from the guest TLD pricing response', function (): void {
    $tld = new Model_Tld();
    $tld->loadBean(new Tests\Helpers\DummyBean());
    $tld->active = true;
    $tld->tld = '.com';
    $tld->created_at = '2026-07-19 10:00:00';
    $tld->updated_at = '2026-07-19 10:01:00';

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('tldFindOneByTld')->once()->with('.com')->andReturn($tld);
    $api = apiEndpoint(new Guest());
    $api->setService($service);

    expect($api->pricing(['tld' => '.com']))->toHaveKey('tld', '.com')
        ->not->toHaveKey('created_at')
        ->not->toHaveKey('updated_at');
});
