<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license   http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace FOSSBilling\Extension\Manager\Directadmin;

use Random\RandomException;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * This class is responsible for managing the DirectAdmin server.
 * It extends the \FOSSBilling\Core\Extension\Contract\Server\Manager class.
 */
class Directadmin extends \FOSSBilling\Core\Extension\Contract\Server\Manager
{
    /**
     * Returns the form configuration for the DirectAdmin server manager.
     * The form includes fields for username and password.
     *
     * @return array the form configuration
     */
    public static function getForm(): array
    {
        return [
            'label' => 'DirectAdmin',
            'form' => [
                'credentials' => [
                    'fields' => [
                        [
                            'name' => 'username',
                            'type' => 'text',
                            'label' => 'Username',
                            'placeholder' => 'Username used to connect to the server',
                            'required' => true,
                            'secret' => true,
                        ],
                        [
                            'name' => 'password',
                            'type' => 'text',
                            'label' => 'Password / Login Key',
                            'placeholder' => 'Password or login key used to connect to the server',
                            'required' => true,
                            'secret' => true,
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * Initialize the server manager.
     * Checks if the host, username, and password are set in the configuration.
     * Throws an exception if any of these are not set.
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception
     */
    public function init(): void
    {
        // Check if host is set in the configuration
        if (empty($this->_config['host'])) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The ":server_manager" server manager is not fully configured. Please configure the :missing', [':server_manager' => 'DirectAdmin', ':missing' => 'hostname'], 2001);
        }

        // Check if username is set in the configuration
        if (empty($this->_config['username'])) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The ":server_manager" server manager is not fully configured. Please configure the :missing', [':server_manager' => 'DirectAdmin', ':missing' => 'username'], 2001);
        }

        // Check if password is set in the configuration
        if (empty($this->_config['password'])) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The ":server_manager" server manager is not fully configured. Please configure the :missing', [':server_manager' => 'DirectAdmin', ':missing' => 'password'], 2001);
        }
    }

    /**
     * Cancels an account on the DirectAdmin server.
     * This method sends a request to the server to delete the account.
     *
     * Some DirectAdmin servers return an error for this request even though the
     * deletion already succeeded, so on failure we double check whether the
     * account still exists before giving up.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account the account to be cancelled
     *
     * @return bool returns true if the account is successfully cancelled
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if there is an error while sending the request to the server and the account still exists
     */
    public function cancelAccount(\FOSSBilling\Core\Extension\Contract\Server\Account $account): bool
    {
        $fields = [
            'confirmed' => 'Confirm',
            'delete' => 'yes',
            'select0' => $account->getUsername(),
        ];

        try {
            $this->request('API_SELECT_USERS', $fields);
        } catch (\FOSSBilling\Core\Extension\Contract\Server\Exception $e) {
            if ($this->accountExists($account)) {
                throw $e;
            }

            $this->getLog()->info("Deletion of {$account->getUsername()} reported an error, but the account no longer exists on the server.");
        }

        return true;
    }

    /**
     * Checks whether an account still exists on the DirectAdmin server.
     * If the check itself fails, the account is assumed to still exist so a
     * transport, authentication, or permission error is never mistaken for a
     * successful deletion.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account the account to check
     *
     * @return bool true if the account still exists, false otherwise
     */
    private function accountExists(\FOSSBilling\Core\Extension\Contract\Server\Account $account): bool
    {
        try {
            $users = $this->request('API_SHOW_USERS');
        } catch (\FOSSBilling\Core\Extension\Contract\Server\Exception) {
            return true;
        }

        return in_array($account->getUsername(), $users['list'] ?? [], true);
    }

    /**
     * Returns the port number for the DirectAdmin server.
     * If the port is set in the configuration, verify that it's a valid port number (1 - 65535).
     * If a valid port is not set in the configuration, it defaults to 2222.
     *
     * @return int the port number
     */
    public function getPort(): int
    {
        return \FOSSBilling\Core\Utils\Normalizer::normalizePort($this->_config['port'] ?? null, 2222);
    }

    /**
     * Changes the domain of an account on the DirectAdmin server.
     * This method is not supported and will always throw an exception.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account   the account for which the domain is to be changed
     * @param string                                              $newDomain the new domain
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception always throws an exception indicating that the method is not supported
     */
    public function changeAccountDomain(\FOSSBilling\Core\Extension\Contract\Server\Account $account, string $newDomain): never
    {
        throw new \FOSSBilling\Core\Extension\Contract\Server\Exception(':type: does not support :action:', [':type:' => 'DirectAdmin', ':action:' => __trans('changing the account domain')]);
    }

    /**
     * Changes the IP of an account on the DirectAdmin server.
     * This method is not supported and will always throw an exception.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account the account for which the IP is to be changed
     * @param string                                              $newIp   the new IP
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception always throws an exception indicating that the method is not supported
     */
    public function changeAccountIp(\FOSSBilling\Core\Extension\Contract\Server\Account $account, string $newIp): never
    {
        throw new \FOSSBilling\Core\Extension\Contract\Server\Exception(':type: does not support :action:', [':type:' => 'DirectAdmin', ':action:' => __trans('changing the account IP')]);
    }

    /**
     * Changes the package of an account on the DirectAdmin server.
     * This method sends a request to the server to change the package of the account.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account the account for which the package is to be changed
     * @param \FOSSBilling\Core\Extension\Contract\Server\Package $package the new package
     *
     * @return bool returns true if the package is successfully changed
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if there is an error while sending the request to the server
     */
    public function changeAccountPackage(\FOSSBilling\Core\Extension\Contract\Server\Account $account, \FOSSBilling\Core\Extension\Contract\Server\Package $package): bool
    {
        $fields = [
            'user' => $account->getUsername(),
            'package' => $account->getPackage()->getName(),
        ];

        // Match the package name with a server package, if it exists. Otherwise, use custom values.
        $packageName = $package->getCustomValue('package') ?: $package->getName();
        $serverPackages = $this->getUserPackages();
        if (in_array($packageName, $serverPackages)) {
            $this->getLog()->info("Using DirectAdmin package name: {$packageName}.");

            $fields['action'] = 'package';
            $fields['package'] = $packageName;
        } else {
            $this->getLog()->info("Using custom package values: {$packageName} does not exist on the server.");

            $fields['action'] = 'customize';
            $fields = array_merge($fields, $this->getCustomPackageFields($package));
        }

        $this->request('API_MODIFY_USER', $fields);

        return true;
    }

    /**
     * Changes the password of an account on the DirectAdmin server.
     * This method sends a request to the server to change the password of the account.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account     the account for which the password is to be changed
     * @param string                                              $newPassword the new password
     *
     * @return bool returns true if the password is successfully changed
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if there is an error while sending the request to the server
     */
    public function changeAccountPassword(\FOSSBilling\Core\Extension\Contract\Server\Account $account, string $newPassword): bool
    {
        $fields = [
            'username' => $account->getUsername(),
            'passwd' => $newPassword,
            'passwd2' => $newPassword,
        ];

        $this->request('API_USER_PASSWD', $fields);

        return true;
    }

    /**
     * Changes the username of an account on the DirectAdmin server.
     * This method is not supported and will always throw an exception.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account     the account for which the username is to be changed
     * @param string                                              $newUsername the new username
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception always throws an exception indicating that the method is not supported
     */
    public function changeAccountUsername(\FOSSBilling\Core\Extension\Contract\Server\Account $account, string $newUsername): never
    {
        throw new \FOSSBilling\Core\Extension\Contract\Server\Exception(':type: does not support :action:', [':type:' => 'DirectAdmin', ':action:' => __trans('username changes')]);
    }

    /**
     * Creates a new account on the DirectAdmin server.
     * This method sends a request to the server with the account details.
     * If the account is a reseller account, additional fields are included in the request.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account the server account
     *
     * @return bool true if the account is created successfully, false otherwise
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception
     */
    public function createAccount(\FOSSBilling\Core\Extension\Contract\Server\Account $account): bool
    {
        $ips = $this->getIps();
        if (empty($ips)) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('There are no available IPs on this server.');
        }

        $ip = $ips[array_rand($ips)];
        $package = $account->getPackage();
        $client = $account->getClient();
        $reseller = (bool) $account->getReseller();
        $packageName = $this->getProvisioningPackage($account);

        $fields = [
            'action' => 'create',
            'add' => 'Submit',
            'username' => $account->getUsername(),
            'email' => $client->getEmail(),
            'passwd' => $account->getPassword(),
            'passwd2' => $account->getPassword(),
            'domain' => $account->getDomain(),
            'ip' => $reseller ? 'shared' : $this->getProvisioningIp(),
            'notify' => 'no',
        ];

        if ($packageName !== null) {
            $this->getLog()->info("Using DirectAdmin package name: {$packageName}.");
            $fields['package'] = $packageName;
        } else {
            $fields = array_merge($fields, $this->getCustomPackageFields($package));
        }

        $response = $this->request($reseller ? 'API_ACCOUNT_RESELLER' : 'API_ACCOUNT_USER', $fields);
        if (($response['error'] ?? null) !== '0') {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('DirectAdmin did not confirm account creation. Check the server before retrying.');
        }

        return true;
    }

    public static function supportsResumableAccountCreation(): bool
    {
        return true;
    }

    public function prepareAccountCreation(\FOSSBilling\Core\Extension\Contract\Server\Account $account): bool
    {
        if ($this->findProvisioningAccount($account) !== null || $this->findDomainOwner($account) !== null) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The hosting username or domain already exists in DirectAdmin. Check the server before activating this order.');
        }

        return true;
    }

    public function resumeAccountProvisioning(\FOSSBilling\Core\Extension\Contract\Server\Account $account, string $step): void
    {
        if ($step !== 'create') {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Invalid DirectAdmin provisioning step.');
        }

        $existing = $this->findProvisioningAccount($account);
        $owner = $this->findDomainOwner($account);
        if ($existing === null && $owner === null) {
            // Reseller lookups are scoped. Replay only the saved identity and let DirectAdmin reject global collisions.
            $this->createAccount($account);

            return;
        }

        $login = explode('|', (string) $this->_config['username'], 2);
        if ($existing === null
            || $existing['username'] !== $account->getUsername()
            || strcasecmp($existing['domain'], (string) $account->getDomain()) !== 0
            || $existing['creator'] !== end($login)
            || $existing['usertype'] !== ($account->getReseller() ? 'reseller' : 'user')
            || $owner !== $account->getUsername()
            || !$this->matchesProvisioningPackage($account, $existing)) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The existing DirectAdmin account does not match this order. Check the server before retrying.');
        }
    }

