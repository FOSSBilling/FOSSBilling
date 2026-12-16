<?php

declare(strict_types=1);

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

// cspell:words usertype

function invokeDirectadminParseResponse(FOSSBilling\Extension\Manager\Directadmin\Directadmin $manager, string $data): array
{
    $reflection = new ReflectionClass($manager);
    $method = $reflection->getMethod('parseResponse');

    return $method->invokeArgs($manager, [$data]);
}

function createDirectadminManager(HttpClientInterface $httpClient, array $options = []): FOSSBilling\Extension\Manager\Directadmin\Directadmin
{
    return new class($options + ['host' => 'directadmin.example.com', 'username' => 'admin', 'password' => 'secret'], $httpClient) extends FOSSBilling\Extension\Manager\Directadmin\Directadmin {
        public function __construct(array $options, private readonly HttpClientInterface $httpClient)
        {
            parent::__construct($options);
        }

        public function getHttpClient(): HttpClientInterface
        {
            return $this->httpClient;
        }
    };
}

beforeEach(function (): void {
    $this->manager = new FOSSBilling\Extension\Manager\Directadmin\Directadmin([
        'host' => 'directadmin.example.com',
        'username' => 'admin',
        'password' => 'secret',
    ]);
});

test('parseResponse decodes the fully-terminated apostrophe entity without a trailing semicolon', function (): void {
    $result = invokeDirectadminParseResponse($this->manager, 'name=O&#39;Brien');

    expect($result['name'])->toBe("O'Brien");
});

test('parseResponse decodes the legacy unterminated apostrophe entity', function (): void {
    $result = invokeDirectadminParseResponse($this->manager, 'name=O&#39Brien');

    expect($result['name'])->toBe("O'Brien");
});

test('password changes keep credentials in the POST body', function (): void {
    $requests = [];
    $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
        $requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

        return new MockResponse('error=0');
    });
    $manager = createDirectadminManager($httpClient);
    $account = (new FOSSBilling\Core\Extension\Contract\Server\Account())->setUsername('example');
    $password = 'test-password@123';

    expect($manager->changeAccountPassword($account, $password))->toBeTrue()
        ->and($requests)->toHaveCount(1)
        ->and($requests[0]['method'])->toBe('POST')
        ->and(parse_url($requests[0]['url'], PHP_URL_QUERY))->toBeNull();

    parse_str($requests[0]['options']['body'], $fields);
    expect($fields)->toBe(['username' => 'example', 'passwd' => $password, 'passwd2' => $password]);
});

test('failed password changes do not expose credentials in logs or transport errors', function (): void {
    $httpClient = new MockHttpClient(static fn (string $method, string $url): MockResponse => new MockResponse('', [
        'error' => 'Could not connect to server for "' . $url . '".',
    ]));
    $manager = createDirectadminManager($httpClient);
    $logger = new Tests\Helpers\TestLogger();
    $manager->setLog($logger);
    $password = 'test-password@123';

    try {
        $manager->changeAccountPassword((new FOSSBilling\Core\Extension\Contract\Server\Account())->setUsername('example'), $password);
        test()->fail('Expected a transport error');
    } catch (FOSSBilling\Core\Extension\Contract\Server\Exception $exception) {
        expect($exception->getMessage())->toContain('Could not connect to server')
            ->not->toContain($password)
            ->not->toContain(urlencode($password))
            ->not->toContain('passwd=');
    }

    $logs = json_encode($logger->calls, JSON_THROW_ON_ERROR);
    expect($logs)->not->toContain($password)
        ->not->toContain(urlencode($password))
        ->not->toContain('passwd=');
});

test('GET requests retain query parameters', function (): void {
    $requests = [];
    $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
        $requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

        return new MockResponse('suspended=no');
    });
    $manager = createDirectadminManager($httpClient);
    $method = (new ReflectionClass($manager))->getMethod('request');

    expect($method->invoke($manager, 'API_SHOW_USER_CONFIG', ['user' => 'example'], false))
        ->toBe(['suspended' => 'no'])
        ->and($requests[0]['method'])->toBe('GET')
        ->and(parse_url($requests[0]['url'], PHP_URL_QUERY))->toBe('user=example');
});

