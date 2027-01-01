<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use function Tests\Helpers\container;
use function Tests\Helpers\createEntity;
use function Tests\Helpers\moduleService;

test('getDi returns dependency injection container', function (): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $di = container();
    $adminClient->setDi($di);
    $getDi = $adminClient->getDi();
    expect($getDi)->toEqual($di);
});

test('getList returns array', function (): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $identity = \Tests\Helpers\admin();
    $adminClient->setIdentity($identity);
    $queryBuilder = Mockery::mock(Doctrine\ORM\QueryBuilder::class);
    $simpleResultArr = [
        'list' => [
            ['id' => 1, 'group' => null],
        ],
    ];

    $repository = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
    $repository->shouldReceive('getSearchQueryBuilder')
        ->once()
        ->with([])
        ->andReturn($queryBuilder);
    $repository->shouldReceive('getListContext')
        ->once()
        ->with([1])
        ->andReturn([1 => ['balance' => 10.0, 'group' => 'VIP']]);

    $serviceMock = Mockery::mock(Box\Mod\Client\Service::class);
    $serviceMock
    ->shouldReceive('getClientRepository')
    ->once()
    ->andReturn($repository);

    $pagerMock = Mockery::mock(FOSSBilling\Core\Pagination\Service::class)->makePartial();

    $pagerMock
    ->shouldReceive('paginateDoctrineQuery')
    ->once()
    ->with($queryBuilder, Mockery::type(FOSSBilling\Core\Pagination\Options::class), Mockery::type(Box\Mod\Staff\Entity\Admin::class))
    ->andReturn($simpleResultArr);

    $invoiceServiceMock = Mockery::mock(Box\Mod\Invoice\Service::class);
    $invoiceServiceMock->shouldReceive('getReservedCreditForClients')->once()->with([1])->andReturn([1 => 4.0]);

    $di = container();
    $di['pager'] = $pagerMock;
    $di['mod_service'] = $di->protect(moduleService([
        'invoice' => $invoiceServiceMock,
    ]));

    $adminClient->setService($serviceMock);
    $adminClient->setDi($di);
    $data = [];

    $result = $adminClient->get_list($data);
    expect($result['list'])->toBe([['id' => 1, 'group' => 'VIP', 'balance' => 6.0]]);
});

test('getPairs returns array', function (): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $serviceMock = Mockery::mock(Box\Mod\Client\Service::class);
    $serviceMock->shouldReceive('getPairs')->atLeast()->once()->andReturn([]);

    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['client' => $serviceMock]));

    $adminClient->setDi($di);

    $data = ['id' => 1];
    $result = $adminClient->get_pairs($data);
    expect($result)->toBeArray();
});

test('get returns array', function (): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $model = createEntity(Box\Mod\Client\Entity\Client::class);

    $serviceMock = Mockery::mock(Box\Mod\Client\Service::class);
    $serviceMock->shouldReceive('get')->atLeast()->once()->andReturn($model);
    $serviceMock
    ->shouldReceive('toApiArray')
    ->atLeast()->once()
    ->andReturn([]);

    $adminClient->setService($serviceMock);

    $result = $adminClient->get([]);
    expect($result)->toBeArray();
});

test('login returns array', function (): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());

    $sessionArray = [
        'id' => 1,
        'email' => 'email@example.com',
        'name' => 'John Smith',
        'role' => 'client',
    ];
    $serviceMock = Mockery::mock(Box\Mod\Client\Service::class);
    $serviceMock->shouldReceive('toSessionArray')->atLeast()->once()->andReturn($sessionArray);

    $sessionMock = Mockery::mock(FOSSBilling\Core\Session::class);
    $sessionMock->shouldReceive('set')->atLeast()->once();

    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['client' => $serviceMock]));
    $di['session'] = $sessionMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $validatorStub = $this->createStub(FOSSBilling\Core\Validation\Validator::class);
    $di['validator'] = $validatorStub;

    $adminClient->setDi($di);

    $data = ['id' => 1];
    $result = $adminClient->login($data);
    expect($result)->toBeArray();
});

