<?php

declare(strict_types=1);

use SimpleXMLElement;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\HttpClient\HttpClientInterface;

// cspell:ignore ipinfo ipmanage

function pleskManagerWithHttpClient(HttpClientInterface $client, array $config = []): FOSSBilling\Extension\Manager\Plesk\Plesk
{
    return new class($client, $config) extends FOSSBilling\Extension\Manager\Plesk\Plesk {
        public function __construct(private readonly HttpClientInterface $client, array $config)
        {
            parent::__construct($config + ['host' => 'plesk.example.com', 'username' => 'admin', 'password' => 'secret', 'secure' => true]);
        }

        public function getHttpClient(): HttpClientInterface
        {
            return $this->client;
        }
    };
}

beforeEach(function (): void {
    $this->account = (new FOSSBilling\Core\Extension\Contract\Server\Account())
        ->setUsername('example')
        ->setDomain('example.com')
        ->setIp('192.0.2.10')
        ->setPassword('secret')
        ->setClient(new FOSSBilling\Core\Extension\Contract\Server\Client())
        ->setPackage((new FOSSBilling\Core\Extension\Contract\Server\Package())->setName('Business Hosting'));
});

test('Plesk creates a subscription with the requested plan and package settings', function (): void {
    $this->account->getPackage()->setCustomValues(['nemailml' => '25', 'ssh' => 'on']);
    $client = new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
        $xml = simplexml_load_string($options['body']);
        $add = $xml->webspace->add;
        expect((string) $xml['version'])->toBe('1.6.9.1')
            ->and(array_keys((array) $add))->toBe(['gen_setup', 'hosting', 'limits', 'permissions', 'plan-name'])
            ->and((string) $add->gen_setup->htype)->toBe('vrt_hst')
            ->and((string) $add->{'plan-name'})->toBe('Business Hosting')
            ->and((string) $add->xpath('./hosting/vrt_hst/property[name="ftp_password"]/value')[0])->toBe('secret')
            ->and((string) $add->xpath('./limits/limit[name="max_maillists"]/value')[0])->toBe('25')
            ->and((string) $add->xpath('./permissions/permission[name="manage_not_chroot_shell"]/value')[0])->toBe('true');

        return new MockResponse('<packet><webspace><add><result><status>ok</status></result></add></webspace></packet>');
    });

    pleskManagerWithHttpClient($client)->setSubscription($this->account);
    expect($client->getRequestsCount())->toBe(1);
});

test('Plesk updates only the package limits and permissions on the primary domain', function (): void {
    $this->account->setReseller(true);
    $package = (new FOSSBilling\Core\Extension\Contract\Server\Package())->setQuota('500')->setCustomValues(['nemailml' => '0', 'cron' => '1']);
    $client = new MockHttpClient([
        new MockResponse('[{"id":7,"ascii_name":"example.com","base_domain_id":0}]'),
        static function (string $method, string $url, array $options): MockResponse {
            $data = json_decode($options['body'], true);
            expect($method)->toBe('PUT')->and($url)->toEndWith('/api/v2/domains/7')
                ->and(array_keys($data))->toBe(['limits', 'permissions'])
                ->and($data['limits']['disk_space'])->toBe(500 * 1024 * 1024)
                ->and($data['limits']['max_maillists'])->toBe(0)
                ->and($data['permissions']['manage_crontab'])->toBeTrue()
                ->and($data['permissions']['manage_maillists'])->toBeFalse();

            return new MockResponse('{"id":7}');
        },
    ]);

    expect(pleskManagerWithHttpClient($client)->changeAccountPackage($this->account, $package))->toBeTrue()
        ->and($client->getRequestsCount())->toBe(2);
});

