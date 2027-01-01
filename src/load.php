<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

use FOSSBilling\Core\Http\ExceptionResponseFactory;
use FOSSBilling\Core\Http\RequestFactory;
use FOSSBilling\Core\SentryHelper;
use FOSSBilling\Core\System\Config;
use FOSSBilling\Core\System\Environment;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

function emitResponse(Response $response): never
{
    sendResponse($response);
    exit(PHP_SAPI === 'cli' && !$response->isSuccessful() ? 1 : 0);
}

function sendResponse(Response $response): void
{
    global $request, $di;

    // Queued cookies (session rotation, locale detection) must ride every emission path, including error responses.
    if (isset($di) && $di instanceof Pimple\Container) {
        $di['cookie_queue']->applyToResponse($response);
    }

    $currentRequest = $request instanceof Request ? $request : Request::createFromGlobals();
    $response->prepare($currentRequest)->send();
}

/*
 * Check if the installer is present.
 */
function checkInstaller(): void
{
    global $filesystem;

    // Ignore this check if not in production environment.
    if (!Environment::isProduction()) {
        return;
    }

    // If the config file and install directory both exist, installation has completed.
    if ($filesystem->exists(PATH_CONFIG) && $filesystem->exists(Path::normalize('install'))) {
        // Bootstrap runs before the DI logger and PHP error log are configured.
        error_log('Removing the install directory now that installation is complete.');
        $filesystem->remove('install');
    }
}

/*
 * Check if SSL required, and enforce if so.
 */
function checkSSL(): void
{
    global $request;

    if (Config::getProperty('security.force_https') && !Environment::isCLI()) {
        if (!$request->isSecure()) {
            emitResponse(new RedirectResponse('https://' . $request->getHost() . $request->getRequestUri()));
        }
    }
}

/*
 * Check the web server config.
 */
function checkWebServer(): void
{
    global $filesystem, $request;

    // Check for missing required .htaccess on Apache and Apache-compatible web servers.
    $webServer = SentryHelper::estimateWebServer($request->server->get('SERVER_SOFTWARE', ''));
    if ($webServer === 'Apache' || $webServer === 'Litespeed') {
        if (!$filesystem->exists('.htaccess')) {
            throw new Exception('Missing .htaccess file', 5);
        }
    }
}

/*
 * Builds a raw PDO DSN (and credentials) to probe the configured database, before Doctrine/the
 * DI container is available. Returns null when the driver isn't one we can probe, or required
 * config is missing, so the caller can fall back to "assume tables exist".
 */
function buildDatabaseProbeDsn(string $driver, array $dbConfig): ?array
{
    if ($driver === 'pdo_sqlite') {
        $path = $dbConfig['path'] ?? $dbConfig['name'] ?? '';

        return $path === '' ? null : ['sqlite:' . $path, null, null];
    }

    $host = $dbConfig['host'] ?? '';
    $database = $dbConfig['name'] ?? '';
    if ($host === '' || $database === '') {
        return null;
    }

    return match ($driver) {
        'pdo_mysql' => [
            sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, FOSSBilling\Core\Utils\Normalizer::normalizePort($dbConfig['port'] ?? null, 3306), $database),
            $dbConfig['user'] ?? '',
            $dbConfig['password'] ?? '',
        ],
        'pdo_pgsql' => [
            sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, FOSSBilling\Core\Utils\Normalizer::normalizePort($dbConfig['port'] ?? null, 5432), $database),
            $dbConfig['user'] ?? '',
            $dbConfig['password'] ?? '',
        ],
        default => null,
    };
}

/*
 * Check whether the configured database has existing tables.
 */