test('create returns int', function (): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $data = [
        'email' => 'email@example.com',
        'first_name' => 'John', 'password' => 'StrongPass123',
    ];

    $model = createEntity(Box\Mod\Client\Entity\Client::class);

    $serviceMock = Mockery::mock(Box\Mod\Client\Service::class);
    $serviceMock->shouldReceive('emailAlreadyRegistered')->atLeast()->once()->andReturn(false);
    $serviceMock->shouldReceive('adminCreateClient')->atLeast()->once()->andReturn(1);

    $di = container();

    $adminClient->setDi($di);
    $adminClient->setService($serviceMock);

    $result = $adminClient->create($data);

    expect($result)->toBeInt();
});

test('create throws exception when email is already registered', function (): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $data = [
        'email' => 'email@example.com',
        'first_name' => 'John', 'password' => 'StrongPass123',
    ];

    $serviceMock = Mockery::mock(Box\Mod\Client\Service::class);
    $serviceMock->shouldReceive('emailAlreadyRegistered')->atLeast()->once()->andReturn(true);

    $di = container();

    $adminClient->setDi($di);
    $adminClient->setService($serviceMock);

    $adminClient->create($data);
})->throws(FOSSBilling\Core\Exception\BaseException::class, 'This email address is already registered.');

test('delete rejects malformed client IDs before accessing the repository', function (mixed $id): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $di = container();
    $entityManager = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $entityManager->shouldNotReceive('getRepository');
    $di['em'] = $entityManager;
    $adminClient->setDi($di);

    (new FOSSBilling\Core\Api\Dispatcher())->validateRequiredParams($adminClient, 'delete', ['id' => $id]);

    expect(fn () => $adminClient->delete(['id' => $id]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Invalid client ID');
})->with([
    'array without identifier' => [['unexpected' => 1]],
    'identifier array' => [['id' => 1]],
    'boolean' => [true],
    'fraction' => [1.5],
    'fraction string' => ['1.5'],
    'zero' => [0],
    'negative' => [-1],
    'text' => ['invalid'],
    'overflow' => ['9223372036854775808'],
]);

test('delete returns true', function (int|string $id): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $data = ['id' => $id];

    $calls = new ArrayObject();
    $dispatcher = new readonly class($calls) {
        public function __construct(private ArrayObject $calls)
        {
        }

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->calls->append($event);

            return $event;
        }
    };

    $serviceMock = Mockery::mock(Box\Mod\Client\Service::class)->makePartial();
    $serviceMock->shouldReceive('remove')->once()->andReturnUsing(static function () use ($calls): void {
        $calls->append('remove');
    });

    $di = container();
    $di['event_dispatcher'] = $dispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $validatorStub = $this->createStub(FOSSBilling\Core\Validation\Validator::class);
    $di['validator'] = $validatorStub;

    $adminClient->setDi($di);
    $adminClient->setService($serviceMock);
    $result = $adminClient->delete($data);

    expect($result)->toBeTrue();
    expect($calls->getArrayCopy())->toEqual([
        new Box\Mod\Client\Event\BeforeAdminClientDeleteEvent(1),
        'remove',
        new Box\Mod\Client\Event\AfterAdminClientDeleteEvent(1),
    ]);
})->with([1, '1']);

test('update returns true', function (): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $data = [
        'id' => 1,
        'first_name' => 'John', 'password' => 'StrongPass123',
        'last_name' => 'Smith',
        'aid' => '0',
        'gender' => 'male',
        'birthday' => '1999-01-01',
        'company' => 'LTD Testing',
        'company_vat' => 'VAT0007',
        'address_1' => 'United States',
        'address_2' => 'Utah',
        'phone_cc' => '+1',
        'phone' => '555-345-345',
        'notes' => 'none',
        'country' => 'US',
        'postcode' => 'IL-11123',
        'city' => 'Chicago',
        'state' => 'IL',
        'currency' => 'USD',
        'tax_exempt' => 'N/A',
        'created_at' => '2012-05-10',
        'email' => 'test@example.com',
        'group_id' => 1,
        'status' => 'test status',
        'company_number' => '1234',
        'type' => '',
        'lang' => 'en',
        'custom_1' => '',
        'custom_2' => '',
        'custom_3' => '',
        'custom_4' => '',
        'custom_5' => '',
        'custom_6' => '',
        'custom_7' => '',
        'custom_8' => '',
        'custom_9' => '',
        'custom_10' => '',
    ];

    $serviceMock = Mockery::mock(Box\Mod\Client\Service::class);
    $serviceMock->shouldReceive('emailAlreadyRegistered')->atLeast()->once()->andReturn(false);
    $serviceMock->shouldReceive('applyEmailChange')
        ->once()
        ->with(Mockery::type(Box\Mod\Client\Entity\Client::class), 'test@example.com');
    $serviceMock->shouldReceive('canChangeCurrency')->atLeast()->once()->andReturn(true);

    $dispatcher = new class {
        public array $events = [];

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['client' => $serviceMock]));
    $di['event_dispatcher'] = $dispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();

    $adminClient->setDi($di);
    $result = $adminClient->update($data);
    expect($result)->toBeTrue();
    expect($dispatcher->events)->toHaveCount(2);
    expect($dispatcher->events[0])->toBeInstanceOf(Box\Mod\Client\Event\BeforeAdminClientUpdateEvent::class);
    expect($dispatcher->events[0]->clientId)->toBe(1);
    expect($dispatcher->events[0]->input)->not->toHaveKey('password');
    expect($dispatcher->events[1])->toEqual(new Box\Mod\Client\Event\AfterAdminClientUpdateEvent(1));
});

