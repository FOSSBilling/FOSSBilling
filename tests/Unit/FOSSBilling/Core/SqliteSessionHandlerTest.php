<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

use Doctrine\DBAL\DriverManager;
use FOSSBilling\Core\Doctrine\NamedLock;
use FOSSBilling\Core\Security\SqliteSessionHandler;

test('SQLite serializes access to a database session without opening a transaction', function (): void {
    $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $connection->executeStatement('CREATE TABLE sessions (sess_id TEXT PRIMARY KEY, sess_data BLOB, sess_lifetime INTEGER, sess_time INTEGER)');
    $pdo = $connection->getNativeConnection();
    $handler = new SqliteSessionHandler($connection, $pdo, ['ttl' => 60]);
    $id = bin2hex(random_bytes(16));
    $lock = 'session:' . substr(hash('sha256', $id), 0, 2);

    $handler->open('', 'test');

    try {
        expect($handler->read($id))->toBe('')
            ->and($pdo->inTransaction())->toBeFalse()
            ->and(NamedLock::acquire($connection, $lock, 0))->toBeFalse();

        $connection->transactional(fn () => $handler->write($id, 'test value'));
    } finally {
        $handler->close();
    }

    expect(NamedLock::acquire($connection, $lock, 0))->toBeTrue();
    NamedLock::release($connection, $lock);

    $handler->open('', 'test');

    try {
        expect($handler->read($id))->toBe('test value');
    } finally {
        $handler->close();
    }
});
