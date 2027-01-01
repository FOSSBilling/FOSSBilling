<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

use Doctrine\ORM\EntityManager;
use FOSSBilling\Core\Cache\CacheFactory;
use FOSSBilling\Core\Doctrine\DriverManagerFactory;
use FOSSBilling\Core\Doctrine\EntityManagerFactory;
use FOSSBilling\Core\Http\CookieNames;
use FOSSBilling\Core\Http\RequestFactory;
use FOSSBilling\Core\Jobs\JobHandlers;
use FOSSBilling\Core\Jobs\JobQueue;
use FOSSBilling\Core\Logging\Factory as LogFactory;
use FOSSBilling\Core\Logging\Logger;
use FOSSBilling\Core\Security\AuthenticationRequiredException;
use FOSSBilling\Core\Security\EmailValidationRequiredException;
use FOSSBilling\Core\Security\SqliteSessionHandler;
use FOSSBilling\Core\System\Config;
use FOSSBilling\Core\System\Environment;
use FOSSBilling\Core\System\Version;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as SymfonySession;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

$di = new Pimple\Container();

global $request;

if (!$request instanceof Request) {
    throw new LogicException('The request must be initialized before loading the DI container.');
}

/*
 * Create a new logger instance and configures it based on the settings in the configuration file.
 *
 * @param void
 *
 * @return FOSSBilling\Core\Logging\Logger A new logger instance
 */
$di['logger'] = function () use ($di) {
    $log = new Logger();
    $log->setDi($di);

    $activity_service = $di['mod_service']('activity');
    $dbWriter = new FOSSBilling\Core\Logging\DatabaseWriter($activity_service);
    $log->addWriter($dbWriter);

    $context = [];
    if (!Environment::isCLI()) {
        if ($di['auth']->isAdminLoggedIn()) {
            $admin = $di['loggedin_admin'];
            $context['admin_id'] = $admin->getId();
        } elseif ($di['auth']->isClientLoggedIn()) {
            $client = $di['loggedin_client'];
            $context['client_id'] = $client->getId();
        }
    }

    $log->addWriter(new LogFactory());

    if ($context !== []) {
        $log = $log->withContext($context);
    }

    return $log;
};

/*
 *
 * @param void
 *
 * @return \FOSSBilling\Core\Security\Crypt
 */
$di['crypt'] = function () use ($di) {
    $crypt = new FOSSBilling\Core\Security\Crypt();
    $crypt->setDi($di);

    return $crypt;
};

/*
 * Creates and returns a Doctrine ORM EntityManager instance.
 *
 * This is the anchor for the shared database connection: the PDO and DBAL
 * services below reuse its connection so that all three participate in the
 * same transaction scope.
 *
 * @param void
 *
 * @return EntityManager The Doctrine ORM EntityManager instance.
 */
$di['em'] = (fn (): EntityManager => EntityManagerFactory::create());

$di['job_handlers'] = $di->factory(static fn (Pimple\Container $container): array => JobHandlers::discover(
    $container['mod_service']('extension')->getCoreAndActiveModules(),
    $container['mod'],
    $container['mod_service'],
));
$di['job_queue'] = $di->factory(static fn (Pimple\Container $container): JobQueue => new JobQueue(
    static fn (): Doctrine\ORM\EntityManagerInterface => $container['em'],
    $container['job_handlers'],
    (new Logger())->addWriter(new LogFactory())->withChannel('cron'),
));

/*
 * Creates a new PDO object for database connections
 *
 * @param void
 *
 * @return PDO The PDO object used for database connections
 */
$di['pdo'] = function () {
    $debug = (bool) Config::getProperty('debug_and_monitoring.debug', false);

    $pdo = DriverManagerFactory::getSharedConnection()->getNativeConnection();
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('PDO service must resolve to a PDO instance');
    }

    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    return $debug ? new DebugBar\DataCollector\PDO\TraceablePDO($pdo) : $pdo;
};

/*
 *
 * @param void
 *
 * @return FOSSBilling\Core\Pagination\Service
 */
