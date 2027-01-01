<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 */

namespace Box\Mod\Invoice\Job;

final readonly class ActivatePaidHostingOrder
{
    /** @param list<int> $addonItemIds */
    public function __construct(
        public int $invoiceItemId,
        public int $orderId,
        public array $addonItemIds = [],
        public ?int $parentOrderId = null,
    ) {
    }
}
