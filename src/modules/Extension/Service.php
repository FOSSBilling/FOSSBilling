<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Extension;

use Box\Mod\Cron\Event\BeforeAdminCronRunEvent;
use Box\Mod\Extension\Entity\Extension;
use Box\Mod\Extension\Entity\ExtensionMeta;
use Box\Mod\Extension\Event\AfterAdminActivateExtensionEvent;
use Box\Mod\Extension\Event\AfterAdminExtensionConfigSaveEvent;
use Box\Mod\Extension\Event\AfterExtensionActivatedEvent;
use Box\Mod\Extension\Event\AfterExtensionDeactivatedEvent;
use Box\Mod\Extension\Event\BeforeAdminActivateExtensionEvent;
use Box\Mod\Extension\Event\BeforeAdminExtensionConfigSaveEvent;
use Box\Mod\Extension\Repository\ExtensionMetaRepository;
use Box\Mod\Extension\Repository\ExtensionRepository;
use FOSSBilling\Core\Container\InjectionAwareInterface;
use FOSSBilling\Core\Enums\ExtensionType;
use FOSSBilling\Core\Filesystem\ZipExtractor;
use FOSSBilling\Core\System\Config;
use FOSSBilling\Extension\Contract\HasLifecycle;
use FOSSBilling\Extension\ExtensionType as BundleType;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Finder\Finder;
use Symfony\Contracts\Cache\ItemInterface;

class Service implements InjectionAwareInterface
{
    private const int MAX_ARCHIVE_ENTRIES = 10_000;
    private const int MAX_EXTRACTED_BYTES = 256 * 1024 * 1024;

    protected ?\Pimple\Container $di = null;
    protected ExtensionRepository $extensionRepository;
    protected ExtensionMetaRepository $extensionMetaRepository;

    public function __construct(private ?Filesystem $filesystem = null)
    {
    }

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
        if (isset($di['filesystem'])) {
            $this->filesystem ??= $di['filesystem'];
        }
        $this->extensionRepository = $di['em']->getRepository(Extension::class);
        $this->extensionMetaRepository = $di['em']->getRepository(ExtensionMeta::class);
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function getExtensionRepository(): ExtensionRepository
    {
        return $this->extensionRepository;
    }

    public function getExtensionMetaRepository(): ExtensionMetaRepository
    {
        return $this->extensionMetaRepository;
    }

    public function getModulePermissions(): array
    {
        return [
            'view' => [
                'type' => 'bool',
                'display_name' => __trans('View extensions'),
                'description' => __trans('Allows the staff member to view installed and available extensions, languages, and extension details.'),
            ],
            'manage_extensions' => [
                'type' => 'bool',
                'display_name' => __trans('Manage extensions'),
                'description' => __trans('Allows the staff member to install, update, or deactivate extensions.'),
            ],
            'uninstall_extensions' => [
                'type' => 'bool',
                'display_name' => __trans('Uninstall extensions'),
                'description' => __trans('Allow the staff member to uninstall extensions, including their associated database records and files.'),
            ],
        ];
    }

    public function isCoreModule(string $mod): bool
    {
        $core = array_map(strtolower(...), $this->di['mod']('extension')->getCoreModules());

        return in_array(strtolower($mod), $core, true);
    }

    public function isExtensionActive(string $type, string $id): bool
    {
        $type = ExtensionType::normalize($type);
        if ($type === ExtensionType::Module->value && $this->isCoreModule($id)) {
            return true;
        }

        return $this->getExtensionRepository()->existsActiveByTypeAndName($type, $id);
    }

    #[AsEventListener]
    public function refreshExtensionsOnCron(BeforeAdminCronRunEvent $event): void
    {
        try {
            $this->getExtensionsList([]);
        } catch (\Exception $e) {
            $this->di['logger']->error($e->getMessage());
        }
    }

    public function removeNotExistingModules(): int
    {
        $list = $this->getExtensionRepository()->findByType(ExtensionType::Module->value);
        $removedItems = 0;
        foreach ($list as $ext) {
            try {
                $mod = $this->di['mod']($ext->getName());
                $mod->getManifest();
            } catch (\Exception) {
                $this->di['em']->remove($ext);
                ++$removedItems;
            }
        }

        if ($removedItems > 0) {
            $this->di['em']->flush();
        }

        return $removedItems;
    }

    /**
     * @return mixed[]
     */
    public function getExtensionsList($filter): array
    {
        $this->removeNotExistingModules();

        $installedEntities = $this->getExtensionRepository()
            ->getSearchQueryBuilder([...$filter, 'status' => Extension::STATUS_INSTALLED])
            ->getQuery()
            ->getResult();

        $has_settings = $filter['has_settings'] ?? null;
        $only_installed = $filter['installed'] ?? null;
        $installed_and_core = $filter['active'] ?? null;
        $search = isset($filter['search']) ? strtolower($filter['search']) : null;
        $result = [];

        if ($installed_and_core) {
            $core = $this->di['mod']('extension')->getCoreModules();
            foreach ($core as $core_mod) {
                $m = $this->di['mod']($core_mod);
                $manifest = $m->getManifest();
                $manifest['status'] = 'core';
                $manifest['has_settings'] = $m->hasSettingsPage();
                $result[] = $manifest;
            }
        }

        foreach ($installedEntities as $ext) {
            $m = $this->di['mod']($ext->getName());

            try {
                $manifest = $m->getManifest();
            } catch (\Exception $e) {
                $this->di['logger']->error("Error while decoding the manifest file for {$ext->getName()} : {$e->getMessage()}.");

                continue;
            }

            $manifest['version'] = $ext->getVersion();
            $manifest['status'] = $ext->getStatus();
            if ($ext->getType() === ExtensionType::Module->value && $ext->getStatus() === Extension::STATUS_INSTALLED) {
                $manifest['has_settings'] = $m->hasSettingsPage();
            }

            $result[] = $manifest;
        }

        if (!$only_installed && !$installed_and_core) {
            // add inactive modules
            $a = $this->_getAvailable();

            // unset installed modules
            foreach ($installedEntities as $ins) {
                if (in_array($ins->getName(), $a, true)) {
                    $key = array_search($ins->getName(), $a, true);
                    unset($a[$key]);
                }
            }

            foreach ($a as $mod) {
                $m = $this->di['mod']($mod);
                $manifest = $m->getManifest();
                $manifest['status'] = null;
                $manifest['has_settings'] = false;
                $manifest['has_settings_routes'] = false;
                $manifest['settings_routes'] = [];

                $result[] = $manifest;
            }
        }

        if ($has_settings) {
            foreach ($result as $idx => $mod) {
                if (!$mod['has_settings']) {
                    unset($result[$idx]);
                }
            }
            $result = array_values($result);
        }

        if (!empty($search)) {
            foreach ($result as $idx => $mod) {
                if (!str_contains(strtolower((string) $mod['name']), $search)) {
                    unset($result[$idx]);
                }
            }
            $result = array_values($result);
        }

        foreach ($result as $key => $value) {
            $iconUrl = $value['icon_url'] ?? null;
            $result[$key]['icon_url'] = $iconUrl !== null ? SYSTEM_URL . $iconUrl : 'assets/icons/cog.svg';
            if ($iconUrl !== null && isset($value['id'])) {
                // getManifest() only sets icon_url when <Module>/<basename>
                // exists as a real file, so the local asset key is safe to
                // derive unconditionally; the templates ignore missing ones.
                $iconFilename = pathinfo($iconUrl, PATHINFO_BASENAME);
                $result[$key]['icon_path'] = 'mod_' . ucfirst((string) $value['id']) . '_' . $iconFilename;
            }
        }

        return $result;
    }

