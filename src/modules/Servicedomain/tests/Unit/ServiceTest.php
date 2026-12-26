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
use Box\Mod\Order\Service as OrderService;
use Box\Mod\Servicedomain\Entity\ServiceDomain;
use Box\Mod\Servicedomain\Entity\Tld;
use Box\Mod\Servicedomain\Entity\TldRegistrar;
use Box\Mod\Servicedomain\Repository\DomainRepository;
use Box\Mod\Servicedomain\Repository\TldRegistrarRepository;
use Box\Mod\Servicedomain\Repository\TldRepository;
use Box\Mod\Servicedomain\Service;
use Box\Mod\System\Service as SystemService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

use function Tests\Helpers\container;
use function Tests\Helpers\createEntity;
use function Tests\Helpers\cryptMock;
use function Tests\Helpers\setEntityId;

class ServicedomainServiceSyncProbe extends Service
{
    public function syncWhoisPublic(ServiceDomain $model, Order $order): void
    {
        $this->syncWhois($model, $order);
    }
}

afterEach(function (): void {
    Mockery::close();
});

test('gets dependency injection container', function (): void {
    $service = new Service();
    $di = container();
    $service->setDi($di);
    $getDi = $service->getDi();
    expect($getDi)->toBe($di);
});

test('gets cart product title', function (array $data, string $expected): void {
    $service = new Service();
    $product = (new Box\Mod\Product\Entity\Product())->setTitle('Example.com Registration');

    $result = $service->getCartProductTitle($product, $data);

    expect($result)->toBe($expected);
})->with([
    [
        [
            'action' => 'register',
            'register_tld' => '.com',
            'register_sld' => 'example',
        ],
        'Domain registration (example.com)',
    ],
    [
        [
            'action' => 'transfer',
            'transfer_tld' => '.com',
            'transfer_sld' => 'example',
        ],
        'Domain transfer (example.com)',
    ],
    [
        [
            'action' => 'owndomain',
            'owndomain_tld' => '.com',
            'owndomain_sld' => 'example',
        ],
        'Domain (example.com)',
    ],
    [
        [
            'action' => 'owndomain',
            'owndomain_tld' => '.' . str_repeat('a', 230),
            'owndomain_sld' => 'example',
        ],
        'Example.com Registration',
    ],
    [
        [],
        'Example.com Registration',
    ],
]);

test('generates order title with domain name', function (array $config, ?string $expected): void {
    $service = new Service();

    expect($service->generateOrderTitle($config))->toBe($expected);
})->with([
    [
        ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com'],
        'Domain registration (example.com)',
    ],
    [
        ['action' => 'transfer', 'transfer_sld' => 'example', 'transfer_tld' => '.com'],
        'Domain transfer (example.com)',
    ],
    [
        ['action' => 'owndomain', 'owndomain_sld' => 'example', 'owndomain_tld' => '.com'],
        'Domain (example.com)',
    ],
    [
        ['action' => 'owndomain', 'domain' => ['owndomain_sld' => 'example', 'owndomain_tld' => '.com']],
        'Domain (example.com)',
    ],
    [
        ['action' => 'owndomain', 'owndomain_sld' => 'example', 'owndomain_tld' => '.' . str_repeat('a', 230)],
        null,
    ],
    [
        ['action' => 'register'],
        null,
    ],
]);

test('gets renewal title with domain name', function (): void {
    $service = new Service();

    expect($service->getRenewalTitle(['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com']))
        ->toBe('Domain renewal (example.com)');
    expect($service->getRenewalTitle(['action' => 'transfer', 'transfer_sld' => 'example', 'transfer_tld' => '.com']))
        ->toBe('Domain renewal (example.com)');
    expect($service->getRenewalTitle(['action' => 'register']))
        ->toBeNull();
    expect($service->getRenewalTitle(['action' => 'owndomain', 'owndomain_sld' => 'example', 'owndomain_tld' => '.' . str_repeat('a', 230)]))
        ->toBeNull();
});

test('throws exception for invalid order data action', function (): void {
    $service = new Service();
    $validatorMock = Mockery::mock(FOSSBilling\Core\Validation\Validator::class);
    $validatorMock->shouldReceive('checkRequiredParamsForArray')
        ->atLeast()->once();

    $di = container();
    $di['validator'] = $validatorMock;
    $service->setDi($di);

    $data = [
        'action' => 'NonExistingAction',
    ];

    expect(fn () => $service->validateOrderData($data))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class);
});

test('validateOrderData accepts an optional product argument', function (): void {
    $service = new Service();
    $validatorMock = Mockery::mock(FOSSBilling\Core\Validation\Validator::class);
    $validatorMock->shouldReceive('checkRequiredParamsForArray')
        ->atLeast()->once();

    $di = container();
    $di['validator'] = $validatorMock;
    $service->setDi($di);

    $data = [
        'action' => 'NonExistingAction',
    ];

    expect(fn () => $service->validateOrderData($data, new Box\Mod\Product\Entity\Product()))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class);
});

test('throws exception for transfer order data with invalid tld', function (array $data, array $isSldValidArr, array $tldFindOneByTldArr, array $canBeTransferred): void {
    $service = new Service();
    $validatorMock = Mockery::mock(FOSSBilling\Core\Validation\Validator::class);
    $validatorMock->shouldReceive('isSldValid')
        ->{$isSldValidArr['called']}()
        ->andReturn($isSldValidArr['returns']);
    $validatorMock->shouldReceive('checkRequiredParamsForArray')
        ->zeroOrMoreTimes();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('tldFindOneByTld')
        ->{$tldFindOneByTldArr['called']}()
        ->andReturn($tldFindOneByTldArr['returns']);
    $serviceMock->shouldReceive('canBeTransferred')
        ->{$canBeTransferred['called']}()
        ->andReturn($canBeTransferred['returns']);

    $di = container();
    $di['validator'] = $validatorMock;
    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->validateOrderData($data))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class);
})->with(function () {
    $tldModel = new Tld();
    $tldModel->setTld('.com');
    $tldModel->setActive(true);

    return [
        [
            [
                'action' => 'transfer',
                'transfer_sld' => 'example',
                'transfer_tld' => '.com',
            ],
            ['called' => 'atLeast', 'returns' => true],
            ['called' => 'atLeast', 'returns' => null],
            ['called' => 'never', 'returns' => true],
        ],
        [
            [
                'action' => 'transfer',
                'transfer_sld' => 'example',
                'transfer_tld' => '.com',
            ],
            ['called' => 'atLeast', 'returns' => true],
            ['called' => 'atLeast', 'returns' => $tldModel],
            ['called' => 'atLeast', 'returns' => false],
        ],
    ];
});

test('throws exception when a tld requires a transfer code and none is provided', function (?string $transferCode): void {
    $tldModel = new Tld();
    $tldModel->setTld('.com');
    $tldModel->setActive(true);
    $tldModel->setRequireTransferCode(true);

    $data = [
        'action' => 'transfer',
        'transfer_sld' => 'example',
        'transfer_tld' => '.com',
    ];
    if ($transferCode !== null) {
        $data['transfer_code'] = $transferCode;
    }

    $validatorMock = Mockery::mock(FOSSBilling\Core\Validation\Validator::class);
    $validatorMock->shouldReceive('isSldValid')->atLeast()->once()->andReturn(true);
    $validatorMock->shouldReceive('checkRequiredParamsForArray')->zeroOrMoreTimes();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('tldFindOneByTld')->atLeast()->once()->andReturn($tldModel);
    $serviceMock->shouldReceive('canBeTransferred')->atLeast()->once()->andReturn(true);

    $di = container();
    $di['validator'] = $validatorMock;
    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->validateOrderData($data))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'A transfer code (EPP/auth code) is required to transfer example.com');
})->with([
    'missing entirely' => [null],
    'blank string' => [''],
    'whitespace only' => ['   '],
]);

test('accepts a transfer order data when the transfer code requirement is satisfied', function (bool $requireTransferCode, ?string $transferCode): void {
    $tldModel = new Tld();
    $tldModel->setTld('.com');
    $tldModel->setActive(true);
    $tldModel->setRequireTransferCode($requireTransferCode);

    $data = [
        'action' => 'transfer',
        'transfer_sld' => 'example',
        'transfer_tld' => '.com',
    ];
    if ($transferCode !== null) {
        $data['transfer_code'] = $transferCode;
    }

    $validatorMock = Mockery::mock(FOSSBilling\Core\Validation\Validator::class);
    $validatorMock->shouldReceive('isSldValid')->atLeast()->once()->andReturn(true);
    $validatorMock->shouldReceive('checkRequiredParamsForArray')->zeroOrMoreTimes();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('tldFindOneByTld')->atLeast()->once()->andReturn($tldModel);
    $serviceMock->shouldReceive('canBeTransferred')->atLeast()->once()->andReturn(true);

    $di = container();
    $di['validator'] = $validatorMock;
    $serviceMock->setDi($di);

    $serviceMock->validateOrderData($data);

    expect($data['period'])->toBe('1Y');
})->with([
    'code required and provided' => [true, 'EPPCODE123'],
    'code not required and omitted' => [false, null],
]);

test('throws exception for register order data with invalid tld', function (array $data, array $isSldValidArr, array $tldFindOneByTldArr, array $isDomainAvailable): void {
    $service = new Service();
    $validatorMock = Mockery::mock(FOSSBilling\Core\Validation\Validator::class);
    $validatorMock->shouldReceive('isSldValid')
        ->{$isSldValidArr['called']}()
        ->andReturn($isSldValidArr['returns']);
    $validatorMock->shouldReceive('checkRequiredParamsForArray')
        ->zeroOrMoreTimes();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('tldFindOneByTld')
        ->{$tldFindOneByTldArr['called']}()
        ->andReturn($tldFindOneByTldArr['returns']);
    $serviceMock->shouldReceive('isDomainAvailable')
        ->{$isDomainAvailable['called']}()
        ->andReturn($isDomainAvailable['returns']);

    $di = container();
    $di['validator'] = $validatorMock;
    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->validateOrderData($data))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class);
})->with(function () {
    $tldModel = new Tld();
    $tldModel->setTld('.com');
    $tldModel->setMinYears(2);
    $tldModel->setActive(true);

    return [
        [
            [
                'action' => 'register',
                'register_sld' => 'example',
                'register_years' => 2,
                'register_tld' => '.com',
            ],
            ['called' => 'atLeast', 'returns' => true],
            ['called' => 'atLeast', 'returns' => null],
            ['called' => 'never', 'returns' => true],
        ],
        [
            [
                'action' => 'register',
                'register_sld' => 'example',
                'register_years' => $tldModel->getMinYears() - 1,
                'register_tld' => '.com',
            ],
            ['called' => 'atLeast', 'returns' => true],
            ['called' => 'atLeast', 'returns' => $tldModel],
            ['called' => 'never', 'returns' => true],
        ],
        [
            [
                'action' => 'register',
                'register_sld' => 'example',
                'register_tld' => '.com',
                'register_years' => 2,
            ],
            ['called' => 'atLeast', 'returns' => true],
            ['called' => 'atLeast', 'returns' => $tldModel],
            ['called' => 'atLeast', 'returns' => false],
        ],
    ];
});

test('rejects a registration period outside the tld allowed periods list', function (): void {
    $tldModel = new Tld();
    $tldModel->setTld('.com');
    $tldModel->setMinYears(1);
    $tldModel->setPeriods('1,2,5');
    $tldModel->setActive(true);

    $data = [
        'action' => 'register',
        'register_sld' => 'example',
        'register_years' => 3,
        'register_tld' => '.com',
    ];

    $validatorMock = Mockery::mock(FOSSBilling\Core\Validation\Validator::class);
    $validatorMock->shouldReceive('isSldValid')->atLeast()->once()->andReturn(true);
    $validatorMock->shouldReceive('checkRequiredParamsForArray')->zeroOrMoreTimes();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('tldFindOneByTld')->atLeast()->once()->andReturn($tldModel);

    $di = container();
    $di['validator'] = $validatorMock;
    $serviceMock->setDi($di);

    expect(fn () => $serviceMock->validateOrderData($data))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class);
});

