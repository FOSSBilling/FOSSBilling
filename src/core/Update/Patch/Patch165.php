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
        if (!$patcher->tableHasColumn('invoice', 'issue_notification_not_before')) {
            $patcher->executeSql('ALTER TABLE `invoice` ADD COLUMN `issue_notification_not_before` DATETIME NULL');
        }

        $patcher->initializePendingInvoiceNotificationExpiry();
    }
}
