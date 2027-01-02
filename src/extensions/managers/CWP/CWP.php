<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license   http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace FOSSBilling\Extension\Manager\CWP;

/**
 * CWP API.
 *
 * @see https://docs.control-webpanel.com/docs/developer-tools/api-manager
 */
class CWP extends \FOSSBilling\Core\Extension\Contract\Server\Manager implements \FOSSBilling\Core\Extension\Contract\Server\ProvisioningCheckpointInterface
{
    // CWP retains create idempotency keys for 24 hours. Leave time for clock skew.
    private const int CREATE_REPLAY_WINDOW = 23 * 3600;

    public static function supportsResumableAccountCreation(): bool
    {
        return true;
    }

    public static function canResumeAccountCreation(#[\SensitiveParameter] array $options): bool
    {
        return self::isRestToken($options['accesshash'] ?? null);
    }

    public function requiresSavedProvisioningPassword(): bool
    {
        return true;
    }

    public static function isResumableAccountCreationEnabled(array $config): bool
    {
        return \FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($config['async_provisioning'] ?? false);
    }

    public static function newServerConfig(#[\SensitiveParameter] ?string $accesshash = null): array
    {
        return ['async_provisioning' => self::isRestToken($accesshash)];
    }

    public static function requiresProvisioningConnectionTest(): bool
    {
        return true;
    }

    public static function validateResumableAccountCreationCredentials(?string $username, #[\SensitiveParameter] ?string $accesshash): void
    {
        if (!self::isRestToken($accesshash)) {
            throw \FOSSBilling\Core\Extension\Contract\Server\Exception::withoutTraceArguments(static fn (): \FOSSBilling\Core\Extension\Contract\Server\Exception => new \FOSSBilling\Core\Extension\Contract\Server\Exception('CWP background provisioning requires a REST API v2 token.'));
        }
    }

    private function usesRest(): bool
    {
        return self::isRestToken($this->_config['accesshash']);
    }

    private static function isRestToken(#[\SensitiveParameter] ?string $accesshash): bool
    {
        return str_starts_with(trim((string) $accesshash), 'cwp2_');
    }

    #[\Override]
    public function generateUsername(string $domain): string
    {
        $username = parent::generateUsername($domain);
        if (!$this->usesRest()) {
            return $username;
        }

        $username = preg_replace('/[^a-z0-9]/', '', strtolower($username));

        if (!ctype_alpha($username[0] ?? '')) {
            $username = 'a' . $username;
        }

        return strlen($username) > 16 ? substr($username, 0, 15) . substr($username, -1) : $username;
    }

    /**
     * Returns the form configuration for the CWP server manager.
     *
     * @return array returns an array with the label and form configuration for the CWP server manager
     */
    public static function getForm(): array
    {
        return [
            'label' => 'CWP',
            'form' => [
                'credentials' => [
                    'fields' => [
                        [
                            'name' => 'accesshash',
                            'type' => 'text',
                            'label' => __trans('API Key'),
                            'placeholder' => __trans('REST API v2 token or legacy API key generated in CWP.'),
                            'required' => true,
                            'secret' => true,
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * Initializes the server manager.
     * Checks if the required parameters (IP, host, access hash, port) are set.
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if any of the required parameters are not set
     */
    public function init(): void
    {
        if (empty($this->_config['ip'])) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The ":server_manager" server manager is not fully configured. Please configure the :missing', [':server_manager' => 'CWP', ':missing' => 'IP address'], 2001);
        }

        if (empty($this->_config['host'])) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The ":server_manager" server manager is not fully configured. Please configure the :missing', [':server_manager' => 'CWP', ':missing' => 'Hostname'], 2001);
        }

        if (empty($this->_config['accesshash'])) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The ":server_manager" server manager is not fully configured. Please configure the :missing', [':server_manager' => 'CWP', ':missing' => 'API Key / Access Hash'], 2001);
        }
        $this->_config['accesshash'] = trim((string) $this->_config['accesshash']);

        $this->_config['port'] = \FOSSBilling\Core\Utils\Normalizer::normalizePort($this->_config['port'] ?? null, 2304);
    }

    /**
     * Returns the login URL for the CWP server manager.
     * Requests a single-use auto-login URL and falls back to the
     * standard panel URL when SSO is unavailable.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account|null $account the account for which the login URL is generated
     *
     * @return string returns the login URL as a string
     */
    public function getLoginUrl(?\FOSSBilling\Core\Extension\Contract\Server\Account $account): string
    {
        $fallback = 'https://' . $this->_config['host'] . ':2083';

        if ($account === null) {
            return $fallback;
        }

        try {
            if ($this->usesRest()) {
                $session = $this->rest('POST', $this->accountPath($account) . '/login');
                $url = $session['url'] ?? null;
            } else {
                // CWP's own WHMCS module uses five minutes for the legacy session.
                $session = $this->request('user_session', ['action' => 'list', 'user' => $account->getUsername(), 'timer' => 5]);
                $url = $session['details'][0]['url'] ?? null;
            }

            if (is_string($url) && $url !== '') {
                return $url;
            }

            // Log the username only: the payload may contain single-use tokens and URLs.
            $this->getLog()->error('CWP did not return a login URL for account {username}', ['username' => $account->getUsername()]);
        } catch (\FOSSBilling\Core\Extension\Contract\Server\Exception $e) {
            $this->getLog()->error('Failed to generate CWP login URL for account {username}: {error}', ['username' => $account->getUsername(), 'error' => $e->getMessage()]);
        }

        return $fallback;
    }

    /**
     * Returns the reseller login URL for the CWP server manager.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account|null $account the account for which the reseller login URL is generated
     *
     * @return string returns the reseller login URL as a string
     */
    public function getResellerLoginUrl(?\FOSSBilling\Core\Extension\Contract\Server\Account $account): string
    {
        $host = $this->_config['host'];

        return 'https://' . $host . ':2031';
    }

    /**
     * Tests the connection to the CWP server.
     * Makes a request to the server and checks if the response is successful.
     *
     * @return bool returns true if the connection test is successful
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if the connection test fails
     */
    public function testConnection(): bool
    {
        if ($this->usesRest()) {
            $this->rest('GET', '/accounts?page[size]=1');
            $this->rest('GET', '/jobs?page[size]=1');

            return true;
        }

        $data = [
            'action' => 'list',
        ];

        if ($this->request('account', $data)) {
            return true;
        }

        throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Failed to connect to the :type: server. Please verify your credentials and configuration', [':type:' => 'CWP']);
    }

    /**
     * Synchronizes the account with the server.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account the account to be synchronized
     *
     * @return \FOSSBilling\Core\Extension\Contract\Server\Account returns the synchronized account
     */
    public function synchronizeAccount(\FOSSBilling\Core\Extension\Contract\Server\Account $account): \FOSSBilling\Core\Extension\Contract\Server\Account
    {
        $this->getLog()->info('Synchronizing account with server ' . $account->getUsername());

        if ($this->usesRest()) {
            $remote = $this->rest('GET', $this->accountPath($account));
            $package = $remote['package']['name'] ?? null;
            if (!is_string($package) || !is_string($remote['status'] ?? null)) {
                throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('CWP did not return valid account details. Check that the account exists and the API key has permission to view it.');
            }

            return (clone $account)->setPackage((new \FOSSBilling\Core\Extension\Contract\Server\Package())->setName($package))
                ->setSuspended($remote['status'] === 'suspended')
                ->setReseller(\FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($remote['reseller'] ?? false))
                ->setIp($remote['ip_address'] ?? $account->getIp());
        }

        $data = [
            'action' => 'list',
            'user' => $account->getUsername(),
        ];

        $new = clone $account;
        $acc = $this->request('accountdetail', $data);

        $info = $acc['account_info'] ?? null;
        if (!is_array($info) || !is_string($info['state'] ?? null) || !is_string($info['package_name'] ?? null)) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('CWP did not return valid account details. Check that the account exists and the API key has permission to view it.');
        }

        if ($info['state'] == 'suspended') {
            $new->setSuspended(true);
        } else {
            $new->setSuspended(false);
        }

        $package = new \FOSSBilling\Core\Extension\Contract\Server\Package();
        $package->setName($info['package_name']);
        $new->setPackage($package);
        $new->setReseller(\FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($info['reseller'] ?? false));

        return $new;
    }

    /**
     * Creates a new account on the CWP server.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account the account to be created
     *
     * @return bool returns true if the account is successfully created
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if the account creation fails
     */
    public function createAccount(\FOSSBilling\Core\Extension\Contract\Server\Account $account): bool
    {
        $this->getLog()->info('Creating account ' . $account->getUsername());

        if ($this->usesRest()) {
            $this->prepareAccountCreation($account);
            $this->provisionWithCheckpoint($account, null, null, static function (): void {});

            return true;
        }

        $client = $account->getClient();
        $package = $account->getPackage()->getName();

        $ip = $this->_config['ip'];

        $data = [
            'action' => 'add',
            'domain' => $account->getDomain(),
            'user' => $account->getUsername(),
            'pass' => base64_encode((string) $account->getPassword()),
            'email' => $client->getEmail(),
            'package' => $package,
            'server_ips' => $ip,
            'encodepass' => true,
        ];

        if ($account->getReseller()) {
            $data['reseller'] = 1;
        }

        if (!$this->request('account', $data)) {
            $placeholders = [':action:' => __trans('create account'), ':type:' => 'CWP'];

            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Failed to :action: on the :type: server, check the error logs for further details', $placeholders);
        }

        return true;
    }

    public function prepareAccountCreation(\FOSSBilling\Core\Extension\Contract\Server\Account $account): bool
    {
        if (!$this->usesRest()) {
            return false;
        }
        if (preg_match('/^[a-z][a-z0-9]{0,15}$/D', (string) $account->getUsername()) !== 1) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('CWP REST API usernames must start with a lowercase letter and contain up to 16 lowercase letters or digits.');
        }
        if ($this->rest('GET', $this->accountPath($account), missing: 'account_not_found') !== null) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('A CWP account already exists for this username. Check the account in CWP before retrying.');
        }

        return true;
    }

    public function provisionWithCheckpoint(\FOSSBilling\Core\Extension\Contract\Server\Account $account, ?string $step, ?string $identity, \Closure $checkpoint, ?array $context = null): void
    {
        self::validateResumableAccountCreationCredentials(null, $this->_config['accesshash']);
        $path = $this->accountPath($account);
        $resellerRequested = (bool) $account->getReseller();
        $details = [
            'username' => $account->getUsername(),
            'domain' => $account->getDomain(),
            'email' => $account->getClient()?->getEmail(),
            'package' => $account->getPackage()->getName(),
            'ip_address' => $account->getIp() ?: $this->_config['ip'],
        ];
        $intent = hash('sha256', json_encode([$details, $account->getReseller()], JSON_THROW_ON_ERROR));
        $token = hash('sha256', $this->_config['accesshash']);

        if ($context === null) {
            if ($step === 'create') {
                $this->prepareAccountCreation($account);
            } elseif ($step !== null) {
                throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The saved CWP attempt is incomplete. Check the account in CWP before retrying.');
            }
        } elseif ($step !== 'cwp-create' || $identity !== $intent) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The CWP account settings changed during provisioning. Restore the previous settings before retrying.');
        }

        if (isset($context['retry_action'])) {
            if (empty($context['retry_approved'])) {
                throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The CWP account creation needs staff review before it can continue.');
            }
            $remote = $this->rest('GET', $path, missing: 'account_not_found');
            if ($context['retry_action'] === 'confirm') {
                if (!$this->matchesAccount($remote, $details, $resellerRequested) || $remote['created'] !== ($context['created'] ?? null)) {
                    throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The CWP account changed after it was presented for review. Check the account in CWP.');
                }
                $account->setIp($remote['ip_address']);

                return;
            }
            if ($remote !== null) {
                $this->reviewCreate($remote, $details, $resellerRequested, $intent, $context, $checkpoint);
            }
            $context = null;
        }

        if ($context === null) {
            $context = ['key' => \Symfony\Component\Uid\Uuid::v4()->toRfc4122(), 'submitted_at' => time(), 'token_hash' => $token];
            $checkpoint('cwp-create', $intent, $context);
        }

        if (!isset($context['job'])) {
            $age = time() - $context['submitted_at'];
            if ($age < 0 || $age >= self::CREATE_REPLAY_WINDOW || $context['token_hash'] !== $token) {
                $remote = $this->rest('GET', $path, missing: 'account_not_found');
                $this->reviewCreate($remote, $details, $resellerRequested, $intent, $context, $checkpoint);
            }

            $job = $this->rest('POST', '/accounts', $details + ['password' => $account->getPassword()], $context['key']);
            $context['job'] = $this->jobId($job);
            $checkpoint('cwp-create', $intent, $context);
        }

        $job = $this->finishedJob($context['job']);
        $remote = $this->rest('GET', $path, missing: 'account_not_found');
        if ($job === null) {
            $this->reviewCreate($remote, $details, $resellerRequested, $intent, $context, $checkpoint);
        }

        $created = $job['result']['account']['created'] ?? null;
        $reseller = \FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($remote['reseller'] ?? false);
        if (!is_string($created) || $created !== ($remote['created'] ?? null)
            || !$this->matchesAccount($remote, $details, $reseller) || ($reseller && !$resellerRequested)) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The CWP account does not match the completed provisioning job and hosting order.');
        }
        if ($resellerRequested && !$reseller) {
            $this->rest('PUT', $path . '/reseller', ['package' => $details['package']]);
            $remote = $this->rest('GET', $path, missing: 'account_not_found');
            if (!$this->matchesAccount($remote, $details, true) || $created !== $remote['created']) {
                throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('CWP could not verify the reseller account after promotion.');
            }
        }

        $account->setIp($remote['ip_address']);
    }

    private function reviewCreate(?array $remote, array $details, bool $reseller, string $intent, array $context, \Closure $checkpoint): never
    {
        if ($remote === null) {
            $context['retry_action'] = 'retry';
        } elseif ($this->matchesAccount($remote, $details, $reseller)) {
            $context['retry_action'] = 'confirm';
            $context['created'] = $remote['created'];
        } else {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('CWP could not confirm the creation job. Check the account and its package and status in CWP before retrying.');
        }

        unset($context['retry_approved']);
        $context['retry_token'] = \Symfony\Component\Uid\Uuid::v4()->toRfc4122();
        $checkpoint('cwp-create', $intent, $context);

        throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('CWP could not confirm the creation job. Review the account and the job in CWP before continuing.');
    }

    private function matchesAccount(?array $remote, array $details, bool $reseller): bool
    {
        return $remote !== null
            && ($remote['username'] ?? null) === $details['username']
            && strcasecmp((string) ($remote['domain'] ?? ''), (string) $details['domain']) === 0
            && strcasecmp((string) ($remote['email'] ?? ''), (string) $details['email']) === 0
            && ($remote['package']['name'] ?? null) === $details['package']
            && ($remote['ip_address'] ?? null) === $details['ip_address']
            && array_key_exists('reseller', $remote)
            && \FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($remote['reseller']) === $reseller
            && ($remote['status'] ?? null) === 'active'
            && is_string($remote['created'] ?? null) && $remote['created'] !== '';
    }

    private function jobId(?array $job): string
    {
        $id = $job['id'] ?? null;
        if (!is_string($id) || preg_match('/^[a-zA-Z0-9_-]+$/D', $id) !== 1) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('CWP did not return a valid job ID.');
        }

        return $id;
    }

    private function finishedJob(string $id): ?array
    {
        for ($attempt = 0; $attempt < 6; ++$attempt) {
            $job = $this->rest('GET', '/jobs/' . rawurlencode($id), missing: 'job_not_found');
            if ($job === null || ($job['status'] ?? null) === 'failed') {
                return null;
            }
            if (($job['status'] ?? null) === 'succeeded') {
                return $job;
            }
            if (!in_array($job['status'] ?? null, ['queued', 'pending', 'running'], true)) {
                throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('CWP returned an unknown job status. Check the job in CWP.');
            }
            if ($attempt < 5) {
                sleep(1);
            }
        }

        throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The CWP job is still running. Retry to check its status.');
    }

    private function accountPath(\FOSSBilling\Core\Extension\Contract\Server\Account $account): string
    {
        return '/accounts/' . rawurlencode((string) $account->getUsername());
    }

    private function rest(string $method, string $path, #[\SensitiveParameter] ?array $data = null, ?string $key = null, ?string $missing = null): ?array
    {
        $verifyTls = \FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($this->_config['config']['tls_verify'] ?? true, true);
        $host = $this->_config['host'];
        $port = $this->_config['port'];
        $options = ['headers' => ['Accept' => 'application/json']];
        if ($data !== null) {
            $options['json'] = $data;
        }
        if ($key !== null) {
            $options['headers']['Idempotency-Key'] = $key;
        }

        try {
            $client = $this->getHttpClient()->withOptions([
                'auth_bearer' => $this->_config['accesshash'],
                'verify_peer' => $verifyTls,
                'verify_host' => $verifyTls,
                'max_redirects' => 0,
                'timeout' => 10,
                'max_duration' => 20,
            ]);
            $response = $client->request($method, 'https://' . $host . ':' . $port . '/v2' . $path, $options);
            $status = $response->getStatusCode();
            $body = json_decode($response->getContent(false), true);
        } catch (\Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The CWP server did not finish responding. Check the server address, port and API configuration.');
        }

        if ($status === 404 && $missing !== null && ($body['code'] ?? null) === $missing) {
            return null;
        }
        if ($status < 200 || $status >= 300) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The CWP REST API returned HTTP status :status. Check server availability and API permissions.', [':status' => $status]);
        }
        if (!is_array($body['data'] ?? null)) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The CWP server returned an invalid REST API response.');
        }

        return $body['data'];
    }

