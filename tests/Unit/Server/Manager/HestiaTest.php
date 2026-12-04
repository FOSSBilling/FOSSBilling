<?php

declare(strict_types=1);

use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

// cspell:words RKEY

test('Hestia rejects missing hostnames during initialization', function (array $config): void {
    expect(fn () => new Server_Manager_Hestia($config))->toThrow(
        Server_Exception::class,
        'The HestiaCP server hostname is missing. Please configure it in the server settings.',
    );
})->with([
    'missing' => [[]],
    'null' => [['host' => null]],
    'empty' => [['host' => '']],
    'whitespace' => [['host' => " \t\n"]],
    'IP without hostname' => [['ip' => '192.0.2.1']],
]);

test('Hestia connects to a configured host', function (string $host, ?int $port, bool $async = false): void {
    $response = $async
        ? new MockResponse('{"apache2":{"SYSTEM":"web server"}}', ['response_headers' => ['Hestia-Exit-Code: 0']])
        : new MockResponse('0');
    $client = new MockHttpClient($response);
    $manager = new class($client, $host, $port, $async) extends Server_Manager_Hestia {
        public function __construct(private readonly HttpClientInterface $httpClient, string $host, ?int $port, bool $async)
        {
            parent::__construct([
                'host' => $host, 'port' => $port, 'username' => 'test-user', 'accesshash' => 'test-key',
                'config' => ['async_provisioning' => $async],
            ]);
        }

        public function getHttpClient(): HttpClientInterface
        {
            return $this->httpClient;
        }
    };

    expect($manager->getLoginUrl())->toBe('https://' . $host . ':' . ($port ?? 8083) . '/')
        ->and($manager->testConnection())->toBeTrue();
    expect($response->getRequestMethod())->toBe('POST')
        ->and($response->getRequestUrl())->toBe('https://' . $host . ':' . ($port ?? 8083) . '/api/');
    if ($async) {
        parse_str($response->getRequestOptions()['body'], $params);
        expect($params)->toMatchArray(['access_key' => 'test-user', 'secret_key' => 'test-key']);
    }
})->with([
    'hostname with default port' => ['hestia.example.com', null],
    'IP host with custom port' => ['192.0.2.1', 8443],
    'background provisioning with access key' => ['hestia.example.com', null, true],
]);

final class HestiaProvisioningFixture
{
    public array $writes = [];
    public array $domains = [];
    public ?array $user = null;
    public ?string $loseResponse = null;
    public ?string $denyCommand = null;
    public ?string $lookalike = null;
    public ?string $foreignComponent = null;
    public string $foreignDomain = 'example.com';
    public string $storedDomain = 'example.com';
    public ?string $suspendedComponent = null;
    public int $serviceInventoryReads = 0;
    public ?string $failedCommand = null;
    public bool $webDirectoryExists = false;
    public string $mailCreationTime = '12:00:01';
    public array $ips = ['192.0.2.1' => ['OWNER' => 'admin', 'NAT' => '198.51.100.1']];
    public array $limits = ['WEB_DOMAINS' => 'unlimited', 'DNS_DOMAINS' => 'unlimited', 'MAIL_DOMAINS' => 'unlimited'];

    public function adapter(bool $async = true, array $credentials = ['username' => 'access-id', 'accesshash' => 'access-secret']): Server_Manager_Hestia
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            parse_str($options['body'], $params);
            $command = $params['cmd'];
            if ($command === $this->denyCommand) {
                return $this->response('Permission denied', 10, 401);
            }
            if ($command === 'v-list-sys-services') {
                ++$this->serviceInventoryReads;
            }