function hasDatabaseTables(): bool
{
    $dbConfig = Config::getProperty('db', []);
    $driver = is_array($dbConfig) ? ($dbConfig['driver'] ?? '') : '';
    if (!is_array($dbConfig) || !in_array($driver, ['pdo_mysql', 'pdo_pgsql', 'pdo_sqlite'], true)) {
        return true;
    }

    // A SQLite database that doesn't exist on disk yet unambiguously has no tables. An in-memory
    // SQLite database (never written by the installer's own SQLite config output, but a real,
    // documented config.php option - see config-sample.php) is the same case: it's always empty
    // on every process start, so it can never be "already installed" either. Handled explicitly
    // here rather than falling through to buildDatabaseProbeDsn(), which returns null for both
    // (no path to probe) - null is elsewhere treated as "assume already installed", the opposite
    // of what's actually true for either of these.
    if ($driver === 'pdo_sqlite' && !empty($dbConfig['memory'])) {
        return false;
    }
    if ($driver === 'pdo_sqlite' && !empty($dbConfig['path']) && !is_file($dbConfig['path'])) {
        return false;
    }

    $probe = buildDatabaseProbeDsn($driver, $dbConfig);
    if ($probe === null) {
        return true;
    }
    [$dsn, $user, $password] = $probe;

    try {
        $pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $tableListQuery = match ($driver) {
            'pdo_mysql' => 'SHOW TABLES',
            'pdo_pgsql' => "SELECT table_name FROM information_schema.tables WHERE table_schema = 'public'",
            'pdo_sqlite' => "SELECT name FROM sqlite_master WHERE type = 'table'",
        };
        $statement = $pdo->query($tableListQuery);

        return $statement !== false && $statement->fetchColumn() !== false;
    } catch (Throwable $e) {
        if ((bool) Config::getProperty('debug', false)) {
            // Database inspection happens before the DI container is available.
            error_log(sprintf(
                'hasDatabaseTables() failed to inspect configured database tables: %s in %s on line %d',
                $e->getMessage(),
                $e->getFile(),
                $e->getLine(),
            ));
        }

        return true;
    }
}

/*
 * Error handler.
 */
function errorHandler(int $number, string $message, string $file, int $line): bool
{
    // If it's an exception, handle it. Otherwise we don't need to do anything as PHP will log it for us.
    if ($number === E_RECOVERABLE_ERROR) {
        exceptionHandler(new ErrorException($message, $number, 0, $file, $line));
    }

    return false;
}

/*
 * Exception handler.
 */
function exceptionHandler(Exception|Error $e): void
{
    $exceptionResponseFactory = new ExceptionResponseFactory();

    if (Environment::isTesting()) {
        $msg = $exceptionResponseFactory->formatTestingMessage($e);
        @file_put_contents(Path::join(PATH_LOG, 'exception_handler.log'), date('c') . ' ' . $msg, FILE_APPEND);
        @file_put_contents(Path::join(PATH_ROOT, 'data', 'log', 'exception_handler.log'), date('c') . ' ' . $msg, FILE_APPEND);
    } else {
        // The exception handler must also work when initialization itself fails.
        error_log("{$e->getMessage()} at {$e->getFile()} : {$e->getLine()}");
    }

    emitResponse($exceptionResponseFactory->create($e));
}

/*
 * Refuse to serve this request while FOSSBilling\Core\Update\Updater::performUpdate() is
 * actively writing files to PATH_ROOT.
 *
 * This intentionally runs before the Composer autoloader is loaded, and
 * before any FOSSBilling class is referenced: while a core update is
 * extracting a release archive on top of the live codebase, a concurrent
 * request that starts autoloading classes mid-swap can see a torn mix of old
 * and new files and fatal out with an "incompatible declaration" error.
 * See https://github.com/FOSSBilling/FOSSBilling/issues/4159.
 *
 * The lock filename below is duplicated as a literal (see
 * Update::LOCK_FILENAME) because this check has to run before that class -
 * or anything else - can be autoloaded. Keep both copies in sync if it
 * changes. A live writer holds an advisory lock regardless of duration.
 * Unlocked markers left by older updaters or killed processes expire after
 * 600 seconds. performUpdate() removes its marker in a finally block.
 */
