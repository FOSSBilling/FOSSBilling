<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Currency\Exception;

use FOSSBilling\Core\Exception\BaseException;

final class RateNotFoundException extends BaseException
{
    public function __construct(string $currencyCode)
    {
        parent::__construct("Unable to fetch conversion rate for currency: {$currencyCode}.", null, 152);
    }
}