test('modifyAccount sends custom package values to DirectAdmin', function (): void {
    $requests = [];
    $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
        $requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

        return new MockResponse('');
    });
    $manager = createDirectadminManager($httpClient);
    $package = (new FOSSBilling\Core\Extension\Contract\Server\Package())
        ->setBandwidth('1024')
        ->setQuota('2048')
        ->setMaxDomains('3')
        ->setMaxSubdomains('4')
        ->setMaxParkedDomains('5')
        ->setMaxFtp('6')
        ->setMaxSql('7')
        ->setMaxPop('8')
        ->setCustomValues([
            'aftp' => '1',
            'catchall' => 'false',
            'cgi' => 'yes',
            'cron' => 'true',
            'nemailf' => '5',
            'nemailml' => 'unlimited',
            'nemailr' => '7',
            'php' => 'on',
            'spam' => 'false',
            'ssh' => '1',
            'ssl' => 'yes',
        ]);
    $account = (new FOSSBilling\Core\Extension\Contract\Server\Account())
        ->setUsername('example')
        ->setNs1('ns1.example.com')
        ->setNs2('ns2.example.com')
        ->setPackage($package);

    expect($manager->modifyAccount($account))->toBeTrue()
        ->and($requests)->toHaveCount(1);

    parse_str($requests[0]['options']['body'], $fields);

    expect($fields)->toMatchArray([
        'action' => 'customize',
        'aftp' => 'ON',
        'catchall' => 'OFF',
        'cgi' => 'ON',
        'cron' => 'ON',
        'dnscontrol' => 'ON',
        'nemailf' => '5',
        'nemailml' => 'unlimited',
        'nemailr' => '7',
        'php' => 'ON',
        'spam' => 'OFF',
        'ssh' => 'ON',
        'ssl' => 'ON',
        'sysinfo' => 'ON',
        'unemailml' => 'ON',
        'user' => 'example',
    ]);
});

test('modifyAccount honors explicit false DNS and system information permissions', function (): void {
    $requests = [];
    $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
        $requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

        return new MockResponse('');
    });
    $manager = createDirectadminManager($httpClient);
    $package = (new FOSSBilling\Core\Extension\Contract\Server\Package())->setCustomValues([
        'dnscontrol' => 'false',
        'sysinfo' => '0',
    ]);
    $account = (new FOSSBilling\Core\Extension\Contract\Server\Account())
        ->setUsername('example')
        ->setPackage($package);

    expect($manager->modifyAccount($account))->toBeTrue();

    parse_str($requests[0]['options']['body'], $fields);

    expect($fields['dnscontrol'])->toBe('OFF')
        ->and($fields['sysinfo'])->toBe('OFF');
});

test('suspendAccount sends the suspension reason to DirectAdmin', function (): void {
    $requests = [];
    $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
        $requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

        return new MockResponse(str_contains($url, 'CMD_API_SHOW_USER_CONFIG') ? 'suspended=no' : '');
    });
    $manager = createDirectadminManager($httpClient);
    $account = (new FOSSBilling\Core\Extension\Contract\Server\Account())
        ->setUsername('example')
        ->setNote('Non-payment');

    expect($manager->suspendAccount($account))->toBeTrue()
        ->and($requests)->toHaveCount(2);

    parse_str($requests[1]['options']['body'], $fields);

    expect($requests[1]['method'])->toBe('POST')
        ->and($requests[1]['url'])->toContain('CMD_API_SELECT_USERS')
        ->and($fields['reason'])->toBe('billing')
        ->and($fields['details'])->toBe('Non-payment');
});

test('suspendAccount maps a custom suspension note to other', function (): void {
    $requests = [];
    $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
        $requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

        return new MockResponse(str_contains($url, 'CMD_API_SHOW_USER_CONFIG') ? 'suspended=no' : '');
    });
    $manager = createDirectadminManager($httpClient);
    $account = (new FOSSBilling\Core\Extension\Contract\Server\Account())
        ->setUsername('example')
        ->setNote('Terms of service violation');

    expect($manager->suspendAccount($account))->toBeTrue();

    parse_str($requests[1]['options']['body'], $fields);

    expect($fields['reason'])->toBe('other')
        ->and($fields['details'])->toBe('Terms of service violation');
});

test('suspendAccount omits an empty suspension reason and details', function (?string $reason): void {
    $requests = [];
    $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
        $requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

        return new MockResponse(str_contains($url, 'CMD_API_SHOW_USER_CONFIG') ? 'suspended=no' : '');
    });
    $manager = createDirectadminManager($httpClient);
    $account = (new FOSSBilling\Core\Extension\Contract\Server\Account())
        ->setUsername('example')
        ->setNote($reason);

    expect($manager->suspendAccount($account))->toBeTrue()
        ->and($requests)->toHaveCount(2);

    parse_str($requests[1]['options']['body'], $fields);

    expect($fields)->not->toHaveKey('reason')
        ->not->toHaveKey('details');
})->with([null, '']);

