<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace FOSSBilling\Core\Jobs;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use FOSSBilling\Core\Doctrine\SearchQueryHelper;
use Pimple\Container;
use Pimple\Psr11\Container as ServiceLocator;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection as TransportConnection;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageToFailureTransportListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnTimeLimitListener;
use Symfony\Component\Messenger\Exception\NoHandlerForMessageException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Worker;

final readonly class JobQueue
{
    public const string TABLE = 'job_message';

    private const string READY = 'jobs';
    private const string FAILED = 'failed';
    private const int REDELIVER_TIMEOUT = 3600;

    private JobSerializer $serializer;
    private DoctrineTransport $transport;
    private Connection $connection;

    /**
     * @param \Closure(): EntityManagerInterface                                 $getEntityManager
     * @param array<class-string, array{handle: callable, onFailure?: callable}> $handlers
     */
    public function __construct(
        private \Closure $getEntityManager,
        private array $handlers,
        private LoggerInterface $logger,
    ) {
        $this->serializer = new JobSerializer();
        // A handler can replace a closed manager while keeping the transport connection.
        $this->connection = ($this->getEntityManager)()->getConnection();
        $this->transport = $this->createTransport(self::READY);
    }

    /** Use the caller's transaction. Handlers must tolerate redelivery. */
    public function enqueue(object $message): void
    {
        if (!isset($this->handlers[$message::class])) {
            throw new \InvalidArgumentException(sprintf('No job handler is registered for %s.', $message::class));
        }

        $this->transport->send(new Envelope($message));
    }

    /** Coalesce a scheduled sweep by message type while the caller holds its schedule lock. */
    public function enqueueSweep(object $message): void
    {
        // Messenger's JSON headers start with the message type, including on retries.
        $type = SearchQueryHelper::escapeLike('{"type":' . json_encode($message::class, JSON_THROW_ON_ERROR));
        $pending = $this->connection->fetchOne(
            'SELECT 1 FROM ' . self::TABLE . " WHERE queue_name = :queue AND headers LIKE :type ESCAPE '!' LIMIT 1",
            ['queue' => self::READY, 'type' => $type . '%'],
        );
        if ($pending === false) {
            $this->enqueue($message);
        }
    }

    /**
     * Inspect the live transport without loading job payloads or handlers.
     *
     * @return array{ready: int, oldest_ready_at: ?string, claimed: int, delayed: int, next_retry_at: ?string}
     */
    public static function getStatus(Connection $connection): array
    {
        $now = time();
        $rows = $connection->fetchAllAssociativeIndexed(
            <<<'SQL'
                SELECT state, COUNT(*) AS total, MIN(available_at) AS first_available_at
                FROM (
                    SELECT CASE
                        WHEN delivered_at >= :redeliver_before THEN 'claimed'
                        WHEN available_at > :now THEN 'delayed'
                        ELSE 'ready'
                    END AS state, available_at
                    FROM job_message
                    WHERE queue_name = :queue
                ) AS messages
                GROUP BY state
                SQL,
            [
                'queue' => self::READY,
                'now' => gmdate('Y-m-d H:i:s', $now),
                'redeliver_before' => gmdate('Y-m-d H:i:s', $now - self::REDELIVER_TIMEOUT),
            ],
        );
        $utc = new \DateTimeZone('UTC');
        $oldestReady = $rows['ready']['first_available_at'] ?? null;
        $nextRetry = $rows['delayed']['first_available_at'] ?? null;

        return [
            'ready' => (int) ($rows['ready']['total'] ?? 0),
            'oldest_ready_at' => $oldestReady === null ? null : (new \DateTimeImmutable($oldestReady, $utc))->format(DATE_ATOM),
            'claimed' => (int) ($rows['claimed']['total'] ?? 0),
            'delayed' => (int) ($rows['delayed']['total'] ?? 0),
            'next_retry_at' => $nextRetry === null ? null : (new \DateTimeImmutable($nextRetry, $utc))->format(DATE_ATOM),
        ];
    }

    public function run(int $limit, int $timeLimit): bool
    {
        $this->assertWorkerState();
        $events = new EventDispatcher();
        $events->addSubscriber(new StopWorkerOnMessageLimitListener($limit));
        $events->addSubscriber(new StopWorkerOnTimeLimitListener($timeLimit));
        $events->addListener(WorkerRunningEvent::class, function (WorkerRunningEvent $event): void {
            if ($event->isWorkerIdle() || !($this->getEntityManager)()->isOpen()) {
                $event->getWorker()->stop();
            }
        });

        $events->addSubscriber(new SendFailedMessageForRetryListener(
            new ServiceLocator(new Container([self::READY => $this->transport])),
            new ServiceLocator(new Container([self::READY => new MultiplierRetryStrategy(delayMilliseconds: 60_000, multiplier: 2)])),
            $this->logger,
        ));
        $sendFailed = new SendFailedMessageToFailureTransportListener(
            new ServiceLocator(new Container([
                self::READY => $this->createTransport(self::FAILED),
            ])),
            $this->logger,
        );
        $events->addListener(WorkerMessageFailedEvent::class, function (WorkerMessageFailedEvent $event) use ($sendFailed): void {
            if ($event->willRetry()) {
                return;
            }

            $this->connection->transactional(function () use ($event, $sendFailed): void {
                $sendFailed->onMessageFailed($event);
                $envelope = $event->getEnvelope();
                $message = $envelope->getMessage();
                $onFailure = $this->handlers[$message::class]['onFailure'] ?? null;
                if ($onFailure !== null) {
                    $onFailure($message, RedeliveryStamp::getRetryCountFromEnvelope($envelope) + 1);
                    // Retire the original before the failure becomes visible to staff. Messenger's later reject is a no-op.
                    $this->transport->reject($envelope);
                }
            });
        }, -100);

        $hadFailures = false;
        $events->addListener(WorkerMessageHandledEvent::class, function (): void {
            ($this->getEntityManager)()->clear();
        });
        $events->addListener(WorkerMessageFailedEvent::class, function () use (&$hadFailures): void {
            $hadFailures = true;
            $this->resetAfterFailure();
        }, 200);

        $handlers = new HandlersLocator(['*' => [$this->handle(...)]]);
        $bus = new MessageBus([new HandleMessageMiddleware($handlers)]);
        $worker = new Worker([self::READY => $this->transport], $bus, $events);
        $worker->run();

        return !$hadFailures;
    }

    private function handle(object $message): void
    {
        if ($message instanceof UnreadableJob) {
            throw new UnrecoverableMessageHandlingException($message->reason);
        }

        $handler = $this->handlers[$message::class]['handle'] ?? throw new NoHandlerForMessageException(sprintf('No job handler is registered for %s.', $message::class));
        $handler($message);
        $this->assertWorkerState();
    }

    private function createTransport(string $queue): DoctrineTransport
    {
        return new DoctrineTransport(new TransportConnection([
            'table_name' => self::TABLE,
            'queue_name' => $queue,
            'redeliver_timeout' => self::REDELIVER_TIMEOUT,
            'auto_setup' => false,
        ], $this->connection), $this->serializer);
    }

    private function resetAfterFailure(): void
    {
        $entityManager = ($this->getEntityManager)();
        $connection = $this->connection;
        if (!$connection->isTransactionActive()) {
            $entityManager->clear();

            return;
        }

        // Roll back the handler's work before Messenger writes the retry using this connection.
        $entityManager->close();
        for ($level = $connection->getTransactionNestingLevel(); $level > 0; --$level) {
            $connection->rollBack();
        }
        if ($connection->isTransactionActive()) {
            throw new \LogicException('The job worker could not close the handler transaction.');
        }
    }

    private function assertWorkerState(): void
    {
        $entityManager = ($this->getEntityManager)();
        if (!$entityManager->isOpen() || $entityManager->getConnection() !== $this->connection || $this->connection->isTransactionActive()) {
            throw new \LogicException('The job worker needs an open EntityManager and a connection outside a transaction.');
        }
    }
}