            return match ($command) {
                'v-list-user' => $this->user === null ? $this->missing() : $this->response(['example' => $this->user + $this->limits]),
                'v-list-user-package' => $this->response(['default' => $this->limits]),
                'v-list-sys-services' => $this->response([
                    'apache2' => ['SYSTEM' => 'web server'],
                    'nginx' => ['SYSTEM' => 'reverse proxy'],
                    'bind9' => ['SYSTEM' => 'dns server'],
                    'mail' => ['SYSTEM' => 'mail server'],
                ]),
                'v-list-user-ips' => $this->user === null ? $this->missing() : $this->response($this->ips),
                'v-search-domain-owner' => $params['arg2'] === $this->foreignComponent ? $this->response('other-user') : $this->missing(),
                'v-list-web-domain', 'v-list-dns-domain', 'v-list-mail-domain' => $this->domain(substr($command, 7, -7), $params['arg1'], $params['arg2']),
                'v-restart-web', 'v-restart-proxy', 'v-restart-dns' => $this->reload($command, $params['arg1']),
                'v-add-user', 'v-add-domain', 'v-add-web-domain', 'v-add-dns-domain', 'v-add-mail-domain' => $this->write($params),
            };
        });

        return new class($http, $async, $credentials) extends Server_Manager_Hestia {
            public function __construct(private readonly HttpClientInterface $http, bool $async, array $credentials)
            {
                parent::__construct(['host' => 'hestia.example.com', 'config' => ['async_provisioning' => $async]] + $credentials);
            }

            public function getHttpClient(): HttpClientInterface
            {
                return $this->http;
            }
        };
    }

    public function account(): Server_Account
    {
        return (new Server_Account())
            ->setUsername('example')->setPassword('test-password')->setDomain('example.com')
            ->setClient((new Server_Client())->setEmail('client@example.com'))
            ->setPackage((new Server_Package())->setName('default'));
    }

    private function write(array $params): MockResponse
    {
        $command = $params['cmd'];
        $this->writes[] = $command;

        if ($command === 'v-add-user') {
            $this->user = [
                'PACKAGE' => $params['arg4'], 'CONTACT' => $params['arg3'], 'ROLE' => 'user', 'SUSPENDED' => 'no',
                'RKEY' => 'test-account-key', 'DATE' => '2026-01-01', 'TIME' => '12:00:00',
            ];
        } else {
            $domain = strtolower(trim($params['arg2'], '.'));
            expect(preg_replace('/^www\./', '', $domain))->toBe($this->storedDomain);
            if ($command === 'v-add-web-domain') {
                expect($params['arg4'])->toBe('yes');
                if ($this->webDirectoryExists) {
                    return $this->response('4', 4);
                }
            } elseif ($command === 'v-add-dns-domain') {
                expect($params['arg3'])->toBe('198.51.100.1')->and($params['arg12'])->toBe('no');
            } elseif ($command === 'v-add-mail-domain') {
                expect($params['arg7'])->toBe('no');
            }
            $this->domains[] = $command === 'v-add-domain' ? 'web' : substr($command, 6, -7);
        }

        if ($command === $this->loseResponse) {
            throw new TransportException('The response was lost');
        }

        return $command === $this->failedCommand ? $this->response('20', 20) : $this->response('0');
    }

    private function reload(string $command, string $restart): MockResponse
    {
        if ($restart === 'no') {
            return $this->response('0');
        }

        expect($restart)->toBe('yes');
        $this->writes[] = $command;

        return $command === $this->failedCommand ? $this->response('20', 20) : $this->response('0');
    }

    private function domain(string $component, string $username, string $domain): MockResponse
    {
        expect($domain)->toBe($this->storedDomain);
        if ($username === 'other-user') {
            return $this->response([$this->foreignDomain => ['SUSPENDED' => 'no']]);
        }
        if ($component === $this->lookalike) {
            return $this->response(['similar.example.com' => ['SUSPENDED' => 'no']]);
        }
        if ($component === $this->suspendedComponent) {
            return $this->response([$this->storedDomain => ['SUSPENDED' => 'yes']]);
        }

        if (!in_array($component, $this->domains, true)) {
            return $this->missing();
        }

        $record = ['SUSPENDED' => 'no'];
        if ($component === 'web') {
            $record['IP'] = '192.0.2.1';
        } else {
            $record += ['DATE' => '2026-01-01', 'TIME' => $component === 'mail' ? $this->mailCreationTime : '12:00:00'];
        }

        return $this->response([$this->storedDomain => $record]);
    }

    private function missing(): MockResponse
    {
        return $this->response('Does not exist', 3, 400);
    }

    private function response(array|string $body, int $code = 0, int $status = 200): MockResponse
    {
        return new MockResponse(is_array($body) ? json_encode($body, JSON_THROW_ON_ERROR) : $body, [
            'http_code' => $status, 'response_headers' => ["Hestia-Exit-Code: $code"],
        ]);
    }
}

