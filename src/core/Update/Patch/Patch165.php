<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace FOSSBilling\Core\Update\Patch;

use FOSSBilling\Core\Update\Patcher;
use Symfony\Component\Filesystem\Path;

class Patch165 implements PatchInterface
{
    public function apply(Patcher $patcher): void
    {
        // The Stripe and PayPalEmail adapters moved to self-contained bundles
        // under src/extensions/gateways. Updates extract archives over the
        // existing installation, so the superseded PSR-0 adapter files need
        // explicit cleanup while user-owned data remains untouched.
        $patcher->executeFileActions([
            Path::join(PATH_LIBRARY, 'Payment', 'Adapter', 'Stripe.php') => 'unlink',
            Path::join(PATH_LIBRARY, 'Payment', 'Adapter', 'PayPalEmail.php') => 'unlink',
        ]);
    }
}
