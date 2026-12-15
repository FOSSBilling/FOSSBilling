<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 */

namespace FOSSBilling\Core\Jobs;

use FOSSBilling\Core\Module;

final class JobHandlers
{
    /**
     * Modules opt in through ServiceJobs::getJobHandlers(). Its optional
     * onFailure callback runs in the transaction that moves the job to the failed queue.
     *
     * @param string[]                          $modules
     * @param \Closure(string): Module          $module
     * @param \Closure(string, string=): object $moduleService
     *
     * @return array<class-string, array{handle: callable, onFailure?: callable}>
     */
    public static function discover(array $modules, \Closure $module, \Closure $moduleService): array
    {
        $handlers = [];
        foreach (array_unique($modules) as $name) {
            $owner = $module($name);
            if (!$owner->hasService('Jobs')) {
                continue;
            }

            $provider = $owner->getService('Jobs');
            if (!is_callable([$provider, 'getJobHandlers'])) {
                continue;
            }

            foreach ($provider->getJobHandlers($moduleService) as $message => $handler) {
                if (isset($handlers[$message])) {
                    throw new \LogicException(sprintf('Multiple modules registered a handler for %s.', $message));
                }
                $handlers[$message] = $handler;
            }
        }

        return $handlers;
    }
}
