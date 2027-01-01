<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

use Box\Mod\Cron\Commands\RunJobs;
use Box\Mod\Cron\Entity\JobMessage;
use Box\Mod\Extension\Entity\Extension;
use Box\Mod\Support\Entity\SupportTicket;
use Box\Mod\Support\Job\CloseExpiredTickets;
use Box\Mod\Support\ServiceJobs as SupportJobs;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\Tools\SchemaTool;
use FOSSBilling\Core\Doctrine\EntityManagerFactory;
use FOSSBilling\Core\Doctrine\SchemaInstaller;
use FOSSBilling\Core\Enums\ExtensionType;
use FOSSBilling\Core\Jobs\JobQueue;
use FOSSBilling\Core\Jobs\UnreadableJob;
use FOSSBilling\Core\Module;
use FOSSBilling\Core\Update\Finalization;
use FOSSBilling\Core\Update\Patcher;
use Pimple\Container;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection as TransportConnection;
use Tests\Helpers\TestLogger;

final readonly class RecordJobResult
{
    public function __construct(public int $id)
    {
    }
}

function runJobQueueCommand(Container $di, array $options = []): CommandTester
{
    $command = new RunJobs();
    $command->setDi($di);
    $tester = new CommandTester($command);
    $tester->execute($options);

    return $tester;
}

beforeEach(function (): void {
    $this->databaseFile = (new Filesystem())->tempnam(sys_get_temp_dir(), 'fossbilling-jobs-');
    $this->databaseParameters = ['driver' => 'pdo_sqlite', 'path' => $this->databaseFile];
    $this->connection = DriverManager::getConnection($this->databaseParameters);
    $this->entityManager = EntityManagerFactory::create($this->connection);
    SchemaInstaller::createSchema($this->entityManager);
    $this->connection->executeStatement('CREATE TABLE job_probe (id INT NOT NULL PRIMARY KEY)');

    $di = require PATH_ROOT . '/di.php';
    $di['em'] = $this->entityManager;
    $di['pdo'] = $this->connection->getNativeConnection();
    $di['logger'] = new TestLogger();
    $di['job_handlers'] = [
        RecordJobResult::class => [
            'handle' => function (RecordJobResult $message): void {
                $this->connection->insert('job_probe', ['id' => $message->id]);
            },
        ],
    ];
    $finalization = Mockery::mock(Finalization::class);
    $finalization->shouldReceive('isRequired')->andReturn(false)->byDefault();
    $finalization->shouldReceive('healSchemaDrift')->byDefault();
    $di['update_finalization'] = $finalization;
    $this->di = $di;
});

afterEach(function (): void {
    $this->connection->close();
    (new Filesystem())->remove($this->databaseFile);
});

test('production discovery registers jobs only while the owning extension is active', function (): void {
    $di = require PATH_ROOT . '/di.php';
    $di['em'] = $this->entityManager;
    $registeredHandlers = $this->di['job_handlers'];
    $provider = Mockery::mock(stdClass::class);
    $provider->shouldReceive('getJobHandlers')->once()->andReturn($registeredHandlers);
    $module = Mockery::mock(Module::class);
    $module->shouldReceive('hasService')->once()->with('Jobs')->andReturn(true);
    $module->shouldReceive('getService')->once()->with('Jobs')->andReturn($provider);
    $resolveModule = $di['mod'];
    $di['mod'] = $di->protect(static fn (string $name): Module => $name === 'probe' ? $module : $resolveModule($name));

    $extension = (new Extension())->setName('probe')->setType(ExtensionType::Module->value)->setStatus(Extension::STATUS_DEACTIVATED);
    $this->entityManager->persist($extension);
    $this->entityManager->flush();
    expect(fn () => $di['job_queue']->enqueue(new RecordJobResult(1)))->toThrow(InvalidArgumentException::class);

    $extension->setStatus(Extension::STATUS_INSTALLED);
    $this->entityManager->flush();
    $queue = $di['job_queue'];
    $queue->enqueue(new RecordJobResult(1));
    expect($queue->run(1, 60))->toBeTrue()
        ->and((int) $this->connection->fetchOne('SELECT id FROM job_probe'))->toBe(1);

    $extension = $this->entityManager->find(Extension::class, $extension->getId());
    $extension->setStatus(Extension::STATUS_DEACTIVATED);
    $this->entityManager->flush();
    expect(fn () => $di['job_queue']->enqueue(new RecordJobResult(2)))->toThrow(InvalidArgumentException::class);
});

