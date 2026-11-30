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
class CWP extends \FOSSBilling\Core\Extension\Contract\Server\Manager
{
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
                            'placeholder' => __trans('API key you generated from within CWP.'),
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

        // `timer` is undocumented by CWP and controls how long the generated
        // session URL stays valid. CWP's own WHMCS module uses 5.
        $data = [
            'action' => 'list',
            'user' => $account->getUsername(),
            'timer' => 5,
        ];

        try {
            $session = $this->request('user_session', $data);
            $url = is_array($session) ? ($session['details'][0]['url'] ?? null) : null;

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
    public function changeAccountPassword(\FOSSBilling\Core\Extension\Contract\Server\Account $account, string $newPassword): bool
    {
        $this->getLog()->info('Changing password on account ' . $account->getUsername());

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