    private function findProvisioningAccount(\FOSSBilling\Core\Extension\Contract\Server\Account $account): ?array
    {
        $result = $this->getAccountInfo($account, allowApiError: true);
        if (($result['error'] ?? null) === '1'
            && ($result['text'] ?? null) === 'Cannot show user'
            && ($result['details'] ?? null) === "You don't have control over that user") {
            return null;
        }

        if (($result['error'] ?? null) === '1'
            && ($result['text'] ?? null) === 'Unable to show user'
            && ($result['details'] ?? null) === 'Error reading their user files') {
            // For an admin, this error can also indicate a damaged or partial account.
            $exists = $this->request('API_USER_EXISTS', ['user' => $account->getUsername()], false);
            if (($exists['error'] ?? null) === '0' && ($exists['exists'] ?? null) === '0') {
                return null;
            }
        }

        if (($result['error'] ?? '0') !== '0') {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Could not verify the hosting account in DirectAdmin.');
        }

        foreach (['username', 'domain', 'creator', 'usertype', 'package'] as $field) {
            if (!is_string($result[$field] ?? null) || $result[$field] === '') {
                throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Could not verify the hosting account in DirectAdmin.');
            }
        }

        return $result;
    }

    private function findDomainOwner(\FOSSBilling\Core\Extension\Contract\Server\Account $account): ?string
    {
        $domain = strtolower((string) $account->getDomain());
        $result = $this->request('API_DOMAIN_OWNERS', ['domain' => $domain], false, allowApiError: true);
        if (($result['error'] ?? null) === '1' && ($result['text'] ?? null) === 'Cannot find that domain') {
            return null;
        }

        // parse_str normalizes dots in the domain key to underscores.
        $owner = $result[str_replace('.', '_', $domain)] ?? null;
        if (($result['error'] ?? '0') !== '0' || !is_string($owner) || $owner === '') {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Could not verify the hosting domain in DirectAdmin.');
        }

        return $owner;
    }