test('the mapped queue table matches the schema defined by Messenger', function (): void {
    $transport = new TransportConnection(['table_name' => JobQueue::TABLE], $this->connection);
    $transportSchema = $transport->configureSchema(new Schema(), $this->connection, static fn (): bool => false);
    $mappedSchema = (new SchemaTool($this->entityManager))->getSchemaFromMetadata([
        $this->entityManager->getClassMetadata(JobMessage::class),
    ]);
    $platform = $this->connection->getDatabasePlatform();

    expect($mappedSchema->toSql($platform))->toBe($transportSchema->toSql($platform));
});

test('install and same-version upgrade create the transport table through the core schema lifecycle', function (): void {
    expect($this->connection->createSchemaManager()->tablesExist(['job_message']))->toBeTrue();

    $this->connection->executeStatement('DROP TABLE job_message');
    $previousEntityPaths = (new Finder())->directories()->in(PATH_MODS)->depth('== 1')->name('Entity')->notPath('Cron/Entity');
    $this->connection->insert('setting', [
        'param' => 'schema_metadata_hash',
        'value' => EntityManagerFactory::entityDefinitionsHash(array_values(array_map(
            static fn (SplFileInfo $directory): string => $directory->getPathname(),
            iterator_to_array($previousEntityPaths),
        ))),
        'public' => 0,
        'created_at' => '2026-01-01 00:00:00',
        'updated_at' => '2026-01-01 00:00:00',
    ]);
    $patcher = new Patcher();
    $patcher->setDi($this->di);
    expect($patcher->isSchemaOutOfSync())->toBeTrue()
        ->and($patcher->ensureSchemaInSync())->toBeTrue()
        ->and($this->connection->createSchemaManager()->tablesExist(['job_message']))->toBeTrue()
        ->and($patcher->isSchemaOutOfSync())->toBeFalse();

    $this->di['job_queue']->enqueue(new RecordJobResult(1));
    expect($patcher->syncPortableSchema())->not->toBeNull()
        ->and((int) $this->connection->fetchOne('SELECT COUNT(*) FROM job_message'))->toBe(1);
});

test('enqueued work shares the producer transaction and the CLI handles committed work', function (): void {
    $observer = DriverManager::getConnection($this->databaseParameters);

    try {
        $jobQueue = $this->di['job_queue'];
        $this->connection->beginTransaction();
        $this->connection->insert('job_probe', ['id' => 1]);
        $jobQueue->enqueue(new RecordJobResult(2));

        expect((int) $observer->fetchOne('SELECT COUNT(*) FROM job_probe'))->toBe(0)
            ->and((int) $observer->fetchOne('SELECT COUNT(*) FROM job_message'))->toBe(0);
        $this->connection->rollBack();
        expect((int) $observer->fetchOne('SELECT COUNT(*) FROM job_probe'))->toBe(0)
            ->and((int) $observer->fetchOne('SELECT COUNT(*) FROM job_message'))->toBe(0);

        $this->connection->transactional(function () use ($jobQueue): void {
            $this->connection->insert('job_probe', ['id' => 1]);
            $jobQueue->enqueue(new RecordJobResult(2));
            $jobQueue->enqueue(new RecordJobResult(3));
        });
        expect((int) $observer->fetchOne('SELECT COUNT(*) FROM job_probe'))->toBe(1)
            ->and((int) $observer->fetchOne('SELECT COUNT(*) FROM job_message'))->toBe(2);

        expect(runJobQueueCommand($this->di, ['--limit' => '1'])->getStatusCode())->toBe(Command::SUCCESS)
            ->and((int) $observer->fetchOne('SELECT COUNT(*) FROM job_message'))->toBe(1);
        expect(runJobQueueCommand($this->di)->getStatusCode())->toBe(Command::SUCCESS)
            ->and((int) $observer->fetchOne('SELECT COUNT(*) FROM job_message'))->toBe(0)
            ->and(array_map(intval(...), $observer->fetchFirstColumn('SELECT id FROM job_probe ORDER BY id')))->toBe([1, 2, 3]);
    } finally {
        $observer->close();
    }
});

