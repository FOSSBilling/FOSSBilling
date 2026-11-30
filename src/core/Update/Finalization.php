<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace FOSSBilling\Core\Update;

use FOSSBilling\Core\Container\InjectionAwareInterface;
use FOSSBilling\Core\Exception\BaseException;
use FOSSBilling\Core\Exception\InformationException;
use FOSSBilling\Core\System\Config;
use FOSSBilling\Core\System\Environment;
use FOSSBilling\Core\System\Version;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

/**
 * Coordinates the post-update finalization flow.
 *
 * The state file under PATH_DATA, update-finalization.json, records both
 * pending finalization work and the last version that completed finalization.
 * If the file is missing or contains a completed version that does not match the
 * currently installed files, the current code creates a pending state. This is
 * how updates from old versions and manual file uploads are forced to go through
 * finalization even though they could not create pending state before files changed.
 */
class Finalization implements InjectionAwareInterface
{
    public const string STATE_FILENAME = 'update-finalization.json';
    private const string FINALIZATION_LOCK_FILENAME = 'update-finalization.lock';

    private const string STATUS_PENDING = 'pending';
    private const string STATUS_FINALIZED = 'finalized';
    private const string STATUS_COMPLETE = 'complete';

    private const array ALLOWED_ADMIN_PATHS = [
        'staff/login',
        'system/update/finalize',
    ];
    private const array ALLOWED_ADMIN_API_CALLS = [
        'system_update_finalization_status',
        'system_finalize_update',
        'system_complete_update_finalization',
        'profile_logout',
    ];

    private ?\Pimple\Container $di = null;
    private Filesystem $filesystem;
    private readonly string $statePath;
    /** @var resource|null */
    private mixed $runtimeLock = null;

    public function __construct()
    {
        $this->filesystem = new Filesystem();
        $this->statePath = Path::join(PATH_DATA, self::STATE_FILENAME);
    }

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
        if (isset($di['filesystem'])) {
            $this->filesystem = $di['filesystem'];
        }
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function isRequired(bool $ensure = true): bool
    {
        if ($ensure && !Environment::isTesting()) {
            $this->ensureCurrentVersionFinalization();
        }

        return $this->stateRequiresFinalization($this->readState());
    }

    public function getStatus(bool $ensure = true): array
    {
        if ($ensure && !Environment::isTesting()) {
            $this->ensureCurrentVersionFinalization();
        }

        $state = $this->readState();

        return [
            'required' => $this->stateRequiresFinalization($state),
            'status' => $state['status'] ?? 'not_required',
            'current_version' => Version::VERSION,
            'state' => $state,
            'pending_patches' => $this->getAvailablePatchCount(),
            'schema_drift' => $this->getSchemaDriftStatus(),
            'json_migration' => $this->getJsonMigrationStatus(),
        ];
    }

    public function ensureCurrentVersionFinalization(): ?array
    {
        $state = $this->readState();
        if ($this->isCompleteForCurrentVersion($state) && !$this->createPatcher()->isJsonMigrationPending()) {
            return null;
        }

        // Pending/finalized states contain the original maintenance-mode state,
        // so keep them intact until the admin completes finalization.
        if ($this->stateRequiresFinalization($state)) {
            return $state;
        }

        $fromVersion = is_string($state['version'] ?? null) ? $state['version'] : null;

        return $this->createPendingState(
            $fromVersion,
            Version::VERSION,
            [
                'source' => $fromVersion !== null ? 'version-state-mismatch' : 'missing-finalization-state',
                'branch' => Config::getProperty('update_branch', 'release'),
            ]
        );
    }

