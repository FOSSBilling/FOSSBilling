<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 */

namespace Box\Mod\Cron;

use FOSSBilling\Core\Container\InjectionAwareInterface;
use FOSSBilling\Core\Doctrine\NamedLock;
use Pimple\Container;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Scheduler\Generator\Checkpoint;
use Symfony\Component\Scheduler\Generator\MessageGenerator;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;

final class ServiceSchedule implements InjectionAwareInterface
{
    private Container $di;

    public function setDi(Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): Container
    {
        return $this->di;
    }

    /** @param \Closure(object): void $dispatch */
    public function dispatchDue(string $name, int $interval, object $job, \Closure $dispatch, ClockInterface $clock = new Clock()): void
    {
        $connection = $this->di['em']->getConnection();
        if ($connection->isTransactionActive()) {
            throw new \LogicException('Scheduled work requires a connection outside a transaction.');
        }
        $lock = 'fb:schedule:' . sha1($connection->getDatabase() . ':' . $name);
        if (!NamedLock::acquire($connection, $lock, 0)) {
            return;
        }

        try {
            // Commit the dispatch and cursor together before releasing the lock.
            $connection->transactional(function () use ($connection, $clock, $name, $interval, $job, $dispatch): void {
                $key = ['param' => $name];
                $saved = $connection->fetchOne('SELECT value FROM setting WHERE param = :param', $key);
                $now = $clock->now();
                $checkpoint = new Checkpoint($name);
                $lastRun = $saved === false ? $now->modify("-$interval seconds") : new \DateTimeImmutable('@' . $saved);
                $checkpoint->save($lastRun, 0);
                $schedule = (new Schedule())
                    ->with(RecurringMessage::every($interval, $job, from: '@0'))
                    // A single cleanup covers the records from all the missed runs.
                    ->processOnlyLastMissedRun(true);

                $generator = new MessageGenerator($schedule, $name, $clock, $checkpoint);
                foreach ($generator->getMessages() as $context => $message) {
                    $dispatch($message);
                    $value = ['value' => $context->triggeredAt->format('U')];
                    if ($saved === false) {
                        $connection->insert('setting', $key + $value);
                    } else {
                        $connection->update('setting', $value, $key);
                    }
                }
            });
        } finally {
            NamedLock::release($connection, $lock);
        }
    }
}