test('Hestia background provisioning is opt-in and checks permissions before writing', function (string $deniedCommand): void {
    $provider = new HestiaProvisioningFixture();
    $account = $provider->account();
    expect($provider->adapter(async: false)->prepareAccountCreation($account))->toBeFalse();

    $provider->denyCommand = $deniedCommand;
    expect(fn () => $provider->adapter()->prepareAccountCreation($account))->toThrow(Server_Exception::class, 'API key cannot run ' . $deniedCommand)
        ->and($provider->writes)->toBe([]);
})->with(['v-list-dns-domain', 'v-restart-dns', 'v-restart-proxy']);

test('Hestia requires both key fields for background provisioning', function (array $credentials): void {
    $provider = new HestiaProvisioningFixture();
    $adapter = $provider->adapter(credentials: $credentials);
    expect(fn () => $adapter->testConnection())->toThrow(Server_Exception::class, 'requires an access key ID and secret key')
        ->and(fn () => $adapter->prepareAccountCreation($provider->account()))->toThrow(Server_Exception::class, 'requires an access key ID and secret key');
})->with([[['username' => 'admin']], [['accesshash' => 'legacy-hash']]]);

test('Hestia resumes missing components after losing the web create response', function (): void {
    $provider = new HestiaProvisioningFixture();
    $adapter = $provider->adapter();
    $account = $provider->account();
    $provider->loseResponse = 'v-add-web-domain';

    $step = $identity = null;
    $checkpoint = function (string $next, string $confirmedIdentity) use (&$step, &$identity, $provider): void {
        if ($next === 'domain') {
            expect($provider->writes)->toBe(['v-add-user']);
        }
        $step = $next;
        $identity = $confirmedIdentity;
    };
    expect($adapter->prepareAccountCreation($account))->toBeTrue();
    expect(fn () => $adapter->provisionWithCheckpoint($account, null, null, $checkpoint))->toThrow(TransportException::class);
    expect($step)->toBe('domain')->and($identity)->toHaveLength(64)
        ->and($provider->serviceInventoryReads)->toBe(1);

    $provider->loseResponse = null;
    $provider->ips['192.0.2.2'] = ['OWNER' => 'example', 'NAT' => '198.51.100.2'];
    $account->getClient()->setEmail('updated@example.com');
    $provider->user['RKEY'] = 'rotated-password-reset-key';
    $adapter->provisionWithCheckpoint($account, $step, $identity, $checkpoint);
    expect($provider->writes)->toBe([
        'v-add-user', 'v-add-web-domain', 'v-add-dns-domain', 'v-add-mail-domain',
        'v-restart-web', 'v-restart-proxy', 'v-restart-dns',
    ])
        ->and($provider->serviceInventoryReads)->toBe(2)
        ->and($step)->toBe('mail-created');
});

