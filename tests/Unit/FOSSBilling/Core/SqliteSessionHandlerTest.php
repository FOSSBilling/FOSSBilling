<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

use Box\Mod\System\Entity\Session;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Tools\SchemaTool;
use FOSSBilling\Core\Doctrine\EntityManagerFactory;
use FOSSBilling\Core\Security\SqliteSessionHandler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    $this->directory = sys_get_temp_dir() . '/fb-session-' . bin2hex(random_bytes(6));
});

afterEach(function (): void {
    (new Filesystem())->remove($this->directory);
});

test('SQLite session access allows business transactions on the same connection', function (): void {
    $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $connection->executeStatement('CREATE TABLE sessions (sess_id TEXT PRIMARY KEY, sess_data BLOB, sess_lifetime INTEGER, sess_time INTEGER)');
    $pdo = $connection->getNativeConnection();
    $handler = new SqliteSessionHandler($pdo, ['ttl' => 60], $this->directory);
    $id = bin2hex(random_bytes(16));
    $lock = $this->directory . '/' . hash('sha256', $id) . '.lock';
    $filesystem = new Filesystem();

    $handler->open('', 'test');

    try {
        expect($handler->read($id))->toBe('')
            ->and($pdo->inTransaction())->toBeFalse()
            ->and($filesystem->exists($lock))->toBeTrue();

        $connection->transactional(fn () => $handler->write($id, 'test value'));
    } finally {
        $handler->close();
    }

    expect($filesystem->exists($lock))->toBeFalse();

    $handler->open('', 'test');

    try {
        expect($handler->read($id))->toBe('test value');
    } finally {
        $handler->close();
    }
});

test('SQLite session writes preserve the fingerprint and creation time', function (): void {
    $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $em = EntityManagerFactory::create($connection);
    (new SchemaTool($em))->createSchema([$em->getClassMetadata(Session::class)]);
    $handler = new SqliteSessionHandler($connection->getNativeConnection(), [
        'db_table' => 'session',
        'db_id_col' => 'id',
        'db_data_col' => 'content',
        'db_lifetime_col' => 'lifetime',
        'db_time_col' => 'modified_at',
        'ttl' => 60,
    ], $this->directory);
    $id = 'existing-session';
    $created = 1_700_000_000;
    $fingerprint = ['agent' => 'test'];
    $connection->insert('session', [
        'id' => $id, 'content' => 'old value', 'lifetime' => time() + 300,
        'modified_at' => $created, 'created_at' => $created, 'fingerprint' => $fingerprint,
    ], ['fingerprint' => Types::JSON]);

    $handler->open('', 'test');

    try {
        expect($handler->read($id))->toBe('old value');
        expect($handler->write($id, "new\0value"))->toBeTrue();
    } finally {
        $handler->close();
    }

    $row = $connection->fetchAssociative('SELECT content, created_at, fingerprint, modified_at, lifetime FROM session WHERE id = ?', [$id]);
    expect($row['content'])->toBe("new\0value")
        ->and($row['created_at'])->toBe($created)
        ->and(json_decode($row['fingerprint'], true, flags: JSON_THROW_ON_ERROR))->toBe($fingerprint)
        ->and($row['modified_at'])->toBeGreaterThan($created)
        ->and($row['lifetime'] - $row['modified_at'])->toBe(60);
});

test('SQLite serializes the same session while unrelated sessions can proceed', function (): void {
    $filesystem = new Filesystem();
    $filesystem->mkdir($this->directory);
    $database = $this->directory . '/sessions.sqlite';
    $lockDirectory = $this->directory . '/locks';
    $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $database]);
    $connection->executeStatement('CREATE TABLE sessions (sess_id TEXT PRIMARY KEY, sess_data BLOB, sess_lifetime INTEGER, sess_time INTEGER)');
    $handler = new SqliteSessionHandler($connection->getNativeConnection(), ['ttl' => 60], $lockDirectory);
    $firstId = 'held-session';
    $secondId = 'held-session-443';
    // These IDs used to collide when only the first byte of the hash was used.
    expect(substr(hash('sha256', $secondId), 0, 2))->toBe(substr(hash('sha256', $firstId), 0, 2));
    $handler->open('', 'test');
    $handler->write($firstId, 'old value');
    $handler->write($secondId, 'different session data');
    $handler->close();

    $script = <<<'PHP'
        require $argv[1];
        $handler = new FOSSBilling\Core\Security\SqliteSessionHandler(new PDO('sqlite:' . $argv[2]), ['ttl' => 60], $argv[3]);
        $handler->open('', 'test');
        echo "ready\n";
        $data = $handler->read($argv[4]);
        $handler->close();
        echo $data;
        PHP;
    $command = [PHP_BINARY, '-r', $script, PATH_VENDOR . '/autoload.php', $database, $lockDirectory];
    $sameSession = new Process([...$command, $firstId], timeout: 5);
    $differentSession = new Process([...$command, $secondId], timeout: 5);

    $handler->open('', 'test');

    try {
        expect($handler->read($firstId))->toBe('old value');
        $sameSession->start();
        $sameSession->waitUntil(fn (string $type, string $output): bool => $type === Process::OUT && str_contains($output, 'ready'));
        $differentSession->mustRun();
        expect($differentSession->getOutput())->toBe("ready\ndifferent session data")
            ->and($sameSession->isRunning())->toBeTrue();
        $handler->write($firstId, 'new value');
        $handler->close();

        $sameSession->wait();
        expect($sameSession->isSuccessful())->toBeTrue()
            ->and($sameSession->getOutput())->toBe("ready\nnew value");
    } finally {
        $sameSession->stop();
        $handler->close();
        $connection->close();
    }
});

test('native session startup releases the rejected SQLite session lock', function (): void {
    $script = <<<'PHP'
        require $argv[1];

        $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE sessions (sess_id TEXT PRIMARY KEY, sess_data BLOB, sess_lifetime INTEGER, sess_time INTEGER)');
        $handler = new FOSSBilling\Core\Security\SqliteSessionHandler($connection->getNativeConnection(), ['ttl' => 60], $argv[2]);
        session_set_save_handler($handler, true);

        $expiredId = 'expired-session';
        $connection->insert('sessions', ['sess_id' => $expiredId, 'sess_data' => 'sample|i:1;', 'sess_lifetime' => 1, 'sess_time' => 1]);
        session_id($expiredId);
        session_start();
        $replacementId = session_id();
        $lock = $argv[2] . '/' . hash('sha256', $expiredId) . '.lock';
        $released = !(new Symfony\Component\Filesystem\Filesystem())->exists($lock);
        $_SESSION['sample'] = 2;
        session_write_close();

        $saved = $connection->fetchOne('SELECT sess_data FROM sessions WHERE sess_id = ?', [$replacementId]);
        echo json_encode([$replacementId !== $expiredId, $released, $saved], JSON_THROW_ON_ERROR);
        PHP;
    $process = new Process([
        PHP_BINARY, '-d', 'session.use_cookies=0', '-d', 'session.use_strict_mode=1', '-d', 'session.serialize_handler=php',
        '-r', $script, PATH_VENDOR . '/autoload.php', $this->directory,
    ]);

    $process->mustRun();
    expect(json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toBe([true, true, 'sample|i:2;']);
});