test('the worker finishes the current job and leaves the next queued when its time limit expires', function (): void {
    $this->di['job_handlers'] = [
        RecordJobResult::class => [
            'handle' => function (RecordJobResult $message): void {
                $this->connection->insert('job_probe', ['id' => $message->id]);
                if ($message->id === 1) {
                    usleep(1_050_000);
                }
            },
        ],
    ];
    $queue = $this->di['job_queue'];
    $queue->enqueue(new RecordJobResult(1));
    $queue->enqueue(new RecordJobResult(2));
    $this->connection->update('job_message', ['available_at' => '2000-01-01 00:00:00'], ['id' => 1]);

    expect(runJobQueueCommand($this->di, ['--time-limit' => '1'])->getStatusCode())->toBe(Command::SUCCESS)
        ->and(array_map(intval(...), $this->connection->fetchFirstColumn('SELECT id FROM job_probe')))->toBe([1])
        ->and((int) $this->connection->fetchOne('SELECT COUNT(*) FROM job_message WHERE delivered_at IS NULL'))->toBe(1);
});

test('the Support sweep closes tickets before escalation and recovers after a failed close', function (): void {
    $db = $this->connection;
    $db->insert('support_helpdesk', ['id' => 1, 'close_after' => 24]);
    foreach ([1, 2, 3] as $id) {
        $db->insert('support_ticket', [
            'id' => $id,
            'support_helpdesk_id' => 1,
            'status' => SupportTicket::STATUS_ONHOLD,
            'updated_at' => $id === 3 ? date('Y-m-d H:i:s') : '2000-01-01 00:00:00',
        ]);
    }
    foreach ([2, 3] as $id) {
        $db->insert('support_ticket_message', ['support_ticket_id' => $id, 'created_at' => '2000-01-01 00:00:00']);
    }
    $db->insert('support_escalation_rule', [
        'name' => 'Reopen awaiting tickets',
        'helpdesks' => '[]',
        'statuses' => '["on_hold"]',
        'priorities' => '[]',
        'minutes' => 60,
        'new_status' => SupportTicket::STATUS_OPEN,
        'new_priority' => '',
        'notify' => '[]',
        'reply' => '',
        'created_at' => '2000-01-01 00:00:00',
        'updated_at' => '2000-01-01 00:00:00',
    ]);
    $db->executeStatement(<<<'SQL'
        CREATE TRIGGER reject_ticket_close
        BEFORE INSERT ON support_ticket_close_event WHEN NEW.ticket_id = 1
        BEGIN SELECT RAISE(ABORT, 'Ticket close interrupted'); END
        SQL);

    $di = $this->di;
    $di['job_handlers'] = $di['job_handlers'] + (new SupportJobs())->getJobHandlers($di['mod_service']);
    $queue = $di['job_queue'];
    $queue->enqueue(new CloseExpiredTickets());
    $queue->enqueue(new RecordJobResult(1));

    expect(runJobQueueCommand($di)->getStatusCode())->toBe(Command::SUCCESS)
        ->and($di['em'])->not->toBe($this->entityManager)
        ->and($db->fetchFirstColumn('SELECT status FROM support_ticket ORDER BY id'))->toBe([SupportTicket::STATUS_ONHOLD, SupportTicket::STATUS_CLOSED, SupportTicket::STATUS_OPEN])
        ->and(array_map(intval(...), $db->fetchFirstColumn('SELECT ticket_id FROM support_ticket_close_event')))->toBe([2])
        ->and(array_map(intval(...), $db->fetchFirstColumn('SELECT ticket_id FROM support_escalation_applied')))->toBe([3])
        ->and((int) $db->fetchOne('SELECT id FROM job_probe'))->toBe(1)
        ->and((int) $db->fetchOne('SELECT COUNT(*) FROM job_message'))->toBe(0);
});