test('update assigns group_ids through the client service', function (): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $client = createEntity(Box\Mod\Client\Entity\Client::class, ['id' => 1]);

    $clientRepository = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
    $clientRepository->shouldReceive('find')->once()->with(1)->andReturn($client);

    $clientService = Mockery::mock(Box\Mod\Client\Service::class);
    $clientService->shouldReceive('setClientGroupIds')->once()->with($client, ['7']);

    $di = container();
    $em = $di['em'];
    $em->shouldReceive('getRepository')->with(Box\Mod\Client\Entity\Client::class)->andReturn($clientRepository);
    $em->shouldReceive('persist')->once()->with($client);
    $em->shouldReceive('flush')->once();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod_service'] = $di->protect(moduleService(['client' => $clientService]));

    $adminClient->setDi($di);
    $adminClient->setService($clientService);

    expect($adminClient->update(['id' => 1, 'group_ids' => ['7']]))->toBeTrue();
});

test('update ignores the empty hidden group_ids input from unchecked boxes', function (): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $client = createEntity(Box\Mod\Client\Entity\Client::class, ['id' => 1]);

    $clientRepository = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
    $clientRepository->shouldReceive('find')->once()->with(1)->andReturn($client);

    $clientService = Mockery::mock(Box\Mod\Client\Service::class);
    $clientService->shouldReceive('setClientGroupIds')->once()->with($client, ['7']);

    $di = container();
    $em = $di['em'];
    $em->shouldReceive('getRepository')->with(Box\Mod\Client\Entity\Client::class)->andReturn($clientRepository);
    $em->shouldReceive('persist')->once()->with($client);
    $em->shouldReceive('flush')->once();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod_service'] = $di->protect(moduleService(['client' => $clientService]));

    $adminClient->setDi($di);
    $adminClient->setService($clientService);

    expect($adminClient->update(['id' => 1, 'group_ids' => ['', '7']]))->toBeTrue();
});

test('update clears groups when group_ids is empty', function (): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $client = createEntity(Box\Mod\Client\Entity\Client::class, ['id' => 1]);

    $clientRepository = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
    $clientRepository->shouldReceive('find')->once()->with(1)->andReturn($client);

    $clientService = Mockery::mock(Box\Mod\Client\Service::class);
    $clientService->shouldReceive('setClientGroupIds')->once()->with($client, []);

    $di = container();
    $em = $di['em'];
    $em->shouldReceive('getRepository')->with(Box\Mod\Client\Entity\Client::class)->andReturn($clientRepository);
    $em->shouldReceive('persist')->once()->with($client);
    $em->shouldReceive('flush')->once();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod_service'] = $di->protect(moduleService(['client' => $clientService]));

    $adminClient->setDi($di);
    $adminClient->setService($clientService);

    expect($adminClient->update(['id' => 1, 'group_ids' => []]))->toBeTrue();
});

