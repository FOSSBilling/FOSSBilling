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
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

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

test('native session startup releases the rejected SQLite session lock', function (): void {
    $directory = sys_get_temp_dir() . '/fb-session-' . bin2hex(random_bytes(6));
    $script = <<<'PHP'
        require $argv[1];
        define('PATH_DATA', $argv[2]);

        $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE sessions (sess_id TEXT PRIMARY KEY, sess_data BLOB, sess_lifetime INTEGER, sess_time INTEGER)');
        $handler = new FOSSBilling\Core\Security\SqliteSessionHandler($connection, $connection->getNativeConnection(), ['ttl' => 60]);
        session_set_save_handler($handler, true);

        $expiredId = 'expired-session';
        $connection->insert('sessions', ['sess_id' => $expiredId, 'sess_data' => 'sample|i:1;', 'sess_lifetime' => 1, 'sess_time' => 1]);
        session_id($expiredId);
        session_start();
        $replacementId = session_id();
        $lock = 'session:' . substr(hash('sha256', $expiredId), 0, 2);
        $released = FOSSBilling\Core\Doctrine\NamedLock::acquire($connection, $lock, 0);
        if ($released) {
            FOSSBilling\Core\Doctrine\NamedLock::release($connection, $lock);
        }
        $_SESSION['sample'] = 2;
        session_write_close();

        $saved = $connection->fetchOne('SELECT sess_data FROM sessions WHERE sess_id = ?', [$replacementId]);
        echo json_encode([$replacementId !== $expiredId, $released, $saved], JSON_THROW_ON_ERROR);
        PHP;
    $process = new Process([
        PHP_BINARY, '-d', 'session.use_cookies=0', '-d', 'session.use_strict_mode=1', '-d', 'session.serialize_handler=php',
        '-r', $script, PATH_VENDOR . '/autoload.php', $directory,
    ]);

    try {
        $process->mustRun();
        expect(json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toBe([true, true, 'sample|i:2;']);
    } finally {
        (new Filesystem())->remove($directory);
    }
});