    private function getProvisioningPackage(\FOSSBilling\Core\Extension\Contract\Server\Account $account): ?string
    {
        $name = $this->getConfiguredPackageName($account);
        $packages = $account->getReseller()
            ? ($this->request('API_PACKAGES_RESELLER', [], false)['list'] ?? [])
            : $this->getUserPackages();

        return in_array($name, $packages, true) ? $name : null;
    }

    private function matchesProvisioningPackage(\FOSSBilling\Core\Extension\Contract\Server\Account $account, array $existing): bool
    {
        if ($existing['package'] !== 'custom') {
            return $existing['package'] === $this->getConfiguredPackageName($account);
        }

        if ($this->getProvisioningPackage($account) !== null) {
            return false;
        }

        $fields = $this->getCustomPackageFields($account->getPackage());
        foreach (['bandwidth', 'quota', 'vdomains', 'nsubdomains', 'domainptr', 'ftp', 'mysql', 'nemails', 'nemailf', 'nemailml', 'nemailr'] as $field) {
            $expected = $fields[$field];
            if ($expected === null || trim($expected) === '') {
                continue;
            }

            $actual = $existing[$field] ?? null;
            // DirectAdmin can return canonical numeric strings for limits entered with decimals or leading zeroes.
            if (!is_string($actual) || strtolower(trim($actual)) != strtolower(trim($expected))) {
                return false;
            }
        }

        return true;
    }