    /**
     * Apply an outstanding update before the session service is constructed.
     *
     * The Symfony session handler reads the current table shape while it is
     * being initialized. This must therefore happen before the first request
     * resolves the session, including after a manually extracted update or an
     * interrupted automatic update.
     */
    public function finalizePendingUpdate(): void
    {
        if ($this->isCompleteForCurrentVersion($this->readState()) && !$this->createPatcher()->isJsonMigrationPending()) {
            $this->healSchemaDrift();

            return;
        }

        $pending = $this->withFinalizationLock(function (): bool {
            $state = $this->ensureCurrentVersionFinalization();
            if (($state['status'] ?? null) === self::STATUS_PENDING) {
                $this->finalizeUpdateLocked($state);

                return true;
            }

            // A previous finalize may have run against stale code (e.g. opcache
            // still serving the pre-update UpdatePatcher, whose patch list ends
            // at the old level) and stamped the state finalized without applying
            // anything. That state has no other path back to pending, so heal it
            // here instead of leaving the install wedged in maintenance mode.
            if (($state['status'] ?? null) === self::STATUS_FINALIZED && $this->getAvailablePatchCount() > 0) {
                $this->finalizeUpdateLocked($state);

                return true;
            }

            return false;
        });

        if ($pending) {
            return;
        }

        $this->healSchemaDrift();
    }

    /**
     * Brings the live schema up to date when entity metadata drifted without a
     * version change (e.g. a code-only deploy adding an entity column).
     *
     * Safe to call from any entry point, including CLI/cron: the drift check
     * runs outside the finalization lock, the sync runs inside it, and both
     * halves never throw - an unreadable database simply reports "in sync".
     *
     * @see https://github.com/FOSSBilling/FOSSBilling/issues/4392
     */
    public function healSchemaDrift(): void
    {
        // No version change (e.g. a code-only deploy with new entity columns), so no
        // finalization runs - check for schema drift outside the lock, sync inside it.
        $patcher = $this->createPatcher();

        // Extension type values and seeded module versions can drift without a
        // version change (e.g. a code-only deploy), which neither the pending
        // finalization nor the schema drift check below would notice. Both
        // no-op on a probe SELECT when there is nothing stale, and never throw.
        $patcher->migrateExtensionTypeValues();
        $patcher->syncSeededModuleVersions();

        // The invoice item order_id backfill likewise converges without a version
        // change: one bounded page per request from the stored scan position, a
        // no-op once a pass reaches the end and records completion. Never throws.
        if ($patcher->isSchemaOutOfSync()) {
            $this->withFinalizationLock(static fn (): bool => $patcher->ensureSchemaInSync());
        }

        // Runs after the drift sync above so the column exists when the backfill
        // checks for it; otherwise the first request after a deploy is a no-op.
        $patcher->backfillInvoiceItemOrderIds(1);
    }

    public function createPendingState(?string $fromVersion, string $targetVersion, array $context = []): array
    {
        $existing = $this->readState();
        if ($this->stateRequiresFinalization($existing)) {
            return $existing;
        }

        $state = [
            'status' => self::STATUS_PENDING,
            'from_version' => $fromVersion,
            'target_version' => $targetVersion,
            'branch' => $context['branch'] ?? Config::getProperty('update_branch', 'release'),
            'update_type' => $context['update_type'] ?? $this->detectUpdateType($fromVersion, $targetVersion),
            'source' => $context['source'] ?? 'update',
            'created_at' => date(DATE_ATOM),
            'finalized_at' => null,
            'completed_at' => null,
            'maintenance_mode' => self::normalizeMaintenanceMode(Config::getProperty('maintenance_mode', [])),
        ];

        // Write the pending state before enabling maintenance mode so a failed
        // config write still leaves recoverable evidence that finalization is pending.
        $this->writeState($state);
        $this->enableMaintenanceMode();

        return $state;
    }

    /**
     * Runs config/database patches with the currently loaded codebase.
     *
     * This is intentionally separate from completeFinalization(): after patches
     * run, the admin still has a review step before maintenance mode is restored.
     */
    public function finalizeUpdate(): array
    {
        return $this->withFinalizationLock(function (): array {
            $state = $this->ensureCurrentVersionFinalization() ?? $this->createPendingState(Version::VERSION, Version::VERSION, ['source' => 'manual']);

            return $this->finalizeUpdateLocked($state);
        });
    }