test('Plesk single sign-on sends the client IP through REST', function (?string $explicitIp, string $expectedIp): void {
    $originalServer = $_SERVER;
    $originalTrustedProxies = Request::getTrustedProxies();
    $originalTrustedHeaderSet = Request::getTrustedHeaderSet();
    $client = new MockHttpClient(static function (string $method, string $url, array $options) use ($expectedIp): MockResponse {
        expect($method)->toBe('POST')
            ->and($url)->toBe('https://plesk.example.com:8443/api/v2/server/session')
            ->and(json_decode($options['body'], true))->toBe(['login' => 'example', 'user_ip' => $expectedIp]);

        return new MockResponse('{"id":"session-id"}', ['http_code' => 201]);
    });
    $manager = pleskManagerWithHttpClient($client)->setSsoClientIp($explicitIp);

    try {
        $_SERVER['REMOTE_ADDR'] = '10.0.0.2';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '8.8.8.8';
        Request::setTrustedProxies(['10.0.0.2'], Request::HEADER_X_FORWARDED_FOR);

        expect($manager->getLoginUrl($this->account))
            ->toBe('https://plesk.example.com:8443/enterprise/rsession_init.php?PLESKSESSID=session-id');
    } finally {
        $_SERVER = $originalServer;
        Request::setTrustedProxies($originalTrustedProxies, $originalTrustedHeaderSet);
    }
})->with([
    'trusted forwarded IP' => [null, '8.8.8.8'],
    'configured client IP' => ['192.0.2.7', '192.0.2.7'],
]);

test('Plesk validates REST and XML permissions with the configured TLS policy', function (): void {
    $operators = ['server', 'customer', 'reseller', 'service-plan', 'webspace'];
    $responses = [
        static function (string $method, string $url, array $options): MockResponse {
            expect($method)->toBe('GET')->and($url)->toEndWith('/api/v2/server')
                ->and($options['verify_peer'])->toBeTrue()->and($options['verify_host'])->toBeTrue();

            return new MockResponse('{"panel_version":"18.0.82"}');
        },
        ...array_map(static fn (string $operator): Closure => static function (string $method, string $url, array $options) use ($operator): MockResponse {
            expect($method)->toBe('POST')->and($url)->toEndWith('/enterprise/control/agent.php')
                ->and($options['body'])->toContain("<$operator><get>")
                ->and($options['verify_peer'])->toBeTrue()->and($options['verify_host'])->toBeTrue();
            $result = $operator === 'server' ? '<status>ok</status><gen_info/>' : '<status>error</status><errcode>1013</errcode>';

            return new MockResponse("<packet><$operator><get><result>$result</result></get></$operator></packet>");
        }, $operators),
    ];
    $client = new MockHttpClient($responses);

    expect(pleskManagerWithHttpClient($client, ['config' => ['async_provisioning' => true]])->testConnection())->toBeTrue()
        ->and($client->getRequestsCount())->toBe(6);
});

test('Plesk never treats an additional site as the subscription to delete', function (): void {
    $client = new MockHttpClient(new MockResponse('[{"id":7,"ascii_name":"example.com","base_domain_id":1}]'));
    $manager = pleskManagerWithHttpClient($client);

    expect(fn (): bool => $manager->deleteSubscription($this->account))->toThrow(FOSSBilling\Core\Extension\Contract\Server\Exception::class, 'matching subscription');
    expect($client->getRequestsCount())->toBe(1);
});

