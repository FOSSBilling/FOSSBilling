<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 */

namespace Box\Mod\Cart;

use Box\Mod\Cart\Job\ExpireAbandonedCarts;

final class ServiceJobs
{
    /** @return array{string, int, ExpireAbandonedCarts} */
    public static function cleanupSchedule(): array
    {
        return ['cart_cleanup_schedule', 300, new ExpireAbandonedCarts()];
    }

    public function getJobHandlers(\Closure $moduleService): array
    {
        return [
            ExpireAbandonedCarts::class => [
                'handle' => static function () use ($moduleService): void {
                    $moduleService('Cart')->expireAbandonedCarts();
                },
            ],
        ];
    }
}
