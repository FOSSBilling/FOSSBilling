<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 */

namespace FOSSBilling\Core\Update\Patch;

use FOSSBilling\Core\Update\Patcher;

class Patch165 implements PatchInterface
{
    public function apply(Patcher $patcher): void
    {
        // Promo redemptions snapshot the required products in effect at
        // checkout. The portable schema sync covers non-MySQL drivers; the
        // guard makes reruns a no-op.
        if (!$patcher->tableHasColumn('promo_redemption', 'required_product_ids')) {
            $patcher->executeSql('ALTER TABLE `promo_redemption` ADD COLUMN `required_product_ids` JSON DEFAULT NULL');
        }
    }
}
