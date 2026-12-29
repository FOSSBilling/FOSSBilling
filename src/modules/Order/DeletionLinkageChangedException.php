<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 */

namespace Box\Mod\Order;

/**
 * Internal signal that the deleted order's invoice linkage changed while
 * its deletion claim was being recorded, so the claim retries against the
 * current invoice instead of validating eligibility under the wrong locks.
 */
class DeletionLinkageChangedException extends \RuntimeException
{
}