$di['pager'] = function () use ($di) {
    $service = new FOSSBilling\Core\Pagination\Service();
    $service->setDi($di);

    return $service;
};

/*
 *
 * @param void
 *
 * @return FOSSBilling\Core\Url
 */
$di['url'] = function () use ($di) {
    $url = new FOSSBilling\Core\Url();
    $url->setDi($di);
    $url->setBaseUri(SYSTEM_URL);

    return $url;
};

/*
 * Returns a new Module object, created with the provided module name.
 *
 * @param string $name The name of the module to create the object with.
 *
 * @return \Module The new Module object that was just created.
 */
$di['mod'] = $di->protect(function ($name) use ($di) {
    $mod = new FOSSBilling\Core\Module($name);
    $mod->setDi($di);

    return $mod;
});

/*
 *
 * @param string $mod the name of the module to get
 *
 * @return mixed the service of the associated module
 */
$di['mod_service'] = $di->protect(fn ($mod, $sub = '') => $di['mod']($mod)->getService($sub));

/*
 *
 * @param string $name the name of the module to get the configuration of
 *
 * @return mixed the configuration of the associated module
 */
$di['mod_config'] = $di->protect(fn ($name) => $di['mod']($name)->getConfig());

$di['cookie_queue'] = fn (): FOSSBilling\Core\Http\CookieQueue => new FOSSBilling\Core\Http\CookieQueue();

$di['event_dispatcher'] = fn (): FOSSBilling\Core\Events\EventDispatcher => new FOSSBilling\Core\Events\EventDispatcher(
    fn (): array => $di['mod_service']('extension')->getCoreAndActiveModules(),
    fn (string $module): object => $di['mod_service']($module),
    $di['logger']->withChannel('event'),
);

/*
 * Creates a new session, applying specified security rules depending on the config.php settings.
 *
 * @param void
 *
 * @return \FOSSBilling\Core\Security\Session
 *
 * @var \FOSSBilling\Core\Security\Session $di['session']
 */
$di['session'] = function () use ($di) {
    if (Environment::isCLI()) {
        // CLI has no HTTP session; in-memory storage stops lazy session bag
        // access from calling session_start() after output.
        $session = new FOSSBilling\Core\Security\Session(new SymfonySession(new MockArraySessionStorage(CookieNames::SESSION)));
        $session->setDi($di);
        $session->setupSession();

        return $session;
    }

    $pdo = $di->offsetGet('pdo');
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('PDO service must resolve to a PDO instance');
    }

    $sessionLifetime = max(1, (int) Config::getProperty('security.session_lifespan', 7200));
    $handlerOptions = [
        'db_table' => 'session',
        'db_id_col' => 'id',
        'db_data_col' => 'content',
        'db_lifetime_col' => 'lifetime',
        'db_time_col' => 'modified_at',
    ];
    // Session locks must allow business queries to manage their own transactions on this connection.
    $handler = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? new SqliteSessionHandler($pdo, $handlerOptions, Path::join(PATH_DATA, 'session-locks'))
        : new PdoSessionHandler($pdo, $handlerOptions + ['lock_mode' => PdoSessionHandler::LOCK_ADVISORY]);
    $currentCookieParams = session_get_cookie_params();
    $cookieParams = [
        'path' => $currentCookieParams['path'],
        'domain' => $currentCookieParams['domain'],
        'secure' => Config::getProperty('security.force_https', true) || $di['request']->isSecure(),
        'httponly' => true,
        // Non-strict mode still pins an explicit SameSite: an unset attribute
        // leaves the behavior to each browser's default, and some (Safari) send
        // cookies on cross-site requests when it is missing.
        'samesite' => Config::getProperty('security.mode', 'strict') === 'strict'
            ? 'Strict'
            : 'Lax',
    ];
    $storage = new NativeSessionStorage([
        'cache_limiter' => '',
        'cookie_lifetime' => 0,
        'gc_maxlifetime' => $sessionLifetime,
        'cookie_path' => $cookieParams['path'],
        'cookie_domain' => $cookieParams['domain'],
        'cookie_secure' => $cookieParams['secure'],
        'cookie_httponly' => $cookieParams['httponly'],
        'cookie_samesite' => $cookieParams['samesite'],
        'serialize_handler' => 'php',
    ], $handler);
    $session = new FOSSBilling\Core\Security\Session(new SymfonySession($storage), $cookieParams);
    $session->setDi($di);
    $session->setupSession();

    return $session;
};

