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
    /** @var array<string, resource> */
    private array $locks = [];

    public function __construct(\PDO $pdo, array $options, private readonly string $lockDirectory)
    {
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

        return parent::doWrite($sessionId, $data);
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
        $deadline = hrtime(true) + 10_000_000_000;

        do {
            // Serialize opening and removing lock files. A waiter closes its handle before
            // retrying, so it can never acquire a lock on a file that has been removed.
            $guard = $this->acquireDirectoryLock();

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
            usleep(100_000);
        } while (hrtime(true) < $deadline);

        throw new \RuntimeException('Unable to acquire the SQLite session lock.');
    }

    /** @param resource $handle */
    private function unlock(string $path, $handle): void
    {
        $guard = $this->acquireDirectoryLock();

        try {
            fclose($handle);
            (new Filesystem())->remove($path);
        } finally {
            fclose($guard);
        }
    }

    /** @return resource */
    private function acquireDirectoryLock()
    {
        $guard = fopen(Path::join($this->lockDirectory, '.guard'), 'c');
        if ($guard === false) {
            throw new \RuntimeException('Unable to open the SQLite session lock directory guard.');
        }
        if (!flock($guard, LOCK_EX)) {
            fclose($guard);

            throw new \RuntimeException('Unable to lock the SQLite session lock directory guard.');
        }

        return $guard;
    }

    private function lockPath(#[\SensitiveParameter] string $sessionId): string
    {
        return Path::join($this->lockDirectory, hash('sha256', $sessionId) . '.lock');
    }
}
