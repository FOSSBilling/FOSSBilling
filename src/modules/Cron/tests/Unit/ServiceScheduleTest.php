<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 */

use Box\Mod\Cart\Service as Cart;
use Box\Mod\Cart\ServiceJobs as CartJobs;
use Box\Mod\Client\Service as Client;
use Box\Mod\Client\ServiceJobs as ClientJobs;
use Box\Mod\Cron\ServiceSchedule;
use Box\Mod\Support\Service as Support;
use Box\Mod\Support\ServiceJobs as SupportJobs;
use Doctrine\DBAL\DriverManager;
use FOSSBilling\Core\Doctrine\EntityManagerFactory;
use FOSSBilling\Core\Doctrine\SchemaInstaller;
use FOSSBilling\Core\Jobs\JobQueue;
use Pimple\Container;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

beforeEach(function (): void {
    $this->databasePath = (new Filesystem())->tempnam(sys_get_temp_dir(), 'fossbilling-schedule-');
    $this->openScheduler = function (): array {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->databasePath]);
        $di = new Container(['em' => EntityManagerFactory::create($connection), 'logger' => new NullLogger()]);
        $cart = new Cart();
        $cart->setDi($di);
        $client = new Client();
        $client->setDi($di);
        $support = new Support();
        $support->setDi($di);
        $scheduler = new ServiceSchedule();
        $scheduler->setDi($di);
        $handlers = (new CartJobs())->getJobHandlers(static fn (): Cart => $cart)
            + (new ClientJobs())->getJobHandlers(static fn (): Client => $client)
            + (new SupportJobs())->getJobHandlers(static fn (): Support => $support);
        $queue = new JobQueue(static fn () => $di['em'], $handlers, $di['logger']);

        return [$scheduler, $queue, $connection, $di['em']];
    };
    [$this->scheduler, $this->queue, $this->connection, $em] = ($this->openScheduler)();
    SchemaInstaller::createSchema($em);
    $this->clock = new MockClock('2026-12-01 12:00:00 UTC');
    $this->schedules = [CartJobs::cleanupSchedule(), ClientJobs::cleanupSchedule()];
});

afterEach(function (): void {
    $this->connection->close();
    (new Filesystem())->remove($this->databasePath);
});

test('sweeps coalesce missed, overlapping, and unprocessed ticks', function (): void {
    $schedules = [...$this->schedules, SupportJobs::autoCloseSchedule()];
    for ($tick = 0; $tick < 3; ++$tick) {
        foreach ($schedules as $schedule) {
            $this->scheduler->dispatchDue(...$schedule, dispatch: $this->queue->enqueueSweep(...), clock: $this->clock);
        }
        $this->clock->modify('+5 minutes');
    }
    expect((int) $this->connection->fetchOne('SELECT COUNT(*) FROM job_message'))->toBe(3)
        ->and($this->queue->run(3, 60))->toBeTrue();

    $this->clock->modify('+21 minutes');
    [$other, $otherQueue, $otherConnection] = ($this->openScheduler)();

    try {
        foreach ($schedules as $schedule) {
            $other->dispatchDue(...$schedule, dispatch: function (object $job) use ($schedule, $otherQueue): void {
                $this->scheduler->dispatchDue(...$schedule, dispatch: $this->queue->enqueueSweep(...), clock: $this->clock);
                $otherQueue->enqueueSweep($job);
            }, clock: $this->clock);
            $this->scheduler->dispatchDue(...$schedule, dispatch: $this->queue->enqueueSweep(...), clock: $this->clock);
        }
        $jobs = array_map(static fn (string $header): string => json_decode($header, true, flags: JSON_THROW_ON_ERROR)['type'],
            $otherConnection->fetchFirstColumn('SELECT headers FROM job_message ORDER BY id'));
        expect($jobs)->toBe(array_map(static fn (array $schedule): string => $schedule[2]::class, $schedules));
    } finally {
        $otherConnection->close();
    }

    $this->connection->insert('cart', ['session_id' => 'abandoned', 'created_at' => '2020-01-01 00:00:00']);
    $this->connection->insert('cart', ['session_id' => 'staff:1:2', 'created_at' => '2020-01-01 00:00:00']);
    $this->connection->insert('client_password_reset', ['hash' => 'old-reminder', 'created_at' => date('Y-m-d H:i:s', time() - 16 * 60)]);
    $this->connection->insert('client_password_reset', ['hash' => 'current-reminder', 'created_at' => date('Y-m-d H:i:s', time() - 14 * 60)]);
    expect($this->queue->run(3, 60))->toBeTrue()
        ->and($this->connection->fetchFirstColumn('SELECT session_id FROM cart'))->toBe(['staff:1:2'])
        ->and($this->connection->fetchFirstColumn('SELECT hash FROM client_password_reset'))->toBe(['current-reminder']);
});

test('a failed dispatch rolls back its schedule and can be retried at the same tick', function (): void {
    $schedule = CartJobs::cleanupSchedule();
    expect(fn () => $this->scheduler->dispatchDue(...$schedule, dispatch: function (object $job): void {
        $this->queue->enqueueSweep($job);

        throw new RuntimeException('Dispatch interrupted');
    }, clock: $this->clock))->toThrow(RuntimeException::class, 'Dispatch interrupted');
    expect((int) $this->connection->fetchOne('SELECT COUNT(*) FROM job_message'))->toBe(0);

    $this->scheduler->dispatchDue(...$schedule, dispatch: $this->queue->enqueueSweep(...), clock: $this->clock);
    expect((int) $this->connection->fetchOne('SELECT COUNT(*) FROM job_message'))->toBe(1);
});

test('the worker still runs the other cleanup when the first one fails', function (string $failedTable): void {
    $this->connection->insert('cart', ['session_id' => 'abandoned', 'created_at' => '2020-01-01 00:00:00']);
    $this->connection->insert('client_password_reset', ['hash' => 'old-reminder', 'created_at' => '2020-01-01 00:00:00']);
    $this->connection->executeStatement("CREATE TRIGGER fail_cleanup BEFORE DELETE ON $failedTable BEGIN SELECT RAISE(ABORT, 'Cleanup failed'); END");

    $schedules = $failedTable === 'cart' ? $this->schedules : array_reverse($this->schedules);
    foreach ($schedules as $schedule) {
        $this->scheduler->dispatchDue(...$schedule, dispatch: $this->queue->enqueueSweep(...), clock: $this->clock);
    }

    $otherTable = $failedTable === 'cart' ? 'client_password_reset' : 'cart';
    expect($this->queue->run(2, 60))->toBeFalse()
        ->and((int) $this->connection->fetchOne("SELECT COUNT(*) FROM $failedTable"))->toBe(1)
        ->and((int) $this->connection->fetchOne("SELECT COUNT(*) FROM $otherTable"))->toBe(0)
        ->and((int) $this->connection->fetchOne('SELECT COUNT(*) FROM job_message'))->toBe(1);

    $retry = $this->connection->fetchAssociative('SELECT id, available_at FROM job_message');
    $this->clock->modify('+5 minutes');
    $this->scheduler->dispatchDue(...$schedules[0], dispatch: $this->queue->enqueueSweep(...), clock: $this->clock);
    expect($this->connection->fetchAllAssociative('SELECT id, available_at FROM job_message'))->toBe([$retry]);
})->with(['cart', 'client_password_reset']);
