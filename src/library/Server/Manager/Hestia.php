<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license   http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */
class Server_Manager_Hestia extends Server_Manager implements Server_ProvisioningCheckpointInterface
{
    private const array DOMAIN_SERVICES = [
        'web' => 'web server',
        'dns' => 'dns server',
        'mail' => 'mail server',
    ];

    private ?array $preparedDomainServices = null;

    public static function supportsResumableAccountCreation(): bool
    {
        return true;
    }

    public static function isResumableAccountCreationEnabled(array $config): bool
    {
        return FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($config['async_provisioning'] ?? false);
    }

    public static function validateResumableAccountCreationCredentials(?string $username, ?string $accesshash): void
    {
        if (trim((string) $username) === '' || trim((string) $accesshash) === '') {
            throw Server_Exception::withoutTraceArguments(static fn (): Server_Exception => new Server_Exception('HestiaCP background provisioning requires an access key ID and secret key.'));
        }
    }

    /**
     * Return server manager parameters.
     */
    public static function getForm(): array
    {
        return [
            'label' => 'Hestia Control Panel',
            'form' => [
                'credentials' => [
                    'fields' => [
                        [
                            'name' => 'username',
                            'type' => 'text',
                            'label' => 'Access Key ID',
                            'placeholder' => 'ID for the access key you\'ve generated in Hestia.',
                            'required' => true,
                            'secret' => true,
                        ],
                        [
                            'name' => 'accesshash',
                            'type' => 'text',
                            'label' => 'Secret Key',
                            'placeholder' => 'Secret key for the access key you\'ve generated in Hestia',
                            'required' => true,
                            'secret' => true,
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * Method is called just after object construct is complete.
     * Add required parameters checks here.
     */
    public function init(): void
    {
        if (trim((string) ($this->_config['host'] ?? '')) === '') {
            throw new Server_Exception('The HestiaCP server hostname is missing. Please configure it in the server settings.');
        }
    }

    /**
     * Returns link to reseller account management.
     */
    public function getResellerLoginUrl(?Server_Account $account = null): string
    {
        return $this->getLoginUrl();
    }

    /**
     * Returns link to account management page.
     */
    public function getLoginUrl(?Server_Account $account = null): string
    {
        return 'https://' . $this->_config['host'] . ':' . $this->getPort() . '/';
    }

    public function getPort(): int
    {
        return FOSSBilling\Core\Utils\Normalizer::normalizePort($this->_config['port'] ?? null, 8083);
    }

    #[Override]
    public function generateUsername(string $domain): string
    {
        $processedDomain = strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $domain));
        $prefix = $this->_config['config']['userprefix'] ?? '';
        $username = $prefix . substr($processedDomain, 0, 7) . random_int(0, 9);

        // HestiaCP doesn't allow usernames to start with a number, so automatically append the letter 'a' to the start of a username that does.
        // See: https://github.com/hestiacp/hestiacp/pull/4195
        if (is_numeric(substr($username, 0, 1))) {
            $username = substr_replace($username, 'a', 0, 1);
        }

        return $username;
    }

    /**
     * This method is called to check if configuration is correct
     * and class can connect to server.
     *
     * @throws Server_Exception
     */
    public function testConnection(): bool
    {
        if (self::isResumableAccountCreationEnabled($this->_config['config'] ?? [])) {
            $this->enabledDomainServices();

            return true;
        }

        // Prepare POST query
        $postVars = [
            'cmd' => 'v-list-users',
            'arg1' => $this->_config['username'],
            'arg2' => $this->_config['password'],
        ];

        // Make request and check sys info
        $result = $this->request($postVars);
        if (intval($result) != 0) {
            throw new Server_Exception('Failed to connect to the :type: server. Please verify your credentials and configuration', [':type:' => 'HestiaCP']);
        }

        return true;
    }

    /**
     * Methods retrieves information from server, assign's new values to
     * cloned Server_Account object and returns it.
     */
    public function synchronizeAccount(Server_Account $account): Server_Account
    {
        $this->getLog()->info('Synchronizing account with server ' . $account->getUsername());

        // @example - retrieve username from server and set it to cloned object
        // $new->setUsername('newusername');
        return clone $account;
    }

    /**
     * Create new account on server.
     *
     * @return true
     *
     * @throws Server_Exception
     */
    public function createAccount(Server_Account $account): bool
    {
        if ($this->request($this->userCreateParameters($account)) !== 0) {
            throw new Server_Exception('Could not create the hosting user in HestiaCP. Check the server logs.');
        }

        if ($this->request($this->commandParameters('v-add-domain', [(string) $account->getUsername(), (string) $account->getDomain()])) !== 0) {
            if ($this->request($this->commandParameters('v-delete-user', [(string) $account->getUsername()])) !== 0) {
                throw new Server_Exception('HestiaCP could not remove the user after a domain setup error. Check the server logs.');
            }

            throw new Server_Exception('HestiaCP could not create the hosting domain. Check the server logs.');
        }

        return true;
    }

    public function prepareAccountCreation(Server_Account $account): bool
    {
        $this->preparedDomainServices = null;
        if (!self::isResumableAccountCreationEnabled($this->_config['config'] ?? [])) {
            return false;
        }

        return $this->prepareQueuedAccountCreation($account);
    }

    public function prepareQueuedAccountCreation(Server_Account $account): bool
    {
        $this->preparedDomainServices = $this->checkNewAccount($account);

        return true;
    }

    public function provisionWithCheckpoint(Server_Account $account, ?string $step, ?string $identity, Closure $checkpoint, ?array $context = null): void
    {
        $enabled = $step === null ? $this->preparedDomainServices : null;
        $this->preparedDomainServices = null;
        $username = (string) $account->getUsername();
        [$requestedDomain, $domain] = $this->provisioningDomainNames($account);

        if ($step === null || $step === 'create') {
            if ($step === 'create') {
                $enabled = $this->checkNewAccount($account);
            }

            $code = $this->provisioningWrite($this->userCreateParameters($account));
            if ($code === 4) {
                throw new Server_Exception('A HestiaCP user already exists for this username. Verify the user on the server before retrying.');
            }
            if ($code !== 0) {
                throw new Server_Exception('Could not create the hosting user in HestiaCP. Check the server logs.');
            }

            $user = $this->confirmedUser($account);
            if (!is_string($user['CONTACT'] ?? null) || strcasecmp($user['CONTACT'], (string) $account->getClient()->getEmail()) !== 0) {
                throw new Server_Exception('The HestiaCP user could not be confirmed for this order. Check the server before retrying.');
            }
            $accountIdentity = $this->accountIdentity($user, $username, $domain);
            $checkpoint('domain', $accountIdentity);
        } elseif (in_array($step, ['domain', 'dns-created', 'mail-created'], true) && $identity !== null) {
            $user = $this->confirmedUser($account);
            $accountIdentity = $this->accountIdentity($user, $username, $domain);
            if ($step === 'domain' && !hash_equals($identity, $accountIdentity)) {
                throw new Server_Exception('The HestiaCP user or requested domain changed during provisioning. Check the server before retrying.');
            }
        } else {
            throw new Server_Exception('Invalid HestiaCP provisioning checkpoint.');
        }

        $enabled ??= $this->enabledDomainServices();
        $domains = [];
        foreach ($this->requiredDomainComponents($user, $enabled) as $component) {
            $domains[$component] = $this->domainComponent($component, $username, $domain);
            if ($domains[$component] === null) {
                $this->assertDomainUnclaimed($component, $domain);
            }
        }

        // HestiaCP lists DNS and mail records before it finishes setting up BIND or Exim.
        $confirmedComponents = match ($step) {
            'dns-created' => ['dns'],
            'mail-created' => array_key_exists('dns', $domains) ? ['dns', 'mail'] : ['mail'],
            default => [],
        };
        $confirmedIdentity = $accountIdentity;
        foreach ($confirmedComponents as $component) {
            if (isset($domains[$component])) {
                $confirmedIdentity = $this->domainIdentity($confirmedIdentity, $component, $domains[$component]);
            }
        }
        if ($confirmedComponents !== [] && (!hash_equals($identity, $confirmedIdentity)
            || (array_key_exists('web', $domains) && $domains['web'] === null))) {
            throw new Server_Exception('The HestiaCP user or domain setup changed during provisioning. Check the server before retrying.');
        }
        foreach (['dns', 'mail'] as $component) {
            if (isset($domains[$component]) && !in_array($component, $confirmedComponents, true)) {
                throw new Server_Exception('HestiaCP lists a :component: domain whose creation was not confirmed. Review the domain on the server before retrying.', [':component:' => $component]);
            }
        }

        $webApplied = false;
        foreach ($domains as $component => $record) {
            if ($record !== null) {
                continue;
            }

            $args = [$username, $requestedDomain];
            if ($component === 'web') {
                // HestiaCP reloads the domain's PHP backend before saving the web record.
                $args = [...$args, '', 'yes'];
            } elseif ($component === 'dns') {
                // Leave the nameserver overrides empty and defer the reload until all records are present.
                $args = [...$args, $this->domainIp($username, $domains['web'] ?? null), ...array_fill(0, 8, ''), 'no'];
            } elseif ($component === 'mail') {
                // Keep HestiaCP's combined domain defaults and defer webmail reloads.
                $args = [...$args, 'no', 'yes', 'yes', '2048', 'no'];
            }
            $code = $this->provisioningWrite($this->commandParameters("v-add-$component-domain", $args));
            if ($component !== 'web' && $code !== 0) {
                throw new Server_Exception('HestiaCP did not confirm :component: domain creation. Review the domain on the server before retrying.', [':component:' => $component]);
            }
            $domains[$component] = in_array($code, [0, 4], true) ? $this->domainComponent($component, $username, $domain) : null;
            if ($domains[$component] === null) {
                if ($component === 'web' && $code === 4) {
                    throw new Server_Exception('HestiaCP reported a web domain conflict without a matching record. Check for a leftover web directory or configuration before retrying.');
                }

                throw new Server_Exception('Could not verify the HestiaCP :component: domain after creation. Check the server before retrying.', [':component:' => $component]);
            }
            if ($component === 'web' && $code === 0) {
                $webApplied = true;
            } elseif ($component !== 'web') {
                $confirmedIdentity = $this->domainIdentity($confirmedIdentity, $component, $domains[$component]);
                $checkpoint("$component-created", $confirmedIdentity);
            }
        }

        // The records may already exist after a failed reload or a lost response.
        foreach ($this->domainReloadCommands(array_keys($domains), $enabled, $webApplied) as $command) {
            if ($this->provisioningWrite($this->commandParameters($command, ['yes'])) !== 0) {
                throw new Server_Exception('HestiaCP could not apply the domain configuration using :command:. Check the server before retrying.', [':command:' => $command]);
            }
        }
    }

    private function checkNewAccount(Server_Account $account): array
    {
        $username = (string) $account->getUsername();
        if ($this->provisioningRead('v-list-user', [$username, 'json']) !== null) {
            throw new Server_Exception('A HestiaCP user already exists for this username. Verify the user on the server before retrying.');
        }

        $package = $this->provisioningPackage($account);
        $limits = $this->provisioningRecord('v-list-user-package', [$package, 'json'], $package);
        if ($limits === null) {
            throw new Server_Exception('The configured HestiaCP package does not exist.');
        }

        [, $domain] = $this->provisioningDomainNames($account);
        $enabled = $this->enabledDomainServices();
        $components = $this->requiredDomainComponents($limits, $enabled);
        foreach ($components as $component) {
            $this->assertDomainUnclaimed($component, $domain);
            if ($this->domainComponent($component, $username, $domain) !== null) {
                throw new Server_Exception('A HestiaCP domain record already exists. Verify the domain before activating this order.');
            }
            if ($component === 'dns') {
                $this->provisioningRead('v-list-user-ips', [$username, 'json']);
            }
        }

        // Check the key's reload permissions before account creation without restarting services.
        foreach ($this->domainReloadCommands($components, $enabled) as $command) {
            if ($this->provisioningWrite($this->commandParameters($command, ['no'])) !== 0) {
                throw new Server_Exception('Could not verify the HestiaCP :command: command.', [':command:' => $command]);
            }
        }

        return $enabled;
    }

    private function provisioningPackage(Server_Account $account): string
    {
        return $account->getPackage()->getName() ?: 'default';
    }

    /** @return array{string, string} The command argument and the name HestiaCP stores. */
    private function provisioningDomainNames(Server_Account $account): array
    {
        $domain = idn_to_ascii(trim((string) $account->getDomain(), '.'));
        if ($domain === false || $domain === '') {
            throw new Server_Exception('The HestiaCP hosting domain is invalid.');
        }

        $domain = strtolower($domain);

        // The create commands remove one leading www label. The lookups use the stored name.
        return [$domain, str_starts_with($domain, 'www.') ? substr($domain, 4) : $domain];
    }

    private function userCreateParameters(Server_Account $account): array
    {
        $client = $account->getClient();

        return $this->commandParameters('v-add-user', [
            (string) $account->getUsername(),
            (string) $account->getPassword(),
            (string) $client->getEmail(),
            $this->provisioningPackage($account),
            trim((string) $client->getFullName()),
        ]);
    }

    private function confirmedUser(Server_Account $account): array
    {
        $username = (string) $account->getUsername();
        $user = $this->provisioningRecord('v-list-user', [$username, 'json'], $username);
        if ($user === null || ($user['ROLE'] ?? null) !== 'user' || ($user['SUSPENDED'] ?? null) !== 'no'
            || ($user['PACKAGE'] ?? null) !== $this->provisioningPackage($account)) {
            throw new Server_Exception('The HestiaCP user could not be confirmed for this order. Check the server before retrying.');
        }

        return $user;
    }

    private function accountIdentity(array $user, string $username, string $domain): string
    {
        // HestiaCP sets DATE and TIME at account creation and rotates RKEY with the password.
        foreach (['DATE', 'TIME'] as $field) {
            if (!is_string($user[$field] ?? null) || $user[$field] === '') {
                throw new Server_Exception('The HestiaCP response did not identify the hosting user.');
            }
        }

        return hash('sha256', json_encode([$username, $user['DATE'], $user['TIME'], $domain], JSON_THROW_ON_ERROR));
    }

    private function domainIdentity(string $identity, string $component, array $record): string
    {
        if (!is_string($record['DATE'] ?? null) || $record['DATE'] === '' || !is_string($record['TIME'] ?? null) || $record['TIME'] === '') {
            throw new Server_Exception('The HestiaCP response did not identify the :component: domain. Check the server before retrying.', [':component:' => $component]);
        }

        return hash('sha256', json_encode([$identity, $record['DATE'], $record['TIME']], JSON_THROW_ON_ERROR));
    }

    private function enabledDomainServices(): array
    {
        $services = $this->provisioningJson('v-list-sys-services', ['json']);
        $enabled = array_column($services ?? [], 'SYSTEM');
        if ($enabled === []) {
            throw new Server_Exception('Could not determine which HestiaCP domain services are enabled.');
        }

        return $enabled;
    }

    /** @return list<string> */
    private function requiredDomainComponents(array $limits, array $enabled): array
    {
        $required = [];
        foreach (self::DOMAIN_SERVICES as $component => $service) {
            if (!in_array($service, $enabled, true)) {
                continue;
            }
            $limit = $limits[strtoupper($component) . '_DOMAINS'] ?? null;
            if (!is_string($limit) || ($limit !== 'unlimited' && !ctype_digit($limit))) {
                throw new Server_Exception('Could not verify the HestiaCP package domain limits.');
            }
            if ($limit === 'unlimited' || (int) $limit > 0) {
                $required[] = $component;
            }
        }
        if ($required === []) {
            throw new Server_Exception('The HestiaCP server and package do not allow any domains.');
        }

        return $required;
    }

    private function domainComponent(string $component, string $username, string $domain): ?array
    {
        $record = $this->provisioningRecord("v-list-$component-domain", [$username, $domain, 'json'], $domain);
        if ($record !== null && ($record['SUSPENDED'] ?? null) !== 'no') {
            throw new Server_Exception('HestiaCP did not report an active :component: domain. Verify the domain on the server before retrying.', [':component:' => $component]);
        }

        return $record;
    }

    /** @return list<string> */
    private function domainReloadCommands(array $components, array $enabled, bool $webApplied = false): array
    {
        $commands = [];
        $web = in_array('web', $components, true);
        $mail = in_array('mail', $components, true);
        if (($web && !$webApplied) || $mail) {
            $commands[] = 'v-restart-web';
            if (in_array('reverse proxy', $enabled, true)) {
                // HestiaCP may defer the actual proxy reload.
                $commands[] = 'v-restart-proxy';
            }
        }
        if (in_array('dns', $components, true)) {
            $commands[] = 'v-restart-dns';
        }

        return $commands;
    }

    private function assertDomainUnclaimed(string $component, string $domain): void
    {
        $owner = $this->provisioningRead('v-search-domain-owner', [$domain, $component]);
        if ($owner === null) {
            return;
        }

        // The search treats dots as wildcards. Verify the returned owner's exact record.
        $records = $this->provisioningJson("v-list-$component-domain", [$owner, $domain, 'json']);
        if (isset($records[$domain])) {
            throw new Server_Exception('HestiaCP reported another owner for the :component: domain. Verify the domain on the server before retrying.', [':component:' => $component]);
        }
    }

    private function domainIp(string $username, ?array $web): string
    {
        $ips = $this->provisioningJson('v-list-user-ips', [$username, 'json']) ?? [];
        $ip = $web['IP'] ?? null;
        if ($web === null) {
            $ipv4 = array_filter($ips, static fn ($address): bool => filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false, ARRAY_FILTER_USE_KEY);
            ksort($ipv4, SORT_STRING);
            $dedicated = array_filter($ipv4, static fn ($details): bool => ($details['OWNER'] ?? null) === $username);
            $ip = array_key_first($dedicated ?: $ipv4);
        }

        $nat = is_string($ip) ? ($ips[$ip]['NAT'] ?? '') : '';
        $address = $nat !== '' ? $nat : $ip;
        if (!is_string($address) || filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new Server_Exception('Could not determine the IP address for the HestiaCP DNS domain.');
        }

        return $address;
    }

    private function provisioningRecord(string $command, array $args, string $key): ?array
    {
        $records = $this->provisioningJson($command, $args);
        if ($records === null) {
            return null;
        }
        if (!is_array($records[$key] ?? null) || $records[$key] === []) {
            throw new Server_Exception('HestiaCP returned a different or incomplete record for :command:. Check the server before retrying.', [':command:' => $command]);
        }

        return $records[$key];
    }

    private function provisioningJson(string $command, array $args): ?array
    {
        $body = $this->provisioningRead($command, $args);
        if ($body === null) {
            return null;
        }

        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new Server_Exception('HestiaCP returned an invalid response for :command:.', [':command:' => $command]);
        }

        return $data;
    }

    private function provisioningRead(string $command, array $args): ?string
    {
        [$status, $code, $body] = $this->provisioningResponse($this->commandParameters($command, $args), returnCode: false);
        if ($status === 400 && $code === '3') {
            return null;
        }
        if ($status !== 200 || $code !== '0' || $body === '') {
            throw new Server_Exception('HestiaCP did not confirm the result of :command:. Check the server before retrying.', [':command:' => $command]);
        }

        return $body;
    }

    private function provisioningWrite(array $params): int
    {
        [$status, $code, $body] = $this->provisioningResponse($params, returnCode: true);
        if ($status !== 200 || $body !== $code || !ctype_digit($body)) {
            throw new Server_Exception('HestiaCP did not confirm the result of :command:. Check the server before retrying.', [':command:' => $params['cmd']]);
        }

        return (int) $body;
    }

    /** @return array{int, ?string, string} */
    private function provisioningResponse(array $params, bool $returnCode): array
    {
        $response = $this->sendRequest($params, $returnCode, requireAccessKey: true);
        $status = $response->getStatusCode();
        $code = $response->getHeaders(false)['hestia-exit-code'][0] ?? null;
        if ($status === 401 && $code === '10') {
            throw new Server_Exception('The HestiaCP API key cannot run :command:. Check the API profile for asynchronous provisioning.', [':command:' => $params['cmd']]);
        }

        return [$status, $code, trim($response->getContent(false))];
    }

    private function commandParameters(string $command, array $args): array
    {
        $params = ['cmd' => $command];
        foreach ($args as $index => $argument) {
            $params['arg' . ($index + 1)] = $argument;
        }

        return $params;
    }

    /**
     * Suspend account on server.
     *
     * @throws Server_Exception
     */
    public function suspendAccount(Server_Account $account): bool
    {
        // Prepare POST query
        $postVars = [
            'cmd' => 'v-suspend-user',
            'arg1' => $account->getUsername(),
            'arg2' => 'no',
        ];

        // Make request and suspend user
        $result = $this->request($postVars);

        // Check for known errors
        if (intval($result) !== 0 && intval($result) !== 6) {
            $placeholders = [':action:' => __trans('suspend account'), ':type:' => 'HestiaCP'];

            throw new Server_Exception('Failed to :action: on the :type: server, check the error logs for further details', $placeholders);
        }

        return true;
    }

    /**
     * Unsuspend account on server.
     *
     * @throws Server_Exception
     */
    public function unsuspendAccount(Server_Account $account): bool
    {
        // Prepare POST query
        $postVars = [
            'cmd' => 'v-unsuspend-user',
            'arg1' => $account->getUsername(),
            'arg2' => 'no',
        ];

        $result = $this->request($postVars);
        if (intval($result) !== 0) {
            $placeholders = [':action:' => __trans('unsuspend account'), ':type:' => 'HestiaCP'];

            throw new Server_Exception('Failed to :action: on the :type: server, check the error logs for further details', $placeholders);
        }

        return true;
    }

    /**
     * Cancel account on server.
     *
     * @throws Server_Exception
     */
    public function cancelAccount(Server_Account $account): bool
    {
        // Prepare POST query
        $postVars = [
            'cmd' => 'v-delete-user',
            'arg1' => $account->getUsername(),
            'arg2' => 'no',
        ];

        // Make request and delete user
        $result = $this->request($postVars);
        if (intval($result) !== 0 && intval($result) !== 3) {
            $placeholders = [':action:' => __trans('cancel account'), ':type:' => 'HestiaCP'];

            throw new Server_Exception('Failed to :action: on the :type: server, check the error logs for further details', $placeholders);
        }

        return true;
    }

    /**
     * Change account package on server.
     *
     * @throws Server_Exception
     */
    public function changeAccountPackage(Server_Account $account, Server_Package $package): bool
    {
        // Prepare POST query
        $postVars = [
            'cmd' => 'v-change-user-package',
            'arg1' => $account->getUsername(),
            'arg2' => $package->getName(),
            'arg3' => 'no',
        ];

        // Make request and change package
        $result = $this->request($postVars);
        if (intval($result) !== 0) {
            $placeholders = [':action:' => __trans('change account package'), ':type:' => 'HestiaCP'];

            throw new Server_Exception('Failed to :action: on the :type: server, check the error logs for further details', $placeholders);
        }

        return true;
    }

    /**
     * Change account username on server.
     *
     * @throws Server_Exception
     */
    public function changeAccountUsername(Server_Account $account, $newUsername): never
    {
        throw new Server_Exception(':type: does not support :action:', [':type:' => 'HestiaCP', ':action:' => __trans('username changes')]);
    }

    /**
     * Change account domain on server.
     *
     * @throws Server_Exception
     */
    public function changeAccountDomain(Server_Account $account, $newDomain): never
    {
        throw new Server_Exception(':type: does not support :action:', [':type:' => 'HestiaCP', ':action:' => __trans('changing the account domain')]);
    }

    /**
     * Change account password on server.
     *
     * @throws Server_Exception
     */
    public function changeAccountPassword(Server_Account $account, string $newPassword): bool
    {
        // Prepare POST query
        $postVars = [
            'cmd' => 'v-change-user-password',
            'arg1' => $account->getUsername(),
            'arg2' => $newPassword,
        ];

        // Make request and change password
        $result = $this->request($postVars);
        if (intval($result) !== 0) {
            $placeholders = [':action:' => __trans('change account password'), ':type:' => 'HestiaCP'];

            throw new Server_Exception('Failed to :action: on the :type: server, check the error logs for further details', $placeholders);
        }

        return true;
    }

    /**
     * Change account IP on server.
     *
     * @throws Server_Exception
     */
    public function changeAccountIp(Server_Account $account, string $newIp): never
    {
        throw new Server_Exception(':type: does not support :action:', [':type:' => 'HestiaCP', ':action:' => __trans('changing the account IP')]);
    }

    /**
     * @throws Server_Exception
     */
    private function request(array $params): int
    {
        $body = trim($this->sendRequest($params, returnCode: true)->getContent());
        if (!ctype_digit($body)) {
            throw new Server_Exception('HestiaCP did not confirm the result of :command:. Check the server before retrying.', [':command:' => $params['cmd']]);
        }
        if ($body !== '0') {
            $this->getLog()->error('HestiaCP returned exit code {code} for {command}.', ['code' => $body, 'command' => $params['cmd']]);
        }

        return (int) $body;
    }

    private function sendRequest(array $params, bool $returnCode, bool $requireAccessKey = false): Symfony\Contracts\HttpClient\ResponseInterface
    {
        $verifyTls = FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($this->_config['config']['tls_verify'] ?? true, true);
        $host = 'https://' . $this->_config['host'] . ':' . $this->getPort() . '/api/';

        // Set return code to yes
        $params['returncode'] = $returnCode ? 'yes' : 'no';

        // Server credentials
        if ($requireAccessKey) {
            $accessKey = trim((string) ($this->_config['username'] ?? ''));
            $secretKey = trim((string) ($this->_config['accesshash'] ?? ''));
            self::validateResumableAccountCreationCredentials($accessKey, $secretKey);
            $params['access_key'] = $accessKey;
            $params['secret_key'] = $secretKey;
        } elseif ($this->_config['accesshash'] != '' && $this->_config['username'] != '') {
            $params['hash'] = $this->_config['username'] . ':' . $this->_config['accesshash'];
        } elseif ($this->_config['accesshash'] != '') {
            $params['hash'] = $this->_config['accesshash'];
        } else {
            $params['user'] = $this->_config['username'];
            $params['password'] = $this->_config['password'];
        }

        // Send POST query
        $client = $this->getHttpClient()->withOptions([
            'verify_peer' => $verifyTls,
            'verify_host' => $verifyTls,
            'timeout' => 120,
        ]);

        return $client->request('POST', $host, [
            'body' => $params,
        ]);
    }
}
