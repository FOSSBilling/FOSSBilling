<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Cron;

use Box\Mod\Cart\ServiceJobs as CartJobs;
use Box\Mod\Client\ServiceJobs as ClientJobs;
use Box\Mod\Cron\Event\AfterAdminCronRunEvent;
use Box\Mod\Cron\Event\BeforeAdminCronRunEvent;
use Box\Mod\Support\ServiceJobs as SupportJobs;
use Box\Mod\System\Entity\Setting;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use FOSSBilling\Core\Api\DateTimeFormat;
use FOSSBilling\Core\Jobs\JobQueue;
use FOSSBilling\Core\System\Config;
use FOSSBilling\Core\System\Environment;
use Symfony\Component\Filesystem\Path;

class Service
{
    private const string WORKER_RUN_SETTING = 'job_worker_last_run';

    protected ?\Pimple\Container $di = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function getModulePermissions(): array
    {
        return [
            'view' => [
                'type' => 'bool',
                'display_name' => __trans('View cron information'),
                'description' => __trans('Allows the staff member to view cron job information.'),
            ],
            'manage' => [
                'type' => 'bool',
                'display_name' => __trans('Run cron jobs'),
                'description' => __trans('Allows the staff member to manually execute cron jobs.'),
            ],
            'manage_settings' => [],
        ];
    }

    public function getCronInfo(): array
    {
        $service = $this->di['mod_service']('system');

        return [
            'cron_path' => Path::join(PATH_ROOT, 'cron.php'),
            'last_cron_exec' => DateTimeFormat::format($service->getParamValue('last_cron_exec')),
            'worker' => $this->getWorkerInfo(),
        ];
    }

    public function recordWorkerRun(string $outcome): void
    {
        // The worker may have closed its entity manager while rolling back a failed job.
        $connection = $this->di['em']->getConnection();
        $key = ['param' => self::WORKER_RUN_SETTING];
        $data = ['value' => $outcome, 'updated_at' => gmdate('Y-m-d H:i:s')];
        if ($connection->update('setting', $data, $key) === 0) {
            try {
                $connection->insert('setting', $key + $data + ['created_at' => $data['updated_at']]);
            } catch (UniqueConstraintViolationException) {
                // Another worker inserted the setting first, or the previous row already had these values.
                $connection->update('setting', $data, $key);
            }
        }
    }

    private function getWorkerInfo(): array
    {
        $connection = $this->di['em']->getConnection();
        $lastRun = $connection->fetchAssociative(
            'SELECT value, updated_at FROM setting WHERE param = :param',
            ['param' => self::WORKER_RUN_SETTING],
        );

        try {
            $queue = JobQueue::getStatus($connection);
        } catch (DatabaseException) {
            $queue = null;
        }

        return [
            'last_run' => $lastRun && $lastRun['updated_at'] && in_array($lastRun['value'], ['completed', 'failed', 'paused'], true) ? [
                'at' => (new \DateTimeImmutable($lastRun['updated_at'], new \DateTimeZone('UTC')))->format(DATE_ATOM),
                'outcome' => $lastRun['value'],
            ] : null,
            'queue' => $queue,
        ];
    }

    public function runCrons(bool $queueScheduledTasks = false): bool
    {
        return $this->di['update_finalization']->withRuntimeLock(fn (): bool => $this->runCronsLocked($queueScheduledTasks));
    }

