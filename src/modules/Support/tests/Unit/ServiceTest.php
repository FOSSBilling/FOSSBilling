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
use Box\Mod\Client\Service as ClientService;
use Box\Mod\Email\Service as EmailService;
use Box\Mod\Order\Entity\Order;
use Box\Mod\Support\Entity\CannedResponse;
use Box\Mod\Support\Entity\CannedResponseCategory;
use Box\Mod\Support\Entity\Helpdesk;
use Box\Mod\Support\Entity\KbArticle;
use Box\Mod\Support\Entity\KbArticleCategory;
use Box\Mod\Support\Entity\SupportTicket;
use Box\Mod\Support\Entity\SupportTicketMessage;
use Box\Mod\Support\Entity\SupportTicketMessageHistory;
use Box\Mod\Support\Entity\SupportTicketNote;
use Box\Mod\Support\Event\AfterTicketClosedEvent;
use Box\Mod\Support\Event\AfterTicketOpenedEvent;
use Box\Mod\Support\Event\AfterTicketRepliedEvent;
use Box\Mod\Support\Event\BeforeGuestTicketCreateEvent;
use Box\Mod\Support\Event\BeforeTicketCreateEvent;
use Box\Mod\Support\Event\TicketActorRole;
use Box\Mod\Support\Repository\CannedResponseCategoryRepository;
use Box\Mod\Support\Repository\CannedResponseRepository;
use Box\Mod\Support\Repository\HelpdeskRepository;
use Box\Mod\Support\Repository\KbArticleCategoryRepository;
use Box\Mod\Support\Repository\KbArticleRepository;
use Box\Mod\Support\Repository\SupportTicketMessageHistoryRepository;
use Box\Mod\Support\Repository\SupportTicketMessageRepository;
use Box\Mod\Support\Repository\SupportTicketNoteRepository;
use Box\Mod\Support\Repository\SupportTicketRepository;
use Box\Mod\Support\Service;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;

use function Tests\Helpers\container;
use function Tests\Helpers\createEntity;
use function Tests\Helpers\setEntityId;

function supportSetEntityId(object $entity, int $id): void
{
    $property = new ReflectionProperty($entity, 'id');
    $property->setValue($entity, $id);
}

function supportKbCategoryFixture(): KbArticleCategory
{
    $category = (new KbArticleCategory())
        ->setTitle('category-title')
        ->setSlug('category-slug')
        ->setDescription('Description');
    $category->setCreatedAt(new DateTimeImmutable('2013-01-01 12:00:00'));
    $category->setUpdatedAt(new DateTimeImmutable('2014-01-01 12:00:00'));
    supportSetEntityId($category, 1);

    return $category;
}

function supportKbArticleFixture(): KbArticle
{
    $article = (new KbArticle())
        ->setCategory(supportKbCategoryFixture())
        ->setTitle('Title')
        ->setSlug('article-slug')
        ->setViews(1)
        ->setContent('Content')
        ->setStatus(KbArticle::ACTIVE);
    $article->setCreatedAt(new DateTimeImmutable('2013-01-01 12:00:00'));
    $article->setUpdatedAt(new DateTimeImmutable('2014-01-01 12:00:00'));
    supportSetEntityId($article, 1);

    return $article;
}

function supportCannedCategoryFixture(): CannedResponseCategory
{
    $category = (new CannedResponseCategory())
        ->setTitle('General');
    $category->setCreatedAt(new DateTimeImmutable('2013-01-01 12:00:00'));
    $category->setUpdatedAt(new DateTimeImmutable('2014-01-01 12:00:00'));
    supportSetEntityId($category, 1);

    return $category;
}

function supportCannedResponseFixture(): CannedResponse
{
    $response = (new CannedResponse())
        ->setCategory(supportCannedCategoryFixture())
        ->setTitle('Name')
        ->setContent('Content');
    $response->setCreatedAt(new DateTimeImmutable('2013-01-01 12:00:00'));
    $response->setUpdatedAt(new DateTimeImmutable('2014-01-01 12:00:00'));
    supportSetEntityId($response, 1);

    return $response;
}

function helpdeskFixture(): Helpdesk
{
    $helpdesk = (new Helpdesk())
        ->setName('General')
        ->setEmail('support@example.com')
        ->setCanReopen(true)
        ->setCloseAfter(24)
        ->setSignature('Signature');
    $helpdesk->setCreatedAt(new DateTimeImmutable('2013-01-01 12:00:00'));
    $helpdesk->setUpdatedAt(new DateTimeImmutable('2014-01-01 12:00:00'));
    supportSetEntityId($helpdesk, 1);

    return $helpdesk;
}

function supportWireKbRepositories(EntityManagerInterface $em, ?KbArticleRepository $articleRepo = null, ?KbArticleCategoryRepository $categoryRepo = null, ?CannedResponseRepository $cannedRepo = null, ?CannedResponseCategoryRepository $cannedCategoryRepo = null, ?HelpdeskRepository $helpdeskRepo = null, ?SupportTicketRepository $supportTicketRepo = null, ?SupportTicketMessageRepository $supportTicketMessageRepo = null, ?SupportTicketNoteRepository $supportTicketNoteRepo = null, ?SupportTicketMessageHistoryRepository $supportTicketMessageHistoryRepo = null): void
{
    $articleRepo ??= Mockery::mock(KbArticleRepository::class)->shouldIgnoreMissing();
    $categoryRepo ??= Mockery::mock(KbArticleCategoryRepository::class)->shouldIgnoreMissing();
    $cannedRepo ??= Mockery::mock(CannedResponseRepository::class)->shouldIgnoreMissing();
    $cannedCategoryRepo ??= Mockery::mock(CannedResponseCategoryRepository::class)->shouldIgnoreMissing();
    $helpdeskRepo ??= Mockery::mock(HelpdeskRepository::class)->shouldIgnoreMissing();
    $supportTicketRepo ??= Mockery::mock(SupportTicketRepository::class)->shouldIgnoreMissing();
    $supportTicketMessageRepo ??= Mockery::mock(SupportTicketMessageRepository::class)->shouldIgnoreMissing();
    $supportTicketNoteRepo ??= Mockery::mock(SupportTicketNoteRepository::class)->shouldIgnoreMissing();
    $supportTicketMessageHistoryRepo ??= Mockery::mock(SupportTicketMessageHistoryRepository::class)->shouldIgnoreMissing();

    $em->shouldReceive('getRepository')
        ->with(KbArticle::class)
        ->byDefault()
        ->andReturn($articleRepo);
    $em->shouldReceive('getRepository')
        ->with(KbArticleCategory::class)
        ->byDefault()
        ->andReturn($categoryRepo);
    $em->shouldReceive('getRepository')
        ->with(CannedResponse::class)
        ->byDefault()
        ->andReturn($cannedRepo);
    $em->shouldReceive('getRepository')
        ->with(CannedResponseCategory::class)
        ->byDefault()
        ->andReturn($cannedCategoryRepo);
    $em->shouldReceive('getRepository')
        ->with(Helpdesk::class)
        ->byDefault()
        ->andReturn($helpdeskRepo);
    $em->shouldReceive('getRepository')
        ->with(SupportTicket::class)
        ->byDefault()
        ->andReturn($supportTicketRepo);
    $em->shouldReceive('getRepository')
        ->with(SupportTicketMessage::class)
        ->byDefault()
        ->andReturn($supportTicketMessageRepo);
    $em->shouldReceive('getRepository')
        ->with(SupportTicketNote::class)
        ->byDefault()
        ->andReturn($supportTicketNoteRepo);
    $em->shouldReceive('getRepository')
        ->with(SupportTicketMessageHistory::class)
        ->byDefault()
        ->andReturn($supportTicketMessageHistoryRepo);
    $em->shouldReceive('wrapInTransaction')->byDefault()->andReturnUsing(fn (callable $callback): mixed => $callback());
    $em->shouldReceive('refresh')->byDefault();
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    supportWireSecretSchema($connection);
    $records = [];
    $connection->shouldReceive('fetchOne')->byDefault()->andReturnUsing(fn (string $sql): mixed => str_contains($sql, 'support_ticket_close_event') ? false : (str_starts_with($sql, 'SELECT 1 FROM support_ticket st') || str_starts_with($sql, 'SELECT support_ticket_id') || str_starts_with($sql, 'SELECT id FROM support_ticket') ? 1 : SupportTicket::STATUS_OPEN));
    $connection->shouldReceive('getDatabasePlatform')->byDefault()->andReturn(new Doctrine\DBAL\Platforms\SQLitePlatform());
    $connection->shouldReceive('delete')->byDefault()->andReturn(0);
    $connection->shouldReceive('insert')->byDefault()->andReturnUsing(function (string $table, array $data) use (&$records): int {
        $records[$data['id']] = $data;

        return 1;
    });
    $connection->shouldReceive('fetchAssociative')->byDefault()->andReturnUsing(function (string $sql, array $params) use (&$records): array|false { return $records[$params[0]] ?? false; });
    $connection->shouldReceive('executeStatement')->byDefault()->andReturn(1);
    $connection->shouldReceive('update')->byDefault()->andReturn(1);
    $connection->shouldReceive('isTransactionActive')->byDefault()->andReturnFalse();
    $em->shouldReceive('getConnection')->byDefault()->andReturn($connection);
}

function supportWireSecretSchema(Mockery\MockInterface $connection): void
{
    $schema = Mockery::mock(Doctrine\DBAL\Schema\AbstractSchemaManager::class);
    $schema->shouldReceive('tablesExist')->byDefault()->andReturnTrue();
    $connection->shouldReceive('createSchemaManager')->byDefault()->andReturn($schema);
}

/*
 * Dependency Injection Tests
 */

test('gets and sets dependency injection container', function (): void {
    $service = new Service();
    $di = container();
    $service->setDi($di);
    $getDi = $service->getDi();
    expect($getDi)->toBe($di);
});

/*
 * Event Handler Tests
 */

test('notifies the client after a typed ticket opened event', function (): void {
    $service = new Service();
    $toApiArrayReturn = [
        'client' => [
            'id' => 1,
        ],
    ];
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $supportTicketModel = new SupportTicket();
    setEntityId($supportTicketModel, 1);
    $serviceMock->shouldReceive('getTicketById')
        ->once()
        ->with(1)
        ->andReturn($supportTicketModel);
    $serviceMock->shouldReceive('toApiArray')
        ->atLeast()->once()
        ->andReturn($toApiArrayReturn);

    $emailServiceMock = Mockery::mock(EmailService::class);
    $emailServiceMock->shouldReceive('sendTemplate')
        ->atLeast()->once()
        ->with(Mockery::on(fn ($email): bool => $email['code'] === 'mod_support_ticket_open'))
        ->andReturn(true);

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'support') {
            return $serviceMock;
        }
    });
    $di['loggedin_client'] = createEntity(Client::class);
    $serviceMock->setDi($di);

    $result = $serviceMock->notifyTicketOpened(new AfterTicketOpenedEvent(1, TicketActorRole::CLIENT));
    expect($result)->toBeNull();
});

test('notifies staff after an admin opens a ticket', function (): void {
    $service = new Service();
    $toApiArrayReturn = [
        'client' => [
            'id' => 1,
        ],
    ];
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $supportTicketModel = new SupportTicket();
    setEntityId($supportTicketModel, 1);
    $serviceMock->shouldReceive('getTicketById')
        ->once()
        ->with(1)
        ->andReturn($supportTicketModel);
    $serviceMock->shouldReceive('toApiArray')
        ->atLeast()->once()
        ->andReturn($toApiArrayReturn);

    $emailServiceMock = Mockery::mock(EmailService::class);
    $emailServiceMock->shouldReceive('sendTemplate')
        ->atLeast()->once()
        ->with(Mockery::on(fn ($email): bool => $email['code'] === 'mod_support_ticket_staff_open'))
        ->andReturn(true);

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'support') {
            return $serviceMock;
        }
    });
    $di['loggedin_admin'] = \Tests\Helpers\admin();
    $serviceMock->setDi($di);

    $result = $serviceMock->notifyTicketOpened(new AfterTicketOpenedEvent(1, TicketActorRole::ADMIN));
    expect($result)->toBeNull();
});

