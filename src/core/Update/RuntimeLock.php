<?php

declare(strict_types=1);

namespace FOSSBilling\Core\Update;

/** Bootstrap-safe lock: readers enter before loading application classes. */
final class RuntimeLock
{
    public const string FILENAME = 'data/uploads/.update-runtime.lock';
    public const string ROOT_FILENAME = '.update-runtime.lock';
    public const string LOCATION_MARKER = '.update-lock-location';
    public const string EXTRACTION_MARKER_FILENAME = '.update-extraction-pending';

    /** @var array<string, resource> */
    private static array $readers = [];

    public static function filename(string $root): string
    {
        return file_exists($root . '/' . self::LOCATION_MARKER) ? self::ROOT_FILENAME : self::FILENAME;
    }

    /** @param resource $legacyLock The legacy bootstrap handle, with its shared lock held. */
    public static function promoteLegacyLock(string $root, mixed $legacyLock): void
    {
        $legacyPath = $root . '/' . self::FILENAME;
        $rootPath = $root . '/' . self::ROOT_FILENAME;
        if (!is_writable($root) || !is_file($legacyPath) || is_link($legacyPath) || is_link($rootPath)) {
            return;
        }

        $opened = fstat($legacyLock);
        if ($opened === false || $opened['ino'] === 0) {
            return;
        }

        // Keep the legacy name so older code and the root path lock the same file.
        // Separate mounts or filesystems without hard links continue using it.
        if (!file_exists($rootPath) && (!function_exists('link') || !@link($legacyPath, $rootPath))) {
            return;
        }

        clearstatcache(true, $rootPath);
        $rootLock = self::open($root, self::ROOT_FILENAME, allowReadOnly: true);
        if ($rootLock === false) {
            return;
        }

        $linked = fstat($rootLock);
        fclose($rootLock);
        if ($linked === false || $opened['dev'] !== $linked['dev'] || $opened['ino'] !== $linked['ino']) {
            return;
        }

        $selector = @fopen($root . '/' . self::LOCATION_MARKER, 'x');
        if ($selector !== false) {
            fclose($selector);
        }
    }

    /** @return resource|false */
    private static function open(string $root, string $filename, bool $allowReadOnly = false): mixed
    {
        $path = $root . '/' . $filename;
        if ($filename === self::ROOT_FILENAME && (!is_file($path) || is_link($path))) {
            return false;
        }

        $handle = @fopen($path, $filename === self::FILENAME ? 'c' : 'r+');

        return $handle === false && $allowReadOnly ? @fopen($path, 'r') : $handle;
    }

    /**
     * Claim a fresh or abandoned extraction marker without unlinking another
     * contender's marker between checking its age and acquiring ownership.
     *
     * @return resource|false
     */
    public static function claimMarker(string $path, int $staleSeconds): mixed
    {
        $handle = @fopen($path, 'x');
        $created = $handle !== false;
        if (!$created) {
            $handle = @fopen($path, 'r+');
        }
        if ($handle === false) {
            return false;
        }
        // A bootstrap probe can briefly hold SH on the newly created file.
        // Wait for that probe instead of abandoning our own fresh marker.
        if (!flock($handle, $created ? LOCK_EX : LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return false;
        }
        clearstatcache(true, $path);
        $opened = fstat($handle);
        $current = @stat($path);
        if ($opened === false || $current === false
            || $opened['dev'] !== $current['dev'] || $opened['ino'] !== $current['ino']
            || (!$created && time() - $opened['mtime'] <= $staleSeconds)) {
            fclose($handle);

            return false;
        }

        // Reuse a stale inode under its exclusive lock. Unlink-and-recreate
        // would let two contenders remove each other's newly created marker.
        return $handle;
    }

    /** @param resource|null $bootstrapLock Already-held bootstrap reader, transferred to this class. */
    public static function acquire(string $root, mixed $bootstrapLock = null): void
    {
        if (isset(self::$readers[$root])) {
            return;
        }
        $handle = $bootstrapLock ?? self::open($root, self::filename($root), allowReadOnly: true);
        if ($handle === false || !flock($handle, LOCK_SH)) {
            if (is_resource($handle)) {
                fclose($handle);
            }

            throw new \RuntimeException('Unable to acquire the application update lock.');
        }
        self::$readers[$root] = $handle;
    }

    /** Older coordination releases retain this reader until process shutdown. */
    public static function acquireFinalizationReader(string $dataPath): void
    {
        $key = 'finalization:' . $dataPath;
        if (isset(self::$readers[$key])) {
            return;
        }
        $handle = @fopen($dataPath . '/update-finalization.lock', 'c');
        if ($handle === false || !flock($handle, LOCK_SH)) {
            if (is_resource($handle)) {
                fclose($handle);
            }

            throw new \RuntimeException('Unable to acquire the update finalization reader.');
        }
        self::$readers[$key] = $handle;
    }

    public static function release(string $root): void
    {
        if (isset(self::$readers[$root])) {
            flock(self::$readers[$root], LOCK_UN);
            fclose(self::$readers[$root]);
            unset(self::$readers[$root]);
        }
    }

    public static function exclusively(string $root, \Closure $callback, float $timeout = 30): mixed
    {
        $held = isset(self::$readers[$root]);
        $handle = $held ? self::$readers[$root] : self::open($root, self::filename($root));
        if ($handle === false || stream_get_meta_data($handle)['mode'] === 'r') {
            throw new \RuntimeException('Unable to open the application update lock for writing.');
        }
        // Release our reader before waiting: two updaters must not keep each
        // other alive with shared locks while each waits for exclusivity.
        flock($handle, LOCK_UN);
        $deadline = microtime(true) + $timeout;

        try {
            while (!flock($handle, LOCK_EX | LOCK_NB)) {
                if (microtime(true) >= $deadline) {
                    throw new \RuntimeException('Active requests or cron jobs are still finishing. No update files were extracted. Please retry the update shortly.');
                }
                usleep(10000);
            }

            return $callback();
        } finally {
            if ($held) {
                flock($handle, LOCK_SH);
            } else {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
        }
    }
}