test('accepts a registration period within the tld allowed periods list', function (): void {
    $tldModel = new Tld();
    $tldModel->setTld('.com');
    $tldModel->setMinYears(1);
    $tldModel->setPeriods('1,2,5');
    $tldModel->setActive(true);

    $data = [
        'action' => 'register',
        'register_sld' => 'example',
        'register_years' => 5,
        'register_tld' => '.com',
    ];

    $validatorMock = Mockery::mock(FOSSBilling\Core\Validation\Validator::class);
    $validatorMock->shouldReceive('isSldValid')->atLeast()->once()->andReturn(true);
    $validatorMock->shouldReceive('checkRequiredParamsForArray')->zeroOrMoreTimes();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('tldFindOneByTld')->atLeast()->once()->andReturn($tldModel);
    $serviceMock->shouldReceive('isDomainAvailable')->atLeast()->once()->andReturn(true);

    $di = container();
    $di['validator'] = $validatorMock;
    $serviceMock->setDi($di);

    $serviceMock->validateOrderData($data);

    expect($data['period'])->toBe('5Y');
});

test('validates additional registrant fields for domain orders', function (string $action): void {
    $tld = new Tld();
    $tld->setTld('.com');
    $tld->setActive(true);
    $tld->setAdditionalFields([
        ['key' => 'kind', 'label' => 'Registrant type', 'type' => 'select', 'required' => true, 'options' => [
            ['value' => 'individual', 'label' => 'Individual'],
            ['value' => 'company', 'label' => 'Company', 'requires' => ['number', 'acknowledged']],
        ]],
        ['key' => 'number', 'label' => 'Company number', 'type' => 'text', 'required' => false],
        ['key' => 'acknowledged', 'label' => 'Acknowledgement', 'type' => 'checkbox', 'required' => false],
    ]);

    $validator = Mockery::mock(FOSSBilling\Core\Validation\Validator::class);
    $validator->shouldReceive('checkRequiredParamsForArray');
    $validator->shouldReceive('isSldValid')->andReturn(true);

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('tldFindOneByTld')->with('.com')->andReturn($tld);
    $service->shouldReceive('isDomainAvailable', 'canBeTransferred')->andReturn(true);
    $di = container();
    $di['validator'] = $validator;
    $service->setDi($di);

    $order = ['action' => $action, $action . '_sld' => 'example', $action . '_tld' => '.com', 'register_years' => 1];
    $data = $order + ['additional_fields' => ['kind' => 'company']];
    expect(fn () => $service->validateOrderData($data))->toThrow('Registrant field Company number is required.');

    $data['additional_fields']['number'] = ' 123 ';
    $data['additional_fields']['acknowledged'] = '0';
    expect(fn () => $service->validateOrderData($data))->toThrow('Registrant field Acknowledgement is required.');

    $data['additional_fields']['acknowledged'] = '1';
    $data['additional_fields']['unknown'] = 'discarded';
    $service->validateOrderData($data);
    expect($data['additional_fields'])->toBe(['kind' => 'company', 'number' => '123', 'acknowledged' => true]);
    $service->validateOrderData($data);
    expect($data['additional_fields']['acknowledged'])->toBeTrue();

    $data = $order + ['additional_fields' => ['kind' => 'crafted']];
    expect(fn () => $service->validateOrderData($data))->toThrow('Invalid value for registrant field Registrant type.');

    $data = $order + ['additional_fields' => ['kind' => 'individual']];
    $service->validateOrderData($data);
    expect($data['additional_fields'])->toBe(['kind' => 'individual']);
})->with(['register', 'transfer']);

test('rejects a crafted order for an inactive tld before contacting the registrar', function (string $action): void {
    $validatorMock = Mockery::mock(FOSSBilling\Core\Validation\Validator::class);
    $validatorMock->shouldReceive('checkRequiredParamsForArray')->atLeast()->once();
    $validatorMock->shouldReceive('isSldValid')->once()->andReturnTrue();

    $tld = new Tld();
    $tld->setTld('.com');
    $tld->setActive(false);
    $tld->setMinYears(1);

    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('tldFindOneByTld')->once()->andReturn($tld);
    $service->shouldReceive('isDomainAvailable')->never();
    $service->shouldReceive('canBeTransferred')->never();

    $di = container();
    $di['validator'] = $validatorMock;
    $service->setDi($di);

    $data = $action === 'register'
        ? ['action' => 'register', 'register_sld' => 'example', 'register_tld' => '.com', 'register_years' => 1]
        : ['action' => 'transfer', 'transfer_sld' => 'example', 'transfer_tld' => '.com'];

    expect(fn () => $service->validateOrderData($data))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'TLD is not active');
})->with(['register', 'transfer']);

test('creates action', function (int|string $registerYears): void {
    $service = new Service();
    $tldModel = new Tld();
    $tldModel->setRegistrar(new TldRegistrar());

    $data = [
        'action' => 'register',
        'register_sld' => 'example',
        'register_tld' => '.com',
        'register_years' => $registerYears,
        'ns2' => 'custom-ns2.example.com',
    ];

    $orderServiceMock = Mockery::mock(OrderService::class);
    $orderServiceMock->shouldReceive('getConfig')
        ->atLeast()->once()
        ->andReturn($data);

    $nameservers = [
        'nameserver_1' => 'ns1.example.com',
        'nameserver_2' => 'ns2.example.com',
        'nameserver_3' => 'ns3.example.com',
        'nameserver_4' => 'ns4.example.com',
    ];
    $systemServiceMock = Mockery::mock(SystemService::class);
    $systemServiceMock->shouldReceive('getNameservers')
        ->atLeast()->once()
        ->andReturn($nameservers);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('tldFindOneByTld')
        ->atLeast()->once()
        ->andReturn($tldModel);
    $serviceMock->shouldReceive('validateOrderData');

    $client = createEntity(Box\Mod\Client\Entity\Client::class, [
        'first_name' => 'first_name',
        'last_name' => 'last_name',
        'email' => 'client@example.com',
        'company' => 'company',
        'address_1' => 'address_1',
        'address_2' => 'address_2',
        'country' => 'country',
        'city' => 'city',
        'state' => 'state',
        'postcode' => 'postcode',
        'phone_cc' => 'phone_cc',
        'phone' => 'phone',
    ]);

    $clientRepo = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
    $clientRepo->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn($client);

    $di = container();
    $di['mod_service'] = $di->protect(function ($name) use ($orderServiceMock, $systemServiceMock) {
        if ($name == 'order') {
            return $orderServiceMock;
        }

        return $systemServiceMock;
    });
    $di['em']->shouldReceive('getRepository')->with(Box\Mod\Client\Entity\Client::class)->andReturn($clientRepo);

    $serviceMock->setDi($di);

    $order = createEntity(Order::class, ['client_id' => 1]);

    $result = $serviceMock->action_create($order);
    expect($result)->toBeInstanceOf(ServiceDomain::class);
    expect($result->getNs2())->toBe('custom-ns2.example.com');
    expect($result->getPeriod())->toBe(2);
})->with([
    'int register_years' => [2],
    'string register_years' => ['2'],
]);

test('throws exception when creating action with missing nameservers', function (): void {
    $service = new Service();
    $tldModel = new Tld();
    $tldModel->setRegistrar(new TldRegistrar());

    $data = [
        'action' => 'register',
        'register_sld' => 'example',
        'register_tld' => '.com',
        'register_years' => 2,
    ];

    $orderServiceMock = Mockery::mock(OrderService::class);
    $orderServiceMock->shouldReceive('getConfig')
        ->atLeast()->once()
        ->andReturn($data);

    $systemServiceMock = Mockery::mock(SystemService::class);
    $systemServiceMock->shouldReceive('getNameservers')
        ->atLeast()->once()
        ->andReturn([]);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('validateOrderData')
        ->atLeast()->once();

    $di = container();
    $di['mod_service'] = $di->protect(function ($name) use ($orderServiceMock, $systemServiceMock) {
        if ($name == 'order') {
            return $orderServiceMock;
        }

        return $systemServiceMock;
    });
    $serviceMock->setDi($di);

    $order = createEntity(Order::class, ['client_id' => 1]);

    expect(fn () => $serviceMock->action_create($order))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class);
});

test('activates action', function (string $action, string $registerDomainCalled, string $transferDomainCalled, bool $retry): void {
    $service = new Service();

    $domainModel = new ServiceDomain();
    $domainModel->setRegistrar(new TldRegistrar());
    $domainModel->setAction($action);
    $domainModel->setClientId(1);
    $domainModel->setContactFirstName('Old');
    $domainModel->setContactLastName('Contact');
    $domainModel->setContactEmail('old@example.test');
    $domainModel->setContactCompany('Old Co');
    $domainModel->setContactAddress1('Old street');
    $domainModel->setContactAddress2('Suite 1');
    $domainModel->setContactCountry('US');
    $domainModel->setContactCity('Old city');
    $domainModel->setContactState('Old state');
    $domainModel->setContactPostcode('10001');
    $domainModel->setContactPhoneCc('44');
    $domainModel->setContactPhone('02079460000');

    $orderServiceMock = Mockery::mock(OrderService::class);
    $orderServiceMock->shouldReceive('getOrderService')
        ->atLeast()->once()
        ->andReturn($domainModel);

    $fields = ['registry_acknowledgement' => true];
    $hasFields = Mockery::on(fn (Registrar_Domain $domain): bool => $domain->getAdditionalFields() === $fields);
    $registrarAdapterMock = Mockery::mock('Registrar_Adapter_Custom');
    $registrarAdapterMock->shouldReceive('registerDomain')
        ->with($hasFields)->{$registerDomainCalled}();
    $registrarAdapterMock->shouldReceive('transferDomain')
        ->with($hasFields)->{$transferDomainCalled}();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_getD')
        ->atLeast()->once()
        ->andReturnUsing(function (ServiceDomain $domain) use ($registrarAdapterMock, $retry): array {
            expect($domain->getContactFirstName())->toBe($retry ? 'Corrected' : 'Old')
                ->and($domain->getContactLastName())->toBe($retry ? 'Person' : 'Contact')
                ->and($domain->getContactEmail())->toBe($retry ? 'corrected@example.test' : 'old@example.test')
                ->and($domain->getContactCompany())->toBe($retry ? 'Corrected Co' : 'Old Co')
                ->and($domain->getContactAddress1())->toBe($retry ? 'Corrected street' : 'Old street')
                ->and($domain->getContactAddress2())->toBe($retry ? 'Suite 2' : 'Suite 1')
                ->and($domain->getContactCountry())->toBe($retry ? 'IE' : 'US')
                ->and($domain->getContactCity())->toBe($retry ? 'Corrected city' : 'Old city')
                ->and($domain->getContactState())->toBe($retry ? 'Corrected state' : 'Old state')
                ->and($domain->getContactPostcode())->toBe($retry ? 'D02 X123' : '10001')
                ->and($domain->getContactPhoneCc())->toBe($retry ? '353' : '44')
                ->and($domain->getContactPhone())->toBe($retry ? '15550100' : '02079460000');

            return [new Registrar_Domain(), $registrarAdapterMock];
        });
    $serviceMock->shouldReceive('syncWhois')
        ->atLeast()->once()
        ->andReturn(null);

    $di = container();
    if ($retry) {
        $client = (new Box\Mod\Client\Entity\Client())
            ->setFirstName('Corrected')
            ->setLastName('Person')
            ->setEmail('corrected@example.test')
            ->setCompany('Corrected Co')
            ->setAddress1('Corrected street')
            ->setAddress2('Suite 2')
            ->setCountry('IE')
            ->setCity('Corrected city')
            ->setState('Corrected state')
            ->setPostcode('D02 X123')
            ->setPhoneCc('353')
            ->setPhone('15550100');
        $clientRepository = Mockery::mock(Doctrine\ORM\EntityRepository::class);
        $clientRepository->shouldReceive('find')->once()->with(1)->andReturn($client);
        $di['em']->shouldReceive('getRepository')->with(Box\Mod\Client\Entity\Client::class)->andReturn($clientRepository);
    } else {
        $di['em']->shouldNotReceive('getRepository');
    }
    $di['mod_service'] = $di->protect(fn ($name) => $orderServiceMock);
    $serviceMock->setDi($di);

    $order = createEntity(Order::class, [
        'client_id' => 1,
        'config' => ['additional_fields' => $fields],
        'status' => $retry ? Order::STATUS_FAILED_SETUP : Order::STATUS_PENDING_SETUP,
    ]);
    $result = $serviceMock->action_activate($order);
    expect($result)->toBeInstanceOf(ServiceDomain::class);
})->with([
    ['register', 'atLeast', 'never', false],
    ['register', 'atLeast', 'never', true],
    ['transfer', 'never', 'atLeast', false],
    ['transfer', 'never', 'atLeast', true],
]);