    private function runCronsLocked(bool $queueScheduledTasks): bool
    {
        $hadCronFlag = isset($this->di['is_cron']);
        $previousCronFlag = $hadCronFlag ? $this->di['is_cron'] : null;
        $this->di['is_cron'] = true;

        try {
            if ($this->di['update_finalization']->isRequired()) {
                $this->di['logger']->withChannel('cron')->warning('Skipped cron execution because update finalization is pending.');

                throw new \FOSSBilling\Core\Exception\InformationException('Update finalization is pending. Cron jobs are paused until finalization is completed.', [], 503);
            }

            // Same-version drift never triggers version-gated finalization, and the
            // ambient sync is skipped on CLI - heal here before invoice/order tasks
            // run. Healing failures only log; execution continues as before.
            // @see https://github.com/FOSSBilling/FOSSBilling/issues/4392
            try {
                $this->di['update_finalization']->healSchemaDrift();
            } catch (\Throwable $exception) {
                $this->di['logger']->withChannel('cron')->warning(
                    'Schema drift healing failed before cron execution: {exception_message}',
                    ['exception_message' => $exception->getMessage()]
                );
            }

            $api = $this->di['api_system'];
            $this->di['logger']->withChannel('cron')->info('Started executing cron jobs.');

            // @core tasks
            $this->di['event_dispatcher']->dispatch(new BeforeAdminCronRunEvent());

            $this->_exec($api, 'invoice_batch_pay_with_credits');
            $this->_exec($api, 'invoice_batch_activate_paid');
            $isolatedTasks = [
                'invoice_batch_deliver_issued_notifications',
                'invoice_batch_generate',
                'invoice_batch_send_reminders',
                'invoice_batch_invoke_due_event',
                'invoice_batch_charge_saved_cards',
                'order_batch_send_suspension_warnings',
                'order_batch_process_cancel_requests',
                'order_batch_suspend_expired',
                'order_batch_cancel_suspended',
                'order_batch_cancel_unpaid',
                'order_batch_process_cancel_requests',
                'support_batch_ticket_auto_close',
                ...($queueScheduledTasks ? ['support_ticket_maintenance'] : []),
                'client_batch_expire_password_reminders',
                'cart_batch_expire',
                'email_batch_sendmail',
            ];
            $scheduledTasks = [
                'client_batch_expire_password_reminders' => ClientJobs::cleanupSchedule(),
                'cart_batch_expire' => CartJobs::cleanupSchedule(),
            ];
            // HTTP cron keeps the Support sweep inline so each close can commit independently.
            if ($queueScheduledTasks) {
                $scheduledTasks['support_batch_ticket_auto_close'] = SupportJobs::autoCloseSchedule();
            }
            $dispatch = $queueScheduledTasks
                ? fn (object $job) => $this->di['job_queue']->enqueueSweep($job)
                : fn (object $job) => ($this->di['job_handlers'][$job::class]['handle'])($job);

            $failedTasks = [];
            foreach ($isolatedTasks as $method) {
                try {
                    if (isset($scheduledTasks[$method])) {
                        $this->di['mod_service']('Cron', 'Schedule')->dispatchDue(...$scheduledTasks[$method], dispatch: $dispatch);
                    } elseif ($method === 'support_ticket_maintenance') {
                        $this->di['mod_service']('Support')->runTicketMaintenance(includeEscalation: false);
                    } else {
                        $this->_exec($api, $method);
                    }
                } catch (\Throwable $exception) {
                    $failedTasks[] = $method;
                    $this->di['logger']->withChannel('cron')->error(
                        'Failed to run cron task {task}: {exception_class}: {exception_message} in {file}:{line}',
                        [
                            'task' => $method,
                            'exception_class' => $exception::class,
                            'exception_message' => $exception->getMessage(),
                            'file' => $exception->getFile(),
                            'line' => $exception->getLine(),
                            'exception' => $exception,
                        ]
                    );
                }
            }

            // Update the last time cron was executed
            $this->di['mod_service']('system')->setParamValue('last_cron_exec', date('Y-m-d H:i:s'), true);

            // Purge old sessions from the DB
            $count = $this->clearOldSessions() ?? 0;
            $this->di['logger']->withChannel('cron')->info("Cleared {$count} outdated sessions from the database.");

            $this->di['event_dispatcher']->dispatch(new AfterAdminCronRunEvent());

            // Delivery may close Doctrine's manager after a failed flush. Run it
            // last so that failure cannot prevent unrelated cron tasks.
            try {
                $this->_exec($api, 'support_batch_ticket_retry_close_events');
            } catch (\Throwable $exception) {
                $failedTasks[] = 'support_batch_ticket_retry_close_events';
                $this->di['logger']->withChannel('cron')->error('Failed to retry support close events: {exception}', ['exception' => $exception]);
            }

            if ($failedTasks !== []) {
                $this->di['logger']->withChannel('cron')->warning('Finished executing cron jobs, but the following tasks failed: ' . implode(', ', $failedTasks) . '.');

                return false;
            }

            $this->di['logger']->withChannel('cron')->info('Finished executing cron jobs.');

            return true;
        } finally {
            if ($hadCronFlag) {
                $this->di['is_cron'] = $previousCronFlag;
            } else {
                unset($this->di['is_cron']);
            }
        }
    }

    /**
     * @param string $method
     */
    protected function _exec($api, $method, array $params = []): void
    {
        $this->di['em']->getRepository(Setting::class)->clearRequestCache();
        $api->{$method}($params);

        $this->writeCliProgress("\e[32mSuccessfully ran {$method}(" . json_encode($params) . ").\e[0m\n");
    }

    protected function writeCliProgress(string $message): void
    {
        if (Environment::isCLI() && defined('STDOUT')) {
            // Write directly to STDOUT so progress does not mark PHP's response output as started.
            fwrite(STDOUT, $message);
        }
    }

    /**
     * @return string|null
     */
    public function getLastExecutionTime()
    {
        $service = $this->di['mod_service']('system');

        return $service->getParamValue('last_cron_exec');
    }

    public function isLate(): bool
    {
        $t1 = new \DateTimeImmutable($this->getLastExecutionTime());
        $t2 = new \DateTimeImmutable('-6min');

        return $t1 < $t2;
    }

    private function clearOldSessions(): ?int
    {
        $now = time();
        $maxAge = $now - Config::getProperty('security.session_lifespan', 7200);
        $sql = 'DELETE FROM session WHERE lifetime < :now OR created_at <= :age';

        return $this->di['em']->getConnection()->executeStatement($sql, [
            'now' => $now,
            'age' => $maxAge,
        ]);
    }
}
