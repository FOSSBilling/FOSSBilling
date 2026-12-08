<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 */

namespace Box\Mod\Support;

use Box\Mod\Support\Job\CloseExpiredTickets;

final class ServiceJobs
{
    /** @return array{string, int, CloseExpiredTickets} */
    public static function autoCloseSchedule(): array
    {
        return ['support_auto_close_schedule', 300, new CloseExpiredTickets()];
    }

    public function getJobHandlers(\Closure $moduleService): array
    {
        return [
            CloseExpiredTickets::class => [
                'handle' => static function () use ($moduleService): void {
                    $support = $moduleService('Support');
                    // Escalation should see the ticket status after the expiry sweep.
                    $support->closeExpiredTickets();
                    $support->runTicketEscalation();
                },
            ],
        ];
    }
}
