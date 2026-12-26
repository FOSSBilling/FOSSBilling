<?php

declare(strict_types=1);

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Affiliate\Event;

use FOSSBilling\Core\Events\Event;

/** Dispatched after a newly registered client is attributed to an affiliate. */
final class AfterAffiliateReferralCreateEvent extends Event
{
    public function __construct(
        public readonly int $referralId,
        public readonly int $affiliateId,
        public readonly int $referredClientId,
    ) {
    }
}
