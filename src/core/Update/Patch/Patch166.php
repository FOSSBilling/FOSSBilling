<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 */

namespace FOSSBilling\Core\Update\Patch;

use FOSSBilling\Core\Update\Patcher;

class Patch166 implements PatchInterface
{
    public function apply(Patcher $patcher): void
    {
        // Promo redemptions snapshot the required products and free-setup
        // benefit in effect at checkout. The portable schema sync covers
        // non-MySQL drivers; the guards make reruns a no-op.
        if (!$patcher->tableHasColumn('promo_redemption', 'required_product_ids')) {
            $patcher->executeSql('ALTER TABLE `promo_redemption` ADD COLUMN `required_product_ids` JSON DEFAULT NULL');
        }
        if (!$patcher->tableHasColumn('promo_redemption', 'free_setup')) {
            $patcher->executeSql('ALTER TABLE `promo_redemption` ADD COLUMN `free_setup` TINYINT(1) DEFAULT NULL');
        }
    }
}