test('Plesk creates an inline reseller subscription with its own plan and an available IP', function (string $freeAddressXml, string $expectedIp): void {
    $this->account->setReseller(true);
    $planGuid = '244eeabe-de5a-83db-257d-43587c85f65d';
    $client = new MockHttpClient([
        static function (string $method, string $url, array $options) use ($freeAddressXml): MockResponse {
            expect($method)->toBe('POST')->and($url)->toEndWith('/api/v2/cli/ipmanage/call')
                ->and(json_decode($options['body'], true))->toBe(['params' => ['--xml-info'], 'fail_on_error' => true]);
            $inventory = '<ipinfo>'
                . '<ip><type>exclusive</type><ip_address>192.0.2.11</ip_address><clients>1</clients><hostings>0</hostings></ip>'
                . '<ip><type>exclusive</type><ip_address>192.0.2.12</ip_address><clients>0</clients><hostings>1</hostings></ip>'
                . $freeAddressXml . '</ipinfo>';

            return new MockResponse(json_encode(['code' => 0, 'stdout' => $inventory], JSON_THROW_ON_ERROR));
        },
        new MockResponse('<packet><reseller><add><result><status>ok</status></result></add></reseller></packet>'),
        new MockResponse('<packet><reseller><get><result><status>ok</status><id>7</id><data><gen-info><login>example</login></gen-info></data></result></get></reseller></packet>'),
        static function (string $method, string $url, array $options) use ($planGuid): MockResponse {
            $packet = new SimpleXMLElement($options['body']);
            $plan = $packet->{'service-plan'}->add;
            expect((string) $plan->{'owner-id'})->toBe('7')
                ->and((string) $plan->xpath('./permissions/permission[name="manage_quota"]/value')[0])->toBe('true');

            return new MockResponse("<packet><service-plan><add><result><status>ok</status><guid>$planGuid</guid></result></add></service-plan></packet>");
        },
        static function (string $method, string $url, array $options) use ($planGuid, $expectedIp): MockResponse {
            $packet = new SimpleXMLElement($options['body']);
            $subscription = $packet->webspace->add;
            expect((string) $subscription->gen_setup->ip_address)->toBe($expectedIp)
                ->and((string) $subscription->gen_setup->{'owner-id'})->toBe('7')
                ->and((string) $subscription->{'plan-guid'})->toBe($planGuid);

            return new MockResponse('<packet><webspace><add><result><status>ok</status></result></add></webspace></packet>');
        },
    ]);

    expect(pleskManagerWithHttpClient($client)->createAccount($this->account))->toBeTrue();
})->with([
    'free dedicated IPv6 address' => ['<ip><type>exclusive</type><ip_address>2001:db8::10</ip_address><clients>0</clients><hostings>0</hostings></ip>', '2001:db8::10'],
    'configured address when exclusive IPs are in use' => ['', '192.0.2.10'],
]);

