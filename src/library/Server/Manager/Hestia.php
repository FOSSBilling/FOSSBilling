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
    private const int DEFAULT_PORT = 8083;

    public static function supportsResumableAccountCreation(): bool
    {
        return true;
    }

    public static function canResumeAccountCreation(#[SensitiveParameter] array $options): bool
    {
        return self::hasAccessKey($options['username'] ?? null, $options['accesshash'] ?? null);
    }

    public static function provisioningTarget(?int $port, bool $secure, #[SensitiveParameter] ?string $username): array
    {
        // Hestia always uses HTTPS, and the username field holds a replaceable key ID.
        return [$port ?? self::DEFAULT_PORT, true, null];
    }

    public function requiresSavedProvisioningPassword(): bool
    {
        return false;
    }

    public static function isResumableAccountCreationEnabled(array $config): bool
    {
        return FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($config['async_provisioning'] ?? false);
    }

    public static function validateResumableAccountCreationCredentials(#[SensitiveParameter] ?string $username, #[SensitiveParameter] ?string $accesshash): void
    {
        if (!self::hasAccessKey($username, $accesshash)) {
            throw Server_Exception::withoutTraceArguments(static fn (): Server_Exception => new Server_Exception('HestiaCP background provisioning requires an access key ID and secret key.'));
        }
    }

    private static function hasAccessKey(#[SensitiveParameter] ?string $username, #[SensitiveParameter] ?string $accesshash): bool
    {
        return trim((string) $username) !== '' && trim((string) $accesshash) !== '';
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
        return FOSSBilling\Core\Utils\Normalizer::normalizePort($this->_config['port'] ?? null, self::DEFAULT_PORT);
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
            return $this->provisioningRead('v-list-users', ['json']) !== null;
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
        return self::isResumableAccountCreationEnabled($this->_config['config'] ?? [])
            && $this->prepareQueuedAccountCreation($account);
    }

    public function prepareQueuedAccountCreation(Server_Account $account): bool
    {
        if ($this->findUser($account) !== null) {
            throw new Server_Exception('A HestiaCP user already exists for this username. Verify the user on the server before retrying.');
        }

        return true;
    }

    public function provisionWithCheckpoint(Server_Account $account, ?string $step, ?string $identity, Closure $checkpoint, ?array $context = null): void
    {
        $username = (string) $account->getUsername();
        $domain = (string) $account->getDomain();
        $user = null;

        if ($step === null || ($step === 'create' && $this->findUser($account) === null)) {
            if ($this->provisioningWrite($this->userCreateParameters($account)) !== 0) {
                throw new Server_Exception('Could not create the hosting user in HestiaCP. Check the server logs.');
            }

            $user = $this->confirmedUser($account);
            $identity = $this->accountIdentity($user, $username, $domain);
            $checkpoint('hestia-domain', $identity);
            $step = 'hestia-domain';
        }

        $user ??= $this->confirmedUser($account, verifyContact: $step === 'create');
        $current = $this->accountIdentity($user, $username, $domain);

        $verified = match ($step) {
            'create' => true,
            'hestia-domain', 'hestia-review' => $identity !== null && hash_equals($identity, $current),
            'domain', 'dns-created', 'mail-created' => $identity !== null && $this->matchesLegacyIdentity($step, $identity, $account, $user),
            default => throw new Server_Exception('Invalid HestiaCP provisioning checkpoint.'),
        };
        if (!$verified) {
            throw new Server_Exception('The HestiaCP user or requested domain changed during provisioning. Check the server before retrying.');
        }

        if ($step === 'hestia-review') {
            if (empty($context['retry_approved'])) {
                throw new Server_Exception('Confirm that setup is complete in HestiaCP before finishing this order.');
            }

            return;
        }

        $checkpoint('hestia-review', $current, [
            'retry_token' => Symfony\Component\Uid\Uuid::v4()->toRfc4122(),
            'retry_action' => 'confirm',
        ]);

        if ($step !== 'hestia-domain') {
            throw new Server_Exception('Confirm that setup is complete in HestiaCP before finishing this order.');
        }

        if ($this->provisioningWrite($this->commandParameters('v-add-domain', [$username, $domain])) !== 0) {
            throw new Server_Exception('HestiaCP did not confirm domain setup. Review and finish setup in the panel.');
        }

        // The stock billing key can read user counters. The combined command can
        // exit successfully without adding anything if no domain service is usable.
        $updated = $this->confirmedUser($account, verifyContact: false);
        if (hash_equals($current, $this->accountIdentity($updated, $username, $domain))) {
            foreach (['U_WEB_DOMAINS', 'U_DNS_DOMAINS', 'U_MAIL_DOMAINS'] as $field) {
                if (ctype_digit((string) ($user[$field] ?? '')) && ctype_digit((string) ($updated[$field] ?? ''))
                    && (int) $updated[$field] > (int) $user[$field]) {
                    return;
                }
            }
        }

        throw new Server_Exception('HestiaCP did not confirm domain setup. Review and finish setup in the panel.');
    }

    private function matchesLegacyIdentity(string $step, string $identity, Server_Account $account, array $user): bool
    {
        $username = (string) $account->getUsername();
        $domain = $this->legacyDomainName($account);
        $base = $this->accountIdentity($user, $username, $domain);
        if ($step === 'domain') {
            return hash_equals($identity, $base);
        }

        // Earlier releases chained the user fingerprint with the creation times
        // of confirmed DNS and mail records, in that order.
        $mail = null;
        if ($step === 'mail-created') {
            $mail = $this->provisioningRecord('v-list-mail-domain', [$username, $domain, 'json'], $domain);
            if ($mail === null) {
                return false;
            }
            if (hash_equals($identity, $this->legacyDomainIdentity($base, $mail))) {
                return true;
            }
        }

        $dns = $this->provisioningRecord('v-list-dns-domain', [$username, $domain, 'json'], $domain);
        if ($dns === null) {
            return false;
        }
        $confirmed = $this->legacyDomainIdentity($base, $dns);

        return hash_equals($identity, $mail === null ? $confirmed : $this->legacyDomainIdentity($confirmed, $mail));
    }

    private function legacyDomainIdentity(string $identity, array $record): string
    {
        foreach (['DATE', 'TIME'] as $field) {
            if (!is_string($record[$field] ?? null) || $record[$field] === '') {
                throw new Server_Exception('The HestiaCP response did not identify the existing domain.');
            }
        }

        return hash('sha256', json_encode([$identity, $record['DATE'], $record['TIME']], JSON_THROW_ON_ERROR));
    }

    private function findUser(Server_Account $account): ?array
    {
        $username = (string) $account->getUsername();

        return $this->provisioningRecord('v-list-user', [$username, 'json'], $username);
    }

    private function provisioningPackage(Server_Account $account): string
    {
        return $account->getPackage()->getName() ?: 'default';
    }

    private function legacyDomainName(Server_Account $account): string
    {
        $domain = idn_to_ascii(trim((string) $account->getDomain(), '.'));
        if ($domain === false || $domain === '') {
            throw new Server_Exception('The HestiaCP hosting domain is invalid.');
        }

        $domain = strtolower($domain);

        // The create commands remove one leading www label. The lookups use the stored name.
        return str_starts_with($domain, 'www.') ? substr($domain, 4) : $domain;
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

    private function confirmedUser(Server_Account $account, bool $verifyContact = true): array
    {
        $user = $this->findUser($account);
        if ($user === null || ($user['ROLE'] ?? null) !== 'user' || ($user['SUSPENDED'] ?? null) !== 'no'
            || ($user['PACKAGE'] ?? null) !== $this->provisioningPackage($account)
            || ($verifyContact && (!is_string($user['CONTACT'] ?? null)
                || strcasecmp($user['CONTACT'], (string) $account->getClient()->getEmail()) !== 0))) {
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

    private function provisioningRecord(string $command, array $args, string $key): ?array
    {
        $body = $this->provisioningRead($command, $args);
        if ($body === null) {
            return null;
        }

        $records = json_decode($body, true);
        if (!is_array($records[$key] ?? null) || $records[$key] === []) {
            throw new Server_Exception('HestiaCP returned a different or incomplete record for :command:. Check the server before retrying.', [':command:' => $command]);
        }

        return $records[$key];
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
            if (in_array($params['cmd'], ['v-list-dns-domain', 'v-list-mail-domain'], true)) {
                throw new Server_Exception('Legacy HestiaCP recovery requires permission to run :command:. Use the previous provisioning key or a billing profile that includes this command, then retry the order.', [':command:' => $params['cmd']]);
            }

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

        $accessKey = trim((string) ($this->_config['username'] ?? ''));
        $secretKey = trim((string) ($this->_config['accesshash'] ?? ''));
        if ($requireAccessKey) {
            self::validateResumableAccountCreationCredentials($accessKey, $secretKey);
        }
        if ($accessKey !== '' && $secretKey !== '') {
            $params['access_key'] = $accessKey;
            $params['secret_key'] = $secretKey;
        } elseif ($secretKey !== '') {
            $params['hash'] = $secretKey;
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
