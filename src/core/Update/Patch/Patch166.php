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

class Patch166 implements PatchInterface
{
    public function apply(Patcher $patcher): void
    {
        // Paying from account credit is core functionality now
        // (client/invoice/pay_with_credit), not a payment gateway. Delete any
        // pay_gateway row left behind by installs that had the pseudo-gateway
        // enabled, and remove its obsolete bundle directory if one exists.
        // Both operations are idempotent on rerun.
        $patcher->executeSql('DELETE FROM pay_gateway WHERE gateway = :gateway', ['gateway' => 'ClientBalance']);
        $patcher->executeFileActions([
            Path::join(PATH_EXTENSIONS, 'gateways', 'ClientBalance') => 'unlink',
        ]);
    }
}