test('notifies staff after an admin closes a ticket', function (): void {
    $service = new Service();
    $toApiArrayReturn = [
        'client' => [
            'id' => 1,
        ],
    ];
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $supportTicketModel = new SupportTicket();
    setEntityId($supportTicketModel, 1);
    $serviceMock->shouldReceive('getTicketById')
        ->once()
        ->with(1)
        ->andReturn($supportTicketModel);
    $serviceMock->shouldReceive('toApiArray')
        ->atLeast()->once()
        ->andReturn($toApiArrayReturn);

    $emailServiceMock = Mockery::mock(EmailService::class);
    $emailServiceMock->shouldReceive('sendTemplate')
        ->atLeast()->once()
        ->with(Mockery::on(fn ($email): bool => $email['code'] === 'mod_support_ticket_staff_close'))
        ->andReturn(true);

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'support') {
            return $serviceMock;
        }
    });
    $di['loggedin_admin'] = \Tests\Helpers\admin();
    $serviceMock->setDi($di);

    $result = $serviceMock->notifyTicketClosed(new AfterTicketClosedEvent(1, TicketActorRole::ADMIN));
    expect($result)->toBeNull();
});

test('notifies staff after an admin replies to a ticket', function (): void {
    $service = new Service();
    $toApiArrayReturn = [
        'client' => [
            'id' => 1,
        ],
    ];
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $supportTicketModel = new SupportTicket();
    setEntityId($supportTicketModel, 1);
    $serviceMock->shouldReceive('getTicketById')
        ->once()
        ->with(1)
        ->andReturn($supportTicketModel);
    $serviceMock->shouldReceive('toApiArray')
        ->atLeast()->once()
        ->andReturn($toApiArrayReturn);

    $emailServiceMock = Mockery::mock(EmailService::class);
    $emailServiceMock->shouldReceive('sendTemplate')
        ->atLeast()->once()
        ->with(Mockery::on(fn ($email): bool => $email['code'] === 'mod_support_ticket_staff_reply'))
        ->andReturn(true);

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'support') {
            return $serviceMock;
        }
    });
    $di['loggedin_admin'] = \Tests\Helpers\admin();
    $serviceMock->setDi($di);

    $result = $serviceMock->notifyTicketReplied(new AfterTicketRepliedEvent(1, TicketActorRole::ADMIN));
    expect($result)->toBeNull();
});

test('notifies guests after a typed ticket opened event', function (): void {
    $service = new Service();
    $toApiArrayReturn = [
        'author_email' => 'email@example.com',
        'author_name' => 'Name',
    ];
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $supportPTicketModel = new SupportTicket();
    setEntityId($supportPTicketModel, 1);
    $supportPTicketModel->setClientId(null);
    $supportPTicketModel->setAccessHash('guest-ticket-hash');
    $supportPTicketModel->setAuthorEmail('email@example.com');
    $supportPTicketModel->setAuthorName('Name');
    $serviceMock->shouldReceive('getTicketById')
        ->once()
        ->with(1)
        ->andReturn($supportPTicketModel);
    $serviceMock->shouldReceive('toApiArray')
        ->atLeast()->once()
        ->andReturn($toApiArrayReturn);

    $emailServiceMock = Mockery::mock(EmailService::class);
    $emailServiceMock->shouldReceive('sendTemplate')
        ->atLeast()->once()
        ->with(Mockery::on(fn ($email): bool => $email['code'] === 'mod_support_ticket_open' && $email['to'] === 'email@example.com'))
        ->andReturn(true);

    $di = container();
    $di['mod_service'] = $di->protect(function ($serviceName) use ($emailServiceMock, $serviceMock) {
        if ($serviceName == 'email') {
            return $emailServiceMock;
        }
        if ($serviceName == 'support') {
            return $serviceMock;
        }
    });
    $di['loggedin_client'] = static function (): void {
        throw new Exception('Client is not logged in');
    };
    $serviceMock->setDi($di);

    $result = $serviceMock->notifyTicketOpened(new AfterTicketOpenedEvent(1, TicketActorRole::GUEST));
    expect($result)->toBeNull();
});

/*
 * Ticket Tests
 */

test('gets ticket by id', function (): void {
    $service = new Service();
    $ticket = new SupportTicket();
    setEntityId($ticket, 1);
    $repo = Mockery::mock(SupportTicketRepository::class);
    $repo->shouldReceive('findOneByIdOrFail')
        ->atLeast()->once()
        ->with(1)
        ->andReturn($ticket);
    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock, supportTicketRepo: $repo);

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    $result = $service->getTicketById(1);
    expect($result)->toBeInstanceOf(SupportTicket::class);
});

test('gets statuses', function (): void {
    $service = new Service();
    $result = $service->getStatuses();
    expect($result)->toBeArray();
});

test('finds one by client', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $supportTicketModel = new SupportTicket();
    setEntityId($supportTicketModel, 1);
    $repo = Mockery::mock(SupportTicketRepository::class);
    $repo->shouldReceive('findOneByClientOrFail')->atLeast()->once()
        ->andReturn($supportTicketModel);
    $service->shouldReceive('getSupportTicketRepository')->atLeast()->once()
        ->andReturn($repo);

    $di = container();
    $service->setDi($di);

    $client = createEntity(Client::class, ['id' => 1]);

    $result = $service->findOneByClient($client, 1);
    expect($result)->toBeInstanceOf(SupportTicket::class);
});

test('throws exception when ticket not found by client', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $repo = Mockery::mock(SupportTicketRepository::class);
    $repo->shouldReceive('findOneByClientOrFail')->atLeast()->once()
        ->andThrow(new FOSSBilling\Core\Exception\InformationException('Ticket not found'));
    $service->shouldReceive('getSupportTicketRepository')->atLeast()->once()
        ->andReturn($repo);

    $di = container();
    $service->setDi($di);

    $client = createEntity(Client::class, ['id' => 1]);

    $service->findOneByClient($client, 1);
})->throws(FOSSBilling\Core\Exception\InformationException::class);

test('counts tickets', function (): void {
    $service = new Service();
    $arr = [
        SupportTicket::STATUS_OPEN => 1,
        SupportTicket::STATUS_ONHOLD => 1,
        SupportTicket::STATUS_CLOSED => 1,
    ];

    $repoMock = Mockery::mock(SupportTicketRepository::class);
    $repoMock->shouldReceive('countGroupedByStatus')
        ->atLeast()->once()
        ->andReturn($arr);

    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock, supportTicketRepo: $repoMock);

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    $result = $service->counter();
    expect($result)->toBeArray();
    expect($result)->toHaveKey('total');
    expect($result['total'])->toBe(array_sum($arr));
});

test('gets latest tickets', function (): void {
    $service = new Service();
    $ticket = new SupportTicket();
    setEntityId($ticket, 1);

    $repoMock = Mockery::mock(SupportTicketRepository::class);
    $repoMock->shouldReceive('findLatest')
        ->atLeast()->once()
        ->andReturn([$ticket, $ticket]);

    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock, supportTicketRepo: $repoMock);

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    $result = $service->getLatest();
    expect($result)->toBeArray();
    expect($result[0])->toBeInstanceOf(SupportTicket::class);
});

test('gets expired tickets', function (): void {
    $service = new Service();

    $repoMock = Mockery::mock(SupportTicketRepository::class);
    $repoMock->shouldReceive('findExpiredOnHold')
        ->atLeast()->once()
        ->andReturn([['id' => 1]]);

    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock, supportTicketRepo: $repoMock);

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    $result = $service->getExpired();
    expect($result)->toBeArray();
    expect($result[0])->toBeArray();
});

test('counts by status', function (): void {
    $service = new Service();

    $repoMock = Mockery::mock(SupportTicketRepository::class);
    $repoMock->shouldReceive('countByStatus')
        ->atLeast()->once()
        ->andReturn(1);

    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock, supportTicketRepo: $repoMock);

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    $result = $service->countByStatus('open');
    expect($result)->toBeInt();
});

test('gets active tickets count for order', function (): void {
    $service = new Service();

    $repoMock = Mockery::mock(SupportTicketRepository::class);
    $repoMock->shouldReceive('countActiveTicketsForOrder')
        ->atLeast()->once()
        ->andReturn(1);

    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock, supportTicketRepo: $repoMock);

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    $order = createEntity(Order::class);

    $result = $service->getSupportTicketRepository()->countActiveTicketsForOrder((int) $order->id);
    expect($result)->toBeInt();
});

test('checks if task already exists returns true', function (): void {
    $service = new Service();

    $repoMock = Mockery::mock(SupportTicketRepository::class);
    $repoMock->shouldReceive('hasPendingTaskForClient')
        ->atLeast()->once()
        ->andReturn(true);

    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock, supportTicketRepo: $repoMock);

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    $client = createEntity(Client::class);

    $result = $service->checkIfTaskAlreadyExists($client, 1, SupportTicket::REL_TYPE_ORDER, SupportTicket::REL_TASK_UPGRADE);
    expect($result)->toBeTrue();
});

test('checks if task already exists returns false', function (): void {
    $service = new Service();

    $repoMock = Mockery::mock(SupportTicketRepository::class);
    $repoMock->shouldReceive('hasPendingTaskForClient')
        ->atLeast()->once()
        ->andReturn(false);

    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock, supportTicketRepo: $repoMock);

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    $client = createEntity(Client::class);

    $result = $service->checkIfTaskAlreadyExists($client, 1, SupportTicket::REL_TYPE_ORDER, SupportTicket::REL_TASK_CANCEL);
    expect($result)->toBeFalse();
});

dataset('closeTicketIdentities', [
    [\Tests\Helpers\admin()],
    [createEntity(Client::class)],
    [new FOSSBilling\Core\Identity\Guest()],
]);

test('closes a ticket and dispatches its typed event after flush', function ($identity): void {
    $service = new Service();
    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock);
    $steps = [];
    $emMock->shouldReceive('flush')->once()->andReturnUsing(function () use (&$steps): void {
        $steps[] = 'flush';
    });

    $events = [];
    $dispatcher = new EventDispatcher();
    $dispatcher->addListener(AfterTicketClosedEvent::class, function (AfterTicketClosedEvent $event) use (&$events, &$steps): void {
        $events[] = $event;
        $steps[] = 'event';
    });

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['event_dispatcher'] = $dispatcher;
    $service->setDi($di);

    $ticket = new SupportTicket();
    setEntityId($ticket, 1);

    $result = $service->closeTicket($ticket, $identity);
    expect($result)->toBeTrue();
    expect($ticket->getStatus())->toBe(SupportTicket::STATUS_CLOSED);
    expect($events)->toHaveCount(1);
    expect($events[0]->ticketId)->toBe(1);
    expect($events[0]->actor)->toBe(match (true) {
        $identity instanceof Box\Mod\Staff\Entity\Admin => TicketActorRole::ADMIN,
        $identity instanceof Client => TicketActorRole::CLIENT,
        default => TicketActorRole::GUEST,
    });
    expect($steps)->toBe(['flush', 'event']);
})->with('closeTicketIdentities');