    private function finalizeUpdateLocked(?array $state): array
    {
        try {
            $this->clearCache();

            $patcher = $this->createPatcher();
            $patcher->applyConfigPatches(force: true);
            $patcher->applyCorePatches(force: true);
            if ($patcher->schemaSyncFailed()) {
                throw new BaseException('The database schema update could not finish. Maintenance mode remains enabled. Check the update log and retry finalization.');
            }

            if ($this->shouldRemoveInstallDirectory()) {
                $this->filesystem->remove(Path::join(PATH_ROOT, 'install'));
            }
            $this->clearCache();
        } catch (IOException $e) {
            $this->logUpdateError($e->getMessage());

            throw new BaseException('Unable to clear cache and/or remove install folder while finalizing the update. Further details are available in the error log.');
        }

        if ($state !== null) {
            $state['status'] = self::STATUS_FINALIZED;
            $state['finalized_at'] = date(DATE_ATOM);
            $this->writeState($state);
        }

        return $this->getStatus(false);
    }

    private function withFinalizationLock(\Closure $callback, ?float $timeout = null): mixed
    {
        // Another reader can be waiting for this session while holding a shared runtime lock.
        // Save it before waiting for exclusivity, so that reader can finish and release its lock.
        if (session_status() === PHP_SESSION_ACTIVE && $this->di !== null && isset($this->di['session'])) {
            $this->di['session']->save();
        }
        $this->filesystem->mkdir(PATH_DATA, 0o755);
        $shared = is_resource($this->runtimeLock);
        $handle = $shared ? $this->runtimeLock : fopen(Path::join(PATH_DATA, self::FINALIZATION_LOCK_FILENAME), 'c');
        if ($handle === false) {
            throw new BaseException('Unable to acquire the update finalization lock.');
        }

        $locked = false;
        if ($timeout === null) {
            $locked = flock($handle, LOCK_EX);
        } else {
            $deadline = microtime(true) + $timeout;
            do {
                $locked = flock($handle, LOCK_EX | LOCK_NB);
                if (!$locked) {
                    usleep(10000);
                }
            } while (!$locked && microtime(true) < $deadline);
        }
        if (!$locked) {
            fclose($handle);

            throw new InformationException('Active requests or cron jobs are still finishing. No update files were extracted. Please retry the update shortly.', [], 503);
        }

        try {
            return $callback();
        } finally {
            if ($shared) {
                flock($handle, LOCK_SH);
            } else {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
        }
    }

    public function acquireRuntimeLock(): void
    {
        if (is_resource($this->runtimeLock)) {
            return;
        }
        $this->filesystem->mkdir(PATH_DATA, 0o755);
        $handle = fopen(Path::join(PATH_DATA, self::FINALIZATION_LOCK_FILENAME), 'c');
        if ($handle === false || !flock($handle, LOCK_SH)) {
            throw new BaseException('Unable to acquire the application update lock.');
        }
        $this->runtimeLock = $handle;
    }

    /** Drain HTTP and cron readers before replacing application files. */
    public function withUpdateLock(\Closure $callback, float $timeout = 30): mixed
    {
        if (session_status() === PHP_SESSION_ACTIVE && $this->di !== null && isset($this->di['session'])) {
            $this->di['session']->save();
        }
        $held = is_resource($this->runtimeLock);
        // An updater must not retain a finalization reader while waiting for
        // bootstrap readers, which may themselves be waiting for finalization.
        $this->releaseRuntimeLock();

        try {
            return RuntimeLock::exclusively(PATH_ROOT, function () use ($callback, $timeout, $held): mixed {
                try {
                    return $this->withFinalizationLock($callback, $timeout);
                } finally {
                    // Restore the old request's schema reader before reopening
                    // bootstrap, so new code cannot migrate ahead of its tail work.
                    if ($held) {
                        $this->acquireRuntimeLock();
                    }
                }
            }, $timeout);
        } finally {
            if ($held) {
                $this->acquireRuntimeLock();
            }
        }
    }

    public function releaseRuntimeLock(): void
    {
        if (is_resource($this->runtimeLock)) {
            flock($this->runtimeLock, LOCK_UN);
            fclose($this->runtimeLock);
            $this->runtimeLock = null;
        }
    }

    public function withRuntimeLock(\Closure $callback): mixed
    {
        $held = is_resource($this->runtimeLock);
        $this->acquireRuntimeLock();

        try {
            return $callback();
        } finally {
            if (!$held) {
                $this->releaseRuntimeLock();
            }
        }
    }

    public function withoutRuntimeLock(\Closure $callback): mixed
    {
        $held = is_resource($this->runtimeLock);
        $this->releaseRuntimeLock();

        try {
            return $callback();
        } finally {
            if ($held) {
                $this->acquireRuntimeLock();
            }
        }
    }

    public function completeFinalization(): void
    {
        $this->withFinalizationLock(fn () => $this->completeFinalizationLocked());
    }

    private function completeFinalizationLocked(): void
    {
        $state = $this->readState();
        if ($state === null || $this->isCompleteForCurrentVersion($state)) {
            // Nothing is pending, but writing a complete state makes fresh/manual
            // states explicit and prevents the fallback from recreating pending work.
            $this->writeCompleteState();

            return;
        }

        if (($state['status'] ?? null) !== self::STATUS_FINALIZED) {
            throw new InformationException('Update finalization must be run before it can be completed.');
        }

        $patchStatus = $this->getPatchStatus();
        $pendingPatches = $patchStatus['pending'] ?? null;
        if ($pendingPatches !== null && $pendingPatches > 0) {
            throw new InformationException('There are still :count: pending update patches (database level :current:, code level :latest:). Re-run finalization before completing the update.', [':count:' => $pendingPatches, ':current:' => $patchStatus['current'] ?? 'unknown', ':latest:' => $patchStatus['latest'] ?? 'unknown']);
        }

        $state['completed_at'] = date(DATE_ATOM);
        // Restore the exact maintenance-mode state captured when the pending
        // state was created. If maintenance was already enabled before the update,
        // it stays enabled.
        $this->restoreMaintenanceMode($state);
        $this->writeCompleteState($state);
        $this->clearCache();
    }

    public function finalizeAndComplete(): void
    {
        // CLI patching has no review screen, so it performs both web steps.
        $this->finalizeUpdate();
        $this->completeFinalization();
    }

    public function writeCompleteState(?array $state = null): void
    {
        $timestamp = date(DATE_ATOM);

        $this->writeState([
            'status' => self::STATUS_COMPLETE,
            'version' => Version::VERSION,
            'from_version' => $state['from_version'] ?? null,
            'target_version' => $state['target_version'] ?? Version::VERSION,
            'finalized_at' => $state['finalized_at'] ?? $timestamp,
            'completed_at' => $state['completed_at'] ?? $timestamp,
        ]);
    }

    public function isAdminPathAllowed(string $path): bool
    {
        $path = trim($path, '/');

        return in_array($path, self::ALLOWED_ADMIN_PATHS, true);
    }

    public function isAdminApiCallAllowed(string $class, string $method): bool
    {
        $call = str_starts_with($method, $class . '_') ? $method : "{$class}_{$method}";

        return in_array($call, self::ALLOWED_ADMIN_API_CALLS, true);
    }

    private function readState(): ?array
    {
        if (!$this->filesystem->exists($this->statePath)) {
            return null;
        }

        try {
            $decoded = json_decode($this->filesystem->readFile($this->statePath), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException|IOException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    private function writeState(array $state): void
    {
        $this->filesystem->mkdir(PATH_DATA, 0o755);
        $this->filesystem->dumpFile($this->statePath, self::encodeJson($state));
    }

    private function enableMaintenanceMode(): void
    {
        $config = Config::getConfig();
        $maintenanceMode = self::normalizeMaintenanceMode($config['maintenance_mode'] ?? []);

        $maintenanceMode['enabled'] = true;
        // Keep login and finalization reachable while every other public/client
        // route remains protected by maintenance mode.
        $maintenanceMode['allowed_urls'] = array_values(array_unique(array_merge(
            (array) ($maintenanceMode['allowed_urls'] ?? []),
            $this->getFinalizationAllowedUrls()
        )));

        $config['maintenance_mode'] = $maintenanceMode;
        Config::setConfig($config, false);
    }

    private function restoreMaintenanceMode(array $state): void
    {
        $config = Config::getConfig();

        $config['maintenance_mode'] = self::normalizeMaintenanceMode($state['maintenance_mode'] ?? []);
        Config::setConfig($config, false);
    }

    private function getFinalizationAllowedUrls(): array
    {
        $adminPrefix = defined('ADMIN_PREFIX') ? rtrim(ADMIN_PREFIX, '/') : '/admin';

        return array_map(
            static fn (string $path): string => $adminPrefix . '/' . $path,
            self::ALLOWED_ADMIN_PATHS
        );
    }

    /**
     * Mirrors checkInstaller()'s guard in load.php: skipped for explicit dev/test
     * environments, so those instances keep the installer.
     */
    private function shouldRemoveInstallDirectory(): bool
    {
        return Environment::isProduction();
    }

    private function getAvailablePatchCount(): ?int
    {
        try {
            // Patch counting depends on the database being reachable. During early
            // recovery paths it is better to show an unknown count than to block the page.
            return $this->createPatcher()->availablePatches();
        } catch (\Throwable) {
            return null;
        }
    }

    private function getPatchStatus(): ?array
    {
        try {
            // Same recoverability contract as getAvailablePatchCount(): an
            // unreadable database reports unknown levels rather than blocking.
            return $this->createPatcher()->patchStatus();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Lock-free schema-drift report for {@see self::getStatus()}. Never
     * throws - an unreadable database reports "no drift", the same
     * recoverability contract as getAvailablePatchCount().
     *
     * @return array{out_of_sync: bool, last_sync_failure: array{hash: string, attempted_at: string}|null}
     */
    private function getSchemaDriftStatus(): array
    {
        try {
            $patcher = $this->createPatcher();

            return [
                'out_of_sync' => $patcher->isSchemaOutOfSyncIgnoringCooldown(),
                'last_sync_failure' => $patcher->lastSchemaSyncFailure(),
            ];
        } catch (\Throwable) {
            return [
                'out_of_sync' => false,
                'last_sync_failure' => null,
            ];
        }
    }

    /**
     * Quarantined JSON values nulled during migration. Never throws - an
     * unreadable database reports no quarantined values, the same
     * recoverability contract as getSchemaDriftStatus().
     *
     * @return array{quarantined: list<array{table: string, column: string, id: string, issue: string, quarantined_at: string}>, quarantined_total: int}
     */
    private function getJsonMigrationStatus(): array
    {
        try {
            if (!$this->di instanceof \Pimple\Container || !isset($this->di['em'], $this->di['crypt'])) {
                return ['quarantined' => [], 'quarantined_total' => 0];
            }
            $store = new \FOSSBilling\Core\Doctrine\JsonQuarantineStore($this->di['em']->getConnection(), $this->di['crypt']);

            return ['quarantined' => $store->list(limit: 10), 'quarantined_total' => $store->count()];
        } catch (\Throwable) {
            return ['quarantined' => [], 'quarantined_total' => 0];
        }
    }

    protected function createPatcher(): Patcher
    {
        $patcher = new Patcher();
        if ($this->di instanceof \Pimple\Container) {
            $patcher->setDi($this->di);
        }

        return $patcher;
    }

    private function clearCache(): void
    {
        $this->filesystem->remove(PATH_CACHE);
        $this->filesystem->mkdir(PATH_CACHE, 0o755);
    }

    private function logUpdateError(string $message): void
    {
        try {
            if ($this->di instanceof \Pimple\Container && $this->di->offsetExists('logger')) {
                $this->di['logger']->withChannel('update')->error($message);

                return;
            }
        } catch (\Throwable) {
            // Logging must not prevent recovery when the old session schema
            // makes normal dependency initialization unavailable.
        }

        error_log('FOSSBilling update: ' . $message);
    }

    private function stateRequiresFinalization(?array $state): bool
    {
        return in_array($state['status'] ?? null, [self::STATUS_PENDING, self::STATUS_FINALIZED], true);
    }

    private function isCompleteForCurrentVersion(?array $state): bool
    {
        return ($state['status'] ?? null) === self::STATUS_COMPLETE
            && ($state['version'] ?? null) === Version::VERSION;
    }

    private function detectUpdateType(?string $fromVersion, string $targetVersion): ?int
    {
        if ($fromVersion === null || $fromVersion === '' || Version::isPreviewVersion($fromVersion) || Version::isPreviewVersion($targetVersion)) {
            return null;
        }

        return Version::getUpdateType($targetVersion, $fromVersion);
    }

    private static function encodeJson(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    }

    private static function normalizeMaintenanceMode(mixed $maintenanceMode): array
    {
        return is_array($maintenanceMode) ? $maintenanceMode : [];
    }
}
