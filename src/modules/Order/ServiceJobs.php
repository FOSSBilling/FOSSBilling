<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 */

namespace Box\Mod\Order;

use Box\Mod\Order\Job\ActivateHostingOrder;

final class ServiceJobs
{
    public function getJobHandlers(\Closure $moduleService): array
    {
        return [
            ActivateHostingOrder::class => [
                'handle' => static function (ActivateHostingOrder $job) use ($moduleService): void {
                    $moduleService('Order')->activateQueuedHostingOrder($job->orderId, $job->addonOrderIds);
                },
                'onFailure' => static function (ActivateHostingOrder $job) use ($moduleService): void {
                    $moduleService('Order')->failQueuedHostingActivation($job->orderId);
                },
            ],
        ];
    }
}