test('auto closes a ticket', function (): void {
    $service = new Service();
    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock);
    $emMock->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $ticket = new SupportTicket();
    setEntityId($ticket, 1);

    $result = $service->autoClose($ticket);
    expect($result)->toBeTrue();
    expect($ticket->getStatus())->toBe(SupportTicket::STATUS_CLOSED);
});

test('checks if ticket can be reopened when not closed', function (): void {
    $service = new Service();

    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $ticket = new SupportTicket();
    setEntityId($ticket, 1);

    $result = $service->canBeReopened($ticket);
    expect($result)->toBeTrue();
});

test('checks if ticket can be reopened', function (): void {
    $service = new Service();
    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock);

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $ticket = new SupportTicket();
    setEntityId($ticket, 1);
    $ticket->setStatus(SupportTicket::STATUS_CLOSED);
    $helpdesk = new Helpdesk();
    setEntityId($helpdesk, 1);
    $helpdesk->setCanReopen(true);
    $ticket->setSupportHelpdesk($helpdesk);

    $result = $service->canBeReopened($ticket);
    expect($result)->toBeTrue();
});

test('removes tickets by client', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $model = new SupportTicket();
    setEntityId($model, 1);

    $repo = Mockery::mock(SupportTicketRepository::class);
    $repo->shouldReceive('findByClientId')->atLeast()->once()
        ->andReturn([$model]);
    $service->shouldReceive('getSupportTicketRepository')->atLeast()->once()
        ->andReturn($repo);
    $service->shouldReceive('getSupportTicketNoteRepository')->atLeast()->once()
        ->andReturn(Mockery::mock(SupportTicketNoteRepository::class)->shouldIgnoreMissing());
    $service->shouldReceive('getSupportTicketMessageRepository')->atLeast()->once()
        ->andReturn(Mockery::mock(SupportTicketMessageRepository::class)->shouldIgnoreMissing());
    $service->shouldReceive('getSupportTicketMessageHistoryRepository')->byDefault()
        ->andReturn(Mockery::mock(SupportTicketMessageHistoryRepository::class)->shouldIgnoreMissing());

    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock);
    $emMock->shouldReceive('remove')->atLeast()->once();
    $emMock->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $client = createEntity(Client::class);

    $result = $service->rmByClient($client);
    expect($result)->toBeNull();
});

test('rmByClient removes tickets with their notes, messages, and history', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $ticket = new SupportTicket();
    setEntityId($ticket, 1);
    $note = new SupportTicketNote();
    setEntityId($note, 2);
    $message = new SupportTicketMessage();
    setEntityId($message, 3);
    $history = new SupportTicketMessageHistory();
    setEntityId($history, 4);

    $repo = Mockery::mock(SupportTicketRepository::class);
    $repo->shouldReceive('findByClientId')->atLeast()->once()
        ->andReturn([$ticket]);
    $service->shouldReceive('getSupportTicketRepository')->atLeast()->once()
        ->andReturn($repo);
    $noteRepo = Mockery::mock(SupportTicketNoteRepository::class);
    $noteRepo->shouldReceive('findByTicketId')->atLeast()->once()
        ->with(1)
        ->andReturn([$note]);
    $service->shouldReceive('getSupportTicketNoteRepository')->atLeast()->once()
        ->andReturn($noteRepo);
    $messageRepo = Mockery::mock(SupportTicketMessageRepository::class);
    $messageRepo->shouldReceive('findByTicketId')->atLeast()->once()
        ->with(1)
        ->andReturn([$message]);
    $service->shouldReceive('getSupportTicketMessageRepository')->atLeast()->once()
        ->andReturn($messageRepo);
    $historyRepo = Mockery::mock(SupportTicketMessageHistoryRepository::class);
    $historyRepo->shouldReceive('findByMessageId')->atLeast()->once()
        ->with(3)
        ->andReturn([$history]);
    $service->shouldReceive('getSupportTicketMessageHistoryRepository')->atLeast()->once()
        ->andReturn($historyRepo);

    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock);
    $removed = [];
    $emMock->shouldReceive('remove')->atLeast()->once()
        ->with(Mockery::on(function ($entity) use (&$removed): bool {
            $removed[] = $entity;

            return true;
        }));
    $emMock->shouldReceive('flush')->once();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $client = createEntity(Client::class);
    setEntityId($client, 9);

    $service->rmByClient($client);
    expect($removed)->toContain($note, $message, $history, $ticket);
});

test('removes a ticket, its messages, and their edit history', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $note = new SupportTicketNote();
    setEntityId($note, 1);
    $message = new SupportTicketMessage();
    setEntityId($message, 1);
    $history = new SupportTicketMessageHistory();
    setEntityId($history, 1);

    $noteRepo = Mockery::mock(SupportTicketNoteRepository::class);
    $noteRepo->shouldReceive('findByTicketId')->atLeast()->once()
        ->andReturn([$note]);
    $messageRepo = Mockery::mock(SupportTicketMessageRepository::class);
    $messageRepo->shouldReceive('findByTicketId')->atLeast()->once()
        ->andReturn([$message]);
    $historyRepo = Mockery::mock(SupportTicketMessageHistoryRepository::class);
    $historyRepo->shouldReceive('findByMessageId')->atLeast()->once()
        ->with(1)
        ->andReturn([$history]);
    $service->shouldReceive('getSupportTicketNoteRepository')->atLeast()->once()
        ->andReturn($noteRepo);
    $service->shouldReceive('getSupportTicketMessageRepository')->atLeast()->once()
        ->andReturn($messageRepo);
    $service->shouldReceive('getSupportTicketMessageHistoryRepository')->atLeast()->once()
        ->andReturn($historyRepo);

    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock);
    $removed = [];
    $emMock->shouldReceive('remove')->atLeast()->once()
        ->with(Mockery::on(function ($entity) use (&$removed): bool {
            $removed[] = $entity;

            return true;
        }));
    $emMock->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $ticket = new SupportTicket();
    setEntityId($ticket, 1);

    $result = $service->rm($ticket);
    expect($result)->toBeTrue();
    expect($removed)->toContain($note, $message, $history, $ticket);
});

test('converts ticket to api array', function (): void {
    $service = new Service();
    $helpdesk = helpdeskFixture();

    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbalMock->shouldReceive('fetchAssociative')
        ->byDefault()
        ->andReturn(['id' => 1, 'first_name' => 'Client', 'last_name' => 'Name', 'email' => 'client@example.com']);

    $ticketMessages = [new SupportTicketMessage(), new SupportTicketMessage()];
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('messageGetRepliesCount')
        ->atLeast()->once()
        ->andReturn(1);
    $serviceMock->shouldReceive('messageToApiArray')
        ->atLeast()->once()
        ->andReturn([]);
    $messageRepo = Mockery::mock(SupportTicketMessageRepository::class)->shouldIgnoreMissing();
    $messageRepo->shouldReceive('findByTicketId')
        ->atLeast()->once()
        ->andReturn($ticketMessages);
    $serviceMock->shouldReceive('getSupportTicketMessageRepository')
        ->atLeast()->once()
        ->andReturn($messageRepo);
    $serviceMock->shouldReceive('noteToApiArray')
        ->atLeast()->once()
        ->andReturn([]);
    $noteRepo = Mockery::mock(SupportTicketNoteRepository::class);
    $note = new SupportTicketNote();
    setEntityId($note, 1);
    $noteRepo->shouldReceive('findByTicketId')->atLeast()->once()
        ->andReturn([$note]);
    $serviceMock->shouldReceive('getSupportTicketNoteRepository')->atLeast()->once()
        ->andReturn($noteRepo);
    $clientServiceMock = Mockery::mock(ClientService::class);
    $clientServiceMock->shouldReceive('toApiArray')
        ->byDefault()
        ->andReturn([]);
    $helpdeskRepo = Mockery::mock(HelpdeskRepository::class);
    $helpdeskRepo->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn($helpdesk);
    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    supportWireKbRepositories($emMock, helpdeskRepo: $helpdeskRepo);
    $clientRepo = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
    $clientRepo->shouldReceive('find')->byDefault()->andReturn(createEntity(Client::class, ['id' => 1, 'first_name' => 'Client', 'last_name' => 'Name']));
    $emMock->shouldReceive('getRepository')->with(Client::class)->andReturn($clientRepo);
    $di = container();
    $di['em'] = $emMock;
    $di['em']->shouldReceive('getConnection')->andReturn($dbalMock);
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod_service'] = $di->protect(fn () => $clientServiceMock);
    $serviceMock->setDi($di);

    $ticket = new SupportTicket();
    setEntityId($ticket, 1);
    $helpdesk = new Helpdesk();
    setEntityId($helpdesk, 1);
    $ticket->setSupportHelpdesk($helpdesk);
    $ticket->setClientId(1);

    $result = $serviceMock->toApiArray($ticket, true, \Tests\Helpers\admin());
    expect($result)->toBeArray();
    expect($result)->toHaveKey('replies');
    expect($result)->toHaveKey('helpdesk');
    expect($result)->toHaveKey('messages');
    expect($result['author'])->toMatchArray([
        'id' => 1,
        'name' => 'Client Name',
        'first_name' => 'Client',
        'last_name' => 'Name',
        'email' => 'client@example.com',
        'role' => 'client',
    ]);
    expect(count($result['messages']))->toBe(count($ticketMessages));
});

test('converts ticket to api array with rel details', function (): void {
    $service = new Service();

    $ticketMessages = [new SupportTicketMessage(), new SupportTicketMessage()];
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('messageGetRepliesCount')
        ->atLeast()->once()
        ->andReturn(1);
    $serviceMock->shouldReceive('messageToApiArray')
        ->atLeast()->once()
        ->andReturn([]);
    $messageRepo = Mockery::mock(SupportTicketMessageRepository::class)->shouldIgnoreMissing();
    $messageRepo->shouldReceive('findByTicketId')
        ->atLeast()->once()
        ->andReturn($ticketMessages);
    $serviceMock->shouldReceive('getSupportTicketMessageRepository')
        ->atLeast()->once()
        ->andReturn($messageRepo);
    $serviceMock->shouldReceive('noteToApiArray')
        ->atLeast()->once()
        ->andReturn([]);
    $noteRepo = Mockery::mock(SupportTicketNoteRepository::class);
    $note = new SupportTicketNote();
    setEntityId($note, 1);
    $noteRepo->shouldReceive('findByTicketId')->atLeast()->once()
        ->andReturn([$note]);
    $serviceMock->shouldReceive('getSupportTicketNoteRepository')->atLeast()->once()
        ->andReturn($noteRepo);
    $clientServiceMock = Mockery::mock(ClientService::class);
    $clientServiceMock->shouldReceive('toApiArray')
        ->byDefault()
        ->andReturn([]);
    $helpdeskRepo = Mockery::mock(HelpdeskRepository::class);
    $helpdeskRepo->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn(helpdeskFixture());
    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    supportWireKbRepositories($emMock, helpdeskRepo: $helpdeskRepo);
    $clientRepo = Mockery::mock(Box\Mod\Client\Repository\ClientRepository::class);
    $clientRepo->shouldReceive('find')->byDefault()->andReturn(createEntity(Client::class, ['id' => 1, 'first_name' => 'Client', 'last_name' => 'Name']));
    $emMock->shouldReceive('getRepository')->with(Client::class)->andReturn($clientRepo);
    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbalMock->shouldReceive('fetchAssociative')
        ->byDefault()
        ->andReturn(['id' => 1, 'first_name' => 'Client', 'last_name' => 'Name', 'email' => 'client@example.com']);
    $emMock->shouldReceive('getConnection')->byDefault()->andReturn($dbalMock);
    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod_service'] = $di->protect(fn () => $clientServiceMock);
    $serviceMock->setDi($di);

    $ticket = new SupportTicket();
    setEntityId($ticket, 1);
    $helpdesk = new Helpdesk();
    setEntityId($helpdesk, 1);
    $ticket->setSupportHelpdesk($helpdesk);
    $ticket->setClientId(1);
    $ticket->setRelId(1);
    $ticket->setRelType('Type');

    $result = $serviceMock->toApiArray($ticket, true, \Tests\Helpers\admin());
    expect($result)->toBeArray();
    expect($result)->toHaveKey('replies');
    expect($result)->toHaveKey('helpdesk');
    expect($result)->toHaveKey('messages');
    expect(count($result['messages']))->toBe(count($ticketMessages));
});

