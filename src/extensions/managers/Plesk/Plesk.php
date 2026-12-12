<?php

declare(strict_types=1);

namespace FOSSBilling\Extension\Manager\Plesk;

use FOSSBilling\Core\Utils\Normalizer;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;

/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license   http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */
class Plesk extends \FOSSBilling\Core\Extension\Contract\Server\Manager implements \FOSSBilling\Core\Extension\Contract\Server\SsoClientIpInterface, \FOSSBilling\Core\Extension\Contract\Server\ProvisioningCheckpointInterface
{
    private const array SUBSCRIPTION_DATASET = ['gen_info' => '', 'hosting-basic' => '', 'subscriptions' => ''];

    private ?string $_clientIp = null;
    private ?float $provisioningDeadline = null;

    public static function supportsResumableAccountCreation(): bool
    {
        return true;
    }

    public static function canResumeAccountCreation(#[\SensitiveParameter] array $options): bool
    {
        return !empty($options['secure']) && trim((string) ($options['username'] ?? '')) !== ''
            && (string) ($options['password'] ?? '') !== '' && trim((string) ($options['host'] ?? '')) !== '';
    }

    public function requiresSavedProvisioningPassword(): bool
    {
        return true;
    }

    public static function isResumableAccountCreationEnabled(array $config): bool
    {
        return Normalizer::normalizeBoolean($config['async_provisioning'] ?? false);
    }

    public static function newServerConfig(#[\SensitiveParameter] ?string $accesshash = null): array
    {
        return ['async_provisioning' => true];
    }

    public static function requiresProvisioningConnectionTest(): bool
    {
        return true;
    }

    public function prepareAccountCreation(\FOSSBilling\Core\Extension\Contract\Server\Account $account): bool
    {
        return self::isResumableAccountCreationEnabled($this->_config['config'] ?? []) && $this->prepareQueuedAccountCreation($account);
    }

    public function prepareQueuedAccountCreation(\FOSSBilling\Core\Extension\Contract\Server\Account $account): bool
    {
        $this->assertProvisioningConnectionSettings();

        return true;
    }

    private function assertProvisioningConnectionSettings(): void
    {
        if (trim((string) $this->_config['host']) === '') {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Enter a Plesk hostname before enabling background provisioning.');
        }
        if (!self::canResumeAccountCreation($this->_config)) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Plesk background provisioning requires HTTPS and administrator credentials.');
        }
    }

    public function provisionWithCheckpoint(\FOSSBilling\Core\Extension\Contract\Server\Account $account, ?string $step, ?string $identity, \Closure $checkpoint, ?array $context = null): void
    {
        \FOSSBilling\Core\Extension\Contract\Server\Exception::withoutTraceArguments(function () use ($account, $step, $identity, $checkpoint, $context): void {
            $this->provisioningDeadline = hrtime(true) / 1e9 + 120;

            try {
                $this->provisionPleskAccount($account, $step, $identity, $checkpoint, $context);
            } finally {
                $this->provisioningDeadline = null;
            }
        });
    }

    private function provisionPleskAccount(\FOSSBilling\Core\Extension\Contract\Server\Account $account, ?string $step, ?string $identity, \Closure $checkpoint, ?array $context): void
    {
        $this->prepareQueuedAccountCreation($account);
        $login = (string) $account->getUsername();
        $domain = idn_to_ascii(rtrim((string) $account->getDomain(), '.'));
        $role = $account->getReseller() ? 'reseller' : 'customer';
        if ($login === '' || !$domain || !filter_var($account->getIp(), FILTER_VALIDATE_IP)) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Plesk background provisioning requires a username, domain, and configured hosting IP address.');
        }
        $domain = strtolower($domain);
        $subscription = $this->createSubscriptionProps($account);
        $subscription['gen_setup']['name'] = $domain;
        $intent = $subscription;
        $intent['hosting']['vrt_hst']['property'] = array_filter(
            $intent['hosting']['vrt_hst']['property'],
            static fn (array $property): bool => $property['name'] !== 'ftp_password',
        );
        $expected = hash('sha256', json_encode([$role, $intent], JSON_THROW_ON_ERROR));

        if ($context === null) {
            if ($step !== null && $step !== 'create') {
                throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The Plesk provisioning checkpoint is incomplete. Review the hosting order.');
            }
            $plan = $role === 'customer' ? $this->pleskLookup('service-plan', 'name', (string) $subscription['plan-name'], []) : null;
            if ($role === 'customer' && $plan === null) {
                throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The configured Plesk hosting plan does not exist.');
            }
            $context = ['attempt' => Uuid::v4()->toRfc4122(), 'customer_plan' => $plan === null ? null : $this->pleskGuid($plan)];
            if ($role === 'reseller') {
                $context['ip'] = $this->selectResellerIp($account->getIp());
            }
            $checkpoint('plesk', $expected, $context);
        } elseif ($step !== 'plesk' || $identity === null || !hash_equals($identity, $expected)
            || !is_string($context['attempt'] ?? null) || !Uuid::isValid($context['attempt'])) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The Plesk provisioning details have changed. Restore the original hosting configuration before retrying.');
        }