    /**
     * @return string[]
     */
    private function _getAvailable(): array
    {
        $mods = [];
        $finder = new Finder();
        $finder->directories()->in(PATH_MODS)->depth('== 0')->name('/\A[a-zA-Z0-9]+\z/');

        foreach ($finder as $dir) {
            $m = $dir->getBasename();
            $mod = $this->di['mod']($m);
            if ($mod->isCore()) {
                continue;
            }

            if (!$mod->hasManifest()) {
                $this->di['logger']->error("Module {$m} manifest file is missing or is not readable.");

                continue;
            }

            $mods[] = strtolower($m);
        }

        return $mods;
    }

    /**
     * @return mixed[]
     */
    public function getAdminNavigation($admin, $url = null): array
    {
        $currentPath = is_string($url) ? parse_url($url, PHP_URL_PATH) : null;
        $currentPath = is_string($currentPath) ? rtrim($currentPath, '/') : null;
        $staff_service = $this->di['mod_service']('staff');
        $nav = [];
        $subpages = [];

        $modules = $this->di['mod']('extension')->getCoreModules();
        $installed = $this->getInstalledMods();
        $list = array_unique(array_merge($modules, $installed));
        foreach ($list as $mod) {
            if (!$staff_service->hasPermission($admin, $mod)) {
                continue;
            }
            $m = $this->di['mod']($mod);
            $obj = $m->getAdminController();

            if (!is_null($obj) && method_exists($obj, 'fetchNavigation')) {
                $n = $obj->fetchNavigation();

                if (isset($n['group'])) {
                    $l = $n['group']['location'];
                    unset($n['group']['location']);
                    $n['group']['active'] = false;
                    $n['group']['uri'] = $this->normalizeNavigationUri($n['group']['uri'] ?? null);
                    $nav[$l] = $n['group'];
                }

                if (isset($n['subpages'])) {
                    foreach ($n['subpages'] as $nn) {
                        if (is_array($nn)) {
                            $nn['active'] = false;
                            $subpages[] = $nn;
                        }
                    }
                }
            }
        }
        // groups sorting
        $nav = \FOSSBilling\Core\Utils\Arr::sortByOneKey($nav, 'index');
        foreach ($subpages as $page) {
            if (!isset($page['location'])) {
                $this->di['logger']->error('Invalid module menu item: ' . print_r($page, true));

                continue;
            }

            if (!isset($nav[$page['location']])) {
                $this->di['logger']->error("Submenu item belongs to not existing location: {$page['location']}.");

                continue;
            }

            $l = $page['location'];
            unset($page['location']);
            $page['uri'] = $this->normalizeNavigationUri($page['uri'] ?? null);
            $page['active'] = $currentPath !== null && $page['uri'] !== null
                && rtrim((string) parse_url($page['uri'], PHP_URL_PATH), '/') === $currentPath;
            $nav[$l]['active'] = $nav[$l]['active'] || $page['active'];
            $nav[$l]['subpages'][] = $page;
        }

        // submenu sorting
        foreach ($nav as &$group) {
            $group['subpages'] = \FOSSBilling\Core\Utils\Arr::sortByOneKey($group['subpages'], 'index');
            $group['uri'] = $this->resolveNavigationGroupUri($group);
        }

        return $nav;
    }

    private function resolveNavigationGroupUri(array $group): ?string
    {
        $groupUri = $this->normalizeNavigationUri($group['uri'] ?? null);
        if (!empty($groupUri)) {
            return $groupUri;
        }

        foreach ($group['subpages'] ?? [] as $subpage) {
            $subpageUri = $this->normalizeNavigationUri($subpage['uri'] ?? null);
            if (!empty($subpageUri)) {
                return $subpageUri;
            }
        }

        return null;
    }

    private function normalizeNavigationUri(?string $uri): ?string
    {
        if (is_null($uri)) {
            return null;
        }

        $uri = trim($uri);
        if ($uri === '') {
            return null;
        }

        if (preg_match('/^(?:[a-z][a-z0-9+.-]*:|\/|#|\?)/i', $uri) === 1) {
            return $uri;
        }

        return $this->di['url']->adminLink(ltrim($uri, '/'));
    }