    /**
     * Suspends an account on the CWP server.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account the account to be suspended
     *
     * @return bool returns true if the account is successfully suspended
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if the account suspension fails
     */
    public function suspendAccount(\FOSSBilling\Core\Extension\Contract\Server\Account $account): bool
    {
        $this->getLog()->info('Suspending account ' . $account->getUsername());

        if ($this->usesRest()) {
            $this->rest('POST', $this->accountPath($account) . '/suspend');

            return true;
        }

        $data = [
            'action' => 'susp',
            'user' => $account->getUsername(),
        ];

        if (!$this->request('account', $data)) {
            $placeholders = [':action:' => __trans('suspend account'), ':type:' => 'CWP'];

            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Failed to :action: on the :type: server, check the error logs for further details', $placeholders);
        }

        return true;
    }

    /**
     * Unsuspends an account on the CWP server.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account the account to be unsuspended
     *
     * @return bool returns true if the account is successfully unsuspended
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if the account unsuspension fails
     */
    public function unsuspendAccount(\FOSSBilling\Core\Extension\Contract\Server\Account $account): bool
    {
        $this->getLog()->info('Un-suspending account ' . $account->getUsername());

        if ($this->usesRest()) {
            $this->rest('POST', $this->accountPath($account) . '/unsuspend');

            return true;
        }

        $data = [
            'action' => 'unsp',
            'user' => $account->getUsername(),
        ];

        if (!$this->request('account', $data)) {
            $placeholders = [':action:' => __trans('unsuspend account'), ':type:' => 'CWP'];

            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Failed to :action: on the :type: server, check the error logs for further details', $placeholders);
        }

        return true;
    }

