<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license   http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */
interface Server_ProvisioningCheckpointInterface
{
    /**
     * @param Closure(string, string): void $checkpoint persist the next step and verified account identity before another write
     */
    public function provisionWithCheckpoint(Server_Account $account, ?string $step, ?string $identity, Closure $checkpoint): void;
}