test('throws exception when activating without order service', function (): void {
    $service = new Service();
    $orderServiceMock = Mockery::mock(OrderService::class);
    $orderServiceMock->shouldReceive('getOrderService')
        ->atLeast()->once()
        ->andReturn(null);

    $di = container();
    $di['mod_service'] = $di->protect(fn ($name) => $orderServiceMock);
    $service->setDi($di);

    $order = createEntity(Order::class, ['client_id' => 1]);

    expect(fn (): ServiceDomain => $service->action_activate($order))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class);
});

test('renews action', function (): void {
    $service = new Service();
    $domainModel = new ServiceDomain();
    $domainModel->setRegistrar(new TldRegistrar());
    $domainModel->setAction('register');

    $orderServiceMock = Mockery::mock(OrderService::class);
    $orderServiceMock->shouldReceive('getOrderService')
        ->atLeast()->once()
        ->andReturn($domainModel);

    $registrarAdapterMock = Mockery::mock('Registrar_Adapter_Custom');
    $registrarAdapterMock->shouldReceive('renewDomain')
        ->atLeast()->once();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_getD')
        ->atLeast()->once()
        ->andReturn([new Registrar_Domain(), $registrarAdapterMock]);
    $serviceMock->shouldReceive('syncWhois')
        ->atLeast()->once();

    $productServiceMock = Mockery::mock(Box\Mod\Product\Service::class);
    $productServiceMock->shouldReceive('getDomainRenewalYears')->once()->andReturnNull();

    $di = container();
    $di['mod_service'] = $di->protect(fn ($name) => $name === 'Product' ? $productServiceMock : $orderServiceMock);
    $serviceMock->setDi($di);

    $order = createEntity(Order::class, ['client_id' => 1]);
    $result = $serviceMock->action_renew($order);

    expect($result)->toBeTrue();
});

test('renews a domain for the years of its order', function (): void {
    $domainModel = new ServiceDomain();
    $domainModel->setRegistrar(new TldRegistrar());
    $domainModel->setAction('register');
    $domainModel->setPeriod(1);

    $orderServiceMock = Mockery::mock(OrderService::class);
    $orderServiceMock->shouldReceive('getOrderService')->andReturn($domainModel);

    $productServiceMock = Mockery::mock(Box\Mod\Product\Service::class);
    $productServiceMock->shouldReceive('getDomainRenewalYears')->once()->andReturn(2);

    $registrarAdapterMock = Mockery::mock('Registrar_Adapter_Custom');
    $registrarAdapterMock->shouldReceive('renewDomain')->once();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_getD')->once()->andReturnUsing(function (ServiceDomain $model) use ($registrarAdapterMock): array {
        expect($model->getPeriod())->toBe(2);

        return [(new Registrar_Domain())->setRegistrationPeriod($model->getPeriod()), $registrarAdapterMock];
    });
    $serviceMock->shouldReceive('syncWhois')->once();

    $di = container();
    $di['em']->shouldReceive('flush')->once();
    $di['mod_service'] = $di->protect(fn ($name) => $name === 'Product' ? $productServiceMock : $orderServiceMock);
    $serviceMock->setDi($di);

    $order = createEntity(Order::class, ['client_id' => 1, 'period' => '2Y']);

    expect($serviceMock->action_renew($order))->toBeTrue()
        ->and($domainModel->getPeriod())->toBe(2);
});

test('throws exception when renewing without order service', function (): void {
    $service = new Service();
    $orderServiceMock = Mockery::mock(OrderService::class);
    $orderServiceMock->shouldReceive('getOrderService')
        ->atLeast()->once()
        ->andReturn(null);

    $di = container();
    $di['mod_service'] = $di->protect(fn ($name) => $orderServiceMock);
    $service->setDi($di);

    $order = createEntity(Order::class, ['id' => 1, 'client_id' => 1]);

    expect(fn (): bool => $service->action_renew($order))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class);
});

test('suspends action', function (): void {
    $service = new Service();
    $order = createEntity(Order::class);
    $result = $service->action_suspend($order);
    expect($result)->toBeTrue();
});

test('unsuspends action', function (): void {
    $service = new Service();
    $order = createEntity(Order::class);
    $result = $service->action_unsuspend($order);
    expect($result)->toBeTrue();
});

test('cancels action', function (): void {
    $service = new Service();

    $domainModel = new ServiceDomain();
    $domainModel->setRegistrar(new TldRegistrar());
    $domainModel->setAction('register');

    $orderServiceMock = Mockery::mock(OrderService::class);
    $orderServiceMock->shouldReceive('getOrderService')
        ->atLeast()->once()
        ->andReturn($domainModel);

    $registrarAdapterMock = Mockery::mock('Registrar_Adapter_Custom');
    $registrarAdapterMock->shouldReceive('deleteDomain')
        ->atLeast()->once();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_getD')
        ->atLeast()->once()
        ->andReturn([new Registrar_Domain(), $registrarAdapterMock]);

    $di = container();
    $di['mod_service'] = $di->protect(fn ($name) => $orderServiceMock);
    $serviceMock->setDi($di);

    $order = createEntity(Order::class, ['client_id' => 1]);
    $result = $serviceMock->action_cancel($order);

    expect($result)->toBeTrue();
});

test('throws exception when canceling without order service', function (): void {
    $service = new Service();
    $orderServiceMock = Mockery::mock(OrderService::class);
    $orderServiceMock->shouldReceive('getOrderService')
        ->atLeast()->once()
        ->andReturn(null);

    $di = container();
    $di['mod_service'] = $di->protect(fn ($name) => $orderServiceMock);
    $service->setDi($di);

    $order = createEntity(Order::class, ['id' => 1, 'client_id' => 1]);

    expect(fn (): bool => $service->action_cancel($order))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class);
});

test('uncancels action', function (): void {
    $service = new Service();
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('action_activate')
        ->atLeast()->once()
        ->andReturn(new ServiceDomain());

    $order = createEntity(Order::class, ['client_id' => 1]);
    $result = $serviceMock->action_uncancel($order);

    expect($result)->toBeTrue();
});

test('deletes action', function (): void {
    $service = new Service();

    $domainModel = new ServiceDomain();
    $domainModel->setRegistrar(new TldRegistrar());
    $domainModel->setAction('register');

    $orderServiceMock = Mockery::mock(OrderService::class);
    $orderServiceMock->shouldReceive('getOrderService')
        ->atLeast()->once()
        ->andReturn($domainModel);

    $registrarAdapterMock = Mockery::mock('Registrar_Adapter_Custom');
    $registrarAdapterMock->shouldReceive('deleteDomain')
        ->atLeast()->once();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_getD')
        ->atLeast()->once()
        ->andReturn([new Registrar_Domain(), $registrarAdapterMock]);

    $di = container();
    $di['mod_service'] = $di->protect(fn ($name) => $orderServiceMock);
    $serviceMock->setDi($di);

    $order = createEntity(Order::class, ['status' => Order::STATUS_ACTIVE]);
    $result = $serviceMock->action_delete($order);

    expect($result)->toBeNull();
});

test('updates nameservers', function (): void {
    $service = new Service();
    $registrarAdapterMock = Mockery::mock('Registrar_Adapter_Custom');
    $registrarAdapterMock->shouldReceive('modifyNs')
        ->atLeast()->once();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_getD')
        ->atLeast()->once()
        ->andReturn([new Registrar_Domain(), $registrarAdapterMock]);

    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    $data = [
        'ns1' => 'ns1.example.com',
        'ns2' => 'ns2.example.com',
        'ns3' => 'ns3.example.com',
        'ns4' => 'ns4.example.com',
    ];

    $serviceDomainModel = new ServiceDomain();
    $result = $serviceMock->updateNameservers($serviceDomainModel, $data);

    expect($result)->toBeTrue();
});

test('throws exception when updating nameservers with missing ns1 or ns2', function (array $data): void {
    $service = new Service();
    $serviceDomainModel = new ServiceDomain();

    expect(fn (): bool => $service->updateNameservers($serviceDomainModel, $data))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class);
})->with([
    [['ns2' => 'ns2.example.com']],
    [['ns1' => 'ns1.example.com']],
]);

test('updates contacts', function (): void {
    $service = new Service();
    $registrarAdapterMock = Mockery::mock('Registrar_Adapter_Custom');
    $registrarAdapterMock->shouldReceive('modifyContact')
        ->atLeast()->once();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_getD')
        ->atLeast()->once()
        ->andReturn([new Registrar_Domain(), $registrarAdapterMock]);

    $validatorMock = Mockery::mock(FOSSBilling\Core\Validation\Validator::class);
    $validatorMock->shouldReceive('checkRequiredParamsForArray')
        ->zeroOrMoreTimes();

    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['validator'] = $validatorMock;
    $serviceMock->setDi($di);

    $data = [
        'contact' => [
            'first_name' => 'first_name',
            'last_name' => 'last_name',
            'email' => 'email',
            'address1' => 'address1',
            'country' => 'country',
            'city' => 'city',
            'state' => 'state',
            'postcode' => 'postcode',
            'phone_cc' => 'phone_cc',
            'phone' => 'phone',
        ],
    ];
    $serviceDomainModel = new ServiceDomain();
    $result = $serviceMock->updateContacts($serviceDomainModel, $data);

    expect($result)->toBeTrue();
    expect($serviceDomainModel->getContactCompany())->toBeNull();
    expect($serviceDomainModel->getContactAddress2())->toBeNull();
});

test('gets transfer code', function (): void {
    $service = new Service();
    $epp = 'EPPCODE';

    $registrarAdapterMock = Mockery::mock('Registrar_Adapter_Custom');
    $registrarAdapterMock->shouldReceive('getEpp')
        ->atLeast()->once()
        ->andReturn($epp);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_getD')
        ->atLeast()->once()
        ->andReturn([new Registrar_Domain(), $registrarAdapterMock]);

    $serviceDomainModel = new ServiceDomain();
    $result = $serviceMock->getTransferCode($serviceDomainModel);

    expect($result)->toBeString();
    expect($result)->toBe($epp);
});

test('locks domain', function (): void {
    $service = new Service();
    $registrarAdapterMock = Mockery::mock('Registrar_Adapter_Custom');
    $registrarAdapterMock->shouldReceive('lock')
        ->atLeast()->once();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_getD')
        ->atLeast()->once()
        ->andReturn([new Registrar_Domain(), $registrarAdapterMock]);

    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    $serviceDomainModel = new ServiceDomain();
    $result = $serviceMock->lock($serviceDomainModel);

    expect($result)->toBeTrue();
});

test('unlocks domain', function (): void {
    $service = new Service();
    $registrarAdapterMock = Mockery::mock('Registrar_Adapter_Custom');
    $registrarAdapterMock->shouldReceive('unlock')
        ->atLeast()->once();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_getD')
        ->atLeast()->once()
        ->andReturn([new Registrar_Domain(), $registrarAdapterMock]);

    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    $serviceDomainModel = new ServiceDomain();
    $result = $serviceMock->unlock($serviceDomainModel);

    expect($result)->toBeTrue();
});

test('enables privacy protection', function (): void {
    $service = new Service();
    $registrarAdapterMock = Mockery::mock('Registrar_Adapter_Custom');
    $registrarAdapterMock->shouldReceive('enablePrivacyProtection')
        ->atLeast()->once();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_getD')
        ->atLeast()->once()
        ->andReturn([new Registrar_Domain(), $registrarAdapterMock]);

    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    $serviceDomainModel = new ServiceDomain();
    $result = $serviceMock->enablePrivacyProtection($serviceDomainModel);

    expect($result)->toBeTrue();
});

test('disables privacy protection', function (): void {
    $service = new Service();
    $registrarAdapterMock = Mockery::mock('Registrar_Adapter_Custom');
    $registrarAdapterMock->shouldReceive('disablePrivacyProtection')
        ->atLeast()->once();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('_getD')
        ->atLeast()->once()
        ->andReturn([new Registrar_Domain(), $registrarAdapterMock]);

    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    $serviceDomainModel = new ServiceDomain();
    $result = $serviceMock->disablePrivacyProtection($serviceDomainModel);

    expect($result)->toBeTrue();
});