test('suspendAccount fetches account info with a GET request', function (): void {
    $requests = [];
    $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
        $requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

        return new MockResponse(str_contains($url, 'CMD_API_SHOW_USER_CONFIG') ? 'suspended=no' : '');
    });
    $manager = createDirectadminManager($httpClient);
    $account = (new FOSSBilling\Core\Extension\Contract\Server\Account())->setUsername('example');

    expect($manager->suspendAccount($account))->toBeTrue()
        ->and($requests[0]['method'])->toBe('GET')
        ->and($requests[0]['url'])->toContain('CMD_API_SHOW_USER_CONFIG');

    parse_str((string) parse_url($requests[0]['url'], PHP_URL_QUERY), $query);
    expect($query)->toBe(['user' => 'example']);
});

test('user packages are fetched with a GET request', function (): void {
    $requests = [];
    $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
        $requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

        return new MockResponse('error=0&list%5B%5D=package1&list%5B%5D=package2');
    });
    $manager = createDirectadminManager($httpClient);
    $method = (new ReflectionClass($manager))->getMethod('getUserPackages');

    expect($method->invoke($manager))->toBe(['package1', 'package2'])
        ->and($requests[0]['method'])->toBe('GET')
        ->and(parse_url($requests[0]['url'], PHP_URL_PATH))->toBe('/CMD_API_PACKAGES_USER')
        ->and($requests[0]['url'])->not->toContain('?');
});

function directadminProvisioningAccount(bool $reseller = false): FOSSBilling\Core\Extension\Contract\Server\Account
{
    return (new FOSSBilling\Core\Extension\Contract\Server\Account())
        ->setUsername('example')
        ->setDomain('example.com')
        ->setPassword('test-password')
        ->setReseller($reseller)
        ->setClient((new FOSSBilling\Core\Extension\Contract\Server\Client())->setEmail('client@example.com'))
        ->setPackage((new FOSSBilling\Core\Extension\Contract\Server\Package())->setName('standard'));
}

test('DirectAdmin preflight rejects an existing account', function (): void {
    $manager = createDirectadminManager(new MockHttpClient(new MockResponse(
        'username=example&domain=example.com&creator=admin&usertype=user&package=standard',
    )));

    expect(fn (): bool => $manager->prepareAccountCreation(directadminProvisioningAccount()))->toThrow(FOSSBilling\Core\Extension\Contract\Server\Exception::class, 'already exists');
});

test('DirectAdmin recovers a matching account without repeating creation', function (bool $reseller, string $package): void {
    $lookups = [];
    $httpClient = new MockHttpClient(function (string $method, string $url) use (&$lookups, $reseller, $package): MockResponse {
        expect($method)->toBe('GET');
        $command = basename((string) parse_url($url, PHP_URL_PATH));
        $lookups[] = $command;

        return new MockResponse(match ($command) {
            'CMD_API_SHOW_USER_CONFIG' => http_build_query([
                'username' => 'example', 'domain' => 'example.com', 'creator' => 'admin',
                'usertype' => $reseller ? 'reseller' : 'user', 'package' => $package,
                'quota' => '100', 'bandwidth' => 'unlimited',
            ]),
            'CMD_API_DOMAIN_OWNERS' => 'example.com=example',
            'CMD_API_PACKAGES_USER', 'CMD_API_PACKAGES_RESELLER' => 'error=0',
        });
    });
    $manager = createDirectadminManager($httpClient);
    $account = directadminProvisioningAccount($reseller);
    $account->getPackage()->setQuota('0100.00')->setBandwidth('unlimited');

    $manager->resumeAccountProvisioning($account, 'create');

    expect($lookups)->toContain('CMD_API_SHOW_USER_CONFIG', 'CMD_API_DOMAIN_OWNERS');
    if ($package === 'custom') {
        expect($lookups)->toContain($reseller ? 'CMD_API_PACKAGES_RESELLER' : 'CMD_API_PACKAGES_USER');
    }
})->with([[false, 'standard'], [true, 'standard'], [false, 'custom'], [true, 'custom']]);