test('the consumer leaves a live claim alone and redelivers it after expiry', function (): void {
    $cron = $this->di['mod_service']('Cron');
    expect($cron->getCronInfo()['worker']['last_run'])->toBeNull();

    $this->di['job_queue']->enqueue(new RecordJobResult(1));
    $this->connection->update('job_message', ['delivered_at' => gmdate('Y-m-d H:i:s')], ['queue_name' => 'jobs']);
    expect($cron->getCronInfo()['worker']['queue'])->toMatchArray(['ready' => 0, 'claimed' => 1, 'delayed' => 0]);
    expect(runJobQueueCommand($this->di)->getStatusCode())->toBe(Command::SUCCESS)
        ->and((int) $this->connection->fetchOne('SELECT COUNT(*) FROM job_probe'))->toBe(0);

    $old = '2000-01-01 00:00:00';
    $this->connection->update('job_message', ['delivered_at' => $old, 'available_at' => $old], ['queue_name' => 'jobs']);
    expect($cron->getCronInfo()['worker']['queue'])->toMatchArray([
        'ready' => 1,
        'oldest_ready_at' => '2000-01-01T00:00:00+00:00',
        'claimed' => 0,
    ]);
    expect(runJobQueueCommand($this->di)->getStatusCode())->toBe(Command::SUCCESS)
        ->and((int) $this->connection->fetchOne('SELECT COUNT(*) FROM job_probe'))->toBe(1)
        ->and((int) $this->connection->fetchOne('SELECT COUNT(*) FROM job_message'))->toBe(0);
    $worker = $cron->getCronInfo()['worker'];
    expect($worker['last_run']['outcome'])->toBe('completed')
        ->and($worker['queue'])->toMatchArray(['ready' => 0, 'claimed' => 0, 'delayed' => 0]);
});

test('the consumer preserves failures and uses Messenger for bounded retries', function (): void {
    $this->di['job_handlers'] = [
        RecordJobResult::class => [
            'handle' => static function (): void {
                throw new RuntimeException('Synthetic handler failure');
            },
        ],
    ];
    $this->di['job_queue']->enqueue(new RecordJobResult(1));
    $cron = $this->di['mod_service']('Cron');

    for ($attempt = 0; $attempt < 3; ++$attempt) {
        expect(runJobQueueCommand($this->di)->getStatusCode())->toBe(Command::FAILURE)
            ->and($this->connection->fetchFirstColumn('SELECT queue_name FROM job_message'))->toBe(['jobs']);
        if ($attempt === 0) {
            $worker = $cron->getCronInfo()['worker'];
            expect($worker['last_run']['outcome'])->toBe('failed')
                ->and($worker['queue'])->toMatchArray(['ready' => 0, 'claimed' => 0, 'delayed' => 1])
                ->and(strtotime($worker['queue']['next_retry_at']))->toBeGreaterThan(time());
        }
        expect(runJobQueueCommand($this->di)->getStatusCode())->toBe(Command::SUCCESS);
        $this->connection->update('job_message', ['available_at' => '2000-01-01 00:00:00'], ['queue_name' => 'jobs']);
    }

    expect(runJobQueueCommand($this->di)->getStatusCode())->toBe(Command::FAILURE)
        ->and($this->connection->fetchFirstColumn('SELECT queue_name FROM job_message'))->toBe(['failed'])
        ->and((int) $this->connection->fetchOne('SELECT COUNT(*) FROM activity_system'))->toBe(0);
    expect($cron->getCronInfo()['worker']['queue'])->toMatchArray(['ready' => 0, 'claimed' => 0, 'delayed' => 0]);
    expect(runJobQueueCommand($this->di)->getStatusCode())->toBe(Command::SUCCESS);
});