test('Hestia targets the same primary domain during direct and queued creation', function (string $requested, string $stored): void {
    $direct = new HestiaProvisioningFixture();
    $direct->storedDomain = $stored;
    $account = $direct->account()->setDomain($requested);
    expect($direct->adapter(async: false)->createAccount($account))->toBeTrue();

    $queued = new HestiaProvisioningFixture();
    $queued->storedDomain = $stored;
    $queued->limits = ['WEB_DOMAINS' => 'unlimited', 'DNS_DOMAINS' => '0', 'MAIL_DOMAINS' => '0'];
    $queued->adapter()->provisionWithCheckpoint($account, null, null, static function (): void {});
    expect($queued->domains)->toBe($direct->domains);
})->with([
    'single www label' => ['www.example.com', 'example.com'],
    'two www labels' => ['www.www.example.com', 'www.example.com'],
]);

test('Hestia retries a failed service reload without recreating the stored domain', function (string $component, string $failedCommand, string $error, string $expectedStep, array $reloads): void {
    $provider = new HestiaProvisioningFixture();
    $provider->limits = array_fill_keys(array_keys($provider->limits), '0');
    $provider->limits[strtoupper($component) . '_DOMAINS'] = 'unlimited';
    $provider->failedCommand = $failedCommand;
    $adapter = $provider->adapter();
    $account = $provider->account()->setDomain($component === 'web' ? 'www.WWW.Example.Com.' : 'WWW.Example.Com.');
    if ($component === 'web') {
        $provider->storedDomain = 'www.example.com';
    }
    $step = $identity = null;
    $checkpoint = function (string $next, string $value) use (&$step, &$identity): void {
        $step = $next;
        $identity = $value;
    };

    expect(fn () => $adapter->provisionWithCheckpoint($account, null, null, $checkpoint))->toThrow(Server_Exception::class, $error);
    expect($provider->domains)->toBe([$component])->and($step)->toBe($expectedStep);
    $provider->writes = [];
    $provider->failedCommand = null;
    $adapter->provisionWithCheckpoint($account, $step, $identity, $checkpoint);

    expect($provider->writes)->toBe($reloads);
})->with([
    'DNS-only package' => ['dns', 'v-restart-dns', 'using v-restart-dns', 'dns-created', ['v-restart-dns']],
    'web-only package' => ['web', 'v-add-web-domain', 'Could not verify the HestiaCP web domain', 'domain', ['v-restart-web', 'v-restart-proxy']],
    'mail-only package' => ['mail', 'v-restart-proxy', 'using v-restart-proxy', 'mail-created', ['v-restart-web', 'v-restart-proxy']],
]);

test('Hestia stops before writes when DNS or mail creation was not confirmed', function (string $component, string $savedStep): void {
    $provider = new HestiaProvisioningFixture();
    $provider->loseResponse = "v-add-$component-domain";
    $adapter = $provider->adapter();
    $account = $provider->account();
    $step = $identity = null;
    $checkpoint = function (string $next, string $value) use (&$step, &$identity): void {
        $step = $next;
        $identity = $value;
    };

    expect(fn () => $adapter->provisionWithCheckpoint($account, null, null, $checkpoint))->toThrow(TransportException::class);
    expect($provider->domains)->toContain($component)->and($step)->toBe($savedStep);
    $provider->writes = [];
    expect(fn () => $adapter->provisionWithCheckpoint($account, $step, $identity, $checkpoint))
        ->toThrow(Server_Exception::class, "$component domain whose creation was not confirmed")
        ->and($provider->writes)->toBe([]);
})->with([['dns', 'domain'], ['mail', 'dns-created']]);

test('Hestia does not apply a replacement mail domain using a saved confirmation', function (): void {
    $provider = new HestiaProvisioningFixture();
    $adapter = $provider->adapter();
    $account = $provider->account();
    $identity = null;
    $adapter->provisionWithCheckpoint($account, null, null, function (string $step, string $value) use (&$identity): void {
        if ($step === 'mail-created') {
            $identity = $value;
        }
    });

    $provider->mailCreationTime = '12:00:02';
    $provider->writes = [];
    expect(fn () => $adapter->provisionWithCheckpoint($account, 'mail-created', $identity, static function (): void {}))
        ->toThrow(Server_Exception::class, 'domain setup changed during provisioning')
        ->and($provider->writes)->toBe([]);
});