    public function update(Extension $model): Extension
    {
        $this->di['mod_service']('Staff')->checkPermissionsAndThrowException('extension', 'manage_extensions');

        $type = ExtensionType::normalize($model->getType());
        $latest = $this->di['extension_manager']->getLatestExtensionRelease($model->getName());
        if (!isset($latest['artifact_id']) || ($latest['tag'] ?? null) !== $model->getVersion()
            || ($type === ExtensionType::Module->value && $this->isCoreModule($model->getName()))) {
            throw new \FOSSBilling\Core\Exception\InformationException('Visit the extension directory for more information on updating this extension.', null, 252);
        }
        if (!$this->di['extension_manager']->isReleaseCompatible($latest)) {
            throw new \FOSSBilling\Core\Exception\InformationException('This extension is not compatible with your version of FOSSBilling.');
        }
        $destination = $this->getExtensionPath($type, $model->getName(), true);
        [$zipPath, $extractedPath] = $this->extractRelease($latest);

        try {
            $this->assertManagedManifest($latest, $type, $model->getName(), $extractedPath);
            $installedManifest = Path::join($destination, 'manifest.json');
            if (!is_file($installedManifest) || is_link($destination) || is_link($installedManifest)) {
                throw new \FOSSBilling\Core\Exception\InformationException('The installed extension has no regular manifest to update.');
            }
            $installed = filesize($installedManifest) <= 256 * 1024 ? json_decode(file_get_contents($installedManifest), true) : null;
            if (!is_array($installed) || ($installed['version'] ?? null) !== $model->getVersion()
                || ($installed['id'] ?? strtolower($model->getName())) !== strtolower($model->getName()) || ($installed['type'] ?? ExtensionType::Module->value) !== $type) {
                throw new \FOSSBilling\Core\Exception\InformationException('The installed extension version differs from its registration; update it manually.');
            }
            // A same-version correction can replace metadata only. Preserve local
            // configuration and refuse packages with changed or missing code.
            $files = (new Finder())->files()->in($extractedPath)->ignoreDotFiles(false)->ignoreVCS(false);
            foreach ($files as $file) {
                $relative = $file->getRelativePathname();
                if ($relative === 'manifest.json') {
                    continue;
                }
                $target = Path::join($destination, $relative);
                if (!is_file($target) || is_link($target) || hash_file('sha256', $file->getPathname()) !== hash_file('sha256', $target)) {
                    throw new \FOSSBilling\Core\Exception\InformationException('The extension files differ from this package; update it manually before applying manifest corrections.');
                }
            }
            $manifest = file_get_contents(Path::join($extractedPath, 'manifest.json'));
            $this->assertRequiresSatisfied(json_decode($manifest, true, 512, JSON_THROW_ON_ERROR));
            $this->filesystem->dumpFile($installedManifest, $manifest);
        } finally {
            $this->filesystem->remove([$zipPath, $extractedPath]);
        }

        return $model;
    }

    /**
     * Activate an extension.
     *
     * @return array|array{has_settings: bool, id: string, redirect: bool, type: string}
     */
    public function activate(Extension $ext): array
    {
        $this->di['mod_service']('Staff')->checkPermissionsAndThrowException('extension', 'manage_extensions');

        $result = [
            'id' => $ext->getName(),
            'type' => $ext->getType(),
            'redirect' => false,
            'has_settings' => false,
        ];

        $bundleType = BundleType::tryFrom((string) $ext->getType());
        // Map canonical stored types (payment-gateway, etc.) to bundle types (gateway, etc.) for BC.
        if ($bundleType === null) {
            $bundleType = match ($ext->getType()) {
                ExtensionType::PaymentGateway->value => BundleType::Gateway,
                ExtensionType::ServerManager->value => BundleType::Manager,
                ExtensionType::DomainRegistrar->value => BundleType::Registrar,
                default => null,
            };
        }
        switch ($ext->getType()) {
            case ExtensionType::Module->value:
                $mod = $this->di['mod']($ext->getName());
                if (!$mod->hasManifest()) {
                    throw new \FOSSBilling\Core\Exception\InformationException('Cannot activate the :mod module: its manifest file is missing. The extension files may be incomplete, please reinstall the extension.', [':mod' => $ext->getName()], 5897);
                }
                $manifest = $mod->getManifest();
                $this->installModule($ext);
                $ext->setVersion($manifest['version'] !== null ? (string) $manifest['version'] : null);
                $result['redirect'] = $mod->hasAdminController();
                $result['has_settings'] = $mod->hasSettingsPage();
                break;
        }

        if ($bundleType instanceof BundleType) {
            $this->installExtensionDependencies($bundleType, (string) $ext->getName());

            // Only modules recorded a version on activation before this;
            // gateways, registrars and managers never did, which is why an
            // upgrade hook was not even possible for them.
            $manifest = $this->di['extension_locator']->manifest($bundleType, (string) $ext->getName());
            $ext->setVersion($manifest->version);

            $this->dispatchLifecycle($bundleType, (string) $ext->getName(), static fn (HasLifecycle $instance) => $instance->activated());
        } elseif ($ext->getType() === ExtensionType::Module->value) {
            $mod = $this->di['mod']($ext->getName());
            $manifest = $mod->getManifest();
            $this->installModule($ext);
            $ext->setVersion($manifest['version'] !== null ? (string) $manifest['version'] : null);
            $result['redirect'] = $mod->hasAdminController();
            $result['has_settings'] = $mod->hasSettingsPage();
        }

        $ext->setStatus(Extension::STATUS_INSTALLED);
        $this->di['em']->flush();

        if ($this->di->offsetExists('event_dispatcher')) {
            if ($ext->getType() === ExtensionType::Module->value) {
                $this->di['event_dispatcher']->refresh();
            }
            $this->di['event_dispatcher']->dispatch(new AfterExtensionActivatedEvent($ext->getId(), $ext->getType(), $ext->getName()));
        }

        return $result;
    }

    /**
     * Deactivate an extension.
     *
     * @throws \FOSSBilling\Core\Exception\InformationException
     */
    public function deactivate(Extension $ext): bool
    {
        $this->di['mod_service']('Staff')->checkPermissionsAndThrowException('extension', 'manage_extensions');

        $extensionType = ExtensionType::tryFrom((string) $ext->getType());
        if ($extensionType instanceof ExtensionType) {
            $this->dispatchLifecycle($extensionType, (string) $ext->getName(), static fn (HasLifecycle $instance) => $instance->deactivated());
        }

        switch ($ext->getType()) {
            case ExtensionType::Module->value:
                $mod = $ext->getName();
                if ($this->isCoreModule($mod)) {
                    throw new \FOSSBilling\Core\Exception\InformationException('Core modules are an integral part of the FOSSBilling system and cannot be deactivated.');
                }

                $this->assertNoInstalledDependents($mod);

                break;

            default:
                break;
        }

        $this->di['em']->remove($ext);
        $this->di['em']->flush();

        if ($this->di->offsetExists('event_dispatcher')) {
            if ($ext->getType() === ExtensionType::Module->value) {
                $this->di['event_dispatcher']->refresh();
            }
            $this->di['event_dispatcher']->dispatch(new AfterExtensionDeactivatedEvent($ext->getId(), $ext->getType(), $ext->getName()));
        }

        return true;
    }