        $hostingIp = $context['ip'] ?? $account->getIp();
        if (!is_string($hostingIp) || ($ip = inet_pton($hostingIp)) === false) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The Plesk provisioning checkpoint has an invalid hosting IP address. Review the hosting order.');
        }
        $subscription['gen_setup']['ip_address'] = $hostingIp;
        $subscription['hosting']['vrt_hst']['ip_address'] = $hostingIp;

        $save = static function (array $state) use ($checkpoint, $expected): void {
            $checkpoint('plesk', $expected, $state);
        };
        $attempt = Uuid::fromString($context['attempt']);
        $accountMarker = Uuid::v5($attempt, 'account')->toRfc4122();
        $section = $role === 'reseller' ? 'gen-info' : 'gen_info';
        if (!isset($context['account'])) {
            $otherRole = $role === 'reseller' ? 'customer' : 'reseller';
            if ($this->pleskLookup($otherRole, 'login', $login, ['dataset' => [$otherRole === 'reseller' ? 'gen-info' : 'gen_info' => '']]) !== null) {
                throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Another Plesk account already uses this username. Review it before retrying.');
            }
            if ($this->findDomains($domain) !== []) {
                throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('A Plesk site already uses this domain. Review it before retrying.');
            }
        }
        $props = array_filter($this->clientCreationProperties($account), static fn ($value): bool => $value !== null && $value !== '');
        // Keep the customer and reseller XML elements in their documented order.
        $props['external-id'] = $accountMarker;
        unset($props['description']);
        $remote = $this->provisionPleskResource($context, $save, 'account', $role, 'login', $login, $accountMarker,
            ['dataset' => [$section => '']], [$section => $props]);
        $accountId = (string) $remote->id;
        if (!ctype_digit($accountId) || (string) $remote->data->{$section}->login !== $login || (string) $remote->data->{$section}->status !== '0') {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Plesk did not confirm an active account for this hosting order.');
        }

        $planGuid = $context['customer_plan'] ?? null;
        if ($role === 'reseller') {
            $planMarker = Uuid::v5($attempt, 'plan')->toRfc4122();
            $properties = $this->resellerPlanProperties($accountId, $subscription, $planMarker);
            $plan = $this->provisionPleskResource($context, $save, 'plan', 'service-plan', 'name', $properties['name'], $planMarker,
                ['owner-id' => $accountId], $properties,
                function (\SimpleXMLElement $result) use ($properties): void {
                    $this->verifyPleskPlan($result, $properties);
                });
            $planGuid = $this->pleskGuid($plan);
        } else {
            $plan = $this->pleskLookup('service-plan', 'guid', (string) $planGuid, []);
            if ($plan === null || $this->pleskGuid($plan) !== $planGuid) {
                throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The original Plesk hosting plan is no longer available.');
            }
        }

        $subscriptionMarker = Uuid::v5($attempt, 'subscription')->toRfc4122();
        $subscription = $this->assignSubscriptionPlan($subscription, $accountId, $planGuid);
        $subscription['gen_setup']['external-id'] = $subscriptionMarker;
        $this->provisionPleskResource($context, $save, 'subscription', 'webspace', 'name', $domain, $subscriptionMarker,
            ['dataset' => self::SUBSCRIPTION_DATASET], $subscription,
            static function (\SimpleXMLElement $result) use ($accountId, $domain, $planGuid, $ip): void {
                $general = $result->data->gen_info;
                $planGuids = array_map(static fn (\SimpleXMLElement $node): string => (string) $node, $result->xpath('./data/subscriptions/subscription/plan/plan-guid') ?: []);
                $hostingIps = array_map(static fn (\SimpleXMLElement $node): string|false => inet_pton((string) $node), $result->xpath('./data/hosting/vrt_hst/ip_address') ?: []);
                if ((string) $general->{'owner-id'} !== $accountId || strtolower((string) $general->{'ascii-name'} ?: (string) $general->name) !== $domain
                    || (string) $general->htype !== 'vrt_hst' || (string) $general->status !== '0' || !in_array($ip, $hostingIps, true)
                    || $planGuids !== [$planGuid]) {
                    throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The Plesk subscription is incomplete or its owner, address, or plan differs. Check the subscription before retrying.');
                }
            });
        $account->setIp($hostingIp);
    }

    private function provisionPleskResource(array &$state, \Closure $save, string $stage, string $operator, string $key, string $name, string $marker, array $scope, array $properties, ?\Closure $verify = null): \SimpleXMLElement
    {
        $find = function () use ($operator, $key, $name, $marker, $scope): ?\SimpleXMLElement {
            $marked = $this->pleskLookup($operator, 'external-id', $marker, $scope);
            $named = $this->pleskLookup($operator, $key, $name, $scope);
            if ($marked === null && $named === null) {
                return null;
            }
            if ($marked === null || $named === null || $this->pleskGuid($marked) !== $this->pleskGuid($named) || $this->pleskExternalId($marked) !== $marker) {
                throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Plesk lists a partial or conflicting :resource:. Check it on the server before retrying.', [':resource:' => $operator]);
            }

            // Plesk may omit the plan name from the external-ID response.
            return $operator === 'service-plan' ? $named : $marked;
        };
        if (isset($state[$stage])) {
            $remote = $operator === 'service-plan' ? $find() : $this->pleskLookup($operator, 'guid', $state[$stage], $scope);
            if ($remote === null || $this->pleskGuid($remote) !== $state[$stage]
                || ($operator !== 'service-plan' && $this->pleskExternalId($remote) !== $marker)) {
                throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('A previously verified Plesk resource disappeared or changed. Check the hosting order before retrying.');
            }
            $verify?->__invoke($remote);

            return $remote;
        }

        $remote = $find();
        if ($remote === null) {
            if (($state['pending'] ?? null) === $stage && empty($state['retry_approved'])) {
                throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Plesk has no verified :resource: after an earlier request. Confirm the outcome before approving a retry.', [':resource:' => $operator]);
            }
            if (isset($state['pending']) && $state['pending'] !== $stage) {
                throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The pending Plesk operation no longer matches the hosting order.');
            }
            $state['pending'] = $stage;
            $state['retry_token'] = Uuid::v4()->toRfc4122();
            unset($state['retry_approved']);
            $save($state);
            $result = $this->pleskXmlRequest($operator, 'add', $properties);
            if ((string) $result->status !== 'ok') {
                throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Plesk did not confirm the :resource: create request (code :code:). The next attempt will check the result.', [':resource:' => $operator, ':code:' => (int) $result->errcode]);
            }
            $remote = $find();
            if ($remote === null) {
                throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Plesk did not return the newly created :resource:. Check the hosting order before retrying.', [':resource:' => $operator]);
            }
        }
        $verify?->__invoke($remote);
        $state[$stage] = $this->pleskGuid($remote);
        unset($state['pending'], $state['retry_token'], $state['retry_approved']);
        $save($state);

        return $remote;
    }

    private function resellerPlanProperties(string $accountId, #[\SensitiveParameter] array $subscription, string $marker): array
    {
        return [
            'name' => 'FOSSBilling ' . $marker,
            'owner-id' => $accountId,
            'limits' => $subscription['limits'],
            'hosting-type' => 'vrt_hst',
            'permissions' => $subscription['permissions'],
            'external-id' => $marker,
        ];
    }

    private function assignSubscriptionPlan(#[\SensitiveParameter] array $subscription, string $accountId, string $planGuid): array
    {
        unset($subscription['gen_setup']['owner-login'], $subscription['plan-name']);
        $subscription['gen_setup']['owner-id'] = $accountId;
        $subscription['plan-guid'] = $planGuid;

        return $subscription;
    }

    private function verifyPleskPlan(\SimpleXMLElement $result, array $properties): void
    {
        if ((string) $result->name !== $properties['name']) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The reseller hosting plan name differs from the requested plan. Review it before retrying.');
        }
        foreach (['limits' => 'limit', 'permissions' => 'permission'] as $group => $entry) {
            $reported = [];
            foreach ($result->xpath('./' . $group . '/' . $entry) ?: [] as $value) {
                $reported[(string) $value->name] = (string) $value->value;
            }
            foreach ($properties[$group][$entry] as $setting) {
                if (($reported[$setting['name']] ?? null) !== (string) $setting['value']) {
                    throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The reseller hosting plan settings on Plesk differ from the requested package. Review the plan before retrying.');
                }
            }
        }
    }

    private function pleskLookup(string $operator, string $key, string $value, array $scope): ?\SimpleXMLElement
    {
        $result = $this->pleskXmlRequest($operator, 'get', ['filter' => [$key => $value], ...$scope]);
        if ((string) $result->status === 'error' && (string) $result->errcode === '1013') {
            return null;
        }
        if ((string) $result->status !== 'ok') {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Plesk lookup for :resource: failed (code :code:). Check the server and its API permissions.', [':resource:' => $operator, ':code:' => (int) $result->errcode]);
        }

        return $result;
    }

    private function pleskGuid(\SimpleXMLElement $result): string
    {
        $guid = (string) ($result->guid ?? $result->data->gen_info->guid ?? $result->data->{'gen-info'}->guid ?? '');
        // Plesk plan GUIDs may use a non-RFC variant nibble.
        if (!preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i', $guid)) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Plesk did not return a valid resource GUID. Check the hosting order before retrying.');
        }

        return strtolower($guid);
    }

    private function pleskExternalId(\SimpleXMLElement $result): string
    {
        return (string) ($result->{'external-id'} ?? $result->data->gen_info->{'external-id'} ?? $result->data->{'gen-info'}->{'external-id'} ?? '');
    }

    private function pleskXmlRequest(string $operator, string $operation, #[\SensitiveParameter] array $properties): \SimpleXMLElement
    {
        $packet = new \SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><packet version="1.6.9.1"/>');
        $this->appendPleskXml($packet->addChild($operator)->addChild($operation), $properties);
        $body = $this->pleskRequest('POST', '/enterprise/control/agent.php', [
            'headers' => ['Content-Type' => 'text/xml', 'HTTP_AUTH_LOGIN' => $this->_config['username'], 'HTTP_AUTH_PASSWD' => $this->_config['password']],
            'body' => $packet->asXML(),
        ]);
        $xml = @simplexml_load_string($body, \SimpleXMLElement::class, LIBXML_NONET);
        $results = $xml === false ? [] : ($xml->xpath('./' . $operator . '/' . $operation . '/result | ./system') ?: []);
        if (count($results) !== 1) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Plesk did not return exactly one identifiable API result.');
        }

        return $results[0];
    }

    private function pleskRestRequest(string $method, string $path, #[\SensitiveParameter] ?array $payload = null): array
    {
        $options = [
            'auth_basic' => [$this->_config['username'], $this->_config['password']],
            'headers' => ['Accept' => 'application/json'],
        ];
        if ($payload !== null) {
            $options['json'] = $payload;
        }

        $data = json_decode($this->pleskRequest($method, '/api/v2' . $path, $options), true);
        if (!is_array($data)) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Plesk returned an invalid REST API response.');
        }

        return $data;
    }

    private function pleskRequest(string $method, string $path, #[\SensitiveParameter] array $options): string
    {
        $remaining = $this->provisioningDeadline === null ? 60 : $this->provisioningDeadline - hrtime(true) / 1e9;
        if ($remaining < 1) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The Plesk provisioning attempt reached its time limit. Retry to check the current state.');
        }
        $verify = Normalizer::normalizeBoolean($this->_config['config']['tls_verify'] ?? true, true);

        try {
            return $this->getHttpClient()->request($method, $this->pleskUrl('https') . $path, $options + [
                'timeout' => min(20, $remaining),
                'max_duration' => min(60, $remaining),
                'max_redirects' => 0,
                'verify_peer' => $verify,
                'verify_host' => $verify,
            ])->getContent();
        } catch (ExceptionInterface $exception) {
            if ($exception instanceof HttpExceptionInterface) {
                throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Plesk refused the API request (HTTP :code:). Check the server credentials and API permissions.', [':code:' => $exception->getResponse()->getStatusCode()]);
            }

            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Plesk did not return an API response. Check the HTTPS connection and TLS certificate settings.');
        }
    }

    private function pleskUrl(string $protocol): string
    {
        $host = (string) $this->_config['host'];
        $host = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? '[' . $host . ']' : $host;

        return $protocol . '://' . $host . ':' . $this->_config['port'];
    }

    private function requirePleskXmlSuccess(\SimpleXMLElement $result): void
    {
        if ((string) $result->status !== 'ok') {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Plesk refused the API request (code :code:).', [':code:' => (int) $result->errcode]);
        }
    }

    private function appendPleskXml(\SimpleXMLElement $parent, array $fields): void
    {
        foreach ($fields as $name => $value) {
            if (is_array($value)) {
                foreach (array_is_list($value) ? $value : [$value] as $children) {
                    $this->appendPleskXml($parent->addChild($name), $children);
                }
            } else {
                $parent->addChild($name, htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8'));
            }
        }
    }

    /**
     * Returns an array with a single key-value pair, where the key is 'label' and the value is 'Plesk'.
     *
     * @return string[] an array with a single key-value pair
     */
    public static function getForm(): array
    {
        return [
            'label' => 'Plesk',
        ];
    }

    #[\Override]
    public static function getSecretFields(): array
    {
        return ['username', 'password'];
    }

    public function init(): void
    {
        $this->_config['port'] = Normalizer::normalizePort($this->_config['port'] ?? null, 8443);
    }

    /**
     * Returns the login URL for a reseller account.
     * This method is a wrapper for the getLoginUrl method.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account|null $account the account for which the login URL should be retrieved
     *
     * @return string the login URL for the reseller account
     */
    public function getResellerLoginUrl(?\FOSSBilling\Core\Extension\Contract\Server\Account $account = null): string
    {
        return $this->getLoginUrl($account);
    }

    /**
     * Sets the visitor IP address the SSO session should be bound to.
     *
     * @param string|null $value the visitor IP address
     */
    public function setSsoClientIp(?string $value): static
    {
        $this->_clientIp = $value;

        return $this;
    }

    /**
     * Returns the login URL for a given account.
     * If an account is provided, a session is created for the account and the session ID is appended to the URL.
     * The session is bound to the visitor IP set via setSsoClientIp() when available.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account|null $account the account for which the login URL should be retrieved
     *
     * @return string the login URL for the account
     */
    public function getLoginUrl(?\FOSSBilling\Core\Extension\Contract\Server\Account $account = null): string
    {
        if ($account === null) {
            return $this->pleskUrl($this->_config['secure'] ? 'https' : 'http');
        }

        $clientIp = $this->_clientIp ?? Request::createFromGlobals()->getClientIp();
        $session = $this->pleskRestRequest('POST', '/server/session', array_filter([
            'login' => $account->getUsername(),
            'user_ip' => $clientIp,
        ], static fn ($value): bool => $value !== null));
        if (!is_string($session['id'] ?? null) || $session['id'] === '') {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Plesk did not return a login session.');
        }

        return $this->pleskUrl('https') . '/enterprise/rsession_init.php?PLESKSESSID=' . rawurlencode($session['id']);
    }

    public function testConnection(): bool
    {
        $background = self::isResumableAccountCreationEnabled($this->_config['config'] ?? []);
        if ($background) {
            $this->assertProvisioningConnectionSettings();
        }
        $this->provisioningDeadline = hrtime(true) / 1e9 + 20;

        try {
            $server = $this->pleskRestRequest('GET', '/server');
            if (empty($server['panel_version'])) {
                throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Plesk did not return server information.');
            }
            if ($background) {
                $this->testProvisioningPermissions();
            }
        } finally {
            $this->provisioningDeadline = null;
        }

        return true;
    }

    private function testProvisioningPermissions(): void
    {
        // Server information requires administrator rights. A reseller can get
        // the same not-found response as an administrator on recovery lookups.
        $server = $this->pleskXmlRequest('server', 'get', ['gen_info' => '']);
        if ((string) $server->status !== 'ok' || !isset($server->gen_info)) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Plesk background provisioning requires administrator XML API access (code :code:).', [':code:' => (int) $server->errcode]);
        }

        // An unused external ID exercises the same read permissions as recovery.
        $marker = Uuid::v4()->toRfc4122();
        $this->pleskLookup('customer', 'external-id', $marker, ['dataset' => ['gen_info' => '']]);
        $this->pleskLookup('reseller', 'external-id', $marker, ['dataset' => ['gen-info' => '']]);
        $this->pleskLookup('service-plan', 'external-id', $marker, []);
        $this->pleskLookup('webspace', 'external-id', $marker, ['dataset' => self::SUBSCRIPTION_DATASET]);
    }

    /**
     * Throws an exception indicating that account synchronization is not supported.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account the account to be synchronized
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception always throws an exception
     */
    public function synchronizeAccount(\FOSSBilling\Core\Extension\Contract\Server\Account $account): never
    {
        throw new \FOSSBilling\Core\Extension\Contract\Server\UnsupportedOperationException(':type: does not support :action:', [':type:' => 'Plesk', ':action:' => __trans('account synchronization')]);
    }

    /**
     * Creates an account on the Plesk server.
     * If the account is a reseller account, an exclusive IP address is assigned to the account if available.
     * A client is created for the account and a subscription is set for the client.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account the account to be created
     *
     * @return true if the account is successfully created
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if the client creation fails
     */
    public function createAccount(\FOSSBilling\Core\Extension\Contract\Server\Account $account): bool
    {
        $this->getLog()->info('Creating account ' . $account->getUsername());

        if ($account->getReseller()) {
            $account->setIp($this->selectResellerIp($account->getIp()));
        }

        $this->createClient($account);
        $this->setSubscription($account);

        return true;
    }

    /**
     * Sets a subscription for a given account.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account the account for which the subscription should be set
     */
    public function setSubscription(\FOSSBilling\Core\Extension\Contract\Server\Account $account): void
    {
        $this->getLog()->info('Setting subscription for account ' . $account->getUsername());
        $subscription = $this->createSubscriptionProps($account);
        if ($account->getReseller()) {
            $accountId = $this->clientId($account);
            $marker = Uuid::v4()->toRfc4122();
            $properties = $this->resellerPlanProperties($accountId, $subscription, $marker);
            $plan = $this->pleskXmlRequest('service-plan', 'add', $properties);
            $this->requirePleskXmlSuccess($plan);
            $subscription = $this->assignSubscriptionPlan($subscription, $accountId, $this->pleskGuid($plan));
        }

        $this->requirePleskXmlSuccess($this->pleskXmlRequest('webspace', 'add', $subscription));
    }

    /**
     * Suspends a given account.
     * The customer's status is set to 16, which is suspended.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account the account to be suspended
     * @param bool                                                $suspend Whether the account should be suspended. Defaults to true.
     *
     * @return bool the result of the API request to suspend the account
     */
    public function suspendAccount(\FOSSBilling\Core\Extension\Contract\Server\Account $account, bool $suspend = true): bool
    {
        $this->pleskRestRequest('PUT', $this->clientPath($account) . ($suspend ? '/suspend' : '/activate'));

        return true;
    }

    /**
     * Unsuspends a given account.
     * Set the customer's status to 0, which is active.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account the account to be unsuspended
     *
     * @return bool the result of the API request to unsuspend the account
     */
    public function unsuspendAccount(\FOSSBilling\Core\Extension\Contract\Server\Account $account): bool
    {
        return $this->suspendAccount($account, false);
    }

    public function cancelAccount(\FOSSBilling\Core\Extension\Contract\Server\Account $account): bool
    {
        $this->pleskRestRequest('DELETE', $this->clientPath($account));

        return true;
    }

    private function clientPath(\FOSSBilling\Core\Extension\Contract\Server\Account $account): string
    {
        return '/clients/' . $this->clientId($account);
    }

    private function clientId(\FOSSBilling\Core\Extension\Contract\Server\Account $account): string
    {
        // The REST client collection has no login filter.
        $operator = $account->getReseller() ? 'reseller' : 'customer';
        $section = $account->getReseller() ? 'gen-info' : 'gen_info';
        $login = (string) $account->getUsername();
        $client = $this->pleskLookup($operator, 'login', $login, ['dataset' => [$section => '']]);
        $id = (string) ($client->id ?? '');
        if (!ctype_digit($id) || (int) $id <= 0 || (string) $client->data->{$section}->login !== $login) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Plesk did not return the matching account.');
        }

        return $id;
    }

    public function changeAccountPackage(\FOSSBilling\Core\Extension\Contract\Server\Account $account, \FOSSBilling\Core\Extension\Contract\Server\Package $package): bool
    {
        $account->setPackage($package);
        $this->updateSubscription($account);

        return true;
    }

    /**
     * Updates the subscription for a given account.
     * Sends a request to the Plesk API to update the subscription for the account.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account the account for which the subscription should be updated
     */
    public function updateSubscription(\FOSSBilling\Core\Extension\Contract\Server\Account $account): void
    {
        $this->getLog()->info('Updating subscription for account ' . $account->getUsername());

        $this->pleskRestRequest('PUT', $this->subscriptionPath($account), $this->getPackageSettings($account));
    }

    /**
     * Changes the password of a given account.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account     the account for which the password should be changed
     * @param string                                              $newPassword the new password
     *
     * @return bool the result of the API request to change the password
     */
    public function changeAccountPassword(\FOSSBilling\Core\Extension\Contract\Server\Account $account, #[\SensitiveParameter] string $newPassword): bool
    {
        $this->getLog()->info('Changing password for account ' . $account->getUsername());

        $this->pleskRestRequest('PUT', $this->clientPath($account), ['password' => $newPassword]);

        return true;
    }

    /**
     * This is not implemented for Plesk.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account     the account for which the username should be changed
     * @param string                                              $newUsername the new username
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception always throws an exception
     */
    public function changeAccountUsername(\FOSSBilling\Core\Extension\Contract\Server\Account $account, string $newUsername): never
    {
        throw new \FOSSBilling\Core\Extension\Contract\Server\Exception(':type: does not support :action:', [':type:' => 'Plesk', ':action:' => __trans('username changes')]);
    }

    /**
     * Changes the domain of a given account.
     * The domain of the account is updated and a request is sent to the Plesk API to update the domain of the account.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account   the account for which the domain should be changed
     * @param string                                              $newDomain the new domain
     *
     * @return bool the result of the API request to change the domain
     */
    public function changeAccountDomain(\FOSSBilling\Core\Extension\Contract\Server\Account $account, string $newDomain): bool
    {
        $this->getLog()->info('Updating domain for account ' . $account->getUsername());

        $this->pleskRestRequest('PUT', $this->subscriptionPath($account), ['name' => $newDomain]);
        $account->setDomain($newDomain);

        return true;
    }

    /**
     * This is not implemented for Plesk.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account the account for which the IP should be changed
     * @param string                                              $newIp   the new IP address
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception always throws an exception
     */
    public function changeAccountIp(\FOSSBilling\Core\Extension\Contract\Server\Account $account, string $newIp): never
    {
        throw new \FOSSBilling\Core\Extension\Contract\Server\Exception(':type: does not support :action:', [':type:' => 'Plesk', ':action:' => __trans('changing the account IP')]);
    }

    public function deleteSubscription(\FOSSBilling\Core\Extension\Contract\Server\Account $account): bool
    {
        $this->pleskRestRequest('DELETE', $this->subscriptionPath($account));

        return true;
    }

    private function subscriptionPath(\FOSSBilling\Core\Extension\Contract\Server\Account $account): string
    {
        $domain = idn_to_ascii(rtrim((string) $account->getDomain(), '.'));
        if ($domain !== false) {
            $domains = $this->findDomains($domain);
            // Additional sites are returned by this endpoint too, with a nonzero base domain ID.
            if (count($domains) === 1 && is_int($domains[0]['id'] ?? null) && $domains[0]['id'] > 0
                && ($domains[0]['base_domain_id'] ?? null) === 0 && strcasecmp($domains[0]['ascii_name'] ?? '', $domain) === 0) {
                return '/domains/' . $domains[0]['id'];
            }
        }

        throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Plesk did not return the matching subscription.');
    }

    private function findDomains(string $domain): array
    {
        return $this->pleskRestRequest('GET', '/domains?name=' . rawurlencode($domain));
    }

    private function selectResellerIp(?string $configuredIp): ?string
    {
        // The REST server IP list does not report client assignments or hosted sites.
        $result = $this->pleskRestRequest('POST', '/cli/ipmanage/call', ['params' => ['--xml-info'], 'fail_on_error' => true]);
        $output = $result['stdout'] ?? null;
        $inventory = is_string($output) ? @simplexml_load_string($output, \SimpleXMLElement::class, LIBXML_NONET) : false;
        if (($result['code'] ?? null) !== 0 || $inventory === false || $inventory->getName() !== 'ipinfo') {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Plesk did not return an identifiable IP address inventory.');
        }

        $ips = [];
        foreach ($inventory->ip as $entry) {
            $ip = (string) $entry->ip_address;
            if ((string) $entry->type === 'exclusive' && (string) $entry->clients === '0'
                && (string) $entry->hostings === '0' && filter_var($ip, FILTER_VALIDATE_IP)) {
                $ips[] = $ip;
            }
        }

        return $ips === [] ? $configuredIp : $ips[array_rand($ips)];
    }

    private function createClient(\FOSSBilling\Core\Extension\Contract\Server\Account $account): void
    {
        $operator = $account->getReseller() ? 'reseller' : 'customer';
        $section = $account->getReseller() ? 'gen-info' : 'gen_info';
        $props = $this->clientCreationProperties($account);
        $this->requirePleskXmlSuccess($this->pleskXmlRequest($operator, 'add', [$section => $props]));
    }

    private function clientCreationProperties(\FOSSBilling\Core\Extension\Contract\Server\Account $account): array
    {
        $client = $account->getClient();

        return [
            'cname' => $client->getCompany(),
            'pname' => $client->getFullname(),
            'login' => $account->getUsername(),
            'passwd' => $account->getPassword(),
            'phone' => $client->getTelephone(),
            'fax' => $client->getFax(),
            'email' => $client->getEmail(),
            'address' => $client->getAddress1(),
            'city' => $client->getCity(),
            'state' => $client->getState(),
            'description' => 'Created using FOSSBilling.',
        ];
    }

    private function getPackageSettings(\FOSSBilling\Core\Extension\Contract\Server\Account $account): array
    {
        $package = $account->getPackage();
        $mailingLists = $package->getCustomValue('nemailml');
        $mailingLists = is_numeric($mailingLists) ? (int) $mailingLists : 0;
        $bandwidth = $package->getBandwidth();
        $quota = $package->getQuota();
        $ssh = Normalizer::normalizeBoolean($package->getCustomValue('ssh'));

        return [
            'limits' => [
                'max_db' => (int) $package->getMaxSql(),
                'max_maillists' => $mailingLists,
                'max_box' => (int) $package->getMaxPop(),
                'max_traffic' => (is_numeric($bandwidth) ? (int) $bandwidth : 0) * 1024 * 1024,
                'disk_space' => (is_numeric($quota) ? (int) $quota : 0) * 1024 * 1024,
                'max_subdom' => (int) $package->getMaxSubdomains(),
                'max_subftp_users' => (int) $package->getMaxFtp(),
                'max_site' => (int) $package->getMaxDomains(),
            ],
            'permissions' => [
                'manage_subdomains' => (bool) $package->getMaxSubdomains(),
                'manage_dns' => true,
                'manage_crontab' => Normalizer::normalizeBoolean($package->getCustomValue('cron')),
                'manage_anonftp' => Normalizer::normalizeBoolean($package->getCustomValue('aftp')),
                'manage_sh_access' => $ssh,
                'manage_maillists' => $mailingLists > 0,
                'create_domains' => true,
                'manage_phosting' => true,
                'manage_quota' => (bool) $account->getReseller(),
                'manage_not_chroot_shell' => $ssh,
                'manage_domain_aliases' => true,
                'manage_subftp' => (bool) $package->getMaxFtp(),
                'manage_spamfilter' => Normalizer::normalizeBoolean($package->getCustomValue('spam')),
            ],
        ];
    }

    private function createSubscriptionProps(#[\SensitiveParameter] \FOSSBilling\Core\Extension\Contract\Server\Account $account): array
    {
        $settings = $this->getPackageSettings($account);

        return [
            'gen_setup' => [
                'name' => $account->getDomain(),
                'owner-login' => $account->getUsername(),
                'htype' => 'vrt_hst',
                'ip_address' => $account->getIp(),
            ],
            'hosting' => [
                'vrt_hst' => [
                    'property' => $this->xmlProperties([
                        'ftp_login' => $account->getUsername(),
                        'ftp_password' => $account->getPassword(),
                        'php' => true,
                        'ssl' => true,
                        'cgi' => true,
                    ]),
                    'ip_address' => $account->getIp(),
                ],
            ],
            'limits' => ['limit' => $this->xmlProperties($settings['limits'])],
            'permissions' => ['permission' => $this->xmlProperties($settings['permissions'])],
            'plan-name' => $account->getPackage()->getName(),
        ];
    }

    private function xmlProperties(#[\SensitiveParameter] array $values): array
    {
        $properties = [];
        foreach ($values as $name => $value) {
            $properties[] = ['name' => $name, 'value' => is_bool($value) ? ($value ? 'true' : 'false') : $value];
        }

        return $properties;
    }
}
