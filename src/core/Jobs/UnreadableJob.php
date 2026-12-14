<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace FOSSBilling\Core\Jobs;

/** Retains the payload for diagnosis or recovery after a failed decode. */
final readonly class UnreadableJob
{
    public function __construct(
        public string $bodyBase64,
        public mixed $headers,
        public string $reason,
    ) {
    }
}
