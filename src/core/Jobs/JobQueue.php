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

use Doctrine\ORM\EntityManagerInterface;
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

    private JobSerializer $serializer;
    private DoctrineTransport $transport;

    /**
     * @param array<class-string, callable> $handlers
     * @param array<class-string, callable> $failureHandlers run with the failure transport write in the same transaction
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private array $handlers,
        private LoggerInterface $logger,
        private array $failureHandlers = [],
    ) {
        $this->serializer = new JobSerializer();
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

    public function run(int $limit, int $timeLimit): bool
    {
        $this->assertWorkerState();
        $events = new EventDispatcher();
        $events->addSubscriber(new StopWorkerOnMessageLimitListener($limit));
        $events->addSubscriber(new StopWorkerOnTimeLimitListener($timeLimit));
        $events->addListener(WorkerRunningEvent::class, function (WorkerRunningEvent $event): void {
            if ($event->isWorkerIdle() || !$this->entityManager->isOpen()) {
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

            $this->entityManager->getConnection()->transactional(function () use ($event, $sendFailed): void {
                $sendFailed->onMessageFailed($event);
                $envelope = $event->getEnvelope();
                $message = $envelope->getMessage();
                if (isset($this->failureHandlers[$message::class])) {
                    ($this->failureHandlers[$message::class])($message, RedeliveryStamp::getRetryCountFromEnvelope($envelope) + 1);
                    // Retire the original before the failure becomes visible to staff. Messenger's later reject is a no-op.
                    $this->transport->reject($envelope);
                }
            });
        }, -100);

        $hadFailures = false;
        $events->addListener(WorkerMessageHandledEvent::class, $this->entityManager->clear(...));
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

        $handler = $this->handlers[$message::class] ?? throw new NoHandlerForMessageException(sprintf('No job handler is registered for %s.', $message::class));
        $handler($message);
        $this->assertWorkerState();
    }

    private function createTransport(string $queue): DoctrineTransport
    {
        return new DoctrineTransport(new TransportConnection([
            'table_name' => self::TABLE,
            'queue_name' => $queue,
            'auto_setup' => false,
        ], $this->entityManager->getConnection()), $this->serializer);
    }

    private function resetAfterFailure(): void
    {
        $connection = $this->entityManager->getConnection();
        if (!$connection->isTransactionActive()) {
            $this->entityManager->clear();

            return;
        }

        // Roll back the handler's work before Messenger writes the retry using this connection.
        $this->entityManager->close();
        for ($level = $connection->getTransactionNestingLevel(); $level > 0; --$level) {
            $connection->rollBack();
        }
        if ($connection->isTransactionActive()) {
            throw new \LogicException('The job worker could not close the handler transaction.');
        }
    }

    private function assertWorkerState(): void
    {
        if (!$this->entityManager->isOpen() || $this->entityManager->getConnection()->isTransactionActive()) {
            throw new \LogicException('The job worker needs an open EntityManager and a connection outside a transaction.');
        }
    }
}
