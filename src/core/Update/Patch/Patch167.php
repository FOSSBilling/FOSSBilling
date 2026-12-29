<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 */

namespace FOSSBilling\Core\Update\Patch;

use FOSSBilling\Core\Update\Patcher;

class Patch167 implements PatchInterface
{
    public function apply(Patcher $patcher): void
    {
        // Promo redemptions snapshot whether the promotion granted free
        // setup at checkout. The portable schema sync covers non-MySQL
        // drivers; the guard makes reruns a no-op.
        if (!$patcher->tableHasColumn('promo_redemption', 'free_setup')) {
            $patcher->executeSql('ALTER TABLE `promo_redemption` ADD COLUMN `free_setup` TINYINT(1) DEFAULT NULL');
        }
    }
}