    /**
     * Cancels an account on the CWP server.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account the account to be cancelled
     *
     * @return bool returns true if the account is successfully cancelled
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if the account cancellation fails
     */
    public function cancelAccount(\FOSSBilling\Core\Extension\Contract\Server\Account $account): bool
    {
        $this->getLog()->info('Canceling account ' . $account->getUsername());

        if ($this->usesRest()) {
            $path = $this->accountPath($account);
            $remote = $this->rest('GET', $path, missing: 'account_not_found');
            if ($remote === null) {
                return true;
            }
            if (($remote['username'] ?? null) !== $account->getUsername()
                || strcasecmp((string) ($remote['domain'] ?? ''), (string) $account->getDomain()) !== 0
                || empty($remote['created'])) {
                throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The CWP account does not match this hosting order.');
            }

            $key = hash('sha256', 'delete:' . $path . ':' . $remote['created']);
            $job = $this->rest('DELETE', $path, key: $key, missing: 'account_not_found');
            if ($job !== null && !$this->finishedJob($this->jobId($job))) {
                throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('CWP could not confirm that it deleted the account. Check the job in CWP before retrying.');
            }

            return true;
        }

        $client = $account->getClient();

        $data = [
            'action' => 'del',
            'user' => $account->getUsername(),
            'email' => $client->getEmail(),
        ];

        if (!$this->request('account', $data)) {
            $placeholders = [':action:' => __trans('cancel account'), ':type:' => 'CWP'];

            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Failed to :action: on the :type: server, check the error logs for further details', $placeholders);
        }

        return true;
    }