    /**
     * Uninstall a deactivated extension, remove its files from the disk and call $extension->uninstall() to trigger database cleanup.
     *
     * @param string $type Type of the extension (module, theme, ...)
     * @param string $id   ID of the extension
     *
     * @throws \FOSSBilling\Core\Exception\BaseException
     */
    public function uninstall(string $type, string $id): bool
    {
        $type = ExtensionType::normalize($type);
        $this->di['mod_service']('Staff')->checkPermissionsAndThrowException('extension', 'uninstall_extensions');

        if ($this->isCoreModule($id)) {
            throw new \FOSSBilling\Core\Exception\InformationException('Core modules are an integral part of the FOSSBilling system and cannot be uninstalled.');
        }

        if ($this->isExtensionActive($type, $id)) {
            throw new \FOSSBilling\Core\Exception\InformationException('Cannot uninstall an active module. Please deactivate it first.');
        }

        // Determine the path based on extension type
        $path = $this->getExtensionPath($type, $id);

        // Try calling $module->uninstall() for modules to trigger database cleanup
        if ($type === ExtensionType::Module->value) {
            $mod = $this->di['mod']($id);

            try {
                $mod->uninstall();
            } catch (\Exception $e) {
                throw new \FOSSBilling\Core\Exception\BaseException('An exception was thrown by the :name module: :err', [':name' => $id, ':err' => $e->getMessage()]);
            } finally {
                $this->getExtensionRepository()->clearInstalledNamesCache();
            }
        }

        // Finally remove the extension files from disk if they exist
        if ($this->filesystem->exists($path)) {
            try {
                $this->filesystem->remove($path);
                $this->di['logger']->info('Removed extension files for "{id}" from {path}', ['id' => $id, 'path' => $path]);
            } catch (IOException $e) {
                $this->di['logger']->warning('Failed to remove extension files for "{id}": {exception}', ['id' => $id, 'exception' => $e]);

                throw new \FOSSBilling\Core\Exception\BaseException('Failed to remove extension files. Please check file permissions and try again or manually remove the files from :path', [':path' => $path]);
            }
        } else {
            throw new \FOSSBilling\Core\Exception\BaseException('Could not find the extension files in the supposed path. Please remove them from the disk manually.');
        }

        return true;
    }

    public function downloadAndExtract(string $type, string $id): bool
    {
        $this->di['mod_service']('Staff')->checkPermissionsAndThrowException('extension', 'manage_extensions');

        $latest = $this->di['extension_manager']->getLatestExtensionRelease($id);

        if (!isset($latest['download_url'])) {
            throw new \FOSSBilling\Core\Exception\BaseException('Couldn\'t find a valid download URL for the extension.');
        }

        if (!$this->di['extension_manager']->isReleaseCompatible($latest)) {
            throw new \FOSSBilling\Core\Exception\InformationException('This extension is not compatible with your version of FOSSBilling.');
        }

        [$zipPath, $extractedPath] = $this->extractRelease($latest);
        if (isset($latest['artifact_id'])) {
            try {
                $this->assertManagedManifest($latest, ExtensionType::normalize($type), $id, $extractedPath);
            } catch (\Throwable $e) {
                $this->filesystem->remove([$zipPath, $extractedPath]);

                throw $e;
            }
        }

        // Get the destination path for the extension (includes LC_MESSAGES for translations)
        // Staging is removed below unless the package was moved into place.
        $moved = false;

        try {
            $destination = $this->getExtensionPath($type, $id, true);

            if ($this->filesystem->exists($destination)) {
                throw new \FOSSBilling\Core\Exception\InformationException('Extension :id seems to be already installed.', [':id' => $id], 436);
            }

            try {
                // Restore the installed root's usual permissions after private staging.
                $this->filesystem->chmod($extractedPath, 0o755);
                $this->filesystem->rename($extractedPath, $destination);
                $moved = true;
            } catch (IOException) {
                throw new \FOSSBilling\Core\Exception\BaseException("Failed to move extension to it's final destination. Please check permissions for the destination folder. (:destination)", [':destination' => $destination], 437);
            }
        } finally {
            if (!$moved) {
                $this->filesystem->remove([$zipPath, $extractedPath]);
            }
        }

        if ($this->filesystem->exists($zipPath)) {
            $this->filesystem->remove($zipPath);
        }

        $this->filesystem->remove($extractedPath);

        return true;
    }