test('checks if domain can be transferred', function (): void {
    $service = new Service();
    $registrarAdapterMock = Mockery::mock('Registrar_Adapter_Custom');
    $registrarAdapterMock->shouldReceive('isDomaincanBeTransferred')
        ->atLeast()->once()
        ->andReturn(true);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('registrarValidateConfiguration')->once();
    $serviceMock->shouldReceive('registrarGetRegistrarAdapter')
        ->once()
        ->andReturn($registrarAdapterMock);

    $tldRegistrar = new TldRegistrar();
    setEntityId($tldRegistrar, 1);

    $di = container();
    $serviceMock->setDi($di);

    $tld = new Tld();
    $tld->setAllowTransfer(true);
    $tld->setTld('.com');
    $tld->setRegistrar($tldRegistrar);

    $result = $serviceMock->canBeTransferred($tld, 'example');

    expect($result)->toBeTrue();
});

test('throws exception when checking transfer with empty sld', function (): void {
    $service = new Service();
    expect(fn () => $service->canBeTransferred(new Tld(), ''))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class);
});

test('throws exception when checking transfer not allowed', function (): void {
    $service = new Service();
    $tldModel = new Tld();
    $tldModel->setAllowTransfer(false);

    expect(fn () => $service->canBeTransferred($tldModel, 'example'))
        ->toThrow(function (FOSSBilling\Core\Exception\InformationException $e): void {
            expect($e->getCode())->toBe(403);
        });
});

test('throws registrar not found when checking transfer without registrar', function (): void {
    $service = new Service();
    $tldModel = new Tld();
    $tldModel->setAllowTransfer(true);
    $tldModel->setTld('.com');

    expect(fn () => $service->canBeTransferred($tldModel, 'example'))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class, 'Registrar not found');
});

test('checks if domain is available', function (): void {
    $service = new Service();
    $registrarAdapterMock = Mockery::mock('Registrar_Adapter_Custom');
    $registrarAdapterMock->shouldReceive('isDomainAvailable')
        ->atLeast()->once()
        ->andReturn(true);

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('registrarValidateConfiguration')->once();
    $serviceMock->shouldReceive('registrarGetRegistrarAdapter')
        ->once()
        ->andReturn($registrarAdapterMock);

    $tldRegistrar = new TldRegistrar();
    setEntityId($tldRegistrar, 1);

    $validatorMock = Mockery::mock(FOSSBilling\Core\Validation\Validator::class);
    $validatorMock->shouldReceive('isSldValid')
        ->atLeast()->once()
        ->andReturn(true);

    $di = container();
    $di['validator'] = $validatorMock;
    $serviceMock->setDi($di);

    $tld = new Tld();
    $tld->setAllowRegister(true);
    $tld->setTld('.com');
    $tld->setRegistrar($tldRegistrar);

    $result = $serviceMock->isDomainAvailable($tld, 'example');

    expect($result)->toBeTrue();
});

test('throws exception when checking availability with empty sld', function (): void {
    $service = new Service();
    $tldModel = new Tld();

    expect(fn () => $service->isDomainAvailable($tldModel, ''))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class);
});

test('throws exception when checking availability with invalid sld', function (): void {
    $service = new Service();
    $validatorMock = Mockery::mock(FOSSBilling\Core\Validation\Validator::class);
    $validatorMock->shouldReceive('isSldValid')
        ->atLeast()->once()
        ->andReturn(false);

    $di = container();
    $di['validator'] = $validatorMock;
    $service->setDi($di);

    $tldModel = new Tld();

    expect(fn () => $service->isDomainAvailable($tldModel, 'example'))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class);
});

test('throws exception when checking availability not allowed to register', function (): void {
    $service = new Service();
    $validatorMock = Mockery::mock(FOSSBilling\Core\Validation\Validator::class);
    $validatorMock->shouldReceive('isSldValid')
        ->atLeast()->once()
        ->andReturn(true);

    $di = container();
    $di['validator'] = $validatorMock;
    $service->setDi($di);

    $model = new Tld();
    $model->setAllowRegister(false);

    expect(fn () => $service->isDomainAvailable($model, 'example'))
        ->toThrow(function (FOSSBilling\Core\Exception\InformationException $e): void {
            expect($e->getCode())->toBe(403);
        });
});

test('serializes the registrar expiration in the legacy format', function (int|string $timestamp): void {
    $whois = new Registrar_Domain();
    $whois->setExpirationTime($timestamp);

    $adapter = Mockery::mock(Registrar_Adapter_Custom::class);
    $adapter->shouldReceive('getDomainDetails')
        ->once()
        ->andReturn($whois);

    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('_getD')
        ->once()
        ->andReturn([new Registrar_Domain(), $adapter]);

    $model = new ServiceDomain();

    $di = container();
    $service->setDi($di);

    $service->syncExpirationDate($model);

    expect($model->getExpiresAt()?->getTimestamp())->toBe((int) $timestamp)
        ->and($service->toApiArray($model))->toMatchArray([
            'registered_at' => null,
            'expires_at' => '2030-06-15 00:00:00',
            'synced_at' => null,
        ]);
})->with([
    'Unix seconds' => [(new DateTimeImmutable('2030-06-15T00:00:00Z'))->getTimestamp()],
    'numeric string from registrar' => [(string) (new DateTimeImmutable('2030-06-15T00:00:00Z'))->getTimestamp()],
]);

test('preserves the existing expiration date when the registrar has none', function (): void {
    $whois = new Registrar_Domain();

    $adapter = Mockery::mock(Registrar_Adapter_Custom::class);
    $adapter->shouldReceive('getDomainDetails')
        ->once()
        ->andReturn($whois);

    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('_getD')
        ->once()
        ->andReturn([new Registrar_Domain(), $adapter]);

    $model = new ServiceDomain();
    $model->setExpiresAt(new DateTimeImmutable('2030-06-15 00:00:00', new DateTimeZone('UTC')));

    $di = container();
    $service->setDi($di);

    $service->syncExpirationDate($model);

    expect($model->getExpiresAt()?->format('Y-m-d H:i:s'))->toBe('2030-06-15 00:00:00');
});

test('syncWhois stores null dates when registrar dates are unavailable', function (): void {
    $whois = new Registrar_Domain();
    $contact = new Registrar_Domain_Contact();
    $contact->setName('Test User')
        ->setEmail('test@example.com')
        ->setCompany('Example')
        ->setAddress1('Address 1')
        ->setAddress2('Address 2')
        ->setCountry('US')
        ->setCity('City')
        ->setState('State')
        ->setZip('12345')
        ->setTelCc('1')
        ->setTel('5551234567');
    $whois->setContactRegistrar($contact);

    $adapter = Mockery::mock(Registrar_Adapter_Custom::class);
    $adapter->shouldReceive('getDomainDetails')
        ->once()
        ->andReturn($whois);

    $service = Mockery::mock(ServicedomainServiceSyncProbe::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('_getD')
        ->once()
        ->andReturn([new Registrar_Domain(), $adapter]);

    $model = new ServiceDomain();

    $order = createEntity(Order::class);

    $di = container();
    $service->setDi($di);

    $service->syncWhoisPublic($model, $order);

    expect($model->getExpiresAt())->toBeNull()
        ->and($model->getRegisteredAt())->toBeNull()
        ->and($model->getSyncedAt())->not->toBeNull();
});

test('synchronizes domain with registrar', function (): void {
    $model = new ServiceDomain();
    $order = createEntity(Order::class);

    $orderServiceMock = Mockery::mock(OrderService::class);
    $orderServiceMock->shouldReceive('getServiceOrder')
        ->once()
        ->with($model)
        ->andReturn($order);

    $service = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('syncWhois')
        ->once()
        ->with($model, $order);

    $di = container();
    $di['mod_service'] = $di->protect(fn ($name): Mockery\MockInterface => $orderServiceMock);
    $service->setDi($di);

    $service->synchronizeDomain($model);
});

test('throws when synchronizing a domain without an order', function (): void {
    $model = new ServiceDomain();

    $orderServiceMock = Mockery::mock(OrderService::class);
    $orderServiceMock->shouldReceive('getServiceOrder')
        ->once()
        ->with($model)
        ->andReturn(null);

    $service = new Service();
    $di = container();
    $di['mod_service'] = $di->protect(fn ($name): Mockery\MockInterface => $orderServiceMock);
    $service->setDi($di);

    expect(fn () => $service->synchronizeDomain($model))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class);
});

test('converts to api array', function (?Box\Mod\Staff\Entity\Admin $identity, string $dbLoadCalled): void {
    $service = new Service();
    $model = new ServiceDomain();

    $model->setSld('sld');
    $model->setTld('tld');
    $model->setNs1('ns1.example.com');
    $model->setNs2('ns2.example.com');
    $model->setNs3('ns3.example.com');
    $model->setNs4('ns4.example.com');
    $model->setPeriod(1);
    $model->setPrivacy(true);
    $model->setLocked(true);
    $model->setRegisteredAt(new DateTimeImmutable(date('Y-m-d H:i:s')));
    $model->setExpiresAt(new DateTimeImmutable(date('Y-m-d H:i:s')));
    $model->setSyncedAt(new DateTimeImmutable(date('Y-m-d H:i:s')));

    $model->setContactFirstName('first_name');
    $model->setContactLastName('last_name');
    $model->setContactEmail('email');
    $model->setContactCompany('company');
    $model->setContactAddress1('address1');
    $model->setContactAddress2('address2');
    $model->setContactCountry('country');
    $model->setContactCity('city');
    $model->setContactState('state');
    $model->setContactPostcode('postcode');
    $model->setContactPhoneCc('phone_cc');
    $model->setContactPhone('phone');
    $model->setTransferCode('EPPCODE');

    $tldRegistrar = new TldRegistrar();
    $tldRegistrar->setName('ResellerClub');
    setEntityId($tldRegistrar, 1);
    $model->setRegistrar($tldRegistrar);

    $di = container();
    $service->setDi($di);

    $result = $service->toApiArray($model, true, $identity);

    expect($result)->toBeArray();
    expect($result)->toHaveKey('domain');
    expect($result)->toHaveKey('sld');
    expect($result)->toHaveKey('tld');
    expect($result)->toHaveKey('ns1');
    expect($result)->toHaveKey('ns2');
    expect($result)->toHaveKey('ns3');
    expect($result)->toHaveKey('ns4');
    expect($result)->toHaveKey('period');
    expect($result)->toHaveKey('privacy');
    expect($result)->toHaveKey('locked');
    expect($result)->toHaveKey('registered_at');
    expect($result)->toHaveKey('expires_at');
    expect($result)->toHaveKey('synced_at');
    expect($result)->toHaveKey('contact');

    $contact = $result['contact'];
    expect($contact)->toBeArray();
    expect($contact)->toHaveKey('first_name');
    expect($contact)->toHaveKey('last_name');
    expect($contact)->toHaveKey('email');
    expect($contact)->toHaveKey('company');
    expect($contact)->toHaveKey('address1');
    expect($contact)->toHaveKey('address2');
    expect($contact)->toHaveKey('country');
    expect($contact)->toHaveKey('city');
    expect($contact)->toHaveKey('state');
    expect($contact)->toHaveKey('postcode');
    expect($contact)->toHaveKey('phone_cc');
    expect($contact)->toHaveKey('phone');

    expect($result['domain'])->toBe($model->getSld() . $model->getTld());
    expect($result['sld'])->toBe($model->getSld());
    expect($result['tld'])->toBe($model->getTld());
    expect($result['ns1'])->toBe($model->getNs1());
    expect($result['ns2'])->toBe($model->getNs2());
    expect($result['ns3'])->toBe($model->getNs3());
    expect($result['ns4'])->toBe($model->getNs4());
    expect($result['period'])->toBe($model->getPeriod());
    expect($result['privacy'])->toBe($model->getPrivacy());
    expect($result['locked'])->toBe($model->isLocked());

    expect($contact['first_name'])->toBe($model->getContactFirstName());
    expect($contact['last_name'])->toBe($model->getContactLastName());
    expect($contact['email'])->toBe($model->getContactEmail());
    expect($contact['company'])->toBe($model->getContactCompany());
    expect($contact['address1'])->toBe($model->getContactAddress1());
    expect($contact['address2'])->toBe($model->getContactAddress2());
    expect($contact['country'])->toBe($model->getContactCountry());
    expect($contact['city'])->toBe($model->getContactCity());
    expect($contact['state'])->toBe($model->getContactState());
    expect($contact['postcode'])->toBe($model->getContactPostcode());
    expect($contact['phone_cc'])->toBe($model->getContactPhoneCc());
    expect($contact['phone'])->toBe($model->getContactPhone());

    if ($identity instanceof Box\Mod\Staff\Entity\Admin) {
        expect($result)->toHaveKey('transfer_code');
        expect($result)->toHaveKey('registrar');
        expect($result['transfer_code'])->toBe($model->getTransferCode());
        expect($result['registrar'])->toBe($tldRegistrar->getName());
    }
})->with([
    [fn () => \Tests\Helpers\admin(), 'atLeast'],
    [null, 'never'],
]);