/*
 * Creates a new request object based on the current request.
 *
 * @param void
 *
 * @link https://symfony.com/doc/current/components/http_foundation.html
 *
 * @return Symfony\Component\HttpFoundation\Request
 */
$di['request'] = $request;

/*
 * The general-purpose application cache. Backed by the filesystem by default; can be configured
 * to use Redis or Memcached instead via the `cache` block in the FOSSBilling configuration file.
 *
 * @param void
 *
 * @link https://symfony.com/doc/current/components/cache.html
 *
 * @return CacheItemPoolInterface
 */
$di['cache'] = fn (): CacheItemPoolInterface => CacheFactory::create(CacheFactory::NAMESPACE_APP, 24 * 60 * 60);

$di['rate_limit_cache'] = fn (): CacheItemPoolInterface => CacheFactory::create(CacheFactory::NAMESPACE_RATE_LIMIT, 24 * 60 * 60);

$di['http_client'] = fn (): HttpClientInterface => HttpClient::create([
    'bindto' => BIND_TO,
    'headers' => [
        'User-Agent' => 'FOSSBilling/' . Version::VERSION,
    ],
]);

$di['filesystem'] = fn (): Filesystem => new Filesystem();

$di['rate_limiter'] = function () use ($di) {
    $rateLimiter = new FOSSBilling\Core\Security\RateLimiter();
    $rateLimiter->setDi($di);

    return $rateLimiter;
};

/*
 *
 * @param void
 *
 * @return FOSSBilling\Core\Security\Authorization
 *
 * @var FOSSBilling\Core\Security\Authorization $di['auth']
 */
$di['auth'] = fn (): FOSSBilling\Core\Security\Authorization => new FOSSBilling\Core\Security\Authorization($di);

/*
 * Checks whether a client is logged in and throws an exception or redirects to the login page if not.
 *
 * @param void
 *
 * @return bool True if a client is logged in.
 *
 * @throws \Exception If a client is not logged in and the request is an API request.
 *
 * @throws \HttpException If a client is not logged in and the request is a browser request.
 */
$di['is_client_logged'] = function () use ($di) {
    /** @var FOSSBilling\Core\Security\Authorization $auth */
    $auth = $di['auth'];
    if (!$auth->isClientLoggedIn()) {
        throw new AuthenticationRequiredException('client');
    }

    return true;
};

/*
 * @param mixed $model The client DB model to check
 * @return bool Returns true if the client's email address is valid or if email confirmation is disabled.
 */
$di['is_client_email_validated'] = $di->protect(function ($model) use ($di) {
    $config = $di['mod_config']('client');
    if (isset($config['require_email_confirmation']) && (bool) $config['require_email_confirmation']) {
        return (bool) $model->getEmailApproved();
    }

    return true;
});

/*
 * Checks whether an admin is logged in and throws an exception or redirects to the login page if not.
 *
 * @param void
 *
 * @return bool True if an admin is logged in.
 *
 * @throws \Exception If an admin is not logged in and the request is an API request.
 *
 */
$di['is_admin_logged'] = function () use ($di) {
    /** @var FOSSBilling\Core\Security\Authorization $auth */
    $auth = $di['auth'];
    if (!$auth->isAdminLoggedIn()) {
        throw new AuthenticationRequiredException('admin');
    }

    return true;
};

/*
 * Returns an existing logged-in client model object.
 *
 * @param void
 *
 * @return \Box\Mod\Client\Entity\Client The existing logged-in client entity.
 */
