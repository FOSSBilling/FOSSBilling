<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 */

namespace Box\Mod\Order;

/**
 * Internal signal that the deleted order's invoice linkage changed while
 * its deletion eligibility was checked or its claim was being recorded,
 * so the caller rolls back (releasing the order lock) and retries
 * against the current invoice instead of locking it under the wrong
 * lock order.
 */
class DeletionLinkageChangedException extends \RuntimeException
{
}
