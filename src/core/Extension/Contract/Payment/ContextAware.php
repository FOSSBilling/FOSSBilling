<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace FOSSBilling\Core\Extension\Contract\Payment;

/**
 * Implemented by a gateway that needs to talk back to FOSSBilling.
 *
 * Core calls this once, after construction, before the gateway is used.
 */
interface ContextAware
{
    public function setContext(Context $context): void;
}