test('converts admin domain to api array without a registrar', function (): void {
    $service = new Service();
    $emMock = Mockery::mock(EntityManagerInterface::class);
    $emMock->shouldNotReceive('getRepository');

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    $result = $service->toApiArray(new ServiceDomain(), false, \Tests\Helpers\admin());

    expect($result['registrar'])->toBeNull();
});

test('syncs domain expiration dates before admin cron through a typed event listener', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('batchSyncExpirationDates')
        ->once()
        ->andReturn(true);
    $serviceMock->shouldReceive('migrateConfigSecrets')->with(true)->once();
    $dispatcher = new FOSSBilling\Core\Events\EventDispatcher(
        static fn (): array => ['servicedomain'],
        static fn (string $module): object => $serviceMock,
    );

    $dispatcher->dispatch(new Box\Mod\Cron\Event\BeforeAdminCronRunEvent());
});

test('batch syncs expiration dates', function (): void {
    $service = new Service();
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('syncExpirationDate')
        ->atLeast()->once();

    $systemServiceMock = Mockery::mock(SystemService::class);
    $systemServiceMock->shouldReceive('getParamValue')
        ->atLeast()->once()
        ->andReturn(null);
    $systemServiceMock->shouldReceive('setParamValue')
        ->atLeast()->once();

    $domainModel = new ServiceDomain();
    $domainRepo = Mockery::mock(DomainRepository::class);
    $domainRepo->shouldReceive('findAll')->andReturn([$domainModel]);
    $domainRepo->shouldIgnoreMissing();

    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $emMock->shouldReceive('getRepository')->with(ServiceDomain::class)->andReturn($domainRepo);

    $di = container();
    $di['em'] = $emMock;
    $di['mod_service'] = $di->protect(fn ($name) => $systemServiceMock);
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    $result = $serviceMock->batchSyncExpirationDates();

    expect($result)->toBeTrue();
});

test('handles domain sync failures without blocking other domains', function (Throwable $failure): void {
    $retryAfterFailure = $failure instanceof Error;
    $failedDomain = new ServiceDomain();
    $healthyDomain = new ServiceDomain();
    $attempts = 0;
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('syncExpirationDate')
        ->times($retryAfterFailure ? 2 : 1)
        ->with($failedDomain)
        ->andReturnUsing(static function () use (&$attempts, $failure): void {
            if (++$attempts === 1) {
                throw $failure;
            }
        });
    $serviceMock->shouldReceive('syncExpirationDate')
        ->times($retryAfterFailure ? 2 : 1)
        ->with($healthyDomain);

    $previousClient = Sentry\SentrySdk::getGlobalScope()->getClient();
    $client = Mockery::mock(Sentry\ClientInterface::class);
    if ($failure instanceof Error) {
        $client->shouldReceive('captureException')->once()->with($failure, Mockery::type(Sentry\State\IsolationScope::class), null)->andReturn(null);
    } else {
        $client->shouldNotReceive('captureException');
    }

    $lastSync = null;
    $systemServiceMock = Mockery::mock(SystemService::class);
    $systemServiceMock->shouldReceive('getParamValue')
        ->times(3)
        ->andReturnUsing(static function () use (&$lastSync): ?string {
            return $lastSync;
        });
    $systemServiceMock->shouldReceive('setParamValue')
        ->once()
        ->with('servicedomain_last_sync', Mockery::type('string'))
        ->andReturnUsing(static function (string $key, string $value) use (&$lastSync): bool {
            $lastSync = $value;

            return true;
        });

    $domainRepo = Mockery::mock(DomainRepository::class);
    $domainRepo->shouldReceive('findAll')->times($retryAfterFailure ? 2 : 1)->andReturn([$failedDomain, $healthyDomain]);
    $domainRepo->shouldIgnoreMissing();

    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $emMock->shouldReceive('getRepository')->with(ServiceDomain::class)->andReturn($domainRepo);

    $di = container();
    $di['em'] = $emMock;
    $di['mod_service'] = $di->protect(fn ($name) => $systemServiceMock);
    $di['logger'] = new Tests\Helpers\TestLogger();
    $serviceMock->setDi($di);

    Sentry\SentrySdk::getGlobalScope()->setClient($client);

    try {
        $firstResult = $serviceMock->batchSyncExpirationDates();
        expect($lastSync === null)->toBe($retryAfterFailure);

        $secondResult = $serviceMock->batchSyncExpirationDates();
        expect($lastSync)->not->toBeNull();

        $thirdResult = $serviceMock->batchSyncExpirationDates();
    } finally {
        Sentry\SentrySdk::getGlobalScope()->setClient($previousClient);
    }

    expect($firstResult)->toBeTrue()
        ->and($secondResult)->toBe($retryAfterFailure)
        ->and($thirdResult)->toBeFalse();
})->with([
    'registrar exception' => [new Exception('registrar unavailable')],
    'adapter type error' => [new TypeError('broken registrar adapter')],
]);

test('a domain sync programming error does not interrupt the before cron event', function (): void {
    $failure = new TypeError('domain sync setup failed');
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('batchSyncExpirationDates')->once()->andThrow($failure);
    $logger = new Tests\Helpers\TestLogger();
    $di = container();
    $di['logger'] = $logger;
    $service->setDi($di);

    $previousClient = Sentry\SentrySdk::getGlobalScope()->getClient();
    $client = Mockery::mock(Sentry\ClientInterface::class);
    $client->shouldReceive('captureException')->once()->with($failure, Mockery::type(Sentry\State\IsolationScope::class), null)->andReturn(null);
    Sentry\SentrySdk::getGlobalScope()->setClient($client);

    try {
        $service->syncExpirationDatesBeforeAdminCronRun(new Box\Mod\Cron\Event\BeforeAdminCronRunEvent());
    } finally {
        Sentry\SentrySdk::getGlobalScope()->setClient($previousClient);
    }

    expect($logger->calls)->toHaveCount(1)
        ->and($logger->calls[0]['params'][0])->toBe('domain sync setup failed');
});

test('returns false when batch sync already run today', function (): void {
    $service = new Service();
    $systemServiceMock = Mockery::mock(SystemService::class);
    $systemServiceMock->shouldReceive('getParamValue')
        ->atLeast()->once()
        ->andReturn(date('Y-m-d H:i:s'));
    $systemServiceMock->shouldReceive('setParamValue')
        ->never();

    $di = container();
    $di['mod_service'] = $di->protect(fn ($name) => $systemServiceMock);
    $service->setDi($di);

    $result = $service->batchSyncExpirationDates();

    expect($result)->toBeFalse();
});