test('update stores the tri-state merge_renewals preference', function (mixed $input, ?bool $expected): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $client = createEntity(Box\Mod\Client\Entity\Client::class, ['id' => 1]);

    $clientRepository = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
    $clientRepository->shouldReceive('find')->once()->with(1)->andReturn($client);

    $clientService = Mockery::mock(Box\Mod\Client\Service::class);

    $di = container();
    $em = $di['em'];
    $em->shouldReceive('getRepository')->with(Box\Mod\Client\Entity\Client::class)->andReturn($clientRepository);
    $em->shouldReceive('persist')->once()->with($client);
    $em->shouldReceive('flush')->once();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod_service'] = $di->protect(moduleService(['client' => $clientService]));

    $adminClient->setDi($di);
    $adminClient->setService($clientService);

    expect($adminClient->update(['id' => 1, 'merge_renewals' => $input]))->toBeTrue()
        ->and($client->getMergeRenewals())->toBe($expected);
})->with([
    'opt-in merges' => ['1', true],
    'opt-out never merges' => ['0', false],
    'string false never merges' => ['false', false],
    'empty inherits the global setting' => ['', null],
]);

test('update rejects a non-integer group id', function (): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $client = createEntity(Box\Mod\Client\Entity\Client::class, ['id' => 1]);

    $clientRepository = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
    $clientRepository->shouldReceive('find')->once()->with(1)->andReturn($client);

    $di = container();
    $em = $di['em'];
    $em->shouldReceive('getRepository')->with(Box\Mod\Client\Entity\Client::class)->andReturn($clientRepository);
    $di['mod_service'] = $di->protect(moduleService(['client' => Mockery::mock(Box\Mod\Client\Service::class)]));

    $adminClient->setDi($di);

    expect(fn () => $adminClient->update(['id' => 1, 'group_ids' => ['invalid']]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'Invalid client group ID');
});

test('update throws exception when email is already registered', function (): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $data = [
        'id' => 1,
        'first_name' => 'John', 'password' => 'StrongPass123',
        'last_name' => 'Smith',
        'aid' => '0',
        'gender' => 'male',
        'birthday' => '1999-01-01',
        'company' => 'LTD Testing',
        'company_vat' => 'VAT0007',
        'address_1' => 'United States',
        'address_2' => 'Utah',
        'phone_cc' => '+1',
        'phone' => '555-345-345',
        'document_type' => 'doc',
        'document_nr' => '1',
        'notes' => 'none',
        'country' => 'Moon',
        'postcode' => 'IL-11123',
        'city' => 'Chicago',
        'state' => 'IL',
        'currency' => 'USD',
        'tax_exempt' => 'N/A',
        'created_at' => '2012-05-10',
        'email' => 'test@example.com',
        'group_id' => 1,
        'status' => 'test status',
        'company_number' => '1234',
        'type' => '',
        'lang' => 'en',
        'custom_1' => '',
        'custom_2' => '',
        'custom_3' => '',
        'custom_4' => '',
        'custom_5' => '',
        'custom_6' => '',
        'custom_7' => '',
        'custom_8' => '',
        'custom_9' => '',
        'custom_10' => '',
    ];

    $serviceMock = Mockery::mock(Box\Mod\Client\Service::class);
    $serviceMock->shouldReceive('emailAlreadyRegistered')->atLeast()->once()->andReturn(true);

    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['client' => $serviceMock]));
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['validator'] = new FOSSBilling\Core\Validation\Validator();

    $adminClient->setDi($di);

    $adminClient->update($data);
})->throws(FOSSBilling\Core\Exception\BaseException::class, 'This email address is already registered.');

test('update rejects changing protected email fields without the change_email permission', function (string $field, mixed $value): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $client = createEntity(Box\Mod\Client\Entity\Client::class, [
        'id' => 1,
        'email' => 'owner@example.com',
        'email_approved' => false,
    ]);

    $clientRepository = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
    $clientRepository->shouldReceive('find')->once()->with(1)->andReturn($client);

    $clientService = Mockery::mock(Box\Mod\Client\Service::class);
    $clientService->shouldNotReceive('emailAlreadyRegistered');
    $clientService->shouldNotReceive('applyEmailChange');

    $staffService = Mockery::mock(Box\Mod\Staff\Service::class);
    $staffService->shouldReceive('checkPermissionsAndThrowException')
        ->once()->with('client', 'edit_profile', null, Mockery::any())->andReturn(true);
    $staffService->shouldReceive('checkPermissionsAndThrowException')
        ->once()->with('client', 'change_email', null, Mockery::any())
        ->andThrow(new FOSSBilling\Core\Exception\InformationException('You need the "client.change_email" permission to perform this action', [], 403));

    $di = container();
    $em = $di['em'];
    $em->shouldReceive('getRepository')->with(Box\Mod\Client\Entity\Client::class)->andReturn($clientRepository);
    $em->shouldNotReceive('persist');
    $em->shouldNotReceive('flush');
    $di['mod_service'] = $di->protect(moduleService(['staff' => $staffService, 'client' => $clientService]));
    $di['logger'] = new Tests\Helpers\TestLogger();

    $adminClient->setDi($di);
    $adminClient->setService($clientService);

    expect(fn (): bool => $adminClient->update(['id' => 1, $field => $value]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'client.change_email');
    expect($client->getEmail())->toBe('owner@example.com')
        ->and($client->getEmailApproved())->toBeFalse();
})->with([
    'email' => ['email', 'attacker@example.com'],
    'email approval' => ['email_approved', 1],
]);

