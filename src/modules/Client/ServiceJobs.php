<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 */

namespace Box\Mod\Client;

use Box\Mod\Client\Job\ExpirePasswordReminders;

final class ServiceJobs
{
    /** @return array{string, int, ExpirePasswordReminders} */
    public static function cleanupSchedule(): array
    {
        return ['password_reminder_cleanup_schedule', 300, new ExpirePasswordReminders()];
    }

    public function getJobHandlers(\Closure $moduleService): array
    {
        return [
            ExpirePasswordReminders::class => [
                'handle' => static function () use ($moduleService): void {
                    $moduleService('Client')->expirePasswordReminders();
                },
            ],
        ];
    }
}