test('DirectAdmin does not write when a lookup is unverifiable or describes a different account', function (string $config, string $domainOwner, bool $namedPackageExists = true): void {
    $httpClient = new MockHttpClient(static fn (string $method, string $url): MockResponse => new MockResponse(match (basename((string) parse_url($url, PHP_URL_PATH))) {
        'CMD_API_SHOW_USER_CONFIG' => $config,
        'CMD_API_USER_EXISTS' => 'error=0&exists=1',
        'CMD_API_DOMAIN_OWNERS' => $domainOwner,
        'CMD_API_PACKAGES_USER' => $namedPackageExists ? 'list%5B%5D=standard' : '',
    }));
    $manager = createDirectadminManager($httpClient);
    $account = directadminProvisioningAccount();
    $account->getPackage()->setQuota('100');

    expect(fn () => $manager->resumeAccountProvisioning($account, 'create'))->toThrow(FOSSBilling\Core\Extension\Contract\Server\Exception::class);
})->with([
    'partial record' => ['username=example&domain=example.com', 'example.com=example'],
    'wrong creator' => ['username=example&domain=example.com&creator=someone&usertype=user&package=standard', 'example.com=example'],
    'wrong account type' => ['username=example&domain=example.com&creator=admin&usertype=reseller&package=standard', 'example.com=example'],
    'wrong package' => ['username=example&domain=example.com&creator=admin&usertype=user&package=other', 'example.com=example'],
    'wrong custom limit' => ['username=example&domain=example.com&creator=admin&usertype=user&package=custom&quota=25', 'example.com=example', false],
    'missing custom limit' => ['username=example&domain=example.com&creator=admin&usertype=user&package=custom', 'example.com=example', false],
    'domain conflict' => ['username=example&domain=example.com&creator=admin&usertype=user&package=standard', 'example.com=someone'],
    'provider error' => ['error=1&text=Internal+error', 'error=1&text=Cannot+find+that+domain'],
    'admin cannot read existing account' => ['error=1&text=Unable+to+show+user&details=Error+reading+their+user+files', 'error=1&text=Cannot+find+that+domain'],
]);

test('DirectAdmin retries only the saved identity and requires an explicit create success', function (bool $reseller, string $reply, bool $success): void {
    $creates = [];
    $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$creates, $reseller, $reply): MockResponse {
        $command = basename((string) parse_url($url, PHP_URL_PATH));
        if ($method === 'POST') {
            parse_str($options['body'], $fields);
            $creates[] = [$command, $fields];

            return new MockResponse($reply);
        }

        return new MockResponse(match ($command) {
            'CMD_API_SHOW_USER_CONFIG' => $reseller
                ? 'error=1&text=Unable+to+show+user&details=Error+reading+their+user+files'
                : 'error=1&text=Cannot+show+user&details=You+don%27t+have+control+over+that+user',
            'CMD_API_USER_EXISTS' => 'error=0&exists=0',
            'CMD_API_DOMAIN_OWNERS' => 'error=1&text=Cannot+find+that+domain&details=',
            'CMD_API_PACKAGES_USER', 'CMD_API_PACKAGES_RESELLER' => 'list%5B%5D=standard',
            'CMD_API_SHOW_RESELLER_IPS' => 'list%5B%5D=2001%3Adb8%3A%3A10',
        });
    });
    $manager = createDirectadminManager($httpClient);
    $account = directadminProvisioningAccount($reseller);

    expect($manager->prepareAccountCreation($account))->toBeTrue();
    if ($success) {
        $manager->resumeAccountProvisioning($account, 'create');
    } else {
        expect(fn () => $manager->resumeAccountProvisioning($account, 'create'))->toThrow(FOSSBilling\Core\Extension\Contract\Server\Exception::class);
    }

    expect($creates)->toHaveCount(1)
        ->and($creates[0][0])->toBe($reseller ? 'CMD_API_ACCOUNT_RESELLER' : 'CMD_API_ACCOUNT_USER')
        ->and($creates[0][1])->toMatchArray([
            'username' => 'example', 'domain' => 'example.com', 'package' => 'standard',
            'ip' => $reseller ? 'shared' : '2001:db8::10', 'notify' => 'no',
        ]);
})->with([
    'user success' => [false, 'error=0', true],
    'reseller success' => [true, 'error=0', true],
    'existing domain' => [false, 'error=1&text=Cannot+Create+Account&details=That+domain+already+exists', false],
    'existing username' => [false, 'error=1&text=Cannot+Create+Account&details=That+username+already+exists+on+the+system', false],
    'uncertain response' => [false, '', false],
]);

test('DirectAdmin brackets IPv6 literals in panel and API URLs', function (string $host): void {
    $manager = createDirectadminManager(new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
        expect($url)->toBe('https://[2001:db8::10]:2222/CMD_API_LOGIN_KEYS');
        parse_str($options['body'], $fields);
        expect($fields['redirect-url'])->toBe('https://[2001:db8::10]:2222');

        return new MockResponse(http_build_query(['error' => '0', 'details' => 'https://login.example.com']));
    }), ['host' => $host, 'secure' => true]);

    expect($manager->getLoginUrl())->toBe('https://[2001:db8::10]:2222')
        ->and($manager->getLoginUrl(directadminProvisioningAccount()))->toBe('https://login.example.com');
})->with(['2001:db8::10', '[2001:db8::10]']);