test('update allows unchanged email and approval values without the change_email permission', function (): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $client = createEntity(Box\Mod\Client\Entity\Client::class, [
        'id' => 1,
        'email' => 'owner@example.com',
        'email_approved' => false,
    ]);

    $clientRepository = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
    $clientRepository->shouldReceive('find')->once()->with(1)->andReturn($client);

    $clientService = Mockery::mock(Box\Mod\Client\Service::class);
    $clientService->shouldReceive('emailAlreadyRegistered')->once()->with('owner@example.com', $client)->andReturn(false);
    $clientService->shouldNotReceive('applyEmailChange');

    $staffService = Mockery::mock(Box\Mod\Staff\Service::class);
    $staffService->shouldReceive('checkPermissionsAndThrowException')
        ->once()->with('client', 'edit_profile', null, Mockery::any())->andReturn(true);

    $di = container();
    $em = $di['em'];
    $em->shouldReceive('getRepository')->with(Box\Mod\Client\Entity\Client::class)->andReturn($clientRepository);
    $em->shouldReceive('persist')->once()->with($client);
    $em->shouldReceive('flush')->once();
    $di['mod_service'] = $di->protect(moduleService(['staff' => $staffService, 'client' => $clientService]));
    $di['logger'] = new Tests\Helpers\TestLogger();

    $adminClient->setDi($di);
    $adminClient->setService($clientService);

    expect($adminClient->update([
        'id' => 1,
        'email' => 'owner@example.com',
        'email_approved' => 0,
    ]))->toBeTrue()
        ->and($client->getEmailApproved())->toBeFalse();
});

test('update applies an authorized email change and ignores the submitted approval value', function (): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $client = createEntity(Box\Mod\Client\Entity\Client::class, [
        'id' => 1,
        'email' => 'owner@example.com',
        'email_approved' => true,
    ]);

    $clientRepository = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
    $clientRepository->shouldReceive('find')->once()->with(1)->andReturn($client);

    $inTransaction = false;

    $clientService = Mockery::mock(Box\Mod\Client\Service::class);
    $clientService->shouldReceive('emailAlreadyRegistered')->once()->with('new@example.com', $client)->andReturn(false);
    $clientService->shouldReceive('applyEmailChange')
        ->once()
        ->with($client, 'new@example.com')
        ->andReturnUsing(static function (Box\Mod\Client\Entity\Client $changedClient, string $email) use (&$inTransaction): bool {
            expect($inTransaction)->toBeTrue();
            $changedClient->setEmail($email);
            $changedClient->setEmailApproved(false);

            return true;
        });
    $clientService->shouldReceive('sendEmailConfirmationForClient')
        ->once()
        ->with($client)
        ->andReturnUsing(static function () use (&$inTransaction): void {
            expect($inTransaction)->toBeFalse();
        });

    $staffService = Mockery::mock(Box\Mod\Staff\Service::class);
    $staffService->shouldReceive('checkPermissionsAndThrowException')
        ->once()->with('client', 'edit_profile', null, Mockery::any())->andReturn(true);
    $staffService->shouldReceive('checkPermissionsAndThrowException')
        ->once()->with('client', 'change_email', null, Mockery::any())->andReturn(true);

    $di = container();
    $em = $di['em'];
    $em->shouldReceive('getRepository')->with(Box\Mod\Client\Entity\Client::class)->andReturn($clientRepository);
    $em->shouldReceive('wrapInTransaction')->once()->andReturnUsing(static function (callable $callback) use (&$inTransaction): mixed {
        $inTransaction = true;

        try {
            return $callback();
        } finally {
            $inTransaction = false;
        }
    });
    $em->shouldReceive('persist')->once()->with($client);
    $em->shouldReceive('flush')->once()->andReturnUsing(static function () use (&$inTransaction): void {
        expect($inTransaction)->toBeTrue();
    });
    $di['mod_service'] = $di->protect(moduleService(['staff' => $staffService, 'client' => $clientService]));
    $di['logger'] = new Tests\Helpers\TestLogger();

    $adminClient->setDi($di);
    $adminClient->setService($clientService);

    expect($adminClient->update([
        'id' => 1,
        'email' => 'new@example.com',
        'email_approved' => 1,
    ]))->toBeTrue()
        ->and($client->getEmail())->toBe('new@example.com')
        ->and($client->getEmailApproved())->toBeFalse();
});

