<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 */

namespace Box\Mod\Invoice;

use Box\Mod\Invoice\Job\ActivatePaidHostingOrder;

final class ServiceJobs
{
    public function getJobHandlers(\Closure $moduleService): array
    {
        return [
            ActivatePaidHostingOrder::class => [
                'handle' => static function (ActivatePaidHostingOrder $job) use ($moduleService): void {
                    $moduleService('Invoice', 'InvoiceItem')->activateQueuedHostingOrder($job);
                },
                'onFailure' => static function (ActivatePaidHostingOrder $job, int $attempts) use ($moduleService): void {
                    $moduleService('Invoice', 'InvoiceItem')->failQueuedHostingActivation($job, $attempts);
                },
            ],
        ];
    }
}