/*
 * Canned Response Tests
 */

test('canned rm', function (): void {
    $service = new Service();
    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $emMock->shouldReceive('remove')
        ->atLeast()->once()
        ->andReturn(null);
    $emMock->shouldReceive('flush')
        ->atLeast()->once()
        ->andReturn(null);
    supportWireKbRepositories($emMock);

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $result = $service->cannedRm(supportCannedResponseFixture());
    expect($result)->toBeTrue();
});

test('canned category rm', function (): void {
    $service = new Service();
    $cannedRepoMock = Mockery::mock(CannedResponseRepository::class);
    $cannedRepoMock->shouldReceive('countByCategoryId')
        ->atLeast()->once()
        ->andReturn(0);
    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $emMock->shouldReceive('remove')
        ->atLeast()->once()
        ->andReturn(null);
    $emMock->shouldReceive('flush')
        ->atLeast()->once()
        ->andReturn(null);
    supportWireKbRepositories($emMock, cannedRepo: $cannedRepoMock);

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $result = $service->cannedCategoryRm(supportCannedCategoryFixture());
    expect($result)->toBeTrue();
});

test('canned create', function (): void {
    $service = new Service();
    $categoryRepoMock = Mockery::mock(CannedResponseCategoryRepository::class);
    $categoryRepoMock->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn(supportCannedCategoryFixture());
    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $emMock->shouldReceive('persist')
        ->atLeast()->once()
        ->andReturnUsing(function (CannedResponse $model): void {
            supportSetEntityId($model, 1);
        });
    $emMock->shouldReceive('flush')
        ->atLeast()->once()
        ->andReturn(null);
    supportWireKbRepositories($emMock, cannedCategoryRepo: $categoryRepoMock);

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $result = $service->cannedCreate('Name', 1, 'Content');
    expect($result)->toBeInt();
    expect($result)->toEqual(1);
});

test('canned update', function (): void {
    $service = new Service();
    $categoryRepoMock = Mockery::mock(CannedResponseCategoryRepository::class);
    $categoryRepoMock->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn(supportCannedCategoryFixture());
    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $emMock->shouldReceive('flush')
        ->atLeast()->once()
        ->andReturn(null);
    supportWireKbRepositories($emMock, cannedCategoryRepo: $categoryRepoMock);

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $model = supportCannedResponseFixture();

    $data = [
        'category_id' => 1,
        'title' => 'Updated Title',
        'content' => 'Updated Content',
    ];

    $result = $service->cannedUpdate($model, $data);
    expect($result)->toBeTrue();
    expect($model->getTitle())->toBe('Updated Title');
});

test('canned category create', function (): void {
    $service = new Service();
    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $emMock->shouldReceive('persist')
        ->atLeast()->once()
        ->andReturnUsing(function (CannedResponseCategory $model): void {
            supportSetEntityId($model, 1);
        });
    $emMock->shouldReceive('flush')
        ->atLeast()->once()
        ->andReturn(null);
    supportWireKbRepositories($emMock);

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $result = $service->cannedCategoryCreate('Name');
    expect($result)->toBeInt();
    expect($result)->toEqual(1);
});

test('canned category update', function (): void {
    $service = new Service();
    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    $emMock->shouldReceive('flush')
        ->atLeast()->once()
        ->andReturn(null);
    supportWireKbRepositories($emMock);

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $model = supportCannedCategoryFixture();

    $result = $service->cannedCategoryUpdate($model, 'Title');
    expect($result)->toBeTrue();
    expect($model->getTitle())->toBe('Title');
});

/*
 * Helpdesk Tests
 */

test('helpdesk rm', function (): void {
    $service = new Service();
    $repo = Mockery::mock(HelpdeskRepository::class);
    $repo->shouldReceive('countTickets')
        ->atLeast()->once()
        ->andReturn(0);

    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock, helpdeskRepo: $repo);
    $emMock->shouldReceive('remove')
        ->atLeast()->once()
        ->andReturn(null);
    $emMock->shouldReceive('flush')
        ->atLeast()->once()
        ->andReturn(null);

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $result = $service->helpdeskRm(helpdeskFixture());
    expect($result)->toBeTrue();
});

test('helpdesk rm has tickets exception', function (): void {
    $service = new Service();
    $repo = Mockery::mock(HelpdeskRepository::class);
    $repo->shouldReceive('countTickets')
        ->atLeast()->once()
        ->andReturn(1);

    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock, helpdeskRepo: $repo);
    $emMock->shouldReceive('remove')
        ->never();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $this->expectException(FOSSBilling\Core\Exception\BaseException::class);
    $service->helpdeskRm(helpdeskFixture());
});

test('helpdesk update', function (): void {
    $service = new Service();
    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    supportWireKbRepositories($emMock);
    $emMock->shouldReceive('flush')
        ->atLeast()->once()
        ->andReturn(null);

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $helpdesk = helpdeskFixture();

    $data = [
        'name' => 'Name',
        'email' => 'email@example.com',
        'can_reopen' => 1,
        'close_after' => 1,
        'signature' => 'Signature',
    ];

    $result = $service->helpdeskUpdate($helpdesk, $data);
    expect($result)->toBeTrue();
    expect($helpdesk->getName())->toBe('Name');
});

test('helpdesk create', function (): void {
    $service = new Service();
    $randId = 1;

    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    supportWireKbRepositories($emMock);
    $emMock->shouldReceive('persist')
        ->atLeast()->once()
        ->andReturnUsing(function (Helpdesk $helpdesk) use ($randId): void {
            supportSetEntityId($helpdesk, $randId);
        });
    $emMock->shouldReceive('flush')
        ->atLeast()->once()
        ->andReturn(null);

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $data = [
        'name' => 'Name',
        'email' => 'email@example.com',
        'can_reopen' => 1,
        'close_after' => 1,
        'signature' => 'Signature',
    ];

    $result = $service->helpdeskCreate($data);
    expect($result)->toBeInt();
    expect($result)->toEqual($randId);
});

test('helpdesk create falls back to the default close_after when omitted, instead of storing NULL', function (): void {
    // Doctrine always includes a mapped column in its INSERT, so an omitted close_after would
    // otherwise write a literal NULL and bypass the column's own DB-level default - silently
    // excluding this helpdesk's tickets from ever being auto-closed by findExpiredOnHold().
    $service = new Service();
    $randId = 1;
    $persisted = null;

    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    supportWireKbRepositories($emMock);
    $emMock->shouldReceive('persist')
        ->atLeast()->once()
        ->andReturnUsing(function (Helpdesk $helpdesk) use ($randId, &$persisted): void {
            supportSetEntityId($helpdesk, $randId);
            $persisted = $helpdesk;
        });
    $emMock->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $service->helpdeskCreate(['name' => 'Name']);

    expect($persisted->getCloseAfter())->toBe(Helpdesk::DEFAULT_CLOSE_AFTER_HOURS);
});

/*
 * Knowledge Base Tests
 */

test('kb rm', function (): void {
    $service = new Service();
    $modelKb = supportKbArticleFixture()->setViews(10);

    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock);
    $emMock->shouldReceive('remove')->once()->with($modelKb);
    $emMock->shouldReceive('flush')->once();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $result = $service->kbRm($modelKb);
    expect($result)->toBeNull();
});

dataset('kbArticleToApiArrayProvider', function () {
    $model = supportKbArticleFixture();
    $category = supportKbCategoryFixture();

    return [
        'shallow without admin' => [
            $model,
            [
                'id' => $model->getId(),
                'slug' => $model->getSlug(),
                'title' => $model->getTitle(),
                'views' => $model->getViews(),
                'created_at' => '2013-01-01 12:00:00',
                'updated_at' => '2014-01-01 12:00:00',
                'category' => [
                    'id' => $category->getId(),
                    'slug' => $category->getSlug(),
                    'title' => $category->getTitle(),
                ],
                'status' => $model->getStatus(),
            ],
            false,
            null,
        ],
        'with content without admin' => [
            $model,
            [
                'id' => $model->getId(),
                'slug' => $model->getSlug(),
                'title' => $model->getTitle(),
                'views' => $model->getViews(),
                'created_at' => '2013-01-01 12:00:00',
                'updated_at' => '2014-01-01 12:00:00',
                'category' => [
                    'id' => $category->getId(),
                    'slug' => $category->getSlug(),
                    'title' => $category->getTitle(),
                ],
                'content' => $model->getContent(),
                'status' => $model->getStatus(),
            ],
            true,
            null,
        ],
        'with content and admin' => [
            $model,
            [
                'id' => $model->getId(),
                'slug' => $model->getSlug(),
                'title' => $model->getTitle(),
                'views' => $model->getViews(),
                'created_at' => '2013-01-01 12:00:00',
                'updated_at' => '2014-01-01 12:00:00',
                'category' => [
                    'id' => $category->getId(),
                    'slug' => $category->getSlug(),
                    'title' => $category->getTitle(),
                ],
                'content' => $model->getContent(),
                'status' => $model->getStatus(),
                'kb_article_category_id' => $model->getKbArticleCategoryId(),
            ],
            true,
            \Tests\Helpers\admin(),
        ],
        'views disabled' => [
            $model,
            [
                'id' => $model->getId(),
                'slug' => $model->getSlug(),
                'title' => $model->getTitle(),
                'created_at' => '2013-01-01 12:00:00',
                'status' => $model->getStatus(),
                'updated_at' => '2014-01-01 12:00:00',
                'category' => [
                    'id' => $category->getId(),
                    'slug' => $category->getSlug(),
                    'title' => $category->getTitle(),
                ],
            ],
            false,
            null,
            false,
        ],
    ];
});

test('kb to api array', function (KbArticle $model, array $expected, bool $includeContent, ?Box\Mod\Staff\Entity\Admin $identity, bool $includeViews = true): void {
    $result = $model->toApiArray($identity, $includeContent, $includeViews);
    expect($result)->toEqual($expected);
})->with('kbArticleToApiArrayProvider');

test('kb article view increment does not update timestamp', function (): void {
    $model = supportKbArticleFixture();

    $updatedAt = $model->getUpdatedAt()?->format('Y-m-d H:i:s');
    $model->incrementViews();

    expect($model->getViews())->toBe(2)
        ->and($model->getUpdatedAt()?->format('Y-m-d H:i:s'))->toBe($updatedAt);
});

test('kb suggestions enabled checks kb setting and area setting', function (): void {
    $service = new Service();

    $extensionService = Mockery::mock(Box\Mod\Extension\Service::class);
    $extensionService->shouldReceive('getConfig')
        ->with('mod_support')
        ->andReturn([
            'kb_enable' => true,
            'kb_suggestions_ticket' => 'on',
        ]);

    $di = container();
    $di['mod_service'] = $di->protect(fn (string $serviceName, ?string $sub = null): Box\Mod\Extension\Service => $extensionService);
    $service->setDi($di);

    expect($service->kbSuggestionsEnabled('ticket'))->toBeTrue()
        ->and($service->kbSuggestionsEnabled('contact'))->toBeFalse();
});