test('update applies an authorized email_approved change when the email is unchanged', function (): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $client = createEntity(Box\Mod\Client\Entity\Client::class, [
        'id' => 1,
        'email' => 'owner@example.com',
        'email_approved' => false,
    ]);

    $clientRepository = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
    $clientRepository->shouldReceive('find')->once()->with(1)->andReturn($client);

    $clientService = Mockery::mock(Box\Mod\Client\Service::class);
    $clientService->shouldNotReceive('applyEmailChange');

    $staffService = Mockery::mock(Box\Mod\Staff\Service::class);
    $staffService->shouldReceive('checkPermissionsAndThrowException')
        ->once()->with('client', 'edit_profile', null, Mockery::any())->andReturn(true);
    $staffService->shouldReceive('checkPermissionsAndThrowException')
        ->once()->with('client', 'change_email', null, Mockery::any())->andReturn(true);

    $di = container();
    $em = $di['em'];
    $em->shouldReceive('getRepository')->with(Box\Mod\Client\Entity\Client::class)->andReturn($clientRepository);
    $em->shouldReceive('persist')->once()->with($client);
    $em->shouldReceive('flush')->once();
    $di['mod_service'] = $di->protect(moduleService(['staff' => $staffService, 'client' => $clientService]));
    $di['logger'] = new Tests\Helpers\TestLogger();

    $adminClient->setDi($di);
    $adminClient->setService($clientService);

    expect($adminClient->update(['id' => 1, 'email_approved' => 1]))->toBeTrue()
        ->and($client->getEmailApproved())->toBeTrue();
});

test('update throws exception when id is not passed', function (): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $data = [];

    $di = container();

    $di['validator'] = new FOSSBilling\Core\Validation\Validator();
    $adminClient->setDi($di);

    // Validate required parameters before calling update
    $validator = $di['validator'];
    $validator->checkRequiredParamsForArray(['id' => 'Client ID was not passed'], $data);

    $adminClient->update($data);
})->throws(FOSSBilling\Core\Exception\BaseException::class, 'Client ID was not passed');

test('changePassword returns true', function (): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $data = [
        'id' => 1,
        'password' => 'strongPass',
        'password_confirm' => 'strongPass',
    ];

    $dispatcher = new class {
        public array $events = [];

        public function dispatch(FOSSBilling\Core\Events\Event $event): FOSSBilling\Core\Events\Event
        {
            $this->events[] = $event;

            return $event;
        }
    };

    $passwordMock = Mockery::mock(FOSSBilling\Core\Security\PasswordManager::class);
    $passwordMock->shouldReceive('hashIt')->atLeast()->once()->with($data['password'])->andReturn('new-password-hash');

    $profileService = Mockery::mock(Box\Mod\Profile\Service::class);
    $profileService->shouldReceive('invalidateSessions')->atLeast()->once();

    $di = container();
    $di['event_dispatcher'] = $dispatcher;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['password'] = $passwordMock;
    $validatorStub = $this->createStub(FOSSBilling\Core\Validation\Validator::class);
    $di['validator'] = $validatorStub;
    $di['mod_service'] = $di->protect(moduleService(['profile' => $profileService]));

    $adminClient->setDi($di);

    $di['em']->getRepository(Box\Mod\Client\Entity\ClientPasswordReset::class)->shouldReceive('changePassword')->once()->with(Mockery::type(Box\Mod\Client\Entity\Client::class), 'new-password-hash');
    $result = $adminClient->change_password($data);
    expect($result)->toBeTrue();
    expect($dispatcher->events)->toEqual([
        new Box\Mod\Client\Event\BeforeAdminClientPasswordChangeEvent(1),
        new Box\Mod\Client\Event\AfterAdminClientPasswordChangeEvent(1),
    ]);
});