function isCoreUpdateLockActive(?int $now = null): bool
{
    // Unlike the transient writer marker, this never expires: extracted files
    // may be mixed until a complete verified release has been restored.
    if (file_exists(PATH_ROOT . '/.update-extraction-pending')) {
        return true;
    }

    $path = PATH_ROOT . DIRECTORY_SEPARATOR . '.update-lock';
    $mtime = @filemtime($path);
    $handle = @fopen($path, 'r');
    if ($handle !== false) {
        try {
            if (!flock($handle, LOCK_SH | LOCK_NB)) {
                return true;
            }
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }
    }
    $now ??= time();

    // A marker with no live owner retains the legacy recovery window.
    return $mtime !== false && ($now - $mtime) <= 600;
}

function blockWhileCoreUpdateIsRunning(bool $runtimeBusy = false): void
{
    if (!$runtimeBusy && !isCoreUpdateLockActive()) {
        return;
    }

    $recovery = file_exists(PATH_ROOT . '/.update-extraction-pending')
        ? ' Update extraction has not completed. If the updater has stopped, restore a complete verified release before clearing .update-extraction-pending.' : '';
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, 'FOSSBilling is currently applying a core update. Please try again in a few moments.' . $recovery . "\n");
        exit(1);
    }

    http_response_code(503);
    header('Retry-After: 5');
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html><head><meta charset="utf-8"><title>Updating&hellip;</title></head>'
        . '<body style="font-family:sans-serif;text-align:center;padding:4rem 1rem;">'
        . '<h1>FOSSBilling is updating</h1>'
        . '<p>This installation is being updated and will be back in a moment. This page will retry automatically.</p>'
        . ($recovery !== '' ? '<p>' . $recovery . '</p>' : '')
        . '<script>setTimeout(function () { location.reload(); }, 5000);</script>'
        . '</body></html>';
    exit;
}

function reportCoreUpdateLockUnavailable(string $lockFilename, bool $rootLockSelected): never
{
    $selectorStep = $rootLockSelected
        ? "\n   Once the legacy folder is writable, remove .update-lock-location to return to the legacy lock path."
        : '';
    $message = <<<TEXT
        FOSSBilling could not open its update lock at $lockFilename.

        Shared-hosting recovery

        1. In your hosting control panel, pause website traffic and disable this site's scheduled cron jobs.
           Confirm that all running web requests, cron jobs and updates have stopped. Ask your host if you cannot verify this.
        2. In File Manager, open the FOSSBilling folder containing index.php and enable Show Hidden Files.
           If $lockFilename exists, leave it in place and ask your host to restore PHP access to the regular lock file.
           For read-only installations or shared lock storage across servers, ask your host to restore the lock storage.
        3. If the lock is missing on a writable, single-server installation, restore the missing data/uploads folder
           from the archive for your installed version and make it writable by PHP. If data/ itself is missing,
           restore that folder from the archive so its access rules are included. Keep existing files in place.$selectorStep
           Leave the update and extraction recovery markers in place.
        4. Re-enable website traffic and confirm the site loads before resuming scheduled cron jobs.
        TEXT;

    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $message . PHP_EOL);
        exit(1);
    }

    error_log('Unable to open the application update lock at ' . PATH_ROOT . '/' . $lockFilename);
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo $message . PHP_EOL;
    exit;
}

/*
 * Pre-initialization.
 */
