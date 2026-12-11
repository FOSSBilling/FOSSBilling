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
        if (!$patcher->tableHasColumn('tld', 'additional_fields')) {
            $patcher->executeSql('ALTER TABLE `tld` ADD COLUMN `additional_fields` JSON DEFAULT NULL');
        }
    }
}
