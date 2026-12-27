<?php

declare(strict_types=1);

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 */

namespace Box\Mod\Invoice\Event;

use FOSSBilling\Core\Events\Event;

/** Dispatched after an invoice has been issued and credit payment attempted. */
final class AfterAdminInvoiceIssueEvent extends Event
{
    public function __construct(
        public readonly int $invoiceId,
        public readonly bool $retryOnFailure = false,
        public readonly bool $emailOnly = false,
        public readonly bool $suppressCreatedEmail = false,
        public readonly bool $ignoreNotBefore = false,
        public readonly bool $recovered = false,
    ) {
    }
}