test('kb article views enabled defaults on and can be disabled', function (array $config, bool $expected): void {
    $service = new Service();

    $extensionService = Mockery::mock(Box\Mod\Extension\Service::class);
    $extensionService->shouldReceive('getConfig')
        ->with('mod_support')
        ->andReturn($config);

    $di = container();
    $di['mod_service'] = $di->protect(fn (string $serviceName, ?string $sub = null): Box\Mod\Extension\Service => $extensionService);
    $service->setDi($di);

    expect($service->kbArticleViewsEnabled())->toBe($expected);
})->with([
    'unset' => [[], true],
    'disabled' => [['kb_article_views_enable' => 'false'], false],
]);

test('kb create article', function (): void {
    $service = new Service();
    $randId = 1;
    $category = supportKbCategoryFixture();

    $categoryRepoMock = Mockery::mock(KbArticleCategoryRepository::class);
    $categoryRepoMock->shouldReceive('find')
        ->once()
        ->with(1)
        ->andReturn($category);

    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock, categoryRepo: $categoryRepoMock);
    $emMock->shouldReceive('getRepository')
        ->once()
        ->with(KbArticleCategory::class)
        ->andReturn($categoryRepoMock);
    $emMock->shouldReceive('persist')
        ->once()
        ->with(Mockery::on(static fn (KbArticle $article): bool => $article->getCategory() === $category))
        ->andReturnUsing(static function (KbArticle $article) use ($randId): void {
            supportSetEntityId($article, $randId);
        });
    $emMock->shouldReceive('flush')->once();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $result = $service->kbCreateArticle(1, 'Title', 'Active', 'Content');
    expect($result)->toBeInt();
    expect($result)->toEqual($randId);
});

test('kb create article category not found exception', function (): void {
    $service = new Service();

    $categoryRepoMock = Mockery::mock(KbArticleCategoryRepository::class);
    $categoryRepoMock->shouldReceive('find')
        ->once()
        ->with(1)
        ->andReturn(null);

    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock, categoryRepo: $categoryRepoMock);
    $emMock->shouldReceive('getRepository')
        ->once()
        ->with(KbArticleCategory::class)
        ->andReturn($categoryRepoMock);
    $emMock->shouldReceive('persist')->never();
    $emMock->shouldReceive('flush')->never();

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    $this->expectException(FOSSBilling\Core\Exception\BaseException::class);
    $service->kbCreateArticle(1, 'Title', 'Active', 'Content');
});

test('kb create article invalid status exception', function (): void {
    $service = new Service();

    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock);
    $emMock->shouldReceive('persist')->never();
    $emMock->shouldReceive('flush')->never();

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    $this->expectException(FOSSBilling\Core\Exception\BaseException::class);
    $service->kbCreateArticle(1, 'Title', 'invalid', 'Content');
});

test('kb update article', function (): void {
    $service = new Service();
    $randId = 1;
    $model = supportKbArticleFixture();

    $repoMock = Mockery::mock(KbArticleRepository::class);
    $repoMock->shouldReceive('find')
        ->once()
        ->with($randId)
        ->andReturn($model);

    $category = supportKbCategoryFixture();
    $categoryRepoMock = Mockery::mock(KbArticleCategoryRepository::class);
    $categoryRepoMock->shouldReceive('find')
        ->once()
        ->with(1)
        ->andReturn($category);

    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock, $repoMock);
    $emMock->shouldReceive('getRepository')
        ->once()
        ->with(KbArticle::class)
        ->andReturn($repoMock);
    $emMock->shouldReceive('getRepository')
        ->once()
        ->with(KbArticleCategory::class)
        ->andReturn($categoryRepoMock);
    $emMock->shouldReceive('flush')->once();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $result = $service->kbUpdateArticle($randId, 1, 'Title', 'article-slug', 'active', 'content', 1);
    expect($result)->toBeBool();
    expect($result)->toBeTrue();
    expect($model->getContent())->toBe('content');
});

test('kb update article category not found exception', function (): void {
    $service = new Service();
    $randId = 1;

    $repoMock = Mockery::mock(KbArticleRepository::class);
    $repoMock->shouldReceive('find')
        ->once()
        ->with($randId)
        ->andReturn(supportKbArticleFixture());

    $categoryRepoMock = Mockery::mock(KbArticleCategoryRepository::class);
    $categoryRepoMock->shouldReceive('find')
        ->once()
        ->with(1)
        ->andReturn(null);

    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock, $repoMock, $categoryRepoMock);
    $emMock->shouldReceive('getRepository')
        ->once()
        ->with(KbArticle::class)
        ->andReturn($repoMock);
    $emMock->shouldReceive('getRepository')
        ->once()
        ->with(KbArticleCategory::class)
        ->andReturn($categoryRepoMock);
    $emMock->shouldReceive('flush')->never();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $this->expectException(FOSSBilling\Core\Exception\BaseException::class);
    $service->kbUpdateArticle($randId, 1, 'Title', 'article-slug', 'active', 'content', 1);
});

test('kb update article invalid status exception', function (): void {
    $service = new Service();

    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock);
    $emMock->shouldReceive('flush')->never();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $this->expectException(FOSSBilling\Core\Exception\BaseException::class);
    $service->kbUpdateArticle(1, null, null, null, 'invalid');
});

test('kb update article not found exception', function (): void {
    $service = new Service();
    $randId = 1;

    $repoMock = Mockery::mock(KbArticleRepository::class);
    $repoMock->shouldReceive('find')
        ->once()
        ->with($randId)
        ->andReturn(null);

    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock, $repoMock);
    $emMock->shouldReceive('getRepository')
        ->once()
        ->with(KbArticle::class)
        ->andReturn($repoMock);
    $emMock->shouldReceive('flush')->never();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $this->expectException(FOSSBilling\Core\Exception\BaseException::class);
    $service->kbUpdateArticle($randId, 1, 'Title', 'article-slug', 'active', 'content', 1);
});

test('kb category rm', function (): void {
    $service = new Service();
    $model = supportKbCategoryFixture();

    $articleRepoMock = Mockery::mock(KbArticleRepository::class);
    $articleRepoMock->shouldReceive('countByCategoryId')
        ->once()
        ->with(1)
        ->andReturn(0);

    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock, $articleRepoMock);
    $emMock->shouldReceive('getRepository')
        ->once()
        ->with(KbArticle::class)
        ->andReturn($articleRepoMock);
    $emMock->shouldReceive('remove')->once()->with($model);
    $emMock->shouldReceive('flush')->once();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $result = $service->kbCategoryRm($model);
    expect($result)->toBeTrue();
});

test('kb category rm has articles exception', function (): void {
    $service = new Service();
    $articleRepoMock = Mockery::mock(KbArticleRepository::class);
    $articleRepoMock->shouldReceive('countByCategoryId')
        ->once()
        ->with(1)
        ->andReturn(1);

    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock, $articleRepoMock);
    $emMock->shouldReceive('getRepository')
        ->once()
        ->with(KbArticle::class)
        ->andReturn($articleRepoMock);
    $emMock->shouldReceive('remove')->never();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $model = supportKbCategoryFixture();

    $this->expectException(FOSSBilling\Core\Exception\BaseException::class);
    $service->kbCategoryRm($model);
});

test('kb create category', function (): void {
    $service = new Service();
    $randId = 1;

    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock);
    $emMock->shouldReceive('persist')
        ->once()
        ->with(Mockery::type(KbArticleCategory::class))
        ->andReturnUsing(static function (KbArticleCategory $category) use ($randId): void {
            supportSetEntityId($category, $randId);
        });
    $emMock->shouldReceive('flush')->once();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $result = $service->kbCreateCategory('Title', 'Description');
    expect($result)->toBeInt();
    expect($result)->toEqual($randId);
});

test('kb update category', function (): void {
    $service = new Service();
    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock);
    $emMock->shouldReceive('flush')->once();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $model = supportKbCategoryFixture();

    $result = $service->kbUpdateCategory($model, 'New Title', 'new-title', 'Description');
    expect($result)->toBeTrue();
    expect($model->getTitle())->toBe('New Title');
});

/*
 * Guest Ticket Tests
 */

test('public find one by hash', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $ticket = new SupportTicket();
    setEntityId($ticket, 1);
    $repo = Mockery::mock(SupportTicketRepository::class);
    $repo->shouldReceive('findOneByAccessHash')->atLeast()->once()
        ->andReturn($ticket);
    $service->shouldReceive('getSupportTicketRepository')->atLeast()->once()
        ->andReturn($repo);

    $di = container();
    $service->setDi($di);

    $result = $service->findOneByHash(sha1(uniqid()));
    expect($result)->toBeInstanceOf(SupportTicket::class);
});

test('public find one by hash not found exception', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $repo = Mockery::mock(SupportTicketRepository::class);
    $repo->shouldReceive('findOneByAccessHash')->atLeast()->once()
        ->andReturn(null);
    $service->shouldReceive('getSupportTicketRepository')->atLeast()->once()
        ->andReturn($repo);

    $di = container();
    $service->setDi($di);

    $this->expectException(FOSSBilling\Core\Exception\BaseException::class);
    $service->findOneByHash(sha1(uniqid()));
});

dataset('closeTicketProvider', fn (): array => [
    'with admin' => [\Tests\Helpers\admin()],
    'with guest' => [new FOSSBilling\Core\Identity\Guest()],
]);

test('public close ticket', function (Box\Mod\Staff\Entity\Admin|FOSSBilling\Core\Identity\Guest $identity): void {
    $service = new Service();
    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock);
    $emMock->shouldReceive('flush')->atLeast()->once();

    $dispatcher = new EventDispatcher();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['event_dispatcher'] = $dispatcher;
    $service->setDi($di);

    $ticket = new SupportTicket();
    setEntityId($ticket, 1);
    $ticket->setAccessHash('test-hash-123');

    $result = $service->closeTicket($ticket, $identity);
    expect($result)->toBeTrue();
})->with('closeTicketProvider');

test('public to api array delegates to ticket serialization', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('toApiArray')
        ->atLeast()->once()
        ->andReturn(['hash' => 'test-hash-123']);

    $ticket = new SupportTicket();
    setEntityId($ticket, 1);

    $result = $serviceMock->toApiArray($ticket, true);
    expect($result)->toEqual(['hash' => 'test-hash-123']);
});

test('guest ticket reply', function (): void {
    $service = new Service();
    $message = new SupportTicketMessage();
    setEntityId($message, 1);

    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock);
    $steps = [];
    $emMock->shouldReceive('persist')->atLeast()->once()
        ->andReturnUsing(function ($entity) use (&$steps): void {
            $steps[] = 'persist';
            if ($entity->getId() === null) {
                \Tests\Helpers\setEntityId($entity, 1);
            }
        });
    $emMock->shouldReceive('flush')->atLeast()->once()->andReturnUsing(function () use (&$steps): void {
        $steps[] = 'flush';
    });

    $requestMock = Symfony\Component\HttpFoundation\Request::create('/', 'POST', server: ['REMOTE_ADDR' => '127.0.0.1']);

    $events = [];
    $dispatcher = new EventDispatcher();
    $dispatcher->addListener(AfterTicketRepliedEvent::class, function (AfterTicketRepliedEvent $event) use (&$events, &$steps): void {
        $events[] = $event;
        $steps[] = 'replied';
    });

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['request'] = $requestMock;
    $di['event_dispatcher'] = $dispatcher;
    $service->setDi($di);

    $ticket = new SupportTicket();
    setEntityId($ticket, 1);
    $ticket->setAccessHash('test-hash-123');

    $result = $service->ticketReply($ticket, new FOSSBilling\Core\Identity\Guest(), 'Content');
    expect($result)->toBeInt();
    expect($events)->toHaveCount(1);
    expect($events[0]->ticketId)->toBe(1);
    expect($events[0]->actor)->toBe(TicketActorRole::GUEST);
    expect($steps)->toBe(['persist', 'flush', 'flush', 'replied']);
});