test('Hestia reports a leftover web directory without treating it as a configured domain', function (): void {
    $provider = new HestiaProvisioningFixture();
    $provider->limits = ['WEB_DOMAINS' => 'unlimited', 'DNS_DOMAINS' => '0', 'MAIL_DOMAINS' => '0'];
    $provider->webDirectoryExists = true;
    $adapter = $provider->adapter();
    $account = $provider->account();
    $step = $identity = null;
    $checkpoint = function (string $next, string $value) use (&$step, &$identity): void {
        $step = $next;
        $identity = $value;
    };

    expect(fn () => $adapter->provisionWithCheckpoint($account, null, null, $checkpoint))
        ->toThrow(Server_Exception::class, 'web domain conflict without a matching record')
        ->and($step)->toBe('domain')
        ->and($provider->domains)->toBe([]);
    $provider->webDirectoryExists = false;
    $adapter->provisionWithCheckpoint($account, $step, $identity, $checkpoint);
    expect($provider->writes)->toBe(['v-add-user', 'v-add-web-domain', 'v-add-web-domain']);
});

test('Hestia allows provisioning when an owner search only matches a similar domain', function (): void {
    $provider = new HestiaProvisioningFixture();
    $provider->foreignComponent = 'web';
    $provider->foreignDomain = 'example-com';
    $adapter = $provider->adapter();
    $account = $provider->account();

    expect($adapter->prepareAccountCreation($account))->toBeTrue();
    $adapter->provisionWithCheckpoint($account, null, null, static function (): void {});
    expect($provider->domains)->toBe(['web', 'dns', 'mail']);
});

test('Hestia leaves an unconfirmed user untouched after a lost create response', function (): void {
    $provider = new HestiaProvisioningFixture();
    $adapter = $provider->adapter();
    $account = $provider->account();
    $provider->loseResponse = 'v-add-user';
    $checkpoint = fn () => throw new LogicException('An uncertain user must not be saved as confirmed');

    expect(fn () => $adapter->provisionWithCheckpoint($account, null, null, $checkpoint))->toThrow(TransportException::class);
    expect(fn () => $adapter->provisionWithCheckpoint($account, 'create', null, $checkpoint))->toThrow(Server_Exception::class, 'user already exists')
        ->and($provider->writes)->toBe(['v-add-user']);
});

test('Hestia refuses to finish a domain for an unverified record', function (string $conflict, string $error): void {
    $provider = new HestiaProvisioningFixture();
    $adapter = $provider->adapter();
    $account = $provider->account();
    $identity = null;
    $checkpoint = function (string $step, string $value) use (&$identity): never {
        $identity = $value;

        throw new RuntimeException('Stop at confirmed user checkpoint');
    };

    expect(fn () => $adapter->provisionWithCheckpoint($account, null, null, $checkpoint))->toThrow(RuntimeException::class, 'Stop at confirmed user checkpoint');
    match ($conflict) {
        'user' => $provider->user['TIME'] = '12:01:00',
        'lookalike' => $provider->lookalike = 'dns',
        'foreign' => $provider->foreignComponent = 'mail',
        'web', 'mail' => $provider->suspendedComponent = $conflict,
    };
    expect(fn () => $adapter->provisionWithCheckpoint($account, 'domain', $identity, $checkpoint))->toThrow(Server_Exception::class, $error)
        ->and($provider->writes)->toBe(['v-add-user']);
})->with([
    ['user', 'user or requested domain changed'],
    ['lookalike', 'different or incomplete record'],
    ['foreign', 'another owner'],
    ['web', 'did not report an active web domain'],
    ['mail', 'did not report an active mail domain'],
]);