$di['loggedin_client'] = function () use ($di) {
    $di['is_client_logged'];
    /** @var FOSSBilling\Core\Security\Session $session */
    $session = $di['session'];
    $client_id = $session->get('client_id');

    try {
        $client = $di['em']->getRepository(Box\Mod\Client\Entity\Client::class)->find($client_id);
        if (!$client instanceof Box\Mod\Client\Entity\Client || $client->getStatus() !== Box\Mod\Client\Entity\Client::ACTIVE) {
            throw new Exception('Client account is not active');
        }

        return $client;
    } catch (Exception) {
        // Either the account was deleted or the session is invalid. Either way, remove the ID from the session so the system doesn't consider someone logged in
        $session->delete('client_id');

        throw new AuthenticationRequiredException('client');
    }
};

/*
 * Signals whether the current request is executing cron tasks (CLI or HTTP-triggered).
 * Set to true by Cron\Service::runCrons(). Used to scope cron-admin identity fallbacks
 * so they cannot fire for unauthenticated requests outside of a genuine cron run.
 */
$di['is_cron'] = false;

/*
 * Returns an existing logged-in admin entity.
 *
 * @param void
 *
 * @return \Box\Mod\Staff\Entity\Admin|null The existing logged-in admin entity, or null if no admin is logged in.
 *
 * @throws \FOSSBilling\Core\Exception\BaseException If the script is running in CLI or CGI mode and there is no cron admin available.
 */
$di['loggedin_admin'] = function () use ($di) {
    if (Environment::isCLI()) {
        return $di['mod_service']('staff')->getCronAdmin();
    }

    $di['is_admin_logged'];
    /** @var FOSSBilling\Core\Security\Session $session */
    $session = $di['session'];
    $admin = $session->get('admin');

    try {
        $model = $di['em']->getRepository(Box\Mod\Staff\Entity\Admin::class)->find($admin['id']);
        if (!$model instanceof Box\Mod\Staff\Entity\Admin || $model->getStatus() !== Box\Mod\Staff\Entity\Admin::STATUS_ACTIVE) {
            throw new Exception('Admin account is not active');
        }

        return $model;
    } catch (Exception) {
        // Either the account was deleted or the session is invalid. Either way, remove the ID from the session so the system doesn't consider someone logged in
        $session->delete('admin');

        throw new AuthenticationRequiredException('admin');
    }
};

$di['set_return_uri'] = function () use ($di): void {
    $request = $di['request'];
    $url = RequestFactory::getRoutePath($request);
    $query = $request->query->all();
    unset($query['_url']);

    if (str_starts_with($url, ADMIN_PREFIX)) {
        $url = substr($url, strlen(ADMIN_PREFIX));
    }

    if (!empty($query)) {
        $url .= '?' . http_build_query($query);
    }

    /** @var FOSSBilling\Core\Security\Session $session */
    $session = $di['session'];
    $session->set('redirect_uri', $url);
};

/*
 * Creates a new API object based on the specified role and returns it.
 *
 * @param string $role The role to create the API object for. Can be 'guest', 'client', or 'admin'.
 *
 * @return \FOSSBilling\Core\Api\Identity The new API identity wrapper that was just created.
 *
 * @throws \Exception If the specified role is not recognized or if a client is trying to use the API while their email is not valid.
 */
$di['api_identity'] = $di->protect(function ($role) use ($di) {
    $identity = match ($role) {
        'guest' => new FOSSBilling\Core\Identity\Guest(),
        'client' => $di['loggedin_client'],
        'admin' => $di['loggedin_admin'],
        default => throw new Exception('Unrecognized Handler type: ' . $role),
    };

    // Checks to enforce email validation for clients
    if ($role === 'client' && !$di['is_client_email_validated']($identity)) {
        $routePath = RequestFactory::getRoutePath($di['request']);
        $isApiRequest = str_starts_with($routePath, '/api/');
        $isAllowedClientApi = str_starts_with($routePath, '/api/client/client/')
            || str_starts_with($routePath, '/api/client/profile/');
        $isAllowedClientPage = str_starts_with($routePath, '/client/profile')
            || str_starts_with($routePath, '/client/logout');

        if (($isApiRequest && !$isAllowedClientApi) || (!$isApiRequest && !$isAllowedClientPage)) {
            throw new EmailValidationRequiredException();
        }
    }

    return new FOSSBilling\Core\Api\Identity($identity);
});