/*
 * Ticket Operations Tests
 */

test('ticket update', function (): void {
    $service = new Service();
    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    supportWireKbRepositories($emMock);
    $emMock->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $ticket = new SupportTicket();
    setEntityId($ticket, 1);

    $data = [
        'status' => SupportTicket::STATUS_OPEN,
        'subject' => 'Subject',
        'priority' => 'high',
    ];

    $result = $service->ticketUpdate($ticket, $data);
    expect($result)->toBeTrue();
    expect($ticket->getPriority())->toBe(150);
});

test('ticket message update', function (): void {
    $service = new Service();
    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock);
    $emMock->shouldReceive('flush')->atLeast()->once();

    $capturedHistory = null;
    $emMock->shouldReceive('persist')->atLeast()->once()
        ->with(Mockery::on(function ($entity) use (&$capturedHistory): bool {
            $capturedHistory = $entity;

            return $entity instanceof SupportTicketMessageHistory;
        }));

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $message = new SupportTicketMessage();
    setEntityId($message, 1);
    $message->setAdminId(1);
    $message->setContent('Original content');

    $admin = \Tests\Helpers\admin(['id' => 7]);

    $result = $service->ticketMessageUpdate($message, 'Edited content', $admin);
    expect($result)->toBeTrue();
    expect($message->getContent())->toBe('Edited content');
    expect($capturedHistory)->not->toBeNull();
    expect($capturedHistory->getContent())->toBe('Original content');
    expect($capturedHistory->getAdminId())->toBe(7);
});

test('ticket message update rejects editing a client-authored message', function (): void {
    $service = new Service();
    $emMock = Mockery::mock(EntityManagerInterface::class)->shouldIgnoreMissing();
    supportWireKbRepositories($emMock);

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $message = new SupportTicketMessage();
    setEntityId($message, 1);
    $message->setClientId(1);
    $message->setContent('Client wrote this');

    $admin = \Tests\Helpers\admin(['id' => 7]);

    $service->ticketMessageUpdate($message, 'Tampered content', $admin);
})->throws(FOSSBilling\Core\Exception\InformationException::class);

test('ticket message update skips creating history when content is unchanged', function (): void {
    $service = new Service();
    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock);
    $emMock->shouldNotReceive('persist');
    $emMock->shouldNotReceive('flush');

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $message = new SupportTicketMessage();
    setEntityId($message, 1);
    $message->setAdminId(1);
    $message->setContent('Same content');

    $admin = \Tests\Helpers\admin(['id' => 7]);

    $result = $service->ticketMessageUpdate($message, 'Same content', $admin);
    expect($result)->toBeTrue();
});

test('gets message history', function (): void {
    $service = new Service();
    $emMock = Mockery::mock(EntityManagerInterface::class);

    $message = new SupportTicketMessage();
    setEntityId($message, 1);

    $history = new SupportTicketMessageHistory();
    setEntityId($history, 1);
    $history->setMessage($message);
    $history->setAdminId(7);
    $history->setContent('**Original** content');

    $historyRepo = Mockery::mock(SupportTicketMessageHistoryRepository::class);
    $historyRepo->shouldReceive('findByMessageId')->atLeast()->once()
        ->with(1)
        ->andReturn([$history]);
    supportWireKbRepositories($emMock, supportTicketMessageHistoryRepo: $historyRepo);

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    $result = $service->getMessageHistory($message);
    expect($result)->toBe([[...$history->toApiArray(), 'content_html' => '<p><strong>Original</strong> content</p>']]);
});

dataset('ticketReplyProvider', function () {
    $admin = \Tests\Helpers\admin(['id' => 1]);

    $client = createEntity(Client::class, ['id' => 1]);

    return [
        'with admin' => [$admin],
        'with client' => [$client],
    ];
});

test('ticket reply', function (Box\Mod\Staff\Entity\Admin|Client $identity): void {
    $service = new Service();
    $message = new SupportTicketMessage();
    setEntityId($message, 1);

    $randId = 1;
    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock);
    $steps = [];
    $emMock->shouldReceive('persist')->atLeast()->once()
        ->andReturnUsing(function ($entity) use (&$steps): void {
            $steps[] = 'persist';
            if ($entity->getId() === null) {
                \Tests\Helpers\setEntityId($entity, 1);
            }
        });
    $emMock->shouldReceive('flush')->atLeast()->once()->andReturnUsing(function () use (&$steps): void {
        $steps[] = 'flush';
    });

    $events = [];
    $dispatcher = new EventDispatcher();
    $dispatcher->addListener(AfterTicketRepliedEvent::class, function (AfterTicketRepliedEvent $event) use (&$events, &$steps): void {
        $events[] = $event;
        $steps[] = 'replied';
    });

    $requestMock = Symfony\Component\HttpFoundation\Request::create('/', 'POST', server: ['REMOTE_ADDR' => '127.0.0.1']);

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['request'] = $requestMock;
    $di['event_dispatcher'] = $dispatcher;
    $service->setDi($di);

    $ticket = new SupportTicket();
    setEntityId($ticket, 1);

    $result = withoutPhpWarnings(fn () => $service->ticketReply($ticket, $identity, 'Content'));
    expect($result)->toBeInt();
    expect($result)->toEqual($randId);
    expect($events)->toHaveCount(1);
    expect($events[0]->ticketId)->toBe(1);
    expect($events[0]->actor)->toBe($identity instanceof Box\Mod\Staff\Entity\Admin ? TicketActorRole::ADMIN : TicketActorRole::CLIENT);
    expect($steps)->toBe(['persist', 'flush', 'flush', 'replied']);
})->with('ticketReplyProvider');

test('ticket create for admin', function (): void {
    $service = new Service();
    $message = new SupportTicketMessage();
    setEntityId($message, 1);

    $randId = 1;
    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock);
    $steps = [];
    $emMock->shouldReceive('persist')->atLeast()->once()
        ->andReturnUsing(function ($entity) use (&$steps): void {
            $steps[] = 'persist';
            if ($entity->getId() === null) {
                \Tests\Helpers\setEntityId($entity, 1);
            }
        });
    $emMock->shouldReceive('flush')->atLeast()->once()->andReturnUsing(function () use (&$steps): void {
        $steps[] = 'flush';
    });

    $dispatcher = new EventDispatcher();
    $events = [];
    $dispatcher->addListener(BeforeTicketCreateEvent::class, function (BeforeTicketCreateEvent $event) use (&$events, &$steps): void {
        $events[] = $event;
        $steps[] = 'before';
    });
    $dispatcher->addListener(AfterTicketOpenedEvent::class, function (AfterTicketOpenedEvent $event) use (&$events, &$steps): void {
        $events[] = $event;
        $steps[] = 'opened';
    });

    $requestMock = Symfony\Component\HttpFoundation\Request::create('/', 'POST', server: ['REMOTE_ADDR' => '127.0.0.1']);

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['request'] = $requestMock;
    $di['event_dispatcher'] = $dispatcher;
    $service->setDi($di);

    $helpdesk = helpdeskFixture();

    $admin = \Tests\Helpers\admin(['id' => 1]);

    $data = [
        'subject' => 'Subject',
        'content' => 'Content',
    ];

    $emMock->shouldReceive('wrapInTransaction')->once()->andReturnUsing(fn (callable $fn) => $fn());

    $result = withoutPhpWarnings(fn () => $service->ticketCreateForAdmin(1, $helpdesk, $data, $admin));
    expect($result)->toBeInt();
    expect($result)->toEqual($randId);
    expect($events)->toHaveCount(2);
    expect($events[0])->toBeInstanceOf(BeforeTicketCreateEvent::class);
    expect($events[0]->actor)->toBe(TicketActorRole::ADMIN);
    expect($events[0]->clientId)->toBe(1);
    expect($events[0]->input)->toBe($data);
    expect($events[1])->toBeInstanceOf(AfterTicketOpenedEvent::class);
    expect($events[1]->ticketId)->toBe(1);
    expect($events[1]->actor)->toBe(TicketActorRole::ADMIN);
    expect($steps)->toBe(['before', 'persist', 'flush', 'persist', 'persist', 'flush', 'opened']);
});

test('ticket create for client', function (): void {
    $service = new Service();
    $ticket = new SupportTicket();
    setEntityId($ticket, 1);

    $randId = 1;
    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock);
    $steps = [];
    $emMock->shouldReceive('persist')->atLeast()->once()
        ->andReturnUsing(function ($entity) use (&$steps): void {
            $steps[] = 'persist';
            if ($entity->getId() === null) {
                \Tests\Helpers\setEntityId($entity, 1);
            }
        });
    $emMock->shouldReceive('flush')->atLeast()->once()->andReturnUsing(function () use (&$steps): void {
        $steps[] = 'flush';
    });
    $cannedRepoMock = Mockery::mock(CannedResponseRepository::class);
    $cannedRepoMock->shouldReceive('find')
        ->atLeast()->once()
        ->andReturn(supportCannedResponseFixture());
    supportWireKbRepositories($emMock, cannedRepo: $cannedRepoMock);

    $dispatcher = new EventDispatcher();
    $events = [];
    $dispatcher->addListener(BeforeTicketCreateEvent::class, function (BeforeTicketCreateEvent $event) use (&$events, &$steps): void {
        $events[] = $event;
        $steps[] = 'before';
    });
    $dispatcher->addListener(AfterTicketOpenedEvent::class, function (AfterTicketOpenedEvent $event) use (&$events, &$steps): void {
        $events[] = $event;
        $steps[] = 'opened';
    });

    $config = [
        'autorespond_enable' => 1,
        'autorespond_message_id' => 1,
    ];
    $supportModMock = Mockery::mock(FOSSBilling\Core\Module::class);
    $supportModMock->shouldReceive('getConfig')
        ->atLeast()->once()
        ->andReturn($config);

    $staffServiceMock = Mockery::mock(Box\Mod\Staff\Service::class);
    $staffServiceMock->shouldReceive('getCronAdmin')
        ->atLeast()->once()
        ->andReturn(\Tests\Helpers\admin());

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('ticketReply')
        ->atLeast()->once()
        ->andReturn(1);
    $serviceMock->shouldReceive('messageCreateForTicket')
        ->atLeast()->once()
        ->andReturn(1);
    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['event_dispatcher'] = $dispatcher;
    $di['mod'] = $di->protect(fn () => $supportModMock);
    $di['mod_service'] = $di->protect(fn () => $staffServiceMock);

    $serviceMock->setDi($di);

    $helpdesk = helpdeskFixture();

    $client = createEntity(Client::class, ['id' => 1]);

    $data = [
        'name' => 'Name',
        'email' => 'email@example.com',
        'subject' => 'Subject',
        'content' => 'content',
    ];

    $emMock->shouldReceive('wrapInTransaction')->once()->andReturnUsing(fn (callable $fn) => $fn());

    $result = $serviceMock->ticketCreateForClient($client, $helpdesk, $data);
    expect($result)->toBeInt();
    expect($result)->toEqual($randId);
    expect($events)->toHaveCount(2);
    expect($events[0])->toBeInstanceOf(BeforeTicketCreateEvent::class);
    expect($events[0]->actor)->toBe(TicketActorRole::CLIENT);
    expect($events[0]->clientId)->toBe(1);
    expect($events[0]->input)->toBe([...$data, 'author_role' => 'client', 'client_id' => 1]);
    expect($events[1])->toBeInstanceOf(AfterTicketOpenedEvent::class);
    expect($events[1]->ticketId)->toBe(1);
    expect($events[1]->actor)->toBe(TicketActorRole::CLIENT);
    expect($steps)->toBe(['before', 'persist', 'flush', 'opened']);
});