test('unsafe handler database state uses the same retry limit and stops the batch', function (string $state): void {
    $this->di['job_handlers'] = [
        RecordJobResult::class => [
            'handle' => function () use ($state): void {
                if ($state === 'closed') {
                    $this->entityManager->wrapInTransaction(function (): void {
                        $this->connection->insert('job_probe', ['id' => 1]);
                        $this->connection->insert('job_probe', ['id' => 1]);
                    });
                } else {
                    $this->connection->beginTransaction();
                    $this->connection->insert('job_probe', ['id' => 1]);
                    $this->connection->beginTransaction();
                    $this->connection->insert('job_probe', ['id' => 2]);
                }
            },
        ],
    ];
    $this->di['job_queue']->enqueue(new RecordJobResult(1));
    $this->di['job_queue']->enqueue(new RecordJobResult(2));
    $this->connection->update('job_message', ['available_at' => '2000-01-01 00:00:00'], ['id' => 1]);

    for ($attempt = 0; $attempt < 4; ++$attempt) {
        $this->entityManager = EntityManagerFactory::create($this->connection);
        $this->di['em'] = $this->entityManager;
        $result = runJobQueueCommand($this->di);
        expect($result->getStatusCode())->toBe(Command::FAILURE)
            ->and($this->entityManager->isOpen())->toBeFalse()
            ->and($this->connection->isTransactionActive())->toBeFalse()
            ->and((int) $this->connection->fetchOne('SELECT COUNT(*) FROM job_probe'))->toBe(0)
            ->and((int) $this->connection->fetchOne('SELECT COUNT(*) FROM job_message WHERE id = 2 AND delivered_at IS NULL'))->toBe(1);

        $this->connection->executeStatement("UPDATE job_message SET available_at = '2000-01-01 00:00:00' WHERE queue_name = 'jobs' AND id <> 2");
    }

    expect($this->connection->fetchFirstColumn('SELECT queue_name FROM job_message ORDER BY id'))->toBe(['jobs', 'failed']);
})->with(['closed', 'transaction']);

test('unreadable messages are retained in the failed queue and the batch continues', function (): void {
    $queue = $this->di['job_queue'];
    $queue->enqueue(new RecordJobResult(1));
    $queue->enqueue(new RecordJobResult(2));
    $body = $this->connection->fetchOne('SELECT body FROM job_message WHERE id = 1');
    $headers = ['type' => 'RenamedJob'];
    $this->connection->update('job_message', ['headers' => json_encode($headers, JSON_THROW_ON_ERROR)], ['id' => 1]);

    expect(runJobQueueCommand($this->di)->getStatusCode())->toBe(Command::FAILURE)
        ->and(array_map(intval(...), $this->connection->fetchFirstColumn('SELECT id FROM job_probe')))->toBe([2]);

    $retained = $this->connection->fetchAssociative('SELECT body, headers, queue_name FROM job_message');
    $payload = json_decode($retained['body'], true, flags: JSON_THROW_ON_ERROR);
    expect($retained['queue_name'])->toBe('failed')
        ->and(json_decode($retained['headers'], true, flags: JSON_THROW_ON_ERROR)['type'])->toBe(UnreadableJob::class)
        ->and(base64_decode($payload['bodyBase64'], true))->toBe($body)
        ->and($payload['headers'])->toBe($headers);
});

test('the CLI surfaces transport failure and does not create schema at runtime', function (): void {
    $this->connection->executeStatement('DROP TABLE job_message');

    $result = runJobQueueCommand($this->di);
    expect($result->getStatusCode())->toBe(Command::FAILURE)
        ->and($result->getDisplay())->toContain('Background job worker failed')
        ->and($this->connection->createSchemaManager()->tablesExist(['job_message']))->toBeFalse();
    $worker = $this->di['mod_service']('Cron')->getCronInfo()['worker'];
    expect($worker['last_run']['outcome'])->toBe('failed')->and($worker['queue'])->toBeNull();
});

test('the CLI leaves the queue untouched while update finalization is pending', function (): void {
    $this->di['job_queue']->enqueue(new RecordJobResult(1));
    $this->di['update_finalization']->shouldReceive('isRequired')->once()->andReturn(true);
    $this->di['update_finalization']->shouldNotReceive('healSchemaDrift');

    $result = runJobQueueCommand($this->di);
    expect($result->getStatusCode())->toBe(Command::FAILURE)
        ->and($result->getDisplay())->toContain('update finalization')
        ->and((int) $this->connection->fetchOne('SELECT COUNT(*) FROM job_message'))->toBe(1)
        ->and((int) $this->connection->fetchOne('SELECT COUNT(*) FROM job_probe'))->toBe(0);
    expect($this->di['mod_service']('Cron')->getCronInfo()['worker']['last_run']['outcome'])->toBe('paused');
});
