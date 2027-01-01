<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace FOSSBilling\Core\Security;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;

final class SqliteSessionHandler extends PdoSessionHandler
{
    private const int LOCK_TIMEOUT_NS = 10_000_000_000;
    private const int LOCK_RETRY_MICROSECONDS = 100_000;

    /** @var array<string, resource> */
    private array $locks = [];

    private readonly string $writeSql;
    private readonly int|\Closure|null $ttl;

    public function __construct(\PDO $pdo, array $options, private readonly string $lockDirectory)
    {
        $table = $options['db_table'] ?? 'sessions';
        $id = $options['db_id_col'] ?? 'sess_id';
        $data = $options['db_data_col'] ?? 'sess_data';
        $lifetime = $options['db_lifetime_col'] ?? 'sess_lifetime';
        $time = $options['db_time_col'] ?? 'sess_time';
        $this->ttl = $options['ttl'] ?? null;

        // Update the session payload in place so the fingerprint and creation time survive.
        $this->writeSql = "INSERT INTO $table ($id, $data, $lifetime, $time) VALUES (:id, :data, :expiry, :time)
            ON CONFLICT ($id) DO UPDATE SET $data = excluded.$data, $lifetime = excluded.$lifetime, $time = excluded.$time";
        parent::__construct($pdo, ['lock_mode' => self::LOCK_NONE] + $options);
    }

    public function validateId(#[\SensitiveParameter] string $sessionId): bool
    {
        if (parent::validateId($sessionId)) {
            return true;
        }

        // PHP can write the replacement ID before closing the handler.
        $path = $this->lockPath($sessionId);
        if (isset($this->locks[$path])) {
            $handle = $this->locks[$path];
            unset($this->locks[$path]);
            $this->unlock($path, $handle);
        }

        return false;
    }

    protected function doRead(#[\SensitiveParameter] string $sessionId): string
    {
        $this->lock($sessionId);

        return parent::doRead($sessionId);
    }

    protected function doWrite(#[\SensitiveParameter] string $sessionId, string $data): bool
    {
        $this->lock($sessionId);

        $now = time();
        $ttl = $this->ttl instanceof \Closure ? ($this->ttl)() : $this->ttl;
        $statement = $this->getConnection()->prepare($this->writeSql);
        $statement->bindValue(':id', $sessionId, \PDO::PARAM_STR);
        $statement->bindValue(':data', $data, \PDO::PARAM_LOB);
        $statement->bindValue(':expiry', $now + (int) ($ttl ?? ini_get('session.gc_maxlifetime')), \PDO::PARAM_INT);
        $statement->bindValue(':time', $now, \PDO::PARAM_INT);

        return $statement->execute();
    }

    protected function doDestroy(#[\SensitiveParameter] string $sessionId): bool
    {
        $this->lock($sessionId);

        return parent::doDestroy($sessionId);
    }

    public function updateTimestamp(#[\SensitiveParameter] string $sessionId, string $data): bool
    {
        $this->lock($sessionId);

        return parent::updateTimestamp($sessionId, $data);
    }

    public function close(): bool
    {
        try {
            return parent::close();
        } finally {
            $locks = $this->locks;
            $this->locks = [];
            foreach ($locks as $path => $handle) {
                $this->unlock($path, $handle);
            }
        }
    }

    private function lock(#[\SensitiveParameter] string $sessionId): void
    {
        $path = $this->lockPath($sessionId);
        if (isset($this->locks[$path])) {
            return;
        }

        (new Filesystem())->mkdir($this->lockDirectory, 0o700);
        $deadline = hrtime(true) + self::LOCK_TIMEOUT_NS;

        do {
            // Serialize opening and removing lock files. A waiter closes its handle before
            // retrying, so it can never acquire a lock on a file that has been removed.
            $guard = $this->acquireDirectoryLock($deadline);
            if ($guard === null) {
                break;
            }

            try {
                $handle = fopen($path, 'c');
                if ($handle === false) {
                    throw new \RuntimeException('Unable to open the SQLite session lock.');
                }
                if (flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
                    $this->locks[$path] = $handle;

                    return;
                }
                fclose($handle);
                if (!$wouldBlock) {
                    break;
                }
            } finally {
                fclose($guard);
            }
        } while (self::waitToRetry($deadline));

        throw new \RuntimeException('Unable to acquire the SQLite session lock.');
    }

    /** @param resource $handle */
    private function unlock(string $path, $handle): void
    {
        try {
            $guard = $this->acquireDirectoryLock(hrtime(true) + self::LOCK_TIMEOUT_NS);
        } finally {
            fclose($handle);
        }

        if ($guard === null) {
            // Leave the file in place when it cannot be removed safely. The next owner can reuse it.
            return;
        }

        try {
            (new Filesystem())->remove($path);
        } finally {
            fclose($guard);
        }
    }

    /** @return resource|null */
    private function acquireDirectoryLock(int $deadline)
    {
        $guard = fopen(Path::join($this->lockDirectory, '.guard'), 'c');
        if ($guard === false) {
            throw new \RuntimeException('Unable to open the SQLite session lock directory guard.');
        }
        do {
            if (flock($guard, LOCK_EX | LOCK_NB, $wouldBlock)) {
                return $guard;
            }
            if (!$wouldBlock) {
                fclose($guard);

                throw new \RuntimeException('Unable to lock the SQLite session lock directory guard.');
            }
        } while (self::waitToRetry($deadline));

        fclose($guard);

        return null;
    }

    private static function waitToRetry(int $deadline): bool
    {
        $remaining = intdiv($deadline - hrtime(true), 1000);
        if ($remaining <= 0) {
            return false;
        }

        usleep(min(self::LOCK_RETRY_MICROSECONDS, $remaining));

        return hrtime(true) < $deadline;
    }

    private function lockPath(#[\SensitiveParameter] string $sessionId): string
    {
        return Path::join($this->lockDirectory, hash('sha256', $sessionId) . '.lock');
    }
}
