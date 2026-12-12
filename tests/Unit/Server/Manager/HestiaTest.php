<?php

declare(strict_types=1);

use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

test('Hestia rejects missing hostnames during initialization', function (array $config): void {
    expect(fn () => new FOSSBilling\Extension\Manager\Hestia\Hestia($config))->toThrow(
        FOSSBilling\Core\Extension\Contract\Server\Exception::class,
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
        ? new MockResponse('{"admin":{"ROLE":"admin"}}', ['response_headers' => ['Hestia-Exit-Code: 0']])
        : new MockResponse('0');
    $client = new MockHttpClient($response);
    $manager = new class($client, $host, $port, $async) extends FOSSBilling\Extension\Manager\Hestia\Hestia {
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
    public ?array $user = null;
    public array $domains = [];
    public bool $createDomain = true;
    public bool $missingUsers = false;
    public ?string $loseResponse = null;
    public ?string $denyCommand = null;

    public function adapter(bool $async = true, array $credentials = ['username' => 'access-id', 'accesshash' => 'access-secret']): FOSSBilling\Extension\Manager\Hestia\Hestia
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            parse_str($options['body'], $params);
            $command = $params['cmd'];
            if ($command === $this->denyCommand) {
                return $this->response('Permission denied', 10, 401);
            }

            return match ($command) {
                'v-list-user' => $this->user === null ? $this->response('Does not exist', 3, 400) : $this->response(['example' => $this->user]),
                'v-list-users' => $this->missingUsers ? $this->response('Does not exist', 3, 400) : $this->response([]),
                'v-list-dns-domain', 'v-list-mail-domain' => isset($this->domains[$command])
                    ? $this->response([$params['arg2'] => $this->domains[$command]]) : $this->response('Does not exist', 3, 400),
                'v-add-user', 'v-add-domain' => $this->write($params),
                default => throw new LogicException('Unexpected Hestia command: ' . $command),
            };
        });

        return new class($http, $async, $credentials) extends FOSSBilling\Extension\Manager\Hestia\Hestia {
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

    public function account(): FOSSBilling\Core\Extension\Contract\Server\Account
    {
        return (new FOSSBilling\Core\Extension\Contract\Server\Account())
            ->setUsername('example')->setPassword('test-password')->setDomain('example.com')
            ->setClient((new FOSSBilling\Core\Extension\Contract\Server\Client())->setEmail('client@example.com'))
            ->setPackage((new FOSSBilling\Core\Extension\Contract\Server\Package())->setName('default'));
    }

    private function write(array $params): MockResponse
    {
        $command = $params['cmd'];
        $this->writes[] = $command;

        if ($command === 'v-add-user') {
            $this->user = [
                'PACKAGE' => $params['arg4'], 'CONTACT' => $params['arg3'], 'ROLE' => 'user', 'SUSPENDED' => 'no',
                'DATE' => '2026-01-01', 'TIME' => '12:00:00', 'U_WEB_DOMAINS' => '0',
            ];
        } elseif ($this->createDomain) {
            $this->user['U_WEB_DOMAINS'] = '1';
        }

        if ($command === $this->loseResponse) {
            throw new TransportException('The response was lost');
        }

        return $this->response('0');
    }

    private function response(array|string $body, int $code = 0, int $status = 200): MockResponse
    {
        return new MockResponse(is_array($body) ? json_encode($body, JSON_THROW_ON_ERROR) : $body, [
            'http_code' => $status, 'response_headers' => ["Hestia-Exit-Code: $code"],
        ]);
    }
}

test('Hestia background provisioning is opt-in and checks permissions before writing', function (): void {
    $provider = new HestiaProvisioningFixture();
    $account = $provider->account();
    expect($provider->adapter(async: false)->prepareAccountCreation($account))->toBeFalse();

    $provider->denyCommand = 'v-list-user';
    expect(fn () => $provider->adapter()->prepareAccountCreation($account))->toThrow(FOSSBilling\Core\Extension\Contract\Server\Exception::class, 'API key cannot run v-list-user')
        ->and($provider->writes)->toBe([]);
});

test('Hestia reports a missing users response as a failed connection test', function (): void {
    $provider = new HestiaProvisioningFixture();
    $provider->missingUsers = true;

    expect($provider->adapter()->testConnection())->toBeFalse();
});

test('Hestia requires both key fields for background provisioning', function (array $credentials): void {
    $provider = new HestiaProvisioningFixture();
    $adapter = $provider->adapter(credentials: $credentials);
    expect(fn () => $adapter->testConnection())->toThrow(FOSSBilling\Core\Extension\Contract\Server\Exception::class, 'requires an access key ID and secret key')
        ->and(fn () => $adapter->prepareAccountCreation($provider->account()))->toThrow(FOSSBilling\Core\Extension\Contract\Server\Exception::class, 'requires an access key ID and secret key');
})->with([[['username' => 'admin']], [['accesshash' => 'legacy-hash']]]);

test('Hestia uses the stock command for domain setup and checks that it created a domain', function (bool $created): void {
    $provider = new HestiaProvisioningFixture();
    $provider->createDomain = $created;
    $adapter = $provider->adapter();
    $account = $provider->account();
    $steps = [];

    expect($adapter->prepareQueuedAccountCreation($account))->toBeTrue();
    $checkpoint = function (string $step) use (&$steps): void {
        $steps[] = $step;
    };
    $provision = fn () => $adapter->provisionWithCheckpoint($account, null, null, $checkpoint);
    if ($created) {
        $provision();
    } else {
        expect($provision)->toThrow(FOSSBilling\Core\Extension\Contract\Server\Exception::class, 'did not confirm domain setup');
    }

    expect($provider->writes)->toBe(['v-add-user', 'v-add-domain'])
        ->and($steps)->toBe(['hestia-domain', 'hestia-review']);
})->with(['domain created' => [true], 'no usable domain services' => [false]]);

test('Hestia offers confirmation after losing the response and never repeats the domain command', function (string $lostCommand): void {
    $provider = new HestiaProvisioningFixture();
    $provider->loseResponse = $lostCommand;
    $adapter = $provider->adapter();
    $account = $provider->account();
    $step = 'create';
    $identity = $context = null;
    $checkpoint = function (string $next, string $fingerprint, ?array $state = null) use (&$step, &$identity, &$context): void {
        [$step, $identity, $context] = [$next, $fingerprint, $state];
    };
    $provision = function () use ($adapter, $account, $checkpoint, &$step, &$identity, &$context): void {
        $adapter->provisionWithCheckpoint($account, $step, $identity, $checkpoint, $context);
    };

    expect($provision)->toThrow(TransportException::class);
    expect($provision)->toThrow(FOSSBilling\Core\Extension\Contract\Server\Exception::class, 'Confirm that setup is complete');
    expect($context['retry_action'])->toBe('confirm');
    $context['retry_approved'] = true;
    $account->getClient()->setEmail('updated@example.com');
    $provision();
    expect($provider->writes)->toBe($lostCommand === 'v-add-user' ? ['v-add-user'] : ['v-add-user', 'v-add-domain']);

    $provider->user['TIME'] = '12:10:00';
    expect($provision)->toThrow(FOSSBilling\Core\Extension\Contract\Server\Exception::class, 'user or requested domain changed');
})->with(['user create' => ['v-add-user'], 'domain create' => ['v-add-domain']]);

test('Hestia routes a verified legacy component checkpoint to staff review', function (array $components): void {
    $provider = new HestiaProvisioningFixture();
    $adapter = $provider->adapter();
    $account = $provider->account();
    $adapter->createAccount($account);
    $provider->writes = [];

    $identity = hash('sha256', json_encode(['example', $provider->user['DATE'], $provider->user['TIME'], 'example.com'], JSON_THROW_ON_ERROR));
    foreach ($components as $component) {
        $record = ['DATE' => '2026-01-01', 'TIME' => '12:05:00'];
        $provider->domains["v-list-$component-domain"] = $record;
        $identity = hash('sha256', json_encode([$identity, $record['DATE'], $record['TIME']], JSON_THROW_ON_ERROR));
    }
    $step = end($components) . '-created';
    $provider->denyCommand = 'v-list-' . $components[0] . '-domain';
    expect(fn () => $adapter->provisionWithCheckpoint($account, $step, $identity, static fn () => throw new LogicException('An unverified checkpoint cannot be reviewed')))
        ->toThrow(FOSSBilling\Core\Extension\Contract\Server\Exception::class, 'Legacy HestiaCP recovery requires permission to run ' . $provider->denyCommand);
    $provider->denyCommand = null;

    $checkpoint = function (string $step, string $identity, array $context): void {
        expect($step)->toBe('hestia-review')
            ->and($context['retry_action'])->toBe('confirm');
    };
    expect(fn () => $adapter->provisionWithCheckpoint($account, $step, $identity, $checkpoint))
        ->toThrow(FOSSBilling\Core\Extension\Contract\Server\Exception::class, 'Confirm that setup is complete');
    $provider->user['TIME'] = '12:10:00';
    expect(fn () => $adapter->provisionWithCheckpoint($account, $step, $identity, static fn () => throw new LogicException('A replacement user cannot be reviewed')))
        ->toThrow(FOSSBilling\Core\Extension\Contract\Server\Exception::class, 'user or requested domain changed')
        ->and($provider->writes)->toBe([]);
})->with(['DNS' => [['dns']], 'mail only' => [['mail']], 'DNS and mail' => [['dns', 'mail']]]);
