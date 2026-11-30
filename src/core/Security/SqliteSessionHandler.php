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

use Doctrine\DBAL\Connection;
use FOSSBilling\Core\Doctrine\NamedLock;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;

final class SqliteSessionHandler extends PdoSessionHandler
{
    /** @var array<string, true> */
    private array $locks = [];

    public function __construct(private readonly Connection $connection, \PDO $pdo, array $options)
    {
        parent::__construct($pdo, ['lock_mode' => self::LOCK_NONE] + $options);
    }

    public function validateId(#[\SensitiveParameter] string $sessionId): bool
    {
        if (parent::validateId($sessionId)) {
            return true;
        }

        // PHP can write the replacement ID before closing the handler.
        $name = self::lockName($sessionId);
        if (isset($this->locks[$name])) {
            NamedLock::release($this->connection, $name);
            unset($this->locks[$name]);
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
            foreach (array_keys($this->locks) as $name) {
                NamedLock::release($this->connection, $name);
            }
            $this->locks = [];
        }
    }

    private function lock(#[\SensitiveParameter] string $sessionId): void
    {
        $name = self::lockName($sessionId);
        if (isset($this->locks[$name])) {
            return;
        }

        if (!NamedLock::acquire($this->connection, $name)) {
            throw new \RuntimeException('Unable to acquire the SQLite session lock.');
        }
        $this->locks[$name] = true;
    }

    private static function lockName(#[\SensitiveParameter] string $sessionId): string
    {
        // Named lock files persist. Use 256 shared buckets to bound disk usage even for new IDs.
        return 'session:' . substr(hash('sha256', $sessionId), 0, 2);
    }
}