test('changePassword throws exception when passwords do not match', function (): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $data = [
        'id' => 1,
        'password' => 'strongPass',
        'password_confirm' => 'NotIdentical',
    ];

    $validatorStub = new FOSSBilling\Core\Validation\Validator();

    $di = container();
    $di['validator'] = $validatorStub;
    $di['mod_service'] = $di->protect(moduleService());
    $adminClient->setDi($di);

    $adminClient->change_password($data);
})->throws(FOSSBilling\Core\Exception\BaseException::class, 'Passwords do not match');

test('balanceGetList delegates to the shared balance list', function (): void {
    $api = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $data = ['client_id' => 3];
    $service = Mockery::mock(Box\Mod\Client\ServiceBalance::class);
    $service->expects('getList')->with($data)->andReturn(['list' => [['id' => 7]]]);
    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['client:balance' => $service]));
    $api->setDi($di);

    expect($api->balance_get_list($data))->toBe(['list' => [['id' => 7]]]);
});

test('balanceDelete returns true', function (): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $data = [
        'id' => 1,
    ];

    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $validatorStub = $this->createStub(FOSSBilling\Core\Validation\Validator::class);
    $di['validator'] = $validatorStub;

    $adminClient->setDi($di);

    $result = $adminClient->balance_delete($data);
    expect($result)->toBeTrue();
});

test('balanceAddFunds returns true', function (): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $data = [
        'id' => 1,
        'amount' => '1.00',
        'description' => 'testDescription',
    ];

    $serviceMock = Mockery::mock(Box\Mod\Client\Service::class);
    $serviceMock->shouldReceive('addFunds')->atLeast()->once();

    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['client' => $serviceMock]));

    $validatorStub = $this->createStub(FOSSBilling\Core\Validation\Validator::class);
    $di['validator'] = $validatorStub;

    $adminClient->setDi($di);

    $result = $adminClient->balance_add_funds($data);
    expect($result)->toBeTrue();
});

test('batchExpirePasswordReminders returns true', function (): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $expiredArr = [
        createEntity(Box\Mod\Client\Entity\ClientPasswordReset::class),
    ];

    $serviceMock = Mockery::mock(Box\Mod\Client\Service::class);
    $serviceMock->shouldReceive('getExpiredPasswordReminders')->atLeast()->once()->andReturn($expiredArr);

    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['client' => $serviceMock]));
    $di['logger'] = new Tests\Helpers\TestLogger();

    $adminClient->setDi($di);

    $result = $adminClient->batch_expire_password_reminders();
    expect($result)->toBeTrue();
});

test('loginHistoryGetList returns array', function (): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $data = [];
    $pagerResultSet = [
        'list' => [],
    ];

    $serviceMock = Mockery::mock(Box\Mod\Client\Service::class);
    $serviceMock
    ->shouldReceive('getHistorySearchQuery')
    ->atLeast()->once()
    ->andReturn(['String', []]);

    $pagerMock = Mockery::mock(FOSSBilling\Core\Pagination\Service::class)->makePartial();

    $pagerMock
    ->shouldReceive('getPaginatedResultSet')
    ->atLeast()->once()
    ->andReturn($pagerResultSet);

    $di = container();
    $di['pager'] = $pagerMock;

    $adminClient->setDi($di);
    $adminClient->setService($serviceMock);

    $result = $adminClient->login_history_get_list($data);
    expect($result)->toBeArray();
});

test('getStatuses returns array', function (): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $serviceMock = Mockery::mock(Box\Mod\Client\Service::class);
    $serviceMock->shouldReceive('counter')->atLeast()->once()->andReturn([]);

    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['client' => $serviceMock]));

    $adminClient->setDi($di);

    $result = $adminClient->get_statuses([]);
    expect($result)->toBeArray();
});

test('groupGetPairs returns array', function (): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $serviceMock = Mockery::mock(Box\Mod\Client\Service::class);
    $serviceMock->shouldReceive('getGroupPairs')->atLeast()->once()->andReturn([]);

    $di = container();
    $di['mod_service'] = $di->protect(moduleService(['client' => $serviceMock]));

    $adminClient->setDi($di);

    $result = $adminClient->group_get_pairs([]);
    expect($result)->toBeArray();
});