test('Plesk retains the reseller address and plan when a partial subscription needs a retry', function (): void {
    $this->account->setReseller(true);
    $accountGuid = 'b47a8902-4ce9-4ad4-843e-23b08d507e2a';
    $planGuid = '244eeabe-de5a-83db-257d-43587c85f65d';
    $domainGuid = '6637ec24-8aa6-427e-9b09-e35104ebe251';
    $accountMarker = null;
    $plan = null;
    $subscriptionMarker = null;
    $partial = false;
    $subscriptionWrite = 'partial';
    $ipLookups = 0;
    $writes = [];
    $client = new MockHttpClient(
        static function (string $method, string $url, array $options) use ($accountGuid, $planGuid, $domainGuid, &$accountMarker, &$plan, &$subscriptionMarker, &$partial, &$subscriptionWrite, &$ipLookups, &$writes): MockResponse {
            if (str_ends_with($url, '/cli/ipmanage/call')) {
                ++$ipLookups;
                $inventory = '<ipinfo><ip><type>exclusive</type><ip_address>2001:db8::42</ip_address><clients>0</clients><hostings>0</hostings></ip></ipinfo>';

                return new MockResponse(json_encode(['code' => 0, 'stdout' => $inventory], JSON_THROW_ON_ERROR));
            }
            if ($method === 'GET') {
                return new MockResponse('[]');
            }
            $request = new SimpleXMLElement($options['body']);
            $resource = $request->children()[0];
            $operation = $resource->children()[0];
            $operator = $resource->getName();
            $action = $operation->getName();
            $response = '<status>error</status><errcode>1013</errcode>';
            if ($action === 'add') {
                $writes[] = $operator;
                $response = '<status>ok</status>';
                if ($operator === 'reseller') {
                    $accountMarker = (string) $operation->{'gen-info'}->{'external-id'};
                } elseif ($operator === 'service-plan') {
                    $plan = $operation;
                } else {
                    expect((string) $operation->gen_setup->ip_address)->toBe('2001:db8::42')
                        ->and((string) $operation->{'plan-guid'})->toBe($planGuid);
                    if ($subscriptionWrite === 'success') {
                        $subscriptionMarker = (string) $operation->gen_setup->{'external-id'};
                    } else {
                        $partial = $subscriptionWrite === 'partial';
                        $response = '<status>error</status><errcode>1007</errcode>';
                    }
                }
            } elseif ($operator === 'reseller' && $accountMarker !== null) {
                $response = "<status>ok</status><id>2</id><data><gen-info><login>example</login><status>0</status><guid>$accountGuid</guid><external-id>$accountMarker</external-id></gen-info></data>";
            } elseif ($operator === 'service-plan' && $plan !== null) {
                $name = isset($operation->filter->name) ? '<name>' . $plan->name . '</name>' : '';
                $response = "<status>ok</status><guid>$planGuid</guid><external-id>{$plan->{'external-id'}}</external-id>"
                    . $name . $plan->limits->asXML() . $plan->permissions->asXML();
            } elseif ($operator === 'webspace' && $partial && isset($operation->filter->name)) {
                $response = "<status>ok</status><data><gen_info><name>example.com</name><owner-id>2</owner-id><htype>none</htype><guid>$domainGuid</guid></gen_info></data>";
            } elseif ($operator === 'webspace' && $subscriptionMarker !== null) {
                $response = "<status>ok</status><data><gen_info><name>example.com</name><owner-id>2</owner-id><htype>vrt_hst</htype><status>0</status><dns_ip_address>203.0.113.5</dns_ip_address><guid>$domainGuid</guid><external-id>$subscriptionMarker</external-id></gen_info><hosting><vrt_hst><ip_address>2001:0db8:0:0:0:0:0:42</ip_address></vrt_hst></hosting><subscriptions><subscription><plan><plan-guid>$planGuid</plan-guid></plan></subscription></subscriptions></data>";
            }

            return new MockResponse("<packet><$operator><$action><result>$response</result></$action></$operator></packet>");
        },
    );
    $manager = pleskManagerWithHttpClient($client);
    $step = $identity = $context = null;
    $checkpoint = static function (string $nextStep, string $nextIdentity, array $nextContext) use (&$step, &$identity, &$context): void {
        $step = $nextStep;
        $identity = $nextIdentity;
        $context = $nextContext;
    };
    $provision = function () use ($manager, $checkpoint, &$step, &$identity, &$context): void {
        $manager->provisionWithCheckpoint($this->account, $step, $identity, $checkpoint, $context);
    };

    expect($provision)->toThrow(FOSSBilling\Core\Extension\Contract\Server\Exception::class, 'did not confirm the webspace create request')
        ->and($this->account->getIp())->toBe('192.0.2.10');
    $firstToken = $context['retry_token'];
    expect($provision)->toThrow(FOSSBilling\Core\Extension\Contract\Server\Exception::class, 'partial or conflicting');
    $partial = false;
    expect($provision)->toThrow(FOSSBilling\Core\Extension\Contract\Server\Exception::class, 'after an earlier request')
        ->and($writes)->toBe(['reseller', 'service-plan', 'webspace']);

    $context['retry_approved'] = true;
    $subscriptionWrite = 'reject';
    expect($provision)->toThrow(FOSSBilling\Core\Extension\Contract\Server\Exception::class, 'did not confirm the webspace create request')
        ->and($context['retry_token'])->not->toBe($firstToken)
        ->and($context)->not->toHaveKey('retry_approved');
    expect($provision)->toThrow(FOSSBilling\Core\Extension\Contract\Server\Exception::class, 'after an earlier request')
        ->and($writes)->toBe(['reseller', 'service-plan', 'webspace', 'webspace']);

    $context['retry_approved'] = true;
    $subscriptionWrite = 'success';
    $provision();
    expect($writes)->toBe(['reseller', 'service-plan', 'webspace', 'webspace', 'webspace'])
        ->and($ipLookups)->toBe(1)
        ->and($context['ip'])->toBe('2001:db8::42')
        ->and($this->account->getIp())->toBe('2001:db8::42')
        ->and($context['subscription'])->toBe($domainGuid)
        ->and($context)->not->toHaveKey('retry_token');
});