test('gets tld search query', function (array $data, array $expectedConditions): void {
    $service = new Service();
    $query = Mockery::mock(QueryBuilder::class);
    foreach ($expectedConditions as [$condition, $parameter, $value]) {
        $query->shouldReceive('andWhere')->once()->with($condition)->andReturnSelf();
        $query->shouldReceive('setParameter')->once()->with($parameter, $value)->andReturnSelf();
    }
    $query->shouldReceive('orderBy')->once()->with('t.tld', SortDirection::Ascending)->andReturnSelf();
    $query->shouldReceive('addOrderBy')->once()->with('t.id', SortDirection::Ascending)->andReturnSelf();

    $tldRepo = Mockery::mock(TldRepository::class);
    $tldRepo->shouldReceive('createQueryBuilder')->once()->with('t')->andReturn($query);

    $emMock = Mockery::mock(EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->once()->with(Tld::class)->andReturn($tldRepo);

    $di = container();
    $di['em'] = $emMock;

    $service->setDi($di);

    expect($service->tldGetSearchQuery($data))->toBe($query);
})->with([
    [
        [],
        [],
    ],
    [
        ['hide_inactive' => true],
        [['t.active = :active', 'active', true]],
    ],
    [
        ['allow_register' => true],
        [['t.allowRegister = :allowRegister', 'allowRegister', true]],
    ],
    [
        ['allow_register' => false],
        [['t.allowRegister = :allowRegister', 'allowRegister', false]],
    ],
    [
        ['allow_transfer' => true],
        [['t.allowTransfer = :allowTransfer', 'allowTransfer', true]],
    ],
    [
        ['allow_transfer' => false],
        [['t.allowTransfer = :allowTransfer', 'allowTransfer', false]],
    ],
    [
        ['hide_inactive' => true, 'allow_register' => true, 'allow_transfer' => true],
        [
            ['t.active = :active', 'active', true],
            ['t.allowRegister = :allowRegister', 'allowRegister', true],
            ['t.allowTransfer = :allowTransfer', 'allowTransfer', true],
        ],
    ],
]);

function tldServiceWithMockedQuery(Mockery\MockInterface $query): Service
{
    $tldRepo = Mockery::mock(TldRepository::class);
    $tldRepo->shouldReceive('createQueryBuilder')->once()->with('t')->andReturn($query);

    $emMock = Mockery::mock(EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->once()->with(Tld::class)->andReturn($tldRepo);

    $di = container();
    $di['em'] = $emMock;

    $service = new Service();
    $service->setDi($di);

    return $service;
}

test('sorts tld search query', function (array $data, string $expectedOrder, SortDirection $expectedDirection, ?SortDirection $expectedTieBreakerDirection): void {
    $query = Mockery::mock(QueryBuilder::class);
    $query->shouldReceive('leftJoin')->never();
    $query->shouldReceive('orderBy')->once()->with($expectedOrder, $expectedDirection)->andReturnSelf();
    if ($expectedTieBreakerDirection !== null) {
        $query->shouldReceive('addOrderBy')->once()->with('t.id', $expectedTieBreakerDirection)->andReturnSelf();
    } else {
        $query->shouldReceive('addOrderBy')->never();
    }

    $service = tldServiceWithMockedQuery($query);

    expect($service->tldGetSearchQuery($data))->toBe($query);
})->with([
    'tld ascending' => [['sort' => 'tld'], 't.tld', SortDirection::Ascending, SortDirection::Ascending],
    'tld descending' => [['sort' => 'tld', 'direction' => 'DESC'], 't.tld', SortDirection::Descending, SortDirection::Descending],
    'registration price' => [['sort' => 'price_registration', 'direction' => 'desc'], 't.priceRegistration', SortDirection::Descending, SortDirection::Descending],
    'renewal price' => [['sort' => 'price_renew'], 't.priceRenew', SortDirection::Ascending, SortDirection::Ascending],
    'transfer price' => [['sort' => 'price_transfer', 'direction' => 'DESC'], 't.priceTransfer', SortDirection::Descending, SortDirection::Descending],
    'id' => [['sort' => 'id'], 't.id', SortDirection::Ascending, null],
    'invalid sort falls back to default' => [['sort' => 't.tld; DROP TABLE tld'], 't.tld', SortDirection::Ascending, SortDirection::Ascending],
    'invalid direction falls back to ascending' => [['sort' => 'tld', 'direction' => 'sideways'], 't.tld', SortDirection::Ascending, SortDirection::Ascending],
]);

test('sorts tld search query by registrar name with a join', function (array $data, SortDirection $expectedDirection, SortDirection $expectedTieBreakerDirection): void {
    $query = Mockery::mock(QueryBuilder::class);
    $query->shouldReceive('leftJoin')->once()->with('t.registrar', 'r')->andReturnSelf();
    $query->shouldReceive('orderBy')->once()->with('r.name', $expectedDirection)->andReturnSelf();
    $query->shouldReceive('addOrderBy')->once()->with('t.id', $expectedTieBreakerDirection)->andReturnSelf();

    $service = tldServiceWithMockedQuery($query);

    expect($service->tldGetSearchQuery($data))->toBe($query);
})->with([
    'registrar ascending' => [['sort' => 'registrar'], SortDirection::Ascending, SortDirection::Ascending],
    'registrar descending' => [['sort' => 'registrar', 'direction' => 'DESC'], SortDirection::Descending, SortDirection::Descending],
]);

test('finds all active tlds', function (): void {
    $service = new Service();

    $tldRepo = Mockery::mock(TldRepository::class);
    $tldRepo->shouldReceive('findAllActive')->atLeast()->once()->andReturn([]);
    $tldRepo->shouldIgnoreMissing();

    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $emMock->shouldReceive('getRepository')->with(Tld::class)->andReturn($tldRepo);

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    $result = $service->tldFindAllActive();

    expect($result)->toBeArray();
});

test('finds one active tld by id', function (): void {
    $service = new Service();
    $tldModel = new Tld();
    setEntityId($tldModel, 1);

    $tldRepo = Mockery::mock(TldRepository::class);
    $tldRepo->shouldReceive('findOneActiveById')->with(1)->andReturn($tldModel);
    $tldRepo->shouldIgnoreMissing();

    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $emMock->shouldReceive('getRepository')->with(Tld::class)->andReturn($tldRepo);

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    $result = $service->tldFindOneActiveById(1);

    expect($result)->toBeInstanceOf(Tld::class);
});

test('gets tld pairs', function (): void {
    $service = new Service();
    $returns = [
        0 => '.com',
    ];

    $tldRepo = Mockery::mock(TldRepository::class);
    $tldRepo->shouldReceive('getIdTldPairs')->andReturn($returns);
    $tldRepo->shouldIgnoreMissing();

    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $emMock->shouldReceive('getRepository')->with(Tld::class)->andReturn($tldRepo);

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    $result = $service->tldGetPairs();

    expect($result)->toBeArray();
    expect($result)->toBe($returns);
});

test('checks if tld is already registered', function (): void {
    $service = new Service();
    $tldModel = new Tld();
    $tldModel->setTld('.com');

    $tldRepo = Mockery::mock(TldRepository::class);
    $tldRepo->shouldReceive('findOneByTld')->with('.com')->andReturn($tldModel);
    $tldRepo->shouldIgnoreMissing();

    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $emMock->shouldReceive('getRepository')->with(Tld::class)->andReturn($tldRepo);

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    $result = $service->tldAlreadyRegistered('.com');

    expect($result)->toBeTrue();
});

test('checks if tld is not registered', function (): void {
    $service = new Service();

    $tldRepo = Mockery::mock(TldRepository::class);
    $tldRepo->shouldReceive('findOneByTld')->with('.com')->andReturn(null);
    $tldRepo->shouldIgnoreMissing();

    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $emMock->shouldReceive('getRepository')->with(Tld::class)->andReturn($tldRepo);

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    $result = $service->tldAlreadyRegistered('.com');

    expect($result)->toBeFalse();
});

test('removes tld', function (): void {
    $service = new Service();

    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $model = new Tld();
    setEntityId($model, 1);

    $result = $service->tldRm($model);

    expect($result)->toBeTrue();
});

test('converts tld to api array', function (): void {
    $service = new Service();
    $tldRegistrar = new TldRegistrar();
    $tldRegistrar->setName('ResellerClub');
    setEntityId($tldRegistrar, 1);

    $di = container();
    $service->setDi($di);

    $model = new Tld();
    setEntityId($model, 1);
    $model->setTld('.com');
    $model->setPriceRegistration('1.00');
    $model->setPriceRenew('1.00');
    $model->setPriceTransfer('1.00');
    $model->setActive(true);
    $model->setAllowRegister(true);
    $model->setAllowTransfer(true);
    $model->setRequireTransferCode(true);
    $model->setMinYears(2);
    $model->setPeriods('5,2,2,10');
    $model->setRegistrar($tldRegistrar);

    $result = $service->tldToApiArray($model, \Tests\Helpers\admin());
    expect($result)->toBeArray();

    expect($result)->toHaveKey('tld');
    expect($result)->toHaveKey('price_registration');
    expect($result)->toHaveKey('price_renew');
    expect($result)->toHaveKey('price_transfer');
    expect($result)->toHaveKey('active');
    expect($result)->toHaveKey('allow_register');
    expect($result)->toHaveKey('allow_transfer');
    expect($result)->toHaveKey('require_transfer_code');
    expect($result)->toHaveKey('min_years');
    expect($result)->toHaveKey('periods');
    expect($result)->toHaveKey('registrar');

    $registrar = $result['registrar'];
    expect($registrar)->toBeArray();
    expect($registrar)->toHaveKey('id');
    expect($registrar)->toHaveKey('title');

    expect($result['tld'])->toBe($model->getTld());
    expect($result['price_registration'])->toBe($model->getPriceRegistration());
    expect($result['price_renew'])->toBe($model->getPriceRenew());
    expect($result['price_transfer'])->toBe($model->getPriceTransfer());
    expect($result['active'])->toBe($model->isActive());
    expect($result['allow_register'])->toBe($model->isAllowRegister());
    expect($result['allow_transfer'])->toBe($model->isAllowTransfer());
    expect($result['require_transfer_code'])->toBe($model->isRequireTransferCode());
    expect($result['min_years'])->toBe($model->getMinYears());
    expect($result['periods'])->toBe([2, 5, 10]);

    expect($registrar['id'])->toBe($tldRegistrar->getId());
    expect($registrar['title'])->toBe($tldRegistrar->getName());
});

test('converts admin tld to api array without a registrar', function (): void {
    $service = new Service();
    $emMock = Mockery::mock(EntityManagerInterface::class);
    $emMock->shouldNotReceive('getRepository');

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    $result = $service->tldToApiArray(new Tld(), \Tests\Helpers\admin());

    expect($result['registrar'])->toBe([
        'id' => null,
        'title' => null,
    ]);
});

test('finds one tld by tld', function (): void {
    $service = new Service();
    $tldModel = new Tld();

    $tldRepo = Mockery::mock(TldRepository::class);
    $tldRepo->shouldReceive('findOneByTld')->once()->with('.com')->andReturn(null);
    $tldRepo->shouldReceive('findOneByTld')->once()->with('com')->andReturn($tldModel);
    $tldRepo->shouldIgnoreMissing();

    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $emMock->shouldReceive('getRepository')->with(Tld::class)->andReturn($tldRepo);

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    $result = $service->tldFindOneByTld(' COM. ');

    expect($result)->toBeInstanceOf(Tld::class);
});

test('normalizes tlds', function (string $input, string $expected): void {
    $service = new Service();

    expect($service->normalizeTld($input))->toBe($expected);
})->with([
    'leading dot' => ['.com', '.com'],
    'missing leading dot' => ['com', '.com'],
    'case and whitespace' => [' .COM.UA. ', '.com.ua'],
    'internationalized tld' => ['.рф', '.xn--p1ai'],
]);

test('finds one tld by id', function (): void {
    $service = new Service();
    $tldModel = new Tld();
    $tldModel->setTld('not a valid tld');

    $tldRepo = Mockery::mock(TldRepository::class);
    $tldRepo->shouldReceive('find')->with(1)->andReturn($tldModel);
    $tldRepo->shouldIgnoreMissing();

    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $emMock->shouldReceive('getRepository')->with(Tld::class)->andReturn($tldRepo);

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    expect($service->tldFindOneById(1))->toBe($tldModel);
    expect($tldModel->getTld())->toBe('not a valid tld');
});

test('rejects invalid tlds', function (string $input): void {
    $service = new Service();

    expect(fn (): string => $service->normalizeTld($input))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'TLD is invalid');
})->with([
    'empty' => '',
    'only dots' => '..',
    'empty label' => '.com..ua',
    'whitespace within label' => '.com ua',
    'leading hyphen' => '.-com',
    'trailing hyphen' => '.com-',
]);

test('gets registrar search query', function (): void {
    $service = new Service();
    $query = Mockery::mock(QueryBuilder::class);
    $query->shouldReceive('orderBy')->once()->with('tr.name', SortDirection::Ascending)->andReturnSelf();
    $query->shouldReceive('addOrderBy')->once()->with('tr.id', SortDirection::Ascending)->andReturnSelf();

    $registrarRepo = Mockery::mock(TldRegistrarRepository::class);
    $registrarRepo->shouldReceive('createQueryBuilder')->once()->with('tr')->andReturn($query);

    $emMock = Mockery::mock(EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->once()->with(TldRegistrar::class)->andReturn($registrarRepo);

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    expect($service->registrarGetSearchQuery([]))->toBe($query);
});

test('sorts registrar search query', function (array $data, string $expectedOrder, SortDirection $expectedDirection, ?SortDirection $expectedTieBreakerDirection): void {
    $service = new Service();
    $query = Mockery::mock(QueryBuilder::class);
    $query->shouldReceive('orderBy')->once()->with($expectedOrder, $expectedDirection)->andReturnSelf();
    if ($expectedTieBreakerDirection !== null) {
        $query->shouldReceive('addOrderBy')->once()->with('tr.id', $expectedTieBreakerDirection)->andReturnSelf();
    } else {
        $query->shouldReceive('addOrderBy')->never();
    }

    $registrarRepo = Mockery::mock(TldRegistrarRepository::class);
    $registrarRepo->shouldReceive('createQueryBuilder')->once()->with('tr')->andReturn($query);

    $emMock = Mockery::mock(EntityManagerInterface::class);
    $emMock->shouldReceive('getRepository')->once()->with(TldRegistrar::class)->andReturn($registrarRepo);

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    expect($service->registrarGetSearchQuery($data))->toBe($query);
})->with([
    'title ascending' => [['sort' => 'title'], 'tr.name', SortDirection::Ascending, SortDirection::Ascending],
    'title descending' => [['sort' => 'title', 'direction' => 'DESC'], 'tr.name', SortDirection::Descending, SortDirection::Descending],
    'id' => [['sort' => 'id'], 'tr.id', SortDirection::Ascending, null],
    'id descending' => [['sort' => 'id', 'direction' => 'DESC'], 'tr.id', SortDirection::Descending, null],
    'invalid sort falls back to default' => [['sort' => 'name'], 'tr.name', SortDirection::Ascending, SortDirection::Ascending],
]);

test('gets available registrars', function (): void {
    $service = new Service();
    $registrars = [
        ['registrar' => 'ResellerClub'],
    ];

    $connectionMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connectionMock->shouldReceive('fetchAllAssociative')
        ->atLeast()->once()
        ->andReturn($registrars);

    $emMock = Mockery::mock(EntityManagerInterface::class);
    $emMock->shouldReceive('getConnection')->andReturn($connectionMock);
    $emMock->shouldReceive('getRepository')->byDefault()->andReturn(Mockery::mock()->shouldIgnoreMissing());

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    $result = $service->registrarGetAvailable();
    expect($result)->toBeArray();
});

test('gets registrar pairs', function (): void {
    $service = new Service();
    $registrars = [
        1 => 'Resellerclub',
        2 => 'Email',
        3 => 'Custom',
    ];

    $trRepo = Mockery::mock(TldRegistrarRepository::class);
    $trRepo->shouldReceive('getIdNamePairs')->andReturn($registrars);
    $trRepo->shouldIgnoreMissing();

    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $emMock->shouldReceive('getRepository')->with(TldRegistrar::class)->andReturn($trRepo);

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    $result = $service->registrarGetPairs();

    expect($result)->toBeArray();
    expect($result)->toHaveCount(3);
});

test('gets active registrar', function (): void {
    $service = new Service();
    $tldRegistrarModel = new TldRegistrar();
    $tldRegistrarModel->setConfig(['key' => 'val']);

    $trRepo = Mockery::mock(TldRegistrarRepository::class);
    $trRepo->shouldReceive('findActiveRegistrar')->andReturn($tldRegistrarModel);
    $trRepo->shouldIgnoreMissing();

    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $emMock->shouldReceive('getRepository')->with(TldRegistrar::class)->andReturn($trRepo);

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    $result = $service->registrarGetActiveRegistrar();

    expect($result)->toBeInstanceOf(TldRegistrar::class);
});

test('gets registrar configuration', function (): void {
    $service = new Service();
    $config = [
        'config_param' => 'config_value',
    ];

    $di = container();
    $di['crypt'] = cryptMock();
    $service->setDi($di);

    $model = new TldRegistrar();
    $model->setConfig($config);

    $result = $service->registrarGetConfiguration($model);

    expect($result)->toBeArray();
    expect($result)->toBe($config);
});

test('gets registrar adapter config', function (): void {
    $service = new Service();
    $model = new TldRegistrar();
    $model->setRegistrar('Custom');

    $result = $service->registrarGetRegistrarAdapterConfig($model);
    expect($result)->toBeArray();
});

test('throws exception when getting registrar adapter config for non-existing registrar', function (): void {
    $service = new Service();
    $model = new TldRegistrar();
    $model->setRegistrar('NonExisting');

    expect(fn () => $service->registrarGetRegistrarAdapterConfig($model))
        ->toThrow(FOSSBilling\Core\Exception\BaseException::class);
});

test('gets registrar adapter', function (): void {
    $service = new Service();
    $di = container();
    $di['crypt'] = cryptMock();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);
    $model = new TldRegistrar();
    $model->setRegistrar('Custom');

    $result = $service->registrarGetRegistrarAdapter($model);

    expect($result)->toBeInstanceOf('Registrar_Adapter_' . $model->getRegistrar());
});

test('validates required registrar fields even when the adapter constructor does not', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('registrarGetConfiguration')->once()->andReturn([]);
    $service->shouldReceive('registrarGetRegistrarAdapterConfig')->once()->andReturn([
        'form' => [
            'host' => ['text', ['label' => 'EPP host', 'required' => true]],
        ],
    ]);
    $model = new TldRegistrar();
    $model->setName('Namingo EPP');
    $model->setRegistrar('Namingo');
    $model->setTestMode(false);

    expect(fn () => $service->registrarValidateConfiguration($model))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'missing required configuration');
});