test('groupCreate returns int', function (): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $data['title'] = 'test Group';

    $newGroupId = 1;
    $serviceMock = Mockery::mock(Box\Mod\Client\Service::class);
    $serviceMock->shouldReceive('createGroup')->atLeast()->once()->andReturn($newGroupId);

    $di = container();
    $adminClient->setService($serviceMock);
    $adminClient->setDi($di);
    $result = $adminClient->group_create($data);

    expect($result)->toBeInt();
    expect($result)->toEqual($newGroupId);
});

test('groupUpdate returns true', function (): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $data['id'] = '2';
    $data['title'] = 'test Group updated';

    $di = container();

    $validatorStub = $this->createStub(FOSSBilling\Core\Validation\Validator::class);
    $di['validator'] = $validatorStub;

    $adminClient->setDi($di);

    $result = $adminClient->group_update($data);

    expect($result)->toBeTrue();
});

test('groupDelete returns true', function (): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $data['id'] = '2';

    $serviceMock = Mockery::mock(Box\Mod\Client\Service::class)->makePartial();
    $serviceMock
    ->shouldReceive('deleteGroup')
    ->atLeast()->once()
    ->andReturn(true);

    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $validatorStub = $this->createStub(FOSSBilling\Core\Validation\Validator::class);
    $di['validator'] = $validatorStub;

    $adminClient->setDi($di);
    $adminClient->setService($serviceMock);

    $result = $adminClient->group_delete($data);

    expect($result)->toBeTrue();
});

test('groupGet returns array', function (): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $data['id'] = '2';

    $di = container();
    $validatorStub = $this->createStub(FOSSBilling\Core\Validation\Validator::class);
    $di['validator'] = $validatorStub;

    $adminClient->setDi($di);

    $result = $adminClient->group_get($data);

    expect($result)->toBeArray();
});

test('batchDelete returns true', function (): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());
    $activityMock = Mockery::mock(Box\Mod\Client\Api\Admin::class)->makePartial();
    $activityMock->shouldReceive('delete')->atLeast()->once()->andReturn(true);

    $validatorStub = $this->createStub(FOSSBilling\Core\Validation\Validator::class);

    $di = container();
    $di['validator'] = $validatorStub;
    $activityMock->setDi($di);

    $result = $activityMock->batch_delete(['ids' => [1, 2, 3]]);
    expect($result)->toBeTrue();
});

test('export_csv requires both view and export permissions', function (): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());

    $serviceMock = Mockery::mock(Box\Mod\Client\Service::class);
    $serviceMock->shouldReceive('exportCSV')->never();

    $di = container();
    $staffServiceMock = $di['mod_service']('staff');
    $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')->byDefault()->andReturn(true);
    $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')
        ->once()
        ->with('client', 'view', null, Mockery::any())
        ->andThrow(new FOSSBilling\Core\Exception\InformationException('You need the "client.view" permission to perform this action', [], 403));

    $adminClient->setDi($di);
    $adminClient->setService($serviceMock);

    expect(fn () => $adminClient->export_csv(['headers' => ['id']]))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class);
});

test('export_csv delegates to service when permissions granted', function (): void {
    $adminClient = apiEndpoint(new Box\Mod\Client\Api\Admin());

    $response = new Symfony\Component\HttpFoundation\Response('id,email', 200, ['Content-Type' => 'text/csv']);
    $serviceMock = Mockery::mock(Box\Mod\Client\Service::class);
    $serviceMock->shouldReceive('exportCSV')
        ->once()
        ->with(['email'])
        ->andReturn($response);

    $di = container();
    $staffServiceMock = $di['mod_service']('staff');
    $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')
        ->once()
        ->with('client', 'view', null, Mockery::any())
        ->andReturn(true)
        ->ordered();
    $staffServiceMock->shouldReceive('checkPermissionsAndThrowException')
        ->once()
        ->with('client', 'export', null, Mockery::any())
        ->andReturn(true)
        ->ordered();

    $adminClient->setDi($di);
    $adminClient->setService($serviceMock);

    $result = $adminClient->export_csv(['headers' => ['email']]);

    expect($result)->toBeInstanceOf(Symfony\Component\HttpFoundation\Response::class);
});