test('guest ticket creation uses values from the typed before event', function (): void {
    $service = new Service();
    $helpdesk = helpdeskFixture();
    $helpdeskRepo = Mockery::mock(HelpdeskRepository::class);
    $helpdeskRepo->shouldReceive('getPairs')->once()->andReturn([(int) $helpdesk->getId() => 'Support']);
    $helpdeskRepo->shouldReceive('find')->once()->andReturn($helpdesk);

    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock, helpdeskRepo: $helpdeskRepo);
    $steps = [];
    $persistedTicket = null;
    $persistedMessage = null;
    $emMock->shouldReceive('persist')->twice()->andReturnUsing(function ($entity) use (&$persistedTicket, &$persistedMessage, &$steps): void {
        if ($entity instanceof SupportTicket) {
            $persistedTicket = $entity;
            setEntityId($entity, 31);
            $steps[] = 'persist-ticket';
        } else {
            $persistedMessage = $entity;
            setEntityId($entity, 32);
            $steps[] = 'persist-message';
        }
    });
    $emMock->shouldReceive('flush')->twice()->andReturnUsing(function () use (&$steps): void {
        $steps[] = 'flush';
    });

    $requestMock = Symfony\Component\HttpFoundation\Request::create('http://localhost/', server: ['REMOTE_ADDR' => '198.51.100.20']);
    $extensionService = Mockery::mock();
    $extensionService->shouldReceive('getConfig')->once()->with('mod_support')->andReturn([]);

    $dispatcher = new EventDispatcher();
    $beforeEvent = null;
    $afterEvent = null;
    $dispatcher->addListener(BeforeGuestTicketCreateEvent::class, function (BeforeGuestTicketCreateEvent $event) use (&$beforeEvent, &$steps): void {
        $beforeEvent = $event;
        $steps[] = 'before';
        $event->setStatus(SupportTicket::STATUS_ONHOLD);
        $event->setSubject('Subject changed by listener');
        $event->setMessage('Message changed by listener');
    });
    $dispatcher->addListener(AfterTicketOpenedEvent::class, function (AfterTicketOpenedEvent $event) use (&$afterEvent, &$steps): void {
        $afterEvent = $event;
        $steps[] = 'opened';
    });

    $di = container();
    $di['em'] = $emMock;
    $di['event_dispatcher'] = $dispatcher;
    $di['request'] = $requestMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod_service'] = $di->protect(fn (string $name) => $extensionService);
    $service->setDi($di);

    $data = [
        'name' => 'Guest',
        'email' => 'guest@example.com',
        'subject' => 'Original subject',
        'content' => 'Original message',
    ];
    $emMock->shouldReceive('wrapInTransaction')->once()->andReturnUsing(fn (callable $fn) => $fn());

    $accessHash = $service->ticketCreateForGuest($data);

    expect($accessHash)->toBeString()->not->toBeEmpty();
    expect($beforeEvent)->toBeInstanceOf(BeforeGuestTicketCreateEvent::class);
    expect($beforeEvent->input)->toBe([...$data, 'author_role' => 'guest', 'ip' => '198.51.100.20']);
    expect($persistedTicket)->toBeInstanceOf(SupportTicket::class);
    expect($persistedTicket->getSubject())->toBe('Subject changed by listener');
    expect($persistedTicket->getStatus())->toBe(SupportTicket::STATUS_ONHOLD);
    expect($persistedTicket->getAccessHash())->toBe($accessHash);
    expect($persistedMessage)->toBeInstanceOf(SupportTicketMessage::class);
    expect($persistedMessage->getContent())->toBe('Message changed by listener');
    expect($afterEvent)->toBeInstanceOf(AfterTicketOpenedEvent::class);
    expect($afterEvent->ticketId)->toBe(31);
    expect($afterEvent->actor)->toBe(TicketActorRole::GUEST);
    expect($steps)->toBe(['before', 'persist-ticket', 'flush', 'persist-message', 'flush', 'opened']);
});

test('ticket create for client task already exists exception', function (): void {
    $service = new Service();
    $serviceMock = Mockery::mock(Service::class)->makePartial();
    $serviceMock->shouldReceive('checkIfTaskAlreadyExists')
        ->byDefault()
        ->andReturn(true);

    $helpdesk = helpdeskFixture();

    $data = [
        'rel_id' => 1,
        'rel_type' => 'Type',
        'rel_task' => 'Task',
        'rel_new_value' => 'New value',
    ];

    $client = createEntity(Client::class, ['id' => 1]);

    $di = container();
    $serviceMock->setDi($di);

    $this->expectException(FOSSBilling\Core\Exception\BaseException::class);
    $serviceMock->ticketCreateForClient($client, $helpdesk, $data);
});

test('ticket task complete', function (): void {
    $service = new Service();
    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock);
    $emMock->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $model = new SupportTicket();
    setEntityId($model, 1);

    $result = $service->ticketTaskComplete($model);
    expect($result)->toBeTrue();
    expect($model->getRelStatus())->toBe(SupportTicket::REL_STATUS_COMPLETE);
});

/*
 * Message Tests
 */

test('message get ticket messages', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $messageRepo = Mockery::mock(SupportTicketMessageRepository::class);
    $messageRepo->shouldReceive('findByTicketId')->atLeast()->once()
        ->andReturn([new SupportTicketMessage()]);
    $service->shouldReceive('getSupportTicketMessageRepository')->atLeast()->once()
        ->andReturn($messageRepo);

    $di = container();
    $service->setDi($di);

    $ticket = new SupportTicket();
    setEntityId($ticket, 1);

    $result = $service->getSupportTicketMessageRepository()->findByTicketId($ticket->getId() ?? 0);
    expect($result)->toBeArray();
});

test('message get replies count', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $messageRepo = Mockery::mock(SupportTicketMessageRepository::class);
    $messageRepo->shouldReceive('countByTicketId')->atLeast()->once()
        ->andReturn(1);
    $service->shouldReceive('getSupportTicketMessageRepository')->atLeast()->once()
        ->andReturn($messageRepo);

    $di = container();
    $service->setDi($di);

    $ticket = new SupportTicket();
    setEntityId($ticket, 1);

    $result = $service->messageGetRepliesCount($ticket);
    expect($result)->toBeInt();
});

test('message get author details admin', function (): void {
    $service = new Service();

    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbalMock->shouldReceive('fetchAssociative')
        ->atLeast()->once()
        ->andReturn(['id' => 1, 'name' => 'Admin Name', 'email' => 'admin@example.com']);

    $di = container();
    $di['em']->shouldReceive('getConnection')->andReturn($dbalMock);
    $service->setDi($di);

    $ticketMsg = new SupportTicketMessage();
    setEntityId($ticketMsg, 1);
    $ticketMsg->setAdminId(1);

    $result = $service->messageGetAuthorDetails($ticketMsg);
    expect($result)->toBeArray();
    expect($result)->toHaveKey('name');
});

test('message get author details client', function (): void {
    $service = new Service();

    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbalMock->shouldReceive('fetchAssociative')
        ->atLeast()->once()
        ->andReturn(['id' => 1, 'first_name' => 'Client', 'last_name' => 'Name', 'email' => 'client@example.com']);

    $di = container();
    $di['em']->shouldReceive('getConnection')->andReturn($dbalMock);
    $service->setDi($di);

    $ticketMsg = new SupportTicketMessage();
    setEntityId($ticketMsg, 1);
    $ticketMsg->setClientId(1);

    $result = $service->messageGetAuthorDetails($ticketMsg);
    expect($result)->toBeArray();
    expect($result)->toHaveKey('name');
});

test('message get author details client with null last name', function (): void {
    $service = new Service();

    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbalMock->shouldReceive('fetchAssociative')
        ->atLeast()->once()
        ->andReturn(['id' => 1, 'first_name' => 'Client', 'last_name' => null, 'email' => 'client@example.com']);

    $di = container();
    $di['em']->shouldReceive('getConnection')->andReturn($dbalMock);
    $service->setDi($di);

    $ticketMsg = new SupportTicketMessage();
    setEntityId($ticketMsg, 1);
    $ticketMsg->setClientId(1);

    $result = $service->messageGetAuthorDetails($ticketMsg);
    expect($result)->toBeArray();
    expect($result)->toHaveKeys(['name', 'role']);
    expect($result['role'])->toBe('client');
    expect($result['name'])->toBe('Client');
});

test('message to api array', function (): void {
    $service = new Service();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('messageGetAuthorDetails')
        ->atLeast()->once()
        ->andReturn([]);

    $di = container();
    $serviceMock->setDi($di);

    $ticketMsg = new SupportTicketMessage();
    setEntityId($ticketMsg, 1);

    $result = $serviceMock->messageToApiArray($ticketMsg);
    expect($result)->toBeArray();
    expect($result)->toHaveKey('author');
});

dataset('messageCreateForTicketProvider', function () {
    $admin = \Tests\Helpers\admin(['id' => 1]);

    $client = createEntity(Client::class, ['id' => 1]);

    return [
        'with admin' => [$admin],
        'with client' => [$client],
    ];
});

test('message create for ticket', function (Box\Mod\Staff\Entity\Admin|Client $identity): void {
    $service = new Service();
    $randId = 1;
    $supportTicketMessage = new SupportTicketMessage();
    setEntityId($supportTicketMessage, 1);

    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock);
    $emMock->shouldReceive('persist')->atLeast()->once()
        ->andReturnUsing(function ($entity): void {
            if ($entity->getId() === null) {
                \Tests\Helpers\setEntityId($entity, 1);
            }
        });
    $emMock->shouldReceive('flush')->atLeast()->once();

    $requestMock = Symfony\Component\HttpFoundation\Request::create('/', 'POST', server: ['REMOTE_ADDR' => '127.0.0.1']);

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['request'] = $requestMock;
    $service->setDi($di);

    $ticket = new SupportTicket();
    setEntityId($ticket, 1);

    $result = withoutPhpWarnings(fn () => $service->messageCreateForTicket($ticket, $identity, 'Content'));
    expect($result)->toBeInt();
    expect($result)->toEqual($randId);
})->with('messageCreateForTicketProvider');

/*
 * Note Tests
 */

test('note get author details', function (): void {
    $service = new Service();

    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbalMock->shouldReceive('fetchAssociative')
        ->atLeast()->once()
        ->andReturn(['id' => 1, 'name' => 'AdminName', 'email' => 'admin@example.com']);

    $di = container();
    $di['em']->shouldReceive('getConnection')->andReturn($dbalMock);
    $service->setDi($di);

    $note = new SupportTicketNote();
    setEntityId($note, 1);
    $note->setAdminId(1);

    $result = $service->noteGetAuthorDetails($note);
    expect($result)->toBeArray();
});

test('note rm', function (): void {
    $service = new Service();
    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock);
    $emMock->shouldReceive('remove')->atLeast()->once();
    $emMock->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $note = new SupportTicketNote();
    setEntityId($note, 1);

    $result = $service->noteRm($note);
    expect($result)->toBeTrue();
});