test('validates conditional registrar fields using boolean snake case accessors', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('registrarGetConfiguration')->once()->andReturn([]);
    $service->shouldReceive('registrarGetRegistrarAdapterConfig')->once()->andReturn([
        'form' => [
            'sandbox_key' => ['text', [
                'required_when' => ['test_mode' => true],
            ]],
        ],
    ]);

    $model = new TldRegistrar();
    $model->setName('Custom');
    $model->setTestMode(true);

    expect(fn () => $service->registrarValidateConfiguration($model))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'missing required configuration');
});

test('throws exception when getting registrar adapter for non-existing registrar', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('registrarGetConfiguration')
        ->atLeast()->once()
        ->andReturn([]);

    $model = new TldRegistrar();
    $model->setRegistrar('NonExisting');

    expect(fn () => $serviceMock->registrarGetRegistrarAdapter($model))
        ->toThrow(Error::class);
});

test('removes registrar', function (): void {
    $service = new Service();

    $model = new TldRegistrar();
    setEntityId($model, 1);
    $model->setName('ResellerClub');

    $domainRepo = Mockery::mock(DomainRepository::class);
    $domainRepo->shouldReceive('findBy')->with(['registrar' => $model])->andReturn([]);
    $domainRepo->shouldIgnoreMissing();

    $tldRepo = Mockery::mock(TldRepository::class);
    $tldRepo->shouldReceive('findBy')->with(['registrar' => $model])->andReturn([]);
    $tldRepo->shouldIgnoreMissing();

    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $emMock->shouldReceive('getRepository')->with(ServiceDomain::class)->andReturn($domainRepo);
    $emMock->shouldReceive('getRepository')->with(Tld::class)->andReturn($tldRepo);

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $result = $service->registrarRm($model);

    expect($result)->toBeTrue();
});

test('throws exception when removing registrar with domains', function (): void {
    $service = new Service();
    $serviceDomainModel = new ServiceDomain();

    $model = new TldRegistrar();
    setEntityId($model, 1);

    $domainRepo = Mockery::mock(DomainRepository::class);
    $domainRepo->shouldReceive('findBy')->with(['registrar' => $model])->andReturn([$serviceDomainModel]);
    $domainRepo->shouldIgnoreMissing();

    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $emMock->shouldReceive('getRepository')->with(ServiceDomain::class)->andReturn($domainRepo);

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    expect(fn (): bool => $service->registrarRm($model))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Registrar is used by 1 domains');
});

test('converts registrar to api array', function (): void {
    $service = new Service();
    $config = [
        'label' => 'Label',
        'form' => 1,
    ];

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('registrarGetRegistrarAdapterConfig')
        ->atLeast()->once()
        ->andReturn($config);
    $serviceMock->shouldNotReceive('registrarGetConfiguration');

    $model = new TldRegistrar();
    setEntityId($model, 1);
    $model->setName('ResellerClub');
    $model->setTestMode(true);
    $model->setConfig(['param1' => 'value1']);

    $serviceMock->setDi(container());
    $serviceMock->registrarToApiArray($model);
});

test('converts registrar to api array masks secrets for an admin', function (): void {
    $service = new Service();
    $di = container();
    $di['crypt'] = cryptMock();
    $service->setDi($di);

    $model = new TldRegistrar();
    setEntityId($model, 1);
    $model->setName('Namecheap');
    $model->setRegistrar('Namecheap');
    $model->setTestMode(false);
    $model->setConfig([
        'api-user-id' => 'reseller-id',
        'api-key' => 'super-secret-key',
        'username' => 'my-username',
    ]);

    $result = $service->registrarToApiArray($model);

    expect($result['secret_fields'])->toContain('api-key');
    expect($result['secret_fields'])->not->toContain('api-user-id');
    expect($result['secret_fields'])->not->toContain('username');
    expect($result['config']['api-user-id'])->toBe('reseller-id');
    expect($result['config']['api-key'])->toBeNull();
    expect($result['config']['api-key_set'])->toBeTrue();
});

test('registrarUpdate keeps the existing secret when the incoming value is blank', function (): void {
    $service = new Service();

    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $di = container();
    $di['em'] = $emMock;
    $di['crypt'] = cryptMock();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['loggedin_admin'] = \Tests\Helpers\admin(['id' => 7]);
    $service->setDi($di);

    $model = new TldRegistrar();
    setEntityId($model, 1);
    $model->setRegistrar('Namecheap');
    $model->setConfig([
        'api-user-id' => 'reseller-id',
        'api-key' => 'existing-secret',
        'username' => 'existing-username',
        'ip' => '127.0.0.1',
    ]);

    $result = $service->registrarUpdate($model, [
        'config' => [
            'api-key' => Service::REGISTRAR_CREDENTIAL_KEEP_SENTINEL,
            'api-user-id' => 'new-reseller-id',
        ],
    ]);

    expect($result)->toBeTrue();
    $stored = $model->getConfig();
    $config = (new FOSSBilling\Core\Security\SecretFields($di['crypt']))->reveal($stored);
    expect($config['api-key'])->toBe('existing-secret');
    expect($config['api-user-id'])->toBe('new-reseller-id');
    expect($stored['api-user-id'])->toBe('new-reseller-id');
});

test('registrarUpdate rotates a secret when a new value is submitted', function (): void {
    $service = new Service();

    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $di = container();
    $di['em'] = $emMock;
    $di['crypt'] = cryptMock();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['loggedin_admin'] = \Tests\Helpers\admin(['id' => 7]);
    $service->setDi($di);

    $model = new TldRegistrar();
    setEntityId($model, 1);
    $model->setRegistrar('Namecheap');
    $model->setConfig([
        'api-user-id' => 'reseller-id',
        'api-key' => 'old-secret',
        'username' => 'existing-username',
        'ip' => '127.0.0.1',
    ]);

    $result = $service->registrarUpdate($model, ['config' => ['api-key' => 'new-secret']]);

    expect($result)->toBeTrue();
    $stored = $model->getConfig();
    $config = (new FOSSBilling\Core\Security\SecretFields($di['crypt']))->reveal($stored);
    expect($config['api-key'])->toBe('new-secret');
});

test('registrarUpdate stores registrar secrets encrypted at rest', function (): void {
    $service = new Service();

    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $di = container();
    $di['em'] = $emMock;
    $di['crypt'] = cryptMock();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['loggedin_admin'] = \Tests\Helpers\admin(['id' => 7]);
    $service->setDi($di);

    $model = new TldRegistrar();
    setEntityId($model, 1);
    $model->setRegistrar('Namecheap');
    $model->setConfig([
        'api-user-id' => 'reseller-id',
        'api-key' => 'old-secret',
        'username' => 'existing-username',
        'ip' => '127.0.0.1',
    ]);

    $result = $service->registrarUpdate($model, ['config' => ['api-key' => 'new-secret']]);

    expect($result)->toBeTrue();

    $raw = json_encode($model->getConfig(), JSON_THROW_ON_ERROR);
    expect($raw)->not->toContain('new-secret')
        ->and($raw)->toContain('reseller-id');

    $stored = $model->getConfig();
    expect($stored['api-key']['_fossbilling_encrypted'])->toStartWith(FOSSBilling\Core\Security\Crypt::CURRENT_FORMAT_PREFIX);

    $config = (new FOSSBilling\Core\Security\SecretFields($di['crypt']))->reveal($stored);
    expect($config['api-key'])->toBe('new-secret');
});

test('reads a legacy plaintext registrar configuration', function (): void {
    $service = new Service();
    $di = container();
    $di['crypt'] = cryptMock();
    $service->setDi($di);

    $model = new TldRegistrar();
    setEntityId($model, 1);
    $model->setName('Namecheap');
    $model->setRegistrar('Namecheap');
    $model->setTestMode(false);
    $model->setConfig([
        'api-key' => 'legacy-secret-key',
    ]);

    $result = $service->registrarToApiArray($model);

    expect($result['config']['api-key'])->toBeNull()
        ->and($result['config']['api-key_set'])->toBeTrue();
});

test('registrar adapter receives decrypted secrets from encrypted storage', function (): void {
    $service = new Service();
    $di = container();
    $di['crypt'] = cryptMock();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $stored = FOSSBilling\Core\SecretConfig::encryptSecretFields(
        ['api-key' => 'super-secret-key', 'username' => 'my-username', 'api-user-id' => 'reseller-id', 'ip' => '127.0.0.1'],
        ['api-key'],
        $di['crypt']
    );

    $model = new TldRegistrar();
    setEntityId($model, 1);
    $model->setName('Namecheap');
    $model->setRegistrar('Namecheap');
    $model->setTestMode(false);
    $model->setConfig($stored);

    $adapter = $service->registrarGetRegistrarAdapter($model);

    expect($adapter)->toBeInstanceOf(Registrar_Adapter_Namecheap::class)
        ->and($adapter->config['api-key'])->toBe('super-secret-key')
        ->and($adapter->config['api-user-id'])->toBe('reseller-id');
});

test('creates tld', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('registrarValidateConfiguration')->once();
    $data = [
        'tld' => '.com',
        'tld_registrar_id' => 1,
        'price_registration' => 1,
        'price_renew' => 1,
        'price_transfer' => 1,
        'min_years' => random_int(1, 5),
        'periods' => '5,1,1,3',
        'allow_register' => 1,
        'allow_transfer' => 1,
        'require_transfer_code' => 1,
        'additional_fields' => [['key' => 'registry_acknowledgement', 'label' => 'Registry acknowledgement', 'type' => 'checkbox']],
    ];

    $tldRegistrar = new TldRegistrar();

    $trRepo = Mockery::mock(TldRegistrarRepository::class);
    $trRepo->shouldReceive('find')->with(1)->andReturn($tldRegistrar);
    $trRepo->shouldIgnoreMissing();

    $createdModel = null;

    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $emMock->shouldReceive('getRepository')->with(TldRegistrar::class)->andReturn($trRepo);
    $emMock->shouldReceive('persist')->once()->andReturnUsing(function ($model) use (&$createdModel): void {
        setEntityId($model, 1);
        $createdModel = $model;
    });
    $emMock->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $result = $service->tldCreate($data);

    expect($result)->toBeInt();
    expect($result)->toBe(1);
    expect($createdModel->getPeriods())->toBe('1,3,5');
    expect($createdModel->isRequireTransferCode())->toBeTrue();
    expect($createdModel->getAdditionalFields())->toBe([$data['additional_fields'][0] + ['required' => false]]);
});

test('defaults require transfer code to false when creating a tld', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('registrarValidateConfiguration')->once();
    $data = [
        'tld' => '.com',
        'tld_registrar_id' => 1,
        'price_registration' => 1,
        'price_renew' => 1,
        'price_transfer' => 1,
    ];

    $tldRegistrar = new TldRegistrar();

    $trRepo = Mockery::mock(TldRegistrarRepository::class);
    $trRepo->shouldReceive('find')->with(1)->andReturn($tldRegistrar);
    $trRepo->shouldIgnoreMissing();

    $createdModel = null;

    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $emMock->shouldReceive('getRepository')->with(TldRegistrar::class)->andReturn($trRepo);
    $emMock->shouldReceive('persist')->once()->andReturnUsing(function ($model) use (&$createdModel): void {
        setEntityId($model, 1);
        $createdModel = $model;
    });
    $emMock->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $service->tldCreate($data);

    expect($createdModel->isRequireTransferCode())->toBeFalse();
    expect($createdModel->getAdditionalFields())->toBe([]);
});