    private function getConfiguredPackageName(\FOSSBilling\Core\Extension\Contract\Server\Account $account): ?string
    {
        $package = $account->getPackage();

        return $package->getCustomValue('package') ?: $package->getName();
    }

    private function getProvisioningIp(): string
    {
        $ips = $this->getIps();
        if ($ips === []) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('There are no available IPs on this server.');
        }

        return $ips[array_rand($ips)];
    }

    /**
     * Returns the login URL for a reseller account on the DirectAdmin server.
     * This method simply calls the getLoginUrl method, as the URL is the same for reseller accounts.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account|null $account The server account. This parameter is not used in this method.
     *
     * @return string the login URL
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception
     */
    public function getResellerLoginUrl(?\FOSSBilling\Core\Extension\Contract\Server\Account $account = null): string
    {
        return $this->getLoginUrl();
    }

    /**
     * Returns the login URL for the DirectAdmin server.
     * The URL includes the host and port from the configuration.
     * If the 'secure' configuration option is set, the URL uses the 'https' protocol.
     * Otherwise, it uses the 'http' protocol.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account|null $account The server account. This parameter is not used in this method.
     *
     * @return string the login URL
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception
     */
    public function getLoginUrl(?\FOSSBilling\Core\Extension\Contract\Server\Account $account = null): string
    {
        if (!$account) {
            return $this->getPanelUrl();
        }

        $fields = [
            'action' => 'create',
            'expiry' => '30m', // when the URL expires, so does the user session
            'login_keys_notify_on_creation' => 0,
            'redirect-url' => $this->getPanelUrl(),
            'type' => 'one_time_url',
        ];

        $result = $this->request('API_LOGIN_KEYS', $fields, true, $account->getUsername());

        return $result['details'];
    }

    private function getPanelUrl(): string
    {
        $host = $this->_config['host'];
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $host = '[' . $host . ']';
        }

        $scheme = $this->_config['secure'] ? 'https' : 'http';

        return $scheme . '://' . $host . ':' . $this->getPort();
    }

    /**
     * Generates a username for a new account on the DirectAdmin server.
     * The username is based on the domain name, but is sanitized to be alphanumeric and start with a letter.
     * The username is also limited to 10 characters to avoid collisions.
     *
     * @param string $domain the domain name
     *
     * @return string the generated username
     *
     * @throws RandomException
     */
    #[\Override]
    public function generateUsername(string $domain): string
    {
        $prefix = $this->_config['config']['userprefix'] ?? '';

        // Username must be alphanumeric.
        $username = preg_replace('/[^A-Za-z0-9]/', '', $prefix . $domain);

        // Username must start with a-z.
        $username = is_numeric(substr((string) $username, 0, 1)) ? substr_replace($username, chr(random_int(97, 122)), 0, 1) : $username;

        // Username must be at most 10 characters long, and sufficiently random to avoid collisions.
        $username = substr((string) $username, 0, 7);

        $random_number = random_int(0, 99);

        return $username . $random_number;
    }

    /**
     * Tests the connection to the DirectAdmin server.
     * This method sends a request to the server and checks if the response is an array.
     *
     * @return bool true if the connection is successful, false otherwise
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception
     */
    public function testConnection(): bool
    {
        // Makes login test connection. As we don't currently force JSON, DirectAdmin will return HTML on a failed attempt, which causes the request to throw an error.
        $this->request('API_LOGIN_TEST');

        return true;
    }

    /**
     * Account synchronization is not supported by this manager.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account the server account
     *
     * @return \FOSSBilling\Core\Extension\Contract\Server\Account the same server account
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception
     */
    public function synchronizeAccount(\FOSSBilling\Core\Extension\Contract\Server\Account $account): \FOSSBilling\Core\Extension\Contract\Server\Account
    {
        throw new \FOSSBilling\Core\Extension\Contract\Server\UnsupportedOperationException(':type: does not support :action:', [':type:' => 'DirectAdmin', ':action:' => __trans('synchronizing the account')]);
    }

    /**
     * Suspends an account on the DirectAdmin server.
     * This method sends a request to the server to suspend the account.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account the account to be suspended
     *
     * @return bool returns true if the account is already suspended or is successfully suspended
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if there is an error while sending the request to the server
     */
    public function suspendAccount(\FOSSBilling\Core\Extension\Contract\Server\Account $account): bool
    {
        $info = $this->getAccountInfo($account);
        if ($info['suspended'] == 'yes') {
            return true;
        }

        $fields = [
            'location' => 'USER_SHOW',
            'suspend' => 'Suspend',
            'select0' => $account->getUsername(),
        ];
        $note = $account->getNote();
        if ($note !== null && $note !== '') {
            $fields['reason'] = strcasecmp($note, 'Non-payment') === 0 ? 'billing' : 'other';
            $fields['details'] = $note;
        }

        $this->request('API_SELECT_USERS', $fields);

        return true;
    }

    /**
     * Unsuspends an account on the DirectAdmin server.
     * This method sends a request to the server to unsuspend the account.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account the account to be unsuspended
     *
     * @return bool returns true if the account is successfully unsuspended
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if the account is not suspended or there is an error while sending the request to the server
     */
    public function unsuspendAccount(\FOSSBilling\Core\Extension\Contract\Server\Account $account): bool
    {
        $info = $this->getAccountInfo($account);
        if ($info['suspended'] == 'no') {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Server Manager DirectAdmin Error: "Account is not suspended"');
        }

        $fields = [
            'location' => 'USER_SHOW',
            'suspend' => 'Unsuspend',
            'select0' => $account->getUsername(),
        ];

        $this->request('API_SELECT_USERS', $fields);

        return true;
    }

    /**
     * Modifies an existing account on the DirectAdmin server.
     * This method sends a request to the server with the updated account details.
     * If certain account parameters are set to 'unlimited', the corresponding fields are set to 'ON'.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account the server account to be modified
     *
     * @return bool returns true if the account is modified successfully
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if there is an error while sending the request to the server
     */
    public function modifyAccount(\FOSSBilling\Core\Extension\Contract\Server\Account $account): bool
    {
        $package = $account->getPackage();

        $fields = $this->getCustomPackageFields($package);
        $fields['dnscontrol'] = $this->getCustomPackageFlag($package, 'dnscontrol', 'ON');
        $fields['sysinfo'] = $this->getCustomPackageFlag($package, 'sysinfo', 'ON');
        $fields['action'] = 'customize';
        $fields['ns1'] = $account->getNs1();
        $fields['ns2'] = $account->getNs2();
        $fields['user'] = $account->getUsername();

        $this->request('API_MODIFY_USER', $fields);

        return true;
    }

    /**
     * Sends a request to the DirectAdmin server.
     *
     * @param string $command       the command to be executed on the server
     * @param array  $fields        the fields to be included in the request
     * @param bool   $post          Whether the request should be a POST request. If false, a GET request is sent.
     * @param bool   $allowApiError return API-level errors to the caller for lookup verification
     *
     * @return array the response from the server, parsed into an array
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if there is an error while sending the request or if the server returns an error
     */
    private function request(string $command, array $fields = [], bool $post = true, string $asUser = '', bool $allowApiError = false): array
    {
        $verifyTls = \FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($this->_config['config']['tls_verify'] ?? true, true);

        // Support login-as for non-admin functions
        $username = $this->_config['username'];
        if ($asUser) {
            $username .= '|' . $asUser;
        }

        // Get the HTTP client with the basic authentication and timeout options set
        $httpClient = $this->getHttpClient()->withOptions([
            'auth_basic' => [$username, $this->_config['password']],
            'headers' => $allowApiError ? ['X-Language-Override' => 'en'] : [],
            'timeout' => 60,
            'verify_host' => $verifyTls,
            'verify_peer' => $verifyTls,
        ]);

        // Construct the URL for the request
        $url = $this->getPanelUrl() . '/CMD_' . $command;
        if (!$post && $fields !== []) {
            $url .= '?' . http_build_query($fields);
        }

        // Log the URL for debugging purposes
        $this->getLog()->debug($url);

        try {
            // If it's a POST request, include the fields in the request body
            if ($post) {
                $request = $httpClient->request('POST', $url, [
                    'body' => $fields,
                ]);
            } else {
                // Otherwise, send a GET request
                $request = $httpClient->request('GET', $url);
            }

            $data = $request->getContent();
        } catch (TransportExceptionInterface|HttpExceptionInterface $error) {
            // If there is an error while sending the request, throw an exception
            $exception = new \FOSSBilling\Core\Extension\Contract\Server\Exception('HttpClientException: :error', [':error' => $error->getMessage()]);
            $this->getLog()->error($exception->getMessage());

            throw $exception;
        }

        // Check if the response data contains HTML, as some endpoints return HTML if the request fails (such as auth requests)
        if (str_contains($data, '<!doctype html>') || str_contains($data, 'DirectAdmin Login')) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Failed to connect to the :type: server. Please verify your credentials and configuration', [':type:' => 'DirectAdmin']);
        }

        // Check if the response data contains an error message indicating that the request cannot be executed
        if (str_contains($data, "The request you've made cannot be executed because it does not exist in your authority level")) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Server Manager DirectAdmin Error: "The request you have made cannot be executed because it does not exist in your authority level"');
        }

        // Parse the response data into an array
        $response = $this->parseResponse($data);

        // If the response contains an error, log the error and throw an exception
        if (!$allowApiError && isset($response['error']) && $response['error'] == 1) {
            $placeholders = [':action:' => $command, ':type:' => 'DirectAdmin'];
            $this->getLog()->error('Failed to ' . $command . ' on the DirectAdmin server: ' . ($response['text'] ?? '') . ': ' . ($response['details'] ?? ''));

            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Failed to :action: on the :type: server, check the error logs for further details', $placeholders);
        }

        // Return the parsed response data, or an empty array if the response is empty
        return empty($response) ? [] : $response;
    }

    /**
     * Parses the response data from the DirectAdmin server.
     * It first logs the raw response data for debugging purposes.
     * Then it replaces certain HTML entities in the data with their corresponding characters.
     * After that, it parses the data into an array using PHP's parse_str function.
     * Finally, it logs the parsed response data and returns it.
     *
     * @param string $data the raw response data from the DirectAdmin server
     *
     * @return array the parsed response data
     */
    private function parseResponse(string $data): array
    {
        // Log the raw response data for debugging purposes
        $this->getLog()->debug('Raw Response: ' . $data);

        // Replace certain HTML entities in the data with their corresponding characters.
        // The fully-terminated entity is replaced first so the legacy unterminated
        // form (missing the trailing semicolon) doesn't leave a stray ";" behind.
        $data = str_replace(['&#39;', '&#39'], "'", $data);
        $data = preg_replace('|(\&\#\d+)|', '$1;', $data);
        $data = html_entity_decode((string) $data);

        // Parse the data into an array
        parse_str($data, $response);

        // Log the parsed response data for debugging purposes
        $this->getLog()->debug('Parsed Response: ' . print_r($response, true));

        // Return the parsed response data
        return $response;
    }

    /**
     * Retrieves the list of IPs from the DirectAdmin server.
     *
     * @return array the list of IPs
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if there is an error while sending the request to the server
     */
    private function getIps(): array
    {
        $results = $this->request('API_SHOW_RESELLER_IPS', [], false);

        return $results['list'] ?? [];
    }

    /**
     * Builds the custom package fields array for DirectAdmin API requests.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Package $package the package to extract custom fields from
     *
     * @return array the custom package fields including unlimited flags
     */
    private function getCustomPackageFields(\FOSSBilling\Core\Extension\Contract\Server\Package $package): array
    {
        $fields = [
            'aftp' => $this->getCustomPackageFlag($package, 'aftp'),
            'bandwidth' => $package->getBandwidth(),
            'catchall' => $this->getCustomPackageFlag($package, 'catchall'),
            'cgi' => $this->getCustomPackageFlag($package, 'cgi'),
            'cron' => $this->getCustomPackageFlag($package, 'cron'),
            'dnscontrol' => $this->getCustomPackageFlag($package, 'dnscontrol', 'ON'),
            'domainptr' => $package->getMaxParkedDomains(),
            'ftp' => $package->getMaxFtp(),
            'login_keys' => $this->getCustomPackageFlag($package, 'login_keys'),
            'mysql' => $package->getMaxSql(),
            'nemailf' => $package->getCustomValue('nemailf'),
            'nemailml' => $package->getCustomValue('nemailml'),
            'nemailr' => $package->getCustomValue('nemailr'),
            'nemails' => $package->getMaxPop(),
            'nsubdomains' => $package->getMaxSubdomains(),
            'php' => $this->getCustomPackageFlag($package, 'php'),
            'quota' => $package->getQuota(),
            'spam' => $this->getCustomPackageFlag($package, 'spam'),
            'ssh' => $this->getCustomPackageFlag($package, 'ssh'),
            'ssl' => $this->getCustomPackageFlag($package, 'ssl'),
            'suspend_at_limit' => $this->getCustomPackageFlag($package, 'suspend_at_limit'),
            'sysinfo' => $this->getCustomPackageFlag($package, 'sysinfo', 'ON'),
            'vdomains' => $package->getMaxDomains(),
        ];

        if ($package->getBandwidth() == 'unlimited') {
            $fields['ubandwidth'] = 'ON';
        }

        if ($package->getQuota() == 'unlimited') {
            $fields['uquota'] = 'ON';
        }

        if ($package->getMaxDomains() == 'unlimited') {
            $fields['uvdomains'] = 'ON';
        }

        if ($package->getMaxSubdomains() == 'unlimited') {
            $fields['unsubdomains'] = 'ON';
        }

        if ($package->getMaxParkedDomains() == 'unlimited') {
            $fields['udomainptr'] = 'ON';
        }

        if ($package->getMaxPop() == 'unlimited') {
            $fields['unemails'] = 'ON';
        }

        if ($package->getMaxSql() == 'unlimited') {
            $fields['umysql'] = 'ON';
        }

        if ($package->getMaxFtp() == 'unlimited') {
            $fields['uftp'] = 'ON';
        }

        if ($fields['nemailf'] == 'unlimited') {
            $fields['unemailf'] = 'ON';
        }

        if ($fields['nemailml'] == 'unlimited') {
            $fields['unemailml'] = 'ON';
        }

        if ($fields['nemailr'] == 'unlimited') {
            $fields['unemailr'] = 'ON';
        }

        return $fields;
    }

    private function getCustomPackageFlag(\FOSSBilling\Core\Extension\Contract\Server\Package $package, string $key, string $default = 'OFF'): string
    {
        $value = $package->getCustomValue($key);
        if ($value === null) {
            return $default;
        }

        return \FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($value) ? 'ON' : 'OFF';
    }

    /**
     * Retrieves the information of an account from the DirectAdmin server.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account the account for which the information is to be retrieved
     *
     * @return array the account information
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if there is an error while sending the request to the server
     */
    private function getAccountInfo(\FOSSBilling\Core\Extension\Contract\Server\Account $account, bool $allowApiError = false): array
    {
        // CMD_API_SHOW_USER_CONFIG only accepts the `user` parameter.
        $fields = [
            'user' => $account->getUsername(),
        ];

        // CMD_API_SHOW_USER_CONFIG is documented as GET-only by DirectAdmin,
        // so the user parameter must travel in the query string.
        return $this->request('API_SHOW_USER_CONFIG', $fields, false, allowApiError: $allowApiError);
    }

    /**
     * Retrieves the list of user packages on the DirectAdmin server.
     *
     * @return array the list of user packages available on the DirectAdmin server
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if there is an error while sending the request to the server
     */
    private function getUserPackages(): array
    {
        return $this->request('API_PACKAGES_USER', [], false)['list'] ?? [];
    }
}