test('note to api array', function (): void {
    $service = new Service();

    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('noteGetAuthorDetails')
        ->atLeast()->once()
        ->andReturn([]);

    $di = container();
    $serviceMock->setDi($di);

    $note = new SupportTicketNote();
    setEntityId($note, 1);

    $result = $serviceMock->noteToApiArray($note);
    expect($result)->toBeArray();
    expect($result)->toHaveKey('author');
});

test('note create', function (): void {
    $service = new Service();
    $randId = 1;
    $supportTicketNote = new SupportTicketNote();
    setEntityId($supportTicketNote, 1);

    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock);
    $emMock->shouldReceive('persist')->atLeast()->once()
        ->andReturnUsing(function ($entity): void {
            if ($entity->getId() === null) {
                \Tests\Helpers\setEntityId($entity, 1);
            }
        });
    $emMock->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $admin = \Tests\Helpers\admin();

    $ticket = new SupportTicket();
    setEntityId($ticket, 1);

    $result = $service->noteCreate($ticket, $admin, 'Note');
    expect($result)->toBeInt();
    expect($result)->toEqual($randId);
});

/*
 * Other Tests
 */

dataset('canClientSubmitNewTicketProvider', function () {
    $ticket = new SupportTicket();
    setEntityId($ticket, 1);
    $ticket->setClientId(5);
    $ticket->setCreatedAt(new DateTimeImmutable());

    $ticket2 = new SupportTicket();
    setEntityId($ticket2, 1);
    $ticket2->setClientId(5);
    $ticket2->setCreatedAt(new DateTimeImmutable('-2 days'));

    return [
        'ticket created today - cannot submit' => [$ticket, 24, false],
        'no previous tickets - can submit' => [null, 24, true],
        'last ticket 2 days ago - can submit' => [$ticket2, 24, true],
    ];
});

test('can client submit new ticket', function (?SupportTicket $ticket, int $hours, bool $expected): void {
    $service = new Service();
    if (!$expected) {
        $this->expectException(FOSSBilling\Core\Exception\BaseException::class);
    }

    $repoMock = Mockery::mock(SupportTicketRepository::class);
    $repoMock->shouldReceive('findOneBy')
        ->atLeast()->once()
        ->andReturn($ticket);

    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock, supportTicketRepo: $repoMock);

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    $client = createEntity(Client::class, ['id' => 5]);

    $config = ['wait_hours' => $hours];

    $result = $service->canClientSubmitNewTicket($client, $config);

    if ($expected) {
        expect($result)->toBeTrue();
    }
})->with('canClientSubmitNewTicketProvider');

test('batch ticket list falls back to a guest author when the client is missing', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();

    $ticketRow = [
        'id' => 7,
        'support_helpdesk_id' => 3,
        'client_id' => 9,
        'access_hash' => null,
        'author_name' => 'Gone Client',
        'author_email' => 'gone@example.com',
    ];

    $ticketRepo = Mockery::mock(SupportTicketRepository::class);
    $ticketRepo->shouldReceive('findBatchRowsByIds')->once()->andReturn([$ticketRow]);
    $service->shouldReceive('getSupportTicketRepository')->andReturn($ticketRepo);

    $messageRepo = Mockery::mock(SupportTicketMessageRepository::class);
    $messageRepo->shouldReceive('countRepliesByTicketIds')->once()->andReturn([]);
    $messageRepo->shouldReceive('findFirstIdsByTicketIds')->once()->andReturn([]);
    $service->shouldReceive('getSupportTicketMessageRepository')->andReturn($messageRepo);

    $helpdeskRepo = Mockery::mock(HelpdeskRepository::class);
    $helpdeskRepo->shouldReceive('findByIds')->once()->andReturn([]);
    $service->shouldReceive('getHelpdeskRepository')->andReturn($helpdeskRepo);

    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbalMock->shouldReceive('fetchAllAssociative')->once()->andReturn([]);

    $di = container();
    $di['em']->shouldReceive('getConnection')->andReturn($dbalMock);
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    $result = $service->getBatchForApi([7], false, null);

    expect($result)->toHaveCount(1);
    expect($result[0]['author'])->toBe([
        'name' => 'Gone Client',
        'email' => 'gone@example.com',
        'role' => 'guest',
    ]);
});

test('ticket reply rejects content over the length limit', function (): void {
    $service = new Service();
    $service->setDi(container());

    $ticket = new SupportTicket();

    expect(fn (): int => $service->ticketReply($ticket, new FOSSBilling\Core\Identity\Guest(), str_repeat('x', 100001)))
        ->toThrow(FOSSBilling\Core\Exception\InformationException::class, 'at most');
});

test('close ticket is idempotent without resending events', function (): void {
    $service = new Service();

    $ticket = new SupportTicket();
    $ticket->setStatus(SupportTicket::STATUS_CLOSED);
    setEntityId($ticket, 1);

    $dispatcher = new EventDispatcher();
    $dispatched = [];
    $dispatcher->addListener(AfterTicketClosedEvent::class, function () use (&$dispatched): void {
        $dispatched[] = true;
    });

    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    supportWireSecretSchema($connection);
    $connection->shouldReceive('getDatabasePlatform')->andReturn(new Doctrine\DBAL\Platforms\SQLitePlatform());
    $connection->shouldReceive('fetchOne')->andReturn(SupportTicket::STATUS_CLOSED);
    $connection->shouldReceive('delete')->andReturn(0);
    $em = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($em);
    $em->shouldReceive('getConnection')->andReturn($connection);
    $di = container();
    $di['em'] = $em;
    $di['event_dispatcher'] = $dispatcher;
    $service->setDi($di);

    expect($service->closeTicket($ticket, Tests\Helpers\admin()))->toBeTrue();
    expect($dispatched)->toBeEmpty();
});

test('closing a ticket purges its secrets', function (): void {
    $service = new Service();
    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock);
    $emMock->shouldReceive('flush')->atLeast()->once();

    $deleted = [];
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    supportWireSecretSchema($connection);
    $connection->shouldReceive('insert')->byDefault()->andReturn(1);
    $connection->shouldReceive('fetchAssociative')->byDefault()->andReturn(false);
    $connection->shouldReceive('isTransactionActive')->byDefault()->andReturnFalse();
    $connection->shouldReceive('fetchOne')->byDefault()->andReturnUsing(fn (string $sql): mixed => str_contains($sql, 'support_ticket_close_event') ? false : (str_starts_with($sql, 'SELECT 1 FROM support_ticket st') || str_starts_with($sql, 'SELECT support_ticket_id') || str_starts_with($sql, 'SELECT id FROM support_ticket') ? 1 : SupportTicket::STATUS_OPEN));
    $connection->shouldReceive('getDatabasePlatform')->byDefault()->andReturn(new Doctrine\DBAL\Platforms\SQLitePlatform());
    $connection->shouldReceive('delete')->andReturnUsing(function (string $table) use (&$deleted): int {
        $deleted[] = $table;

        return 0;
    });
    $emMock->shouldReceive('getConnection')->andReturn($connection);

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['event_dispatcher'] = new EventDispatcher();
    $service->setDi($di);

    $ticket = new SupportTicket();
    setEntityId($ticket, 1);

    expect($service->closeTicket($ticket, Tests\Helpers\admin()))->toBeTrue();
    expect($deleted)->toContain('support_ticket_secret');
});

test('removing a ticket cleans its pins, assignment, ratings, feedback and merge rows', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $model = new SupportTicket();
    setEntityId($model, 60);

    $deleted = [];
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    supportWireSecretSchema($connection);
    $connection->shouldReceive('insert')->byDefault()->andReturn(1);
    $connection->shouldReceive('fetchAssociative')->byDefault()->andReturn(false);
    $connection->shouldReceive('isTransactionActive')->byDefault()->andReturnFalse();
    $connection->shouldReceive('fetchOne')->byDefault()->andReturnUsing(fn (string $sql): mixed => str_contains($sql, 'support_ticket_close_event') ? false : (str_starts_with($sql, 'SELECT 1 FROM support_ticket st') || str_starts_with($sql, 'SELECT support_ticket_id') || str_starts_with($sql, 'SELECT id FROM support_ticket') ? 1 : SupportTicket::STATUS_OPEN));
    $connection->shouldReceive('getDatabasePlatform')->byDefault()->andReturn(new Doctrine\DBAL\Platforms\SQLitePlatform());
    $connection->shouldReceive('delete')->andReturnUsing(function (string $table, array $where) use (&$deleted): int {
        $deleted[] = $table . ':' . json_encode($where);

        return 0;
    });

    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock);
    $emMock->shouldReceive('getConnection')->andReturn($connection);
    $emMock->shouldReceive('remove')->atLeast()->once();
    $emMock->shouldReceive('flush')->atLeast()->once();

    $di = container();
    $di['em'] = $emMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service->setDi($di);

    expect($service->rm($model))->toBeTrue();
    foreach (['support_ticket_pin', 'support_ticket_assignment', 'support_ticket_message_rating', 'support_ticket_feedback', 'support_ticket_feedback_request'] as $table) {
        expect($deleted)->toContain($table . ':{"ticket_id":60}');
    }
    expect($deleted)->toContain('support_ticket_merge:{"ticket_id":60}');
    expect($deleted)->toContain('support_ticket_merge:{"merged_into":60}');
});

test('a retried close email uses its stored admin and propagates delivery failure', function (): void {
    $service = Mockery::mock(Service::class)->makePartial();
    $ticket = createEntity(SupportTicket::class, ['id' => 10]);
    $admin = Tests\Helpers\admin(['id' => 7]);
    $service->shouldReceive('getTicketById')->once()->with(10)->andReturn($ticket);
    $service->shouldReceive('toApiArray')->once()->with($ticket, true, $admin)->andReturn([]);
    $email = Mockery::mock(EmailService::class);
    $email->shouldReceive('sendTemplate')->once()->andThrow(new RuntimeException('mail queue unavailable'));
    $di = container();
    $adminRepo = Mockery::mock(Box\Mod\Staff\Repository\AdminRepository::class);
    $adminRepo->shouldReceive('find')->once()->with(7)->andReturn($admin);
    $di['em']->shouldReceive('getRepository')->with(Box\Mod\Staff\Entity\Admin::class)->andReturn($adminRepo);
    $di['mod_service'] = $di->protect(Tests\Helpers\moduleService(['support' => $service, 'email' => $email]));
    $service->setDi($di);

    expect(fn () => $service->notifyTicketClosed(new AfterTicketClosedEvent(10, TicketActorRole::ADMIN, 7)))
        ->toThrow(RuntimeException::class, 'mail queue unavailable');
});

/*
 * To API Array Tests
 */

test('returns an empty messages array for a ticket without messages', function (): void {
    $service = new Service();
    $ticket = new SupportTicket();
    setEntityId($ticket, 1);

    $messageRepo = Mockery::mock(SupportTicketMessageRepository::class);
    $messageRepo->shouldReceive('findFirstByTicketId')
        ->atLeast()->once()
        ->with(1)
        ->andReturnNull();
    $messageRepo->shouldReceive('findByTicketId')
        ->atLeast()->once()
        ->with(1)
        ->andReturn([]);
    $messageRepo->shouldReceive('countByTicketId')
        ->atLeast()->once()
        ->with(1)
        ->andReturn(0);

    $emMock = Mockery::mock(EntityManagerInterface::class);
    supportWireKbRepositories($emMock, supportTicketMessageRepo: $messageRepo);

    $di = container();
    $di['em'] = $emMock;
    $service->setDi($di);

    $result = $service->toApiArray($ticket);

    expect($result)->toBeArray();
    expect($result)->toHaveKey('messages');
    expect($result['messages'])->toBe([]);
});