test('updates tld', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('registrarValidateConfiguration')->once();
    $data = [
        'tld' => '.com',
        'tld_registrar_id' => 1,
        'price_registration' => 1,
        'price_renew' => 1,
        'price_transfer' => 1,
        'min_years' => random_int(1, 5),
        'periods' => '10,2',
        'allow_register' => true,
        'allow_transfer' => true,
        'require_transfer_code' => true,
        'active' => true,
    ];

    $tldRegistrar = new TldRegistrar();

    $trRepo = Mockery::mock(TldRegistrarRepository::class);
    $trRepo->shouldReceive('find')->with(1)->andReturn($tldRegistrar);
    $trRepo->shouldIgnoreMissing();

    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $emMock->shouldReceive('getRepository')->with(TldRegistrar::class)->andReturn($trRepo);
    $emMock->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $service->setDi($di);

    $model = new Tld();
    $model->setTld('.com');

    $result = $service->tldUpdate($model, $data);

    expect($result)->toBeTrue();
    expect($model->getPeriods())->toBe('2,10');
    expect($model->isRequireTransferCode())->toBeTrue();
});

test('preserves require transfer code when updating a tld without the field', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('registrarValidateConfiguration')->never();

    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $emMock->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $model = new Tld();
    $model->setTld('.com');
    $model->setRequireTransferCode(true);

    $service->tldUpdate($model, ['tld' => '.com']);

    expect($model->isRequireTransferCode())->toBeTrue();
});

test('clears tld periods when an empty value is provided', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('registrarValidateConfiguration')->never();

    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $emMock->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $model = new Tld();
    $model->setTld('.com');
    $model->setPeriods('1,2,5');

    $result = $service->tldUpdate($model, ['tld' => '.com', 'periods' => '']);

    expect($result)->toBeTrue();
    expect($model->getPeriods())->toBeNull();
});

test('saves additional registrant definitions and preserves them on unrelated updates', function (): void {
    $service = new Service();
    $di = container();
    $di['em'] = Mockery::mock(EntityManagerInterface::class)
        ->expects('flush')->times(3)->getMock();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $tld = (new Tld())->setTld('.co.uk');
    $fields = [
        [
            'key' => 'registrant_type',
            'label' => 'Registrant type',
            'type' => 'select',
            'required' => true,
            'options' => [
                ['value' => 'individual', 'label' => 'Individual'],
                ['value' => 'company', 'label' => 'Company', 'requires' => ['company_number']],
            ],
        ],
        ['key' => 'company_number', 'label' => 'Company number', 'type' => 'text', 'required' => false],
    ];

    $service->tldUpdate($tld, ['additional_fields' => $fields]);
    $service->tldUpdate($tld, ['price_renew' => '10.00']);

    expect($service->tldToApiArray($tld, \Tests\Helpers\admin())['additional_fields'])->toBe($fields)
        ->and($service->tldToApiArray($tld))->not->toHaveKey('additional_fields');

    $service->tldUpdate($tld, ['additional_fields' => []]);
    expect($tld->getAdditionalFields())->toBe([]);
});

test('rejects invalid additional registrant definitions before changing the tld', function (mixed $fields): void {
    $service = new Service();
    $tld = (new Tld())->setTld('.co.uk');

    expect(fn () => $service->tldUpdate($tld, ['additional_fields' => $fields]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class);
    expect($tld->getAdditionalFields())->toBe([]);
})->with([
    'not a list' => ['invalid'],
    'duplicate key' => [[
        ['key' => 'company_number', 'label' => 'Company number', 'type' => 'text'],
        ['key' => 'company_number', 'label' => 'Company number', 'type' => 'text'],
    ]],
    'missing select choices' => [[
        ['key' => 'registrant_type', 'label' => 'Registrant type', 'type' => 'select'],
    ]],
    'unknown required field' => [[
        ['key' => 'registrant_type', 'label' => 'Registrant type', 'type' => 'select',
            'options' => [['value' => 'company', 'label' => 'Company', 'requires' => ['company_number']]]],
    ]],
]);

test('rejects invalid tld pricing and minimum periods', function (array $data): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('registrarValidateConfiguration')->never();

    $di = container();
    $service->setDi($di);

    expect(fn () => $service->tldCreate(array_replace([
        'tld' => '.com',
        'tld_registrar_id' => 1,
        'price_registration' => 1,
        'price_renew' => 1,
        'price_transfer' => 1,
        'min_years' => 1,
    ], $data)))->toThrow(FOSSBilling\Core\Exception\InformationException::class);
})->with([
    'negative registration price' => [['price_registration' => -1]],
    'non-numeric renewal price' => [['price_renew' => 'free']],
    'non-positive minimum period' => [['min_years' => 0]],
    'non-numeric period in periods list' => [['periods' => '1,2,five']],
    'non-positive period in periods list' => [['periods' => '1,0,3']],
]);

test('creates registrar', function (): void {
    $service = new Service();

    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $emMock->shouldReceive('persist')->atLeast()->once();
    $emMock->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $result = $service->registrarCreate('ResellerClub');

    expect($result)->toBeTrue();
});

test('copies registrar', function (): void {
    $service = new Service();

    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $emMock->shouldReceive('persist')->once()->andReturnUsing(function ($model): void {
        setEntityId($model, 1);
    });
    $emMock->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $model = new TldRegistrar();
    $model->setName('ResellerClub');
    $model->setRegistrar('ResellerClub');
    $model->setTestMode(true);

    $result = $service->registrarCopy($model);

    expect($result)->toBeInt();
    expect($result)->toBe(1);
});

test('updates registrar', function (): void {
    $service = new Service();

    $di = container();
    $di['crypt'] = cryptMock();
    $di['logger'] = new Tests\Helpers\TestLogger();

    $service->setDi($di);

    $data = [
        'title' => 'ResellerClub',
        'test_mode' => 1,
        'config' => [
            'param1' => 'value1',
        ],
    ];

    $model = new TldRegistrar();
    $model->setRegistrar('Custom');

    $result = $service->registrarUpdate($model, $data);

    expect($result)->toBeTrue();
});

test('preserves registrar configuration fields omitted from an update', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('registrarGetRegistrarAdapterConfig')
        ->once()
        ->andReturn(['form' => []]);
    $service->shouldReceive('registrarValidateConfiguration')->once();

    $di = container();
    $di['crypt'] = cryptMock();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $model = new TldRegistrar();
    $model->setRegistrar('Custom');
    $model->setConfig(['existing' => 'value']);

    $service->registrarUpdate($model, ['config' => ['new' => 'value']]);

    expect($model->getConfig())->toBe([
        'existing' => 'value',
        'new' => 'value',
    ]);
});

test('allows registrar metadata updates with an incomplete existing configuration', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('registrarValidateConfiguration')->never();

    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $model = new TldRegistrar();
    $model->setName('Old name');
    $model->setRegistrar('Custom');
    $model->setConfig(null);

    expect($service->registrarUpdate($model, ['title' => 'New name']))->toBeTrue();
    expect($model->getName())->toBe('New name');
});

test('updates domain', function (): void {
    $service = new Service();

    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();

    $service->setDi($di);

    $data = [
        'ns1' => 'ns1.example.com',
        'ns2' => 'ns2.example.com',
        'ns3' => 'ns3.example.com',
        'ns4' => 'ns4.example.com',
        'period' => 1,
        'privacy' => 1,
        'locked' => 1,
        'transfer_code' => 'EPPCODE',
    ];

    $model = new ServiceDomain();
    setEntityId($model, 1);

    $result = $service->updateDomain($model, $data);

    expect($result)->toBeTrue();
});

test('an unreadable registrar credential can be edited without revealing the old value', function (): void {
    $service = new Service();
    $di = container();
    $di['crypt'] = cryptMock();
    $di['em']->shouldReceive('flush')->once();
    $di['loggedin_admin'] = Tests\Helpers\admin(['id' => 7]);
    $service->setDi($di);
    $model = (new TldRegistrar())->setRegistrar('Namecheap')->setConfig([
        'api-key' => ['_fossbilling_encrypted' => 'v3:broken'],
        'api-user-id' => 'reseller', 'username' => 'example', 'ip' => '127.0.0.1',
    ]);
    setEntityId($model, 1);
    $masked = $service->registrarToApiArray($model);
    expect($masked['config']['api-key'])->toBeNull()->and($masked['config']['api-key_set'])->toBeTrue();
    $service->registrarUpdate($model, ['config' => ['api-key' => 'replacement-secret']]);
    expect($service->registrarGetConfiguration($model)['api-key'])->toBe('replacement-secret');
});

test('cron retries deferred registrar encryption without changing another registrar', function (): void {
    $first = (new TldRegistrar())->setRegistrar('Namecheap')->setConfig(['api-key' => 'first-secret']);
    $second = (new TldRegistrar())->setRegistrar('Namecheap')->setConfig(['api-key' => 'second-secret']);
    setEntityId($first, 1);
    setEntityId($second, 2);
    $available = false;
    $repo = Mockery::mock(TldRegistrarRepository::class);
    $repo->shouldReceive('findAll')->times(3)->andReturn([$first, $second]);
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('registrarGetRegistrarAdapterConfig')->andReturnUsing(function (TldRegistrar $model) use (&$available): array {
        if (!$available && $model->getId() === 1) {
            throw new FOSSBilling\Core\Exception\InformationException('Missing adapter');
        }

        return ['form' => ['api-key' => ['password', ['secret' => true]]]];
    });
    $di = container();
    $di['em']->shouldReceive('getRepository')->with(TldRegistrar::class)->andReturn($repo);
    $di['em']->shouldReceive('flush')->times(3);
    $service->setDi($di);
    $service->migrateConfigSecrets();
    $preserved = $second->getConfig();
    expect($first->getConfig()['api-key'])->toBe('first-secret')->and($preserved['api-key'])->toBeArray();
    $available = true;
    $event = new Box\Mod\Cron\Event\BeforeAdminCronRunEvent();
    $service->retryDeferredConfigSecrets($event);
    $upgraded = $first->getConfig();
    $service->retryDeferredConfigSecrets($event);
    expect($first->getConfig())->toBe($upgraded)->and($second->getConfig())->toBe($preserved)
        ->and($service->registrarGetConfiguration($first)['api-key'])->toBe('first-secret');
});

test('deferred registrar retry stops cron after unexpected persistence or adapter errors', function (Throwable $failure): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $service->shouldReceive('migrateConfigSecrets')->with(true)->once()->andThrow($failure);

    expect(fn () => $service->retryDeferredConfigSecrets(new Box\Mod\Cron\Event\BeforeAdminCronRunEvent()))
        ->toThrow($failure::class, $failure->getMessage());
})->with([
    'adapter contract' => [new TypeError('Broken adapter contract')],
    'closed entity manager' => [Doctrine\ORM\Exception\EntityManagerClosed::create()],
]);

test('clientSettableConfigKeys allows domain fields but not free domain offer', function (): void {
    $service = new Service();
    $allowed = $service->clientSettableConfigKeys();

    expect($allowed)->toContain('action');
    expect($allowed)->toContain('register_sld');
    expect($allowed)->toContain('register_tld');
    expect($allowed)->toContain('register_years');
    expect($allowed)->toContain('transfer_sld');
    expect($allowed)->toContain('transfer_tld');
    expect($allowed)->toContain('owndomain_sld');
    expect($allowed)->toContain('owndomain_tld');
    expect($allowed)->toContain('ns1');
    expect($allowed)->toContain('ns2');
    expect($allowed)->toContain('ns3');
    expect($allowed)->toContain('ns4');
    expect($allowed)->not->toContain('free_domain');
    expect($allowed)->not->toContain('free_transfer');
    expect($allowed)->not->toContain('free_tlds');
    expect($allowed)->not->toContain('free_domain_periods');
});

test('adminControlledConfigKeys returns the domain admin keys', function (): void {
    $service = new Service();

    expect($service->adminControlledConfigKeys())->toContain(
        'free_domain',
        'free_transfer',
        'free_tlds',
        'free_domain_periods',
        'free_domain_renewals',
    );
});