function preInit(): void
{
    // Define root path.
    define('PATH_ROOT', __DIR__);

    blockWhileCoreUpdateIsRunning();
    // Lock before loading even the helper: an update may replace its API too.
    // Keep this bootstrap-safe path selection in sync with RuntimeLock::filename().
    $bootstrapLock = null;
    $rootLockSelected = false;
    if (getenv('APP_ENV') !== 'test') {
        $rootLockSelected = file_exists(PATH_ROOT . '/.update-lock-location');
        $lockFilename = $rootLockSelected ? '.update-runtime.lock' : 'data/uploads/.update-runtime.lock';
        $lockPath = PATH_ROOT . '/' . $lockFilename;
        if ($rootLockSelected && (!is_file($lockPath) || is_link($lockPath))) {
            reportCoreUpdateLockUnavailable($lockFilename, $rootLockSelected);
        }
        $bootstrapLock = @fopen($lockPath, $rootLockSelected ? 'r+' : 'c');
        if ($bootstrapLock === false) {
            $bootstrapLock = @fopen($lockPath, 'r');
        }
        if ($bootstrapLock === false) {
            reportCoreUpdateLockUnavailable($lockFilename, $rootLockSelected);
        }
        if (!flock($bootstrapLock, LOCK_SH | LOCK_NB, $wouldBlock)) {
            if ($wouldBlock) {
                // Retry from a fresh bootstrap after extraction, rather than
                // resuming functions compiled from the previous release.
                blockWhileCoreUpdateIsRunning(true);
            }

            throw new RuntimeException('Unable to acquire the application update lock.');
        }
        blockWhileCoreUpdateIsRunning();
    }
    require_once PATH_ROOT . '/core/Update/RuntimeLock.php';
    if (is_resource($bootstrapLock)) {
        FOSSBilling\Core\Update\RuntimeLock::acquire(PATH_ROOT, $bootstrapLock);
        if (!$rootLockSelected) {
            FOSSBilling\Core\Update\RuntimeLock::promoteLegacyLock(PATH_ROOT, $bootstrapLock);
        }
    }

    // Check vendor folder exists and load Composer autoloader.
    define('PATH_VENDOR', PATH_ROOT . DIRECTORY_SEPARATOR . 'vendor');
    if (!file_exists(PATH_VENDOR)) {
        throw new Exception('The composer packages are missing.', 1);
    }
    require PATH_VENDOR . DIRECTORY_SEPARATOR . 'autoload.php';

    // Define global paths.
    define('PATH_LIBRARY', Path::join(PATH_ROOT, 'library'));
    require Path::join(PATH_LIBRARY, 'TranslationFunctions.php');
    define('PATH_CORE', Path::join(PATH_ROOT, 'core'));
    define('PATH_THEMES', Path::join(PATH_ROOT, 'themes'));
    define('PATH_MODS', Path::join(PATH_ROOT, 'modules'));
    define('PATH_EXTENSIONS', Path::join(PATH_ROOT, 'extensions'));
    define('PATH_LANGS', Path::join(PATH_ROOT, 'locale'));
    $testRuntime = PHP_SAPI === 'cli' && getenv('APP_ENV') === 'test' && defined('PATH_TEST_RUNTIME')
        ? PATH_TEST_RUNTIME
        : null;
    $pathUploads = Path::join(PATH_ROOT, 'data', 'uploads');
    if (getenv('APP_ENV') === 'test') {
        $pathUploads = Path::join($testRuntime ?? Path::join(sys_get_temp_dir(), 'fossbilling_test_data'), 'uploads');
        (new Filesystem())->mkdir($pathUploads, 0o755);
    }
    define('PATH_UPLOADS', $pathUploads);
    define('PATH_CONFIG', Path::join($testRuntime ?? PATH_ROOT, 'config.php'));

    // Load required FOSSBilling libraries.
    require Path::join(PATH_CORE, 'Http', 'ErrorPage.php');
    require Path::join(PATH_CORE, 'SentryHelper.php');
    require Path::join(PATH_CORE, 'System', 'Environment.php');
    require Path::join(PATH_CORE, 'Http', 'ApiResponseFactory.php');
    require Path::join(PATH_CORE, 'Http', 'ExceptionResponseFactory.php');
    require Path::join(PATH_CORE, 'Http', 'RequestFactory.php');
    require Path::join(PATH_CORE, 'Http', 'ResponseFactory.php');
    require Path::join(PATH_CORE, 'Http', 'RouteDefinition.php');
    require Path::join(PATH_CORE, 'Http', 'RouteMatch.php');
    require Path::join(PATH_CORE, 'Http', 'RouteMatcher.php');
    require Path::join(PATH_CORE, 'System', 'Config.php');

    // Register the autoloader for extensions installed under PATH_EXTENSIONS.
    // Composer cannot see these, as they may be installed after composer ran.
    require Path::join(PATH_LIBRARY, 'FOSSBilling', 'Extension', 'ExtensionType.php');
    require Path::join(PATH_LIBRARY, 'FOSSBilling', 'Extension', 'Autoloader.php');
    FOSSBilling\Extension\Autoloader::register();
}

/*
 * Initialize the application.
 */
