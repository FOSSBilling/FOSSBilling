<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 */

namespace Box\Mod\Order\Job;

final readonly class ActivateHostingOrder
{
    /** @param list<int> $addonOrderIds */
    public function __construct(public int $orderId, public array $addonOrderIds = [])
    {
    }
}
