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
    /** Whether resuming a checkpoint can replay a request containing the original password. */
    public function requiresSavedProvisioningPassword(): bool;

    /** @param Closure(string, string, ?array=): void $checkpoint Persist the checkpoint before the next write. */
    public function provisionWithCheckpoint(Server_Account $account, ?string $step, ?string $identity, Closure $checkpoint, ?array $context = null): void;
}