$di['api_dispatcher'] = function () use ($di): FOSSBilling\Core\Api\Dispatcher {
    $dispatcher = new FOSSBilling\Core\Api\Dispatcher();
    $dispatcher->setDi($di);

    return $dispatcher;
};

$di['api_proxy'] = $di->protect(function (string $role) use ($di): FOSSBilling\Core\Api\Proxy {
    $identity = $di['api_identity']($role);
    $api = new FOSSBilling\Core\Api\Proxy($identity);
    $api->setDi($di);

    return $api;
});

/*
 *
 * @param void
 *
 * @return \FOSSBilling\Core\Api\Proxy
 */
$di['api_guest'] = fn () => $di['api_proxy']('guest');

/*
 *
 * @param void
 *
 * @return \FOSSBilling\Core\Api\Proxy
 */
$di['api_client'] = fn () => $di['api_proxy']('client');

/*
 *
 * @param void
 *
 * @return \FOSSBilling\Core\Api\Proxy
 */
$di['api_admin'] = fn () => $di['api_proxy']('admin');

/*
 *
 * @param void
 *
 * @return \FOSSBilling\Core\Api\Proxy Internal-only system API proxy used for cron/background processing.
 */
$di['api_system'] = function () use ($di) {
    $identity = $di['mod_service']('staff')->getCronAdmin();
    $api = new FOSSBilling\Core\Api\Proxy($identity);
    $api->setDi($di);

    return $api;
};

$di['network'] = function () use ($di) {
    $service = new FOSSBilling\Core\Utils\Network();
    $service->setDi($di);

    return $service;
};

/*
 *
 * @param void
 *
 * @return \FOSSBilling\Core\Validation\DomainValidator
 */
$di['domainValidator'] = function () use ($di) {
    $validator = new FOSSBilling\Core\Validation\DomainValidator();
    $validator->setDi($di);

    return $validator;
};

/*
 *
 * @param void
 *
 * @return \FOSSBilling\Core\Validation\Validator
 */
$di['validator'] = function () use ($di) {
    $validator = new FOSSBilling\Core\Validation\Validator();
    $validator->setDi($di);

    return $validator;
};

/*
 *
 * @param void
 *
 * @return \FOSSBilling\Core\Remote\CentralAlerts
 */
$di['central_alerts'] = function () use ($di) {
    $centralalerts = new FOSSBilling\Core\Remote\CentralAlerts();
    $centralalerts->setDi($di);

    return $centralalerts;
};

/*
 *
 * @param void
 *
 * @return \FOSSBilling\Core\Remote\ExtensionManager
 */
$di['extension_manager'] = function () use ($di) {
    $extension = new FOSSBilling\Core\Remote\ExtensionManager();
    $extension->setDi($di);

    return $extension;
};

/*
 *
 * @param void
 *
 * @return \FOSSBilling\Core\Update\Updater
 */
$di['updater'] = function () use ($di) {
    $updater = new FOSSBilling\Core\Update\Updater();
    $updater->setDi($di);

    return $updater;
};

$di['update_finalization'] = function () use ($di) {
    $finalization = new FOSSBilling\Core\Update\Finalization();
    $finalization->setDi($di);

    return $finalization;
};

$di['update_readiness'] = new FOSSBilling\Core\Update\ReadinessCheck(
    \PATH_ROOT,
    \PATH_DATA,
    \PATH_CONFIG,
);

/*
 * Locates the extensions installed under PATH_EXTENSIONS.
 */
$di['extension_locator'] = fn (): FOSSBilling\Extension\ExtensionLocator => new FOSSBilling\Extension\ExtensionLocator();

/*
 * Installs an extension's own Composer dependencies into its bundle.
 */
$di['extension_dependencies'] = fn (): FOSSBilling\Extension\DependencyInstaller => new FOSSBilling\Extension\DependencyInstaller($di['filesystem']);