function init(): void
{
    // Define custom error handlers.
    set_exception_handler(exceptionHandler(...));
    set_error_handler(errorHandler(...));

    // Initialize required Symfony components.
    global $filesystem, $request;
    $filesystem = new Filesystem();
    $request = RequestFactory::createFromGlobals(RequestFactory::getPreConfigProxyConfig($_SERVER));
    RequestFactory::normalizeRoutePath($request);

    // Check config exists and is valid, redirecting to installer or throwing an exception if not.
    $configExists = $filesystem->exists(PATH_CONFIG);
    $configIsValid = $configExists && Config::isConfigValid();
    $installerExists = $filesystem->exists(Path::join('install', 'install.php'));

    if (!$configExists && $installerExists) {
        emitResponse(new RedirectResponse($request->getBasePath() . '/install/install.php', 307));
    } elseif (!$configIsValid) {
        throw new Exception('The FOSSBilling configuration file is empty or invalid.', 3);
    }

    if (Environment::isDevelopment() && Config::getProperty('debug_and_monitoring.debug', false) && $installerExists && !hasDatabaseTables()) {
        emitResponse(new RedirectResponse($request->getBasePath() . '/install/install.php', 307));
    }

    RequestFactory::configureFromConfig($request);

    // Set globals and relevant settings based on the config.
    date_default_timezone_set(Config::getProperty('i18n.timezone', 'UTC'));
    define('ADMIN_PREFIX', Config::getProperty('admin_area_prefix'));
    if (!defined('DEBUG')) {
        define('DEBUG', (bool) Config::getProperty('debug_and_monitoring.debug', false));
    }
    $pathData = Path::normalize(Config::getProperty('path_data'));
    if (Environment::isTesting()) {
        $pathData = Path::getDirectory(PATH_UPLOADS);
        $filesystem->mkdir([Path::join($pathData, 'cache'), Path::join($pathData, 'log')], 0o755);
    }
    define('PATH_DATA', $pathData);
    define('PATH_CACHE', Path::join(PATH_DATA, 'cache'));
    define('PATH_LOG', Path::join(PATH_DATA, 'log'));
    define('INSTANCE_ID', Config::getProperty('info.instance_id', 'Unknown'));

    // Set the system URL.
    $scheme = Config::getProperty('security.force_https', true) || $request->isSecure() ? 'https://' : 'http://';

    // Keep the app working correctly if the URL didn't get correctly updated
    $url = str_replace(['https://', 'http://'], '', Config::getProperty('url'));
    define('SYSTEM_URL', $scheme . $url);

    // Set the default interface.
    define('BIND_TO', FOSSBilling\Core\Utils\Network::getDefaultInterface());

    // Load the DI container.
    global $di;
    $di = require Path::join(PATH_ROOT, 'di.php');

    if (!Environment::isCLI() && !Environment::isTesting()) {
        $di['update_finalization']->finalizePendingUpdate();
        $di['update_finalization']->acquireRuntimeLock();
    }

    // Now that the config file is loaded, we can enable Sentry.
    SentryHelper::registerSentry($request->server->get('SERVER_SOFTWARE', ''));
}

/*
 * Post-initialization.
 */
function postInit(): void
{
    // Set error and exception handlers, and default logging settings.
    ini_set('log_errors', '1');
    ini_set('html_errors', false);
    ini_set('error_log', Path::join(PATH_LOG, 'php_error.log'));
    error_reporting(E_ALL);

    // @phpstan-ignore if.alwaysFalse (DEBUG is a runtime constant that may be true during debugging)
    if (DEBUG) {
        ini_set('display_errors', '1');
        ini_set('display_startup_errors', '1');
    } else {
        ini_set('display_errors', '0');
        ini_set('display_startup_errors', '0');
    }
}

// Perform pre-initialization (loading required dependencies, etc.).
preInit();

// Initialize the application.
init();

// Verify the installer was removed.
checkInstaller();

// Check if SSL required, and enforce if so.
checkSSL();

// Check web server and web server settings.
checkWebServer();

// Perform post-initialization (setting error handlers, etc).
postInit();