    /**
     * Changes the package of an account on the CWP server.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account the account for which the package is to be changed
     * @param \FOSSBilling\Core\Extension\Contract\Server\Package $package the new package
     *
     * @return bool returns true if the package is successfully changed
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if the package change fails
     */
    public function changeAccountPackage(\FOSSBilling\Core\Extension\Contract\Server\Account $account, \FOSSBilling\Core\Extension\Contract\Server\Package $package): bool
    {
        $this->getLog()->info('Changing package on account ' . $account->getUsername());

        if ($this->usesRest()) {
            $this->rest('PATCH', $this->accountPath($account), ['package' => $package->getName()]);

            return true;
        }

        $data = [
            'action' => 'upd',
            'user' => $account->getUsername(),
            'package' => $account->getPackage()->getName(),
        ];

        if (!$this->request('changepack', $data)) {
            $placeholders = [':action:' => __trans('change account package'), ':type:' => 'CWP'];

            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Failed to :action: on the :type: server, check the error logs for further details', $placeholders);
        }

        return true;
    }

    /**
     * Changes the password of an account on the CWP server.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account     the account for which the password is to be changed
     * @param string                                              $newPassword the new password
     *
     * @return bool returns true if the password is successfully changed
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if the password change fails
     */
    public function changeAccountPassword(\FOSSBilling\Core\Extension\Contract\Server\Account $account, #[\SensitiveParameter] string $newPassword): bool
    {
        $this->getLog()->info('Changing password on account ' . $account->getUsername());

        if ($this->usesRest()) {
            $this->rest('PATCH', $this->accountPath($account), ['password' => $newPassword]);

            return true;
        }

        $data = [
            'action' => 'udp',
            'user' => $account->getUsername(),
            'pass' => $newPassword,
        ];

        if (!$this->request('changepass', $data)) {
            $placeholders = [':action:' => __trans('change account password'), ':type:' => 'CWP'];

            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Failed to :action: on the :type: server, check the error logs for further details', $placeholders);
        }

        return true;
    }

    /**
     * Throws an exception because CWP does not support username changes.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account     the account for which the username is to be changed
     * @param string                                              $newUsername the new username
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception always throws an exception because CWP does not support username changes
     */
    public function changeAccountUsername(\FOSSBilling\Core\Extension\Contract\Server\Account $account, string $newUsername): never
    {
        throw new \FOSSBilling\Core\Extension\Contract\Server\Exception(':type: does not support :action:', [':type:' => 'CWP', ':action:' => __trans('username changes')]);
    }

    /**
     * Throws an exception because CWP does not support changing the account domain.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account   the account for which the domain is to be changed
     * @param string                                              $newDomain the new domain
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception always throws an exception because CWP does not support changing the account domain
     */
    public function changeAccountDomain(\FOSSBilling\Core\Extension\Contract\Server\Account $account, string $newDomain): never
    {
        throw new \FOSSBilling\Core\Extension\Contract\Server\Exception(':type: does not support :action:', [':type:' => 'CWP', ':action:' => __trans('changing the account domain')]);
    }

    /**
     * Throws an exception because CWP does not support changing the account IP.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account the account for which the IP is to be changed
     * @param string                                              $newIp   the new IP
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception always throws an exception because CWP does not support changing the account IP
     */
    public function changeAccountIp(\FOSSBilling\Core\Extension\Contract\Server\Account $account, string $newIp): never
    {
        throw new \FOSSBilling\Core\Extension\Contract\Server\Exception(':type: does not support :action:', [':type:' => 'CWP', ':action:' => __trans('changing the account IP')]);
    }

    /**
     * Makes an API request to the CWP server.
     *
     * @param string $func the function to be called on the server
     * @param array  $data the data to be sent with the request
     *
     * @return mixed returns the response from the server
     */
    private function request(string $func, array $data): mixed
    {
        $verifyTls = \FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($this->_config['config']['tls_verify'] ?? true, true);

        // Add the access hash to the data array
        $data['key'] = $this->_config['accesshash'];

        // Get the host and port from the config
        $host = $this->_config['host'];
        $port = $this->_config['port'];

        // Construct the URL for the request
        $url = 'https://' . $host . ':' . $port . '/v1/' . $func;

        // Get the HTTP client with TLS verification options from server configuration
        $clientOptions = [
            'verify_peer' => $verifyTls,
            'verify_host' => $verifyTls,
        ];

        if ($func === 'user_session') {
            // Bound the interactive login request so a hung panel fails fast
            // to the manual login URL instead of stalling the page load.
            $clientOptions['timeout'] = 10;
            $clientOptions['max_duration'] = 20;
        }

        $client = $this->getHttpClient()->withOptions($clientOptions);

        // Make the request and convert the response to an array
        try {
            $request = $client->request('POST', $url, [
                'body' => $data,
            ]);
            $response = $request->toArray();
        } catch (\Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface $e) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The CWP server returned HTTP status :status. Check server availability and API configuration.', [':status' => $e->getResponse()->getStatusCode()]);
        } catch (\Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The CWP server returned an invalid JSON response. Check the server address, port and API configuration.');
        } catch (\Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The CWP server could not be reached. Check the server address, port and API configuration.');
        }

        // Get the status, result, and message from the response, with default values if they are not set
        $status = $response['status'] ?? 'Error';
        $result = $response['result'] ?? $response['msj'] ?? null;
        $msg = $response['msg'] ?? 'CWP did not return a message in it\'s response.';

        // If the status is not 'OK', log an error message and return false
        if ($status !== 'OK') {
            $this->getLog()->error('CWP Server manager error. Status: ' . $status . '. Message: ' . $msg);

            return false;
        }

        // Functions that return data instead of a simple success flag
        if (in_array($func, ['accountdetail', 'user_session'], true)) {
            return $result;
        }

        return true;
    }
}