/*
 * Creates a new server manager object and returns it.
 *
 * @param string $manager The name of the server manager to create.
 * @param array $config The configuration options for the server manager.
 *
 * @return \FOSSBilling\Core\Extension\Contract\Server\Manager The new server manager object that was just created.
 */
$di['server_manager'] = $di->protect(function ($manager, $config) use ($di) {
    $class = $di->offsetGet('extension_locator')->resolveClass(FOSSBilling\Extension\ExtensionType::Manager, ucfirst((string) $manager));

    $s = new $class($config);
    $s->setLog($di['logger']);

    return $s;
});

// Resolve adapter capabilities without initializing the server manager.
$di['server_manager_class'] = $di->protect(static function (string $manager) use ($di): ?string {
    $managerName = ucfirst($manager);
    if (preg_match('/\A[A-Za-z0-9_\x80-\xff]+\z/', $managerName) !== 1) {
        return null;
    }

    try {
        return $di->offsetGet('extension_locator')->resolveClass(FOSSBilling\Extension\ExtensionType::Manager, $managerName);
    } catch (FOSSBilling\Core\Exception\BaseException) {
        return null;
    }
});

/*
 * Creates a new FOSSBilling\Core\Period object using the provided period code and returns it.
 *
 * @param string $code The two character period code to create the period object with.
 *
 * @return FOSSBilling\Core\Period The new period object that was just created.
 */
$di['period'] = $di->protect(fn (string $code): FOSSBilling\Core\Period => new FOSSBilling\Core\Period($code));

/*
 * Gets the current client area theme.
 *
 * @param void
 *
 * @return \Box\Mod\Theme\Model\Theme The current client area theme.
 */
$di['theme'] = function () use ($di) {
    $service = $di['mod_service']('theme');

    return $service->getCurrentClientAreaTheme();
};

/*
 * Loads an existing cart session or creates a new one if there is no session.
 *
 * @param void
 *
 * @return mixed The either existing or new cart.
 */
$di['cart'] = function () use ($di) {
    $service = $di['mod_service']('cart');

    return $service->getSessionCart();
};

/*
 * @param void
 *
 * @return \Box\Mod\Servicelicense\Server
 */
$di['license_server'] = function () use ($di) {
    $server = new Box\Mod\Servicelicense\Server();
    $server->setDi($di);

    return $server;
};

/*
 * @param void
 *
 * @return \FOSSBilling\Core\GeoIP\Reader
 */
$di['geoip'] = function () use ($di) {
    $reader = new FOSSBilling\Core\GeoIP\Reader();
    $reader->setDi($di);

    return $reader;
};

/*
 * @param void
 *
 * @return \FOSSBilling\Core\Security\PasswordManager
 */
$di['password'] = fn (): FOSSBilling\Core\Security\PasswordManager => new FOSSBilling\Core\Security\PasswordManager();

/*
 * Creates a new FOSSBilling\Core\I18n\Translator object and sets the specified text domain, locale, and other options.
 *
 * @param string $textDomain The text domain to create the translation object with.
 *
 * @return FOSSBilling\Core\I18n\Translator The new translation object that was just created.
 */
$di['translate'] = $di->protect(function ($textDomain = '') use ($di) {
    $tr = new FOSSBilling\Core\I18n\Translator();

    if (!empty($textDomain)) {
        $tr->setDomain($textDomain);
    }

    $locale = FOSSBilling\Core\I18n\I18n::getActiveLocale($di['request'], true, $di['cookie_queue']);

    $tr->setLocale($locale);
    $tr->setup();

    return $tr;
});

$di['response_factory'] = fn (): FOSSBilling\Core\Http\ResponseFactory => new FOSSBilling\Core\Http\ResponseFactory();

$di['csv_response_factory'] = fn (): FOSSBilling\Core\Http\CsvResponseFactory => new FOSSBilling\Core\Http\CsvResponseFactory($di['em']->getConnection());

$di['twig_factory'] = fn (): FOSSBilling\Core\Twig\TwigFactory => new FOSSBilling\Core\Twig\TwigFactory($di);

return $di;