    /** Download and stage a verified archive without changing installed files. */
    private function extractRelease(array $latest): array
    {
        if (!is_string($latest['download_url'] ?? null) || filter_var($latest['download_url'], FILTER_VALIDATE_URL) === false
            || !in_array(strtolower((string) parse_url($latest['download_url'], PHP_URL_SCHEME)), ['http', 'https'], true)) {
            throw new \FOSSBilling\Core\Exception\InformationException('The extension download URL is invalid.');
        }
        if ((isset($latest['artifact_id']) && !isset($latest['sha256']))
            || (isset($latest['sha256']) && (!is_string($latest['sha256']) || preg_match('/\A[a-f0-9]{64}\z/', $latest['sha256']) !== 1))) {
            throw new \FOSSBilling\Core\Exception\InformationException('The extension package checksum is missing or invalid.');
        }
        $extractedPath = Path::join(PATH_CACHE, bin2hex(random_bytes(16)));
        $zipPath = Path::join(PATH_CACHE, bin2hex(random_bytes(16)) . '.zip');

        // Create a temporary directory to extract the extension
        $this->filesystem->mkdir($extractedPath, 0o700);

        try {
            $response = $this->di['http_client']->request('GET', $latest['download_url'], ['timeout' => 15, 'max_duration' => 60]);
            if ($response->getStatusCode() !== 200) {
                throw new \FOSSBilling\Core\Exception\BaseException('Failed to download the extension with error :code', [':code' => $response->getStatusCode()]);
            }
            $fileHandler = fopen($zipPath, 'xb');
            if ($fileHandler === false) {
                throw new \FOSSBilling\Core\Exception\BaseException('Failed to create the temporary extension archive.');
            }
            $hash = hash_init('sha256');
            $size = 0;

            try {
                $this->filesystem->chmod($zipPath, 0o600);
                foreach ($this->di['http_client']->stream($response) as $chunk) {
                    $bytes = $chunk->getContent();
                    $size += strlen($bytes);
                    if ($size > 17 * 1024 * 1024 || fwrite($fileHandler, $bytes) !== strlen($bytes)) {
                        throw new \FOSSBilling\Core\Exception\BaseException('Extension download exceeded its size limit or could not be saved.');
                    }
                    hash_update($hash, $bytes);
                }
            } finally {
                fclose($fileHandler);
            }
            if (isset($latest['sha256']) && !hash_equals($latest['sha256'], hash_final($hash))) {
                throw new \FOSSBilling\Core\Exception\InformationException('The extension download failed SHA-256 verification.');
            }
        } catch (\Throwable $e) {
            if (isset($response)) {
                $response->cancel();
            }
            $this->filesystem->remove([$zipPath, $extractedPath]);

            throw $e;
        }

        // Extract the archive
        $extracted = false;

        try {
            // Validate the complete archive before allowing any entry to be written.
            (new ZipExtractor())->extract($zipPath, $extractedPath, static function (string $entryName, int $mode): void {
                $fileType = $mode & 0o170000;
                if (!\FOSSBilling\Core\Update\Updater::isSafeArchiveEntry($entryName)
                    || !in_array($fileType, [0, 0o040000, 0o100000], true)) {
                    throw new \FOSSBilling\Core\Exception\BaseException('The extension archive contains an unsafe file path or file type and cannot be extracted.');
                }
            }, maxEntries: self::MAX_ARCHIVE_ENTRIES, maxBytes: self::MAX_EXTRACTED_BYTES);
            $extracted = true;
        } catch (\RuntimeException $e) {
            $this->di['logger']->error($e->getMessage());

            throw new \FOSSBilling\Core\Exception\BaseException('Failed to extract file, please check file and folder permissions. Further details are available in the error log.');
        } finally {
            if (!$extracted) {
                $this->filesystem->remove([$zipPath, $extractedPath]);
            }
        }

        return [$zipPath, $extractedPath];
    }

