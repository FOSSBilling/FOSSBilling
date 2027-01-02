<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license   http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace FOSSBilling\Core\Extension\Contract\Server;

interface ProvisioningCheckpointInterface
{
    /** Whether resuming a checkpoint can replay a request containing the original password. */
    public function requiresSavedProvisioningPassword(): bool;

    /**
     * The service reserves the username before calling this method. A null step means the
     * reservation was made in this call. A saved step may follow an unconfirmed panel write.
     * Verify the attempt before adopting or changing any existing account.
     *
     * Context is adapter data. The service owns encrypted_password, which it keeps out of
     * adapter context. To request staff review, save retry_token with a fresh token and
     * retry_action of 'retry' or 'confirm'. Approval removes the token and sets retry_approved.
     * Clear that approval when recording another attempt.
     *
     * @param \Closure(string, string, ?array=): void $checkpoint commits the step, identity and context before the next write
     */
    public function provisionWithCheckpoint(Account $account, ?string $step, ?string $identity, \Closure $checkpoint, ?array $context = null): void;
}
