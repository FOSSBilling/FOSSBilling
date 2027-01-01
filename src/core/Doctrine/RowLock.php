<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace FOSSBilling\Core\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;

/**
 * Portable row-locking for SELECT statements that must serialize concurrent writers against a
 * single row (e.g. "claim this row before acting on it").
 *
 * MySQL, MariaDB, and PostgreSQL support row locks inside transactions. On
 * SQLite, callers that need to serialize the read must first acquire a write
 * lock, since a deferred transaction begins without one.
 */
final class RowLock
{
    /**
     * Returns ' FOR UPDATE' for platforms that support it, or an empty string otherwise. Append
     * this to the end of a SELECT statement: `'SELECT ... WHERE ...' . RowLock::suffix($connection)`.
     */
    public static function suffix(Connection $connection): string
    {
        return $connection->getDatabasePlatform() instanceof SQLitePlatform ? '' : ' FOR UPDATE';
    }

    /**
     * Use after locking the parent row. MySQL/MariaDB need the clause for a
     * current read under REPEATABLE READ. PostgreSQL forbids it on aggregates,
     * and each statement gets a fresh snapshot under READ COMMITTED.
     */
    public static function aggregateSuffix(Connection $connection): string
    {
        return $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform ? ' FOR UPDATE' : '';
    }
}