    private function assertManagedManifest(array $release, string $type, string $id, string $path): void
    {
        $manifestPath = Path::join($path, 'manifest.json');
        $raw = is_file($manifestPath) && !is_link($manifestPath) ? file_get_contents($manifestPath) : false;
        $manifest = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($manifest) || ($manifest['manifest_version'] ?? null) !== 1
            || ($manifest['id'] ?? null) !== strtolower($id) || ($manifest['type'] ?? null) !== $type
            || ($manifest['version'] ?? null) !== ($release['tag'] ?? null)
            || ($manifest['requires'] ?? null) != ($release['requires'] ?? null)) {
            throw new \FOSSBilling\Core\Exception\InformationException('The package manifest does not match the selected extension release.');
        }
    }

    public function getInstalledMods()
    {
        return $this->getExtensionRepository()->findInstalledNamesByType(ExtensionType::Module->value);
    }

    private function installModule(Extension $ext): bool
    {
        $this->di['mod_service']('Staff')->checkPermissionsAndThrowException('extension', 'manage_extensions');

        $mod = $this->di['mod']($ext->getName());

        if ($mod->isCore()) {
            throw new \FOSSBilling\Core\Exception\InformationException('FOSSBilling core modules cannot be installed or removed');
        }

        $info = $mod->getManifest();
        if (isset($info['minimum_fossbilling_version']) && \FOSSBilling\Core\System\Version::compareVersion($info['minimum_fossbilling_version']) > 0) {
            throw new \FOSSBilling\Core\Exception\InformationException('Module cannot be installed. It requires at least :min version of FOSSBilling. You are using :v', [':min' => $info['minimum_fossbilling_version'], ':v' => \FOSSBilling\Core\System\Version::VERSION]);
        }
        $this->assertRequiresSatisfied($info);

        // Allow install module even if no installer exists
        // as it can be simple module
        // perform install script if available
        try {
            $mod->install();
        } catch (\FOSSBilling\Core\Exception\BaseException $e) {
            if ($e->getCode() != 408) {
                throw $e;
            }
        }

        $ext->setVersion($info['version'] !== null ? (string) $info['version'] : null);
        $this->di['em']->flush();

        return true;
    }

    /**
     * Enforce the v1 manifest `requires` constraints before a module installs.
     * Only a missing `requires` key skips the check; any other non-object
     * value is invalid. The FOSSBilling constraint is always parsed, but the
     * version comparison is skipped on preview builds, where the running
     * version is a placeholder or VCS hash that no constraint can
     * meaningfully evaluate.
     *
     * @param array<string, mixed> $info
     */
    private function assertRequiresSatisfied(array $info): void
    {
        if (!array_key_exists('requires', $info)) {
            return;
        }

        $requires = $info['requires'];
        if (!is_array($requires)) {
            throw new \FOSSBilling\Core\Exception\InformationException('Module cannot be installed. Its manifest declares invalid module requirements.');
        }

        if (isset($requires['fossbilling'])) {
            $constraint = (string) $requires['fossbilling'];
            $this->assertConstraintParses($constraint);

            if (!\FOSSBilling\Core\System\Version::isPreviewVersion()) {
                $this->assertConstraintSatisfied(
                    \FOSSBilling\Core\System\Version::VERSION,
                    $constraint,
                    'Module cannot be installed. It requires FOSSBilling :constraint, you are using :v.',
                    [':constraint' => $constraint, ':v' => \FOSSBilling\Core\System\Version::VERSION]
                );
            }
        }

        if (isset($requires['php'])) {
            $this->assertConstraintSatisfied(
                PHP_VERSION,
                (string) $requires['php'],
                'Module cannot be installed. It requires PHP :constraint, the server runs :v.',
                [':constraint' => (string) $requires['php'], ':v' => PHP_VERSION]
            );
        }

        $dependencies = array_key_exists('modules', $requires) ? $requires['modules'] : [];
        if (!is_array($dependencies)) {
            throw new \FOSSBilling\Core\Exception\InformationException('Module cannot be installed. Its manifest declares invalid module requirements.');
        }

        foreach ($dependencies as $dependency => $constraint) {
            $dependency = (string) $dependency;
            if (!$this->isExtensionActive(ExtensionType::Module->value, $dependency)) {
                throw new \FOSSBilling\Core\Exception\InformationException('Module cannot be installed. It requires the :dependency module (:constraint), which is not installed or activated.', [':dependency' => $dependency, ':constraint' => (string) $constraint]);
            }

            $installedVersion = $this->getInstalledModuleVersion($dependency);
            if (!is_string($installedVersion) || !(new \Composer\Semver\VersionParser())->isValid($installedVersion)) {
                throw new \FOSSBilling\Core\Exception\InformationException('Module cannot be installed. Its requirement :dependency has an invalid installed version (:v).', [':dependency' => $dependency, ':v' => is_string($installedVersion) ? $installedVersion : 'null']);
            }

            $this->assertConstraintSatisfied(
                $installedVersion,
                (string) $constraint,
                'Module cannot be installed. It requires :dependency :constraint, installed version is :v.',
                [':dependency' => $dependency, ':constraint' => (string) $constraint, ':v' => $installedVersion]
            );
        }
    }

    /**
     * @throws \FOSSBilling\Core\Exception\InformationException when the constraint is unmet
     */
    private function assertConstraintSatisfied(string $version, string $constraint, string $message, array $placeholders): void
    {
        $this->assertConstraintParses($constraint);

        if (!\Composer\Semver\Semver::satisfiedBy([$version], $constraint)) {
            throw new \FOSSBilling\Core\Exception\InformationException($message, $placeholders);
        }
    }

    /**
     * @throws \FOSSBilling\Core\Exception\InformationException when the constraint is invalid
     */
    private function assertConstraintParses(string $constraint): void
    {
        try {
            (new \Composer\Semver\VersionParser())->parseConstraints($constraint);
        } catch (\UnexpectedValueException) {
            throw new \FOSSBilling\Core\Exception\InformationException('Module cannot be installed. Its manifest declares an invalid version requirement (:constraint).', [':constraint' => $constraint]);
        }
    }

    /**
     * Block deactivating a module that installed modules still require.
     * Only installed (non-core) modules are consulted: core modules cannot
     * be uninstalled and ship without requirements, while manifests that
     * cannot be read - or do not declare valid requirements - cannot name
     * a dependent and are safely skipped.
     *
     * @throws \FOSSBilling\Core\Exception\InformationException when a dependent is found
     */
    private function assertNoInstalledDependents(string $module): void
    {
        foreach ($this->getInstalledMods() as $installed) {
            if (!is_string($installed) || strtolower($installed) === strtolower($module)) {
                continue;
            }

            try {
                $manifest = $this->di['mod']($installed)->getManifest();
            } catch (\Throwable) {
                continue;
            }

            $requires = is_array($manifest['requires'] ?? null) ? $manifest['requires'] : [];
            $dependencies = is_array($requires['modules'] ?? null) ? array_keys($requires['modules']) : [];
            foreach ($dependencies as $dependency) {
                if (strtolower((string) $dependency) === strtolower($module)) {
                    throw new \FOSSBilling\Core\Exception\InformationException('Cannot deactivate :module: the installed :dependent module requires it. Deactivate :dependent first.', [':module' => $module, ':dependent' => $installed]);
                }
            }
        }
    }

    private function getInstalledModuleVersion(string $module): ?string
    {
        // The on-disk manifest is ground truth for what is actually installed:
        // files replaced without reactivation leave a stale version behind in
        // the extension row, which must not satisfy (or fail) the check. But
        // only a declared version counts: getManifest() fills a default for
        // manifests that omit it, and a missing version must fail the check
        // rather than ride on that default.
        $mod = $this->di['mod']($module);
        if (!$mod->hasDeclaredVersion()) {
            return null;
        }

        $manifest = $mod->getManifest();

        return is_string($manifest['version'] ?? null) ? $manifest['version'] : null;
    }

    public function activateExistingExtension(array $data): array
    {
        if (!isset($data['type'], $data['id']) || $data['type'] === '' || $data['id'] === '') {
            throw new \FOSSBilling\Core\Exception\InformationException('Extension type and ID are required');
        }
        $data['type'] = ExtensionType::normalize((string) $data['type']);

        if ($data['type'] === ExtensionType::Module->value) {
            try {
                $this->di['mod']($data['id'])->getManifest();
            } catch (\Exception) {
                throw new \FOSSBilling\Core\Exception\InformationException('Cannot activate the :mod module: its manifest file is missing or invalid. The extension files may be incomplete, please reinstall the extension.', [':mod' => $data['id']], 5897);
            }

        }

        $ext = $this->getExtensionRepository()->findOneByTypeAndName($data['type'], $data['id']);
        $persistedNewly = false;
        if (!$ext instanceof Extension) {
            $ext = new Extension();
            $ext->setName($data['id']);
            $ext->setType($data['type']);
            $ext->setVersion(null);
            $ext->setStatus(Extension::STATUS_DEACTIVATED);
            $this->di['em']->persist($ext);
            $this->di['em']->flush();
            $persistedNewly = true;
        }
        $ext_id = $ext->getId();
        $this->di['event_dispatcher']->dispatch(new BeforeAdminActivateExtensionEvent((int) $ext_id, $ext->getType(), $ext->getName()));

        try {
            $result = $this->activate($ext);
        } catch (\Exception $e) {
            if ($persistedNewly) {
                $this->di['em']->remove($ext);
                $this->di['em']->flush();
            }

            throw $e;
        }
        $this->di['event_dispatcher']->dispatch(new AfterAdminActivateExtensionEvent((int) $ext_id, $ext->getType(), $ext->getName()));
        $this->di['logger']->info('Activated extension "{data_id}"', ['data_id' => $data['id']]);

        return $result;
    }

    public function getConfig(string $ext): array
    {
        $encrypted = $this->di['cache']->get("encrypted_config_{$ext}", function (ItemInterface $item) use ($ext): ?string {
            $item->expiresAfter(60 * 60);

            return $this->getExtensionMetaRepository()->findOneByExtensionAndScope($ext, 'config')?->getMetaValue();
        });
        $config = [];
        if ($encrypted !== null && $encrypted !== '') {
            $decrypted = $this->di['crypt']->decrypt($encrypted, $this->_getSalt());
            if (!is_string($decrypted) || !is_array($config = json_decode($decrypted, true))) {
                throw new \FOSSBilling\Core\Exception\InformationException('Encrypted extension configuration could not be read.');
            }
        }
        $config['ext'] = $ext;

        return $config;
    }

    public function setConfig(array $data): bool
    {
        // Intentional defense-in-depth: this method stores sensitive configuration,
        // so authorization is enforced here independently of any caller-side checks.
        $this->hasManagePermission($data['ext']);
        $ext = $data['ext'];

        $configurationKeys = array_values(array_filter(
            array_keys($data),
            static fn (int|string $key): bool => is_string($key) && $key !== 'ext',
        ));
        sort($configurationKeys);
        $this->di['event_dispatcher']->dispatch(new BeforeAdminExtensionConfigSaveEvent($ext, $configurationKeys));

        $meta = $this->getExtensionMetaRepository()->findOneByExtensionAndScope($ext, 'config');
        $config = json_encode($data, JSON_THROW_ON_ERROR);
        $encrypted = $this->di['crypt']->encrypt($config, $this->_getSalt());

        if ($meta === null) {
            $meta = new ExtensionMeta();
            $meta->setExtension($ext);
            $meta->setMetaKey('config');
            $meta->setMetaValue($encrypted);
            $this->di['em']->persist($meta);
        } else {
            $meta->setMetaValue($encrypted);
        }
        $this->di['em']->flush();

        $this->di['event_dispatcher']->dispatch(new AfterAdminExtensionConfigSaveEvent($ext, $configurationKeys));
        $this->di['logger']->info("Updated extension {$ext} configuration.");
        $this->di['cache']->delete("encrypted_config_{$ext}");

        return true;
    }

    /**
     * Get the filesystem path for an extension based on its type and ID.
     *
     * @param string $type Extension type
     * @param string $id   Extension ID
     *
     * @return string The filesystem path for the extension
     *
     * @throws \FOSSBilling\Core\Exception\InformationException If the extension type is not supported
     */
    /**
     * Call an extension-level HasLifecycle hook, if the extension implements
     * one — without instantiating it if it doesn't.
     *
     * These are extension-level events (activate()/deactivate() are existing
     * call sites that stood empty for gateways, registrars and managers, per
     * §3.7 of the gateway API design), so the instance is constructed with no
     * settings — there is no configured instance to hand it yet. An extension
     * whose constructor requires arguments is skipped with a log entry rather
     * than guessed at.
     */
    private function dispatchLifecycle(ExtensionType $type, string $id, \Closure $call): void
    {
        try {
            $class = $this->di['extension_locator']->resolveClass($type, $id);
        } catch (InformationException) {
            return;
        }

        $reflection = new \ReflectionClass($class);
        if (!$reflection->implementsInterface(HasLifecycle::class)) {
            return;
        }

        $constructor = $reflection->getConstructor();
        if ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0) {
            $this->di['logger']->warning('The %s extension "%s" implements HasLifecycle but its constructor requires arguments; skipping the lifecycle hook.', $type->value, $id);

            return;
        }

        $call($reflection->newInstance());
    }

    /**
     * Install an extension's own Composer dependencies, if it declares any.
     *
     * Extensions carry their dependencies rather than core carrying them, so an
     * install only downloads a gateway's SDK once that gateway is switched on.
     */
    private function installExtensionDependencies(ExtensionType $type, string $id): void
    {
        $installer = $this->di['extension_dependencies'];
        $directory = $type->pathFor($id);

        if (!$installer->hasDependencies($directory) || $installer->isInstalled($directory)) {
            return;
        }

        $this->di['logger']->info('Installing dependencies for the %s extension "%s"', $type->value, $id);
        $installer->install($directory);

        $this->warnAboutDependencyConflicts($type, $id, $directory);
    }

    /**
     * Log any package this extension shares with another at a different version.
     *
     * A PHP process holds one version of a class, so whichever extension loads
     * first decides which version everybody gets. Nothing here can fix that,
     * but leaving it undiagnosed turns it into a bug report about the wrong
     * extension entirely.
     */
    private function warnAboutDependencyConflicts(ExtensionType $type, string $id, string $directory): void
    {
        $others = [];
        foreach (ExtensionType::cases() as $otherType) {
            foreach ($this->di['extension_locator']->listInstalled($otherType) as $otherId) {
                if ($otherType === $type && $otherId === $id) {
                    continue;
                }

                $others[$otherType->value . '/' . $otherId] = $otherType->pathFor($otherId);
            }
        }

        foreach ($this->di['extension_dependencies']->findConflicts($directory, $others) as $package => $conflict) {
            foreach ($conflict['conflicts'] as $otherLabel => $otherVersion) {
                $this->di['logger']->warning(
                    'The %s extension "%s" requires %s %s, but %s already provides %s. Only one version can be loaded.',
                    $type->value,
                    $id,
                    $package,
                    $conflict['version'],
                    $otherLabel,
                    $otherVersion
                );
            }
        }
    }

    public function getExtensionPath(string $type, string $id, bool $includeMessagesSubdir = false): string
    {
        $type = ExtensionType::normalize($type);
        $this->assertValidExtensionIdentifier($id);

        $basePath = $this->getExtensionBasePath($type);
        // New self-contained bundles (gateway/registrar/manager) live under src/extensions;
        // legacy payment gateways lived under src/library. Both use ucfirst(id) layout.
        $bundleType = BundleType::tryFrom($type);
        if ($bundleType === null) {
            $bundleType = match ($type) {
                ExtensionType::PaymentGateway->value => BundleType::Gateway,
                ExtensionType::ServerManager->value => BundleType::Manager,
                ExtensionType::DomainRegistrar->value => BundleType::Registrar,
                default => null,
            };
        }
        if ($bundleType instanceof BundleType) {
            // getExtensionBasePath already resolved to the bundle directory; join the id.
            // BundleType::pathFor does the same; use basePath for consistency with $includeMessagesSubdir handling.
            $path = Path::join($basePath, ucfirst($id));
        } else {
            $path = match ($type) {
                ExtensionType::Module->value,
                ExtensionType::PaymentGateway->value => Path::join($basePath, ucfirst($id)),
                ExtensionType::Theme->value => Path::join($basePath, $id),
                ExtensionType::Translation->value => $includeMessagesSubdir
                    ? Path::join($basePath, $id, 'LC_MESSAGES')
                    : Path::join($basePath, $id),
                default => throw new \FOSSBilling\Core\Exception\InformationException('Extension type (:type) is not supported for automatic path determination.', [':type' => $type]),
            };
        }

        $this->assertPathWithinBasePath($path, $basePath);

        return $path;
    }

    private function getExtensionBasePath(string $type): string
    {
        $bundleType = BundleType::tryFrom($type);
        if ($bundleType === null) {
            $bundleType = match ($type) {
                ExtensionType::PaymentGateway->value => BundleType::Gateway,
                ExtensionType::ServerManager->value => BundleType::Manager,
                ExtensionType::DomainRegistrar->value => BundleType::Registrar,
                default => null,
            };
        }
        if ($bundleType instanceof BundleType) {
            return $bundleType->directory();
        }

        return match ($type) {
            ExtensionType::Module->value => PATH_MODS,
            ExtensionType::Theme->value => PATH_THEMES,
            ExtensionType::Translation->value => PATH_LANGS,
            ExtensionType::PaymentGateway->value => Path::join(PATH_LIBRARY, 'Payment', 'Adapter'),
            // Legacy server managers/registrars (pre-extensions) also lived under src/library.
            ExtensionType::ServerManager->value => Path::join(PATH_LIBRARY, 'Server', 'Manager'),
            ExtensionType::DomainRegistrar->value => Path::join(PATH_LIBRARY, 'Registrar', 'Adapter'),
            default => throw new \FOSSBilling\Core\Exception\InformationException('Extension type (:type) is not supported for automatic path determination.', [':type' => $type]),
        };
    }

    private function assertValidExtensionIdentifier(string $id): void
    {
        if (preg_match('/\A[A-Za-z0-9_-]+\z/', $id) !== 1) {
            throw new \FOSSBilling\Core\Exception\InformationException('Extension ID contains invalid characters.');
        }
    }

    private function assertPathWithinBasePath(string $path, string $basePath): void
    {
        $canonicalBasePath = Path::canonicalize($basePath);
        $canonicalPath = Path::canonicalize($path);

        if (!Path::isBasePath($canonicalBasePath, $canonicalPath)) {
            throw new \FOSSBilling\Core\Exception\InformationException('Extension path resolved outside the expected extension directory.');
        }
    }

    private function _getSalt(): ?string
    {
        return Config::getProperty('info.salt');
    }

    /**
     * @return mixed[]
     */
    public function getCoreAndActiveModules(): array
    {
        $list = $this->getExtensionRepository()->findInstalledNamesByType(ExtensionType::Module->value);

        $extensionMod = $this->di['mod']('extension');
        $mods = $extensionMod->getCoreModules();

        $modules = array_merge($mods, $list);
        sort($modules);

        return $modules;
    }

    public function getCoreAndActiveModulesAndPermissions(): array
    {
        $enabledModules = $this->getCoreAndActiveModules();
        $modules = [];

        foreach ($enabledModules as $module) {
            if ($module == 'index') {
                continue;
            }

            $permissions = $this->getSpecificModulePermissions($module);
            $modules[$module]['permissions'] = $permissions;
        }

        return $modules;
    }

    public function getSpecificModulePermissions(string $module): array
    {
        $class = 'Box\Mod\\' . ucfirst($module) . '\Service';
        if (class_exists($class) && method_exists($class, 'getModulePermissions')) {
            $moduleService = new $class();
            if (method_exists($moduleService, 'setDi')) {
                $moduleService->setDi($this->di);
            }
            $permissions = $moduleService->getModulePermissions();

            if (isset($permissions['hide_permissions']) && !$permissions['hide_permissions']) {
                unset($permissions['hide_permissions']);
            }

            // Fill in the manage_settings permission as it will always be the same
            if (isset($permissions['manage_settings'])) {
                $permissions['manage_settings'] = [
                    'type' => 'bool',
                    'display_name' => __trans('Manage settings'),
                    'description' => __trans('Allows the staff member to edit settings for this module.'),
                ];
            }

            return $permissions;
        }

        return [];
    }

    // Checks if the current user has permission to edit a module's settings
    public function hasManagePermission(string $module): void
    {
        $staff_service = $this->di['mod_service']('Staff');
        $permission_module = str_starts_with($module, 'mod_') ? substr($module, 4) : $module;

        // Inactive modules can only be managed by staff allowed to manage extensions,
        // for example to write default configuration during module installation
        if (!$this->isExtensionActive(ExtensionType::Module->value, $permission_module)) {
            $staff_service->checkPermissionsAndThrowException('extension', 'manage_extensions');

            return;
        }

        // First check if any access is allowed to the module for this person
        if (!$staff_service->hasPermission(null, $permission_module)) {
            throw new \FOSSBilling\Core\Exception\InformationException('You do not have permission to access the :mod: module', [':mod:' => $permission_module], 403);
        }

        $module_permissions = $this->getSpecificModulePermissions($permission_module);

        // If they have access, let's see if that module has a permission specifically for managing settings and check if they have that permission.
        if (!array_key_exists('manage_settings', $module_permissions) || !$staff_service->hasPermission(null, $permission_module, 'manage_settings')) {
            throw new \FOSSBilling\Core\Exception\InformationException('You do not have permission to perform this action', [], 403);
        }
    }
}
