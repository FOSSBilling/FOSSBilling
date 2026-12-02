<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license   http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace FOSSBilling\Extension\Manager\Whm;

use Random\RandomException;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;

/**
 * cPanel API.
 *
 * @see https://api.docs.cpanel.net/whm/introduction
 */
class Whm extends \FOSSBilling\Core\Extension\Contract\Server\Manager
{
    /**
     * Returns the form configuration for the WHM (cPanel) server manager.
     *
     * @return array the form configuration as an associative array
     */
    public static function getForm(): array
    {
        return [
            'label' => 'WHM (cPanel)',
            'form' => [
                'credentials' => [
                    'fields' => [
                        [
                            'name' => 'username',
                            'type' => 'text',
                            'label' => 'Username',
                            'placeholder' => 'Username to connect to the server',
                            'required' => true,
                            'secret' => true,
                        ],
                        [
                            'name' => 'accesshash',
                            'type' => 'text',
                            'label' => 'Access Hash or API Token',
                            'placeholder' => 'Access hash or WHM API token to connect to the server',
                            'required' => true,
                            'secret' => true,
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * Initializes the WHM server manager.
     * Checks if the necessary configuration options are set and throws an exception if any are missing.
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if any necessary configuration options are missing
     */
    public function init(): void
    {
        if (empty($this->_config['host'])) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The ":server_manager" server manager is not fully configured. Please configure the :missing', [':server_manager' => 'cPanel WHM', ':missing' => 'hostname'], 2001);
        }

        if (empty($this->_config['username'])) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The ":server_manager" server manager is not fully configured. Please configure the :missing', [':server_manager' => 'cPanel WHM', ':missing' => 'username'], 2001);
        }

        if (empty($this->_config['password']) && empty($this->_config['accesshash'])) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The ":server_manager" server manager is not fully configured. Please configure the :missing', [':server_manager' => 'cPanel WHM', ':missing' => 'authentication credentials'], 2001);
        }

        // If port not set, use WHM default.
        $this->_config['port'] = \FOSSBilling\Core\Utils\Normalizer::normalizePort($this->_config['port'] ?? null, 2087);
    }

    /**
     * Returns the login URL for a cPanel account.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account|null $account The account for which to get the login URL. This parameter is currently not used.
     *
     * @return string the login URL
     */
    public function getLoginUrl(?\FOSSBilling\Core\Extension\Contract\Server\Account $account = null): string
    {
        if ($account) {
            $action = 'create_user_session';
            $params = [
                'api.version' => 2,
                'user' => $account->getUsername(),
                'service' => 'cpaneld',
            ];

            try {
                $response = $this->request($action, $params);
                if (isset($response->data->url)) {
                    return $response->data->url;
                }
                $this->getLog()->error('Unexpected API response: ' . print_r($response, true));

                return 'https://' . $this->_config['host'] . '/cpanel';
            } catch (\FOSSBilling\Core\Extension\Contract\Server\Exception $e) {
                $this->getLog()->error("Failed to get login URL: {$e->getMessage()}.");

                return 'https://' . $this->_config['host'] . '/cpanel';
            }
        } else {
            return 'https://' . $this->_config['host'] . '/cpanel';
        }
    }

    /**
     * Returns the login URL for a WHM reseller account.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account|null $account The account for which to get the login URL. This parameter is currently not used.
     *
     * @return string the login URL
     */
    public function getResellerLoginUrl(?\FOSSBilling\Core\Extension\Contract\Server\Account $account = null): string
    {
        if ($account) {
            // API action for creating a user session
            $action = 'create_user_session';
            $params = [
                'api.version' => 2,
                'user' => $account->getUsername(),
                'service' => 'whostmgrd',
            ];

            try {
                // Call the request function
                $response = $this->request($action, $params);
                // Check if the response is an object and access it accordingly
                if (isset($response->data->url)) {
                    return $response->data->url;
                }
                $this->getLog()->error('Unexpected API response: ' . print_r($response, true));

                return 'https://' . $this->_config['host'] . '/whm';
            } catch (\FOSSBilling\Core\Extension\Contract\Server\Exception $e) {
                $this->getLog()->error("Failed to get login URL: {$e->getMessage()}.");

                return 'https://' . $this->_config['host'] . '/whm';
            }
        } else {
            return 'https://' . $this->_config['host'] . '/whm';
        }
    }

    /**
     * Tests the connection to the WHM server.
     * Sends a request to the WHM server to get its version.
     *
     * @return true if the connection was successful
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if an error occurs during the request
     */
    public function testConnection(): bool
    {
        $this->request('version');

        return true;
    }

    /**
     * Generates a username for a new account on the WHM server.
     * The username is generated based on the domain name, with some modifications to comply with WHM's username restrictions.
     *
     * @param string $domain the domain name for which to generate a username
     *
     * @return string the generated username
     *
     * @throws RandomException if an error occurs during the generation of a random number
     */
    #[\Override]
    public function generateUsername(string $domain): string
    {
        $processedDomain = strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $domain));
        $username = substr($processedDomain, 0, 7) . random_int(0, 9);

        // WHM doesn't allow usernames to start with "test", so replace it with a random string if it does (test3456 would then become something like a62f93456).
        if (str_starts_with($username, 'test')) {
            $username = substr_replace($username, 'a' . bin2hex(random_bytes(2)), 0, 5);
        }

        // WHM doesn't allow usernames to start with a number, so automatically append the letter 'a' to the start of a username that does.
        if (is_numeric(substr($username, 0, 1))) {
            $username = substr_replace($username, 'a', 0, 1);
        }

        return $username;
    }

    /**
     * Synchronizes an account with the WHM server.
     * Sends a request to the WHM server to get the account's details and updates the \FOSSBilling\Core\Extension\Contract\Server\Account object accordingly.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account the account to be synchronized
     *
     * @return \FOSSBilling\Core\Extension\Contract\Server\Account the updated account
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if an error occurs during the request, or if the account does not exist on the WHM server
     */
    public function synchronizeAccount(\FOSSBilling\Core\Extension\Contract\Server\Account $account): \FOSSBilling\Core\Extension\Contract\Server\Account
    {
        $this->getLog()->info('Synchronizing account {domain} {username} with server', ['domain' => $account->getDomain(), 'username' => $account->getUsername()]);

        $action = 'accountsummary';
        $varHash = [
            'user' => $account->getUsername(),
        ];

        $result = $this->request($action, $varHash);
        if (!isset($result->acct[0])) {
            $this->getLog()->error('Could not synchronize account with cPanel server. Account does not exist.');

            return $account;
        }

        $acc = $result->acct[0];

        $new = clone $account;
        $new->setSuspended((bool) $acc->suspended);
        $new->setDomain($acc->domain);
        $new->setUsername($acc->user);
        $new->setIp($acc->ip);

        return $new;
    }

    /**
     * Creates a new account on the WHM server.
     * Sends a request to the WHM server to create a new account with the details provided in the \FOSSBilling\Core\Extension\Contract\Server\Account object.
     * If the account is a reseller account, it also sets up the reseller and, if the hosting plan defines an
     * 'acl' custom value, assigns that ACL list to it.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account The account to be created. This object should contain all the necessary details for the new account.
     *
     * @return bool returns true if the account was successfully created, false otherwise
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if an error occurs during the request, or if the response from the WHM server indicates an error
     */
    public function createAccount(\FOSSBilling\Core\Extension\Contract\Server\Account $account): bool
    {
        // Log the account creation
        $this->getLog()->info('Creating account ' . $account->getUsername());

        // Get the client and package associated with the account
        $client = $account->getClient();
        $package = $account->getPackage();

        // Check if the package exists on the WHM server, create it if not
        $this->checkPackageExists($package, true);

        // Prepare the parameters for the API request
        $action = 'createacct';
        $varHash = [
            'username' => $account->getUsername(),
            'domain' => $account->getDomain(),
            'password' => $account->getPassword(),
            'contactemail' => $client->getEmail(),
            'plan' => $this->getPackageName($package),
            'useregns' => 0,
        ];

        // If the account is a reseller account, add the 'reseller' parameter
        if ($account->getReseller()) {
            $varHash['reseller'] = 1;
        }

        // Send the request to the WHM API
        $json = $this->request($action, $varHash);
        $result = ($json->result[0]->status == 1);

        if ($result && $account->getReseller()) {
            $this->resumeAccountProvisioning($account, 'setupreseller');
        }

        // Return the result of the account creation
        return $result;
    }

    public static function supportsResumableAccountCreation(): bool
    {
        return true;
    }

    public function prepareAccountCreation(\FOSSBilling\Core\Extension\Contract\Server\Account $account): bool
    {
        if ($this->findProvisioningAccount($account) !== null) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The hosting account already exists. Check the server before activating this order.');
        }

        return true;
    }

    private function findProvisioningAccount(\FOSSBilling\Core\Extension\Contract\Server\Account $account): ?object
    {
        $response = $this->request('listaccts', [
            'api.version' => 1,
            'search' => $account->getUsername(),
            'searchtype' => 'user',
            'searchmethod' => 'exact',
        ]);
        if (($response->metadata->result ?? null) != 1 || !isset($response->data->acct) || !is_array($response->data->acct) || count($response->data->acct) > 1) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Could not verify the hosting account on the WHM server.');
        }

        if ($response->data->acct === []) {
            return null;
        }
        $existing = $response->data->acct[0] ?? null;
        if (!is_object($existing)) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Could not verify the hosting account on the WHM server.');
        }

        return $existing;
    }

    public function resumeAccountProvisioning(\FOSSBilling\Core\Extension\Contract\Server\Account $account, string $step): void
    {
        if (!in_array($step, ['create', 'setupreseller', 'setacls'], true) || ($step !== 'create' && !$account->getReseller())) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Invalid WHM provisioning step.');
        }

        $existing = $this->findProvisioningAccount($account);
        if ($step === 'create' && $existing === null) {
            if (!$this->createAccount($account)) {
                throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The server manager did not create the hosting account.');
            }

            return;
        }
        if ($existing === null
            || ($existing->user ?? null) !== $account->getUsername()
            || ($existing->domain ?? null) !== $account->getDomain()
            || ($existing->owner ?? null) !== $this->_config['username']
            || ($existing->plan ?? null) !== $this->getPackageName($account->getPackage())) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('The existing WHM account does not match this order. Check the server before retrying.');
        }

        if ($step === 'create') {
            if (!$account->getReseller()) {
                return;
            }
            $step = 'setupreseller';
        }

        try {
            if ($step === 'setupreseller') {
                $this->request('setupreseller', ['user' => $account->getUsername(), 'makeowner' => 0]);
                $step = 'setacls';
            }

            $acl = $account->getPackage()->getCustomValue('acl');
            if (!empty($acl)) {
                $this->request('setacls', ['reseller' => $account->getUsername(), 'acllist' => $acl]);
            }
        } catch (\Throwable) {
            // createacct succeeded; preserve the pending step instead of creating the account again.
            throw new \FOSSBilling\Core\Extension\Contract\Server\PartialProvisioningException($step);
        }
    }

    /**
     * Suspends an account on the WHM server.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account the account to be suspended
     *
     * @return bool returns true if the account was successfully suspended
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if an error occurs during the request
     */
    public function suspendAccount(\FOSSBilling\Core\Extension\Contract\Server\Account $account): bool
    {
        // Log the suspension
        $this->getLog()->info('Suspending account ' . $account->getUsername());

        // Define the action and parameters for the API request
        $action = 'suspendacct';
        $varHash = [
            'user' => $account->getUsername(),
            'reason' => $account->getNote(),
        ];

        // Send the request to the WHM API
        $this->request($action, $varHash);

        return true;
    }

    /**
     * Unsuspends an account on the WHM server.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account the account to be unsuspended
     *
     * @return bool returns true if the account was successfully unsuspended
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if an error occurs during the request
     */
    public function unsuspendAccount(\FOSSBilling\Core\Extension\Contract\Server\Account $account): bool
    {
        // Log the unsuspension
        $this->getLog()->info('Activating account ' . $account->getUsername());

        // Define the action and parameters for the API request
        $action = 'unsuspendacct';
        $varHash = [
            'user' => $account->getUsername(),
        ];

        // Send the request to the WHM API
        $this->request($action, $varHash);

        return true;
    }

    /**
     * Cancels an account on the WHM server.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account the account to be cancelled
     *
     * @return bool returns true if the account was successfully cancelled
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if an error occurs during the request
     */
    public function cancelAccount(\FOSSBilling\Core\Extension\Contract\Server\Account $account): bool
    {
        // Log the cancellation
        $this->getLog()->info('Canceling account ' . $account->getUsername());

        // Define the action and parameters for the API request
        $action = 'removeacct';
        $varHash = [
            'user' => $account->getUsername(),
            'keepdns' => 0,
        ];

        // Send the request to the WHM API
        $this->request($action, $varHash);

        return true;
    }

    /**
     * Changes the package of an account on the WHM server.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account the account for which to change the package
     * @param \FOSSBilling\Core\Extension\Contract\Server\Package $package the new package
     *
     * @return bool returns true if the package was successfully changed
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if an error occurs during the request
     */
    public function changeAccountPackage(\FOSSBilling\Core\Extension\Contract\Server\Account $account, \FOSSBilling\Core\Extension\Contract\Server\Package $package): bool
    {
        // Log the package change
        $this->getLog()->info('Changing account ' . $account->getUsername() . ' package');

        // Check if the package exists on the WHM server, create it if not
        $this->checkPackageExists($package, true);

        // Define the action and parameters for the API request
        $varHash = [
            'user' => $account->getUsername(),
            'pkg' => $this->getPackageName($package),
        ];

        // Send the request to the WHM API
        $this->request('changepackage', $varHash);

        return true;
    }

    /**
     * Changes the password of an account on the WHM server.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account     the account for which to change the password
     * @param string                                              $newPassword the new password
     *
     * @return bool returns true if the password was successfully changed
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if an error occurs during the request
     */
    public function changeAccountPassword(\FOSSBilling\Core\Extension\Contract\Server\Account $account, string $newPassword): bool
    {
        // Log the password change
        $this->getLog()->info('Changing account ' . $account->getUsername() . ' password');

        // Define the action and parameters for the API request
        $action = 'passwd';
        $varHash = [
            'user' => $account->getUsername(),
            'pass' => $newPassword,
            'db_pass_update' => true,
        ];

        // Send the request to the WHM API
        $result = $this->request($action, $varHash);

        // If the password change failed, throw an exception
        if (isset($result->passwd[0]) && $result->passwd[0]->status == 0) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception($result->passwd[0]->statusmsg);
        }

        return true;
    }

    /**
     * Changes the username of an account on the WHM server.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account     the account for which to change the username
     * @param string                                              $newUsername the new username
     *
     * @return bool returns true if the username was successfully changed
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if an error occurs during the request
     */
    public function changeAccountUsername(\FOSSBilling\Core\Extension\Contract\Server\Account $account, string $newUsername): bool
    {
        // Log the username change
        $this->getLog()->info('Changing account ' . $account->getUsername() . ' username');

        // Define the action and parameters for the API request
        $action = 'modifyacct';
        $varHash = [
            'user' => $account->getUsername(),
            'newuser' => $newUsername,
        ];

        // Send the request to the WHM API
        $this->request($action, $varHash);

        return true;
    }

    /**
     * Changes the domain of an account on the WHM server.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account   the account for which to change the domain
     * @param string                                              $newDomain the new domain
     *
     * @return bool returns true if the domain was successfully changed
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if an error occurs during the request
     */
    public function changeAccountDomain(\FOSSBilling\Core\Extension\Contract\Server\Account $account, string $newDomain): bool
    {
        // Log the domain change
        $this->getLog()->info('Changing account ' . $account->getUsername() . ' domain');

        // Define the action and parameters for the API request
        $action = 'modifyacct';
        $varHash = [
            'user' => $account->getUsername(),
            'domain' => $newDomain,
        ];

        // Send the request to the WHM API
        $this->request($action, $varHash);

        return true;
    }

    /**
     * Changes the IP of an account on the WHM server.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Account $account the account for which to change the IP
     * @param string                                              $newIp   the new IP
     *
     * @return bool returns true if the IP was successfully changed
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if an error occurs during the request
     */
    public function changeAccountIp(\FOSSBilling\Core\Extension\Contract\Server\Account $account, string $newIp): bool
    {
        // Log the IP change
        $this->getLog()->info('Changing account ' . $account->getUsername() . ' ip');

        // Define the action and parameters for the API request
        $action = 'setsiteip';
        $varHash = [
            'domain' => $account->getDomain(),
            'ip' => $newIp,
        ];

        // Send the request to the WHM API
        $this->request($action, $varHash);

        return true;
    }

    /**
     * Retrieves the packages from the WHM server.
     *
     * @return array an array of packages, each represented as an associative array of package details
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if an error occurs during the request
     */
    public function getPackages(): array
    {
        // Send a request to the WHM server to list the packages.
        // `want=all` ensures reseller tokens also see packages they cannot
        // create accounts with, which plain `listpkgs` may filter out.
        $pkgs = $this->request('listpkgs', ['want' => 'all']);
        $packages = $this->extractPackageList($pkgs);
        $return = [];

        // Iterate over the packages and add their details to the return array
        foreach ($packages as $pkg) {
            $name = (string) $this->getPackageField($pkg, ['name'], '');
            if ($name === '') {
                continue;
            }
            $return[] = [
                'title' => $name,
                'name' => $name,
                'feature_list' => $this->getPackageField($pkg, ['FEATURELIST', 'featurelist']),
                'theme' => $this->getPackageField($pkg, ['CPMOD', 'cpmod']),
                'quota' => $this->getPackageField($pkg, ['QUOTA', 'quota']),
                'bandwidth' => $this->getPackageField($pkg, ['BWLIMIT', 'bwlimit']),
                'max_ftp' => $this->getPackageField($pkg, ['MAXFTP', 'maxftp']),
                'max_sql' => $this->getPackageField($pkg, ['MAXSQL', 'maxsql']),
                'max_emails' => $this->getPackageField($pkg, ['MAXLST', 'maxlst']),
                'max_sub' => $this->getPackageField($pkg, ['MAXSUB', 'maxsub']),
                'max_pop' => $this->getPackageField($pkg, ['MAXPOP', 'maxpop']),
                'max_park' => $this->getPackageField($pkg, ['MAXPARK', 'maxpark']),
                'max_addon' => $this->getPackageField($pkg, ['MAXADDON', 'maxaddon']),
                'has_shell' => $this->getPackageField($pkg, ['HASSHELL', 'hasshell'], 'n') == 'n' ? 0 : 1,
                'has_ip' => $this->getPackageField($pkg, ['IP', 'ip'], 'n') == 'n' ? 0 : 1,
                'has_cgi' => $this->getPackageField($pkg, ['CGI', 'cgi'], 'n') == 'n' ? 0 : 1,
                'has_frontpage' => $this->getPackageField($pkg, ['FRONTPAGE', 'frontpage'], 'n') == 'n' ? 0 : 1,
                'free_registration' => 0,
                'free_transfer' => 0,
                'free_renewal' => 0,
            ];
        }

        return $return;
    }

    /**
     * Sends a request to the WHM server and returns the response.
     * This method sends a request to the WHM server using the provided action and parameters.
     * It handles the creation of the HTTP client, the construction of the request URL and headers,
     * and the sending of the request. It also handles any errors that may occur during the request,
     * logging them and throwing a \FOSSBilling\Core\Extension\Contract\Server\Exception if necessary.
     *
     * @param string $action the action to be performed on the WHM server
     * @param array  $params the parameters to be sent with the request
     *
     * @return mixed the response from the WHM server, decoded from JSON into a PHP variable
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if an error occurs during the request, or if the response from the WHM server indicates an error
     */
    private function request(string $action, array $params = []): mixed
    {
        $verifyTls = \FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($this->_config['config']['tls_verify'] ?? true, true);

        // Create the HTTP client with the necessary options
        $client = $this->getHttpClient()->withOptions([
            'verify_peer' => $verifyTls,
            'verify_host' => $verifyTls,
            'timeout' => 90, // Account creation can timeout if set too low - see #1086.
        ]);

        // Construct the request URL
        $url = ($this->_config['secure'] ? 'https' : 'http') . '://' . $this->_config['host'] . ':' . $this->_config['port'] . '/json-api/' . $action;

        // Construct the authorization header
        $username = $this->_config['username'];
        $accessHash = $this->_config['accesshash'];
        $password = $this->_config['password'];
        $authHeader = (!empty($accessHash)) ? 'WHM ' . $username . ':' . $accessHash
            : 'Basic ' . $username . ':' . $password;

        // Log the request
        $this->getLog()->debug('Requesting WHM server action "{action}" with params "{params}"', ['action' => $action, 'params' => print_r($params, true)]);

        // Send the request and handle any errors
        try {
            $response = $client->request('POST', $url, [
                'headers' => ['Authorization' => $authHeader],
                'body' => $params,
            ]);
        } catch (HttpExceptionInterface $error) {
            $e = new \FOSSBilling\Core\Extension\Contract\Server\Exception('HttpClientException: :error', [':error' => $error->getMessage()]);
            $this->getLog()->error($e->getMessage());

            throw $e;
        }

        // Decode the response from JSON into a PHP variable
        $body = $response->getContent();
        $json = json_decode($body);

        // Check the response for errors and throw a \FOSSBilling\Core\Extension\Contract\Server\Exception if any are found
        if (!is_object($json)) {
            $msg = sprintf('Function call "%s" response is invalid, body: %s', $action, $body);
            $this->getLog()->critical($msg);

            $placeholders = [':action:' => $action, ':type:' => 'cPanel'];

            throw new \FOSSBilling\Core\Extension\Contract\Server\Exception('Failed to :action: on the :type: server, check the error logs for further details', $placeholders);
        }

        if (isset($json->cpanelresult->error)) {
            $reason = (string) $json->cpanelresult->error;

            $this->throwWhmError($action, $reason);
        }

        if (isset($json->data->result) && $json->data->result == '0') {
            $reason = (string) ($json->data->reason ?? 'Unknown error');

            $this->throwWhmError($action, $reason);
        }

        if (isset($json->result) && is_array($json->result) && $json->result[0]->status == 0) {
            $reason = (string) ($json->result[0]->statusmsg ?? 'Unknown error');

            $this->throwWhmError($action, $reason);
        }

        if (isset($json->status) && $json->status != '1') {
            $reason = (string) ($json->statusmsg ?? 'Unknown error');

            $this->throwWhmError($action, $reason);
        }

        if (isset($json->metadata->result) && $json->metadata->result == '0') {
            $reason = (string) ($json->metadata->reason ?? 'Unknown error');
            if ($action === 'listaccts'
                && ($json->metadata->command ?? null) === $action
                && $json->metadata->result === 0
                && $reason === 'No accounts found.'
                && !property_exists($json, 'data')) {
                // WHM can report an exact username lookup with no matches as an API failure.
                $json->metadata->result = 1;
                $json->data = (object) ['acct' => []];

                return $json;
            }

            $this->throwWhmError($action, $reason);
        }

        // Return the response
        return $json;
    }

    /**
     * Logs the WHM failure reason and throws a generic exception.
     *
     * The full WHM reason stays in the logs and is never exposed to API
     * callers or stored in order history. An "already exists" addpkg response
     * is translated to a dedicated exception so callers can handle it
     * without matching on message text.
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception
     */
    private function throwWhmError(string $action, string $reason): never
    {
        $this->getLog()->critical('WHM server response error calling action {action}: "{error}"', ['action' => $action, 'error' => $reason]);
        $placeholders = [':action:' => $action, ':type:' => 'cPanel'];
        $message = 'Failed to :action: on the :type: server, check the error logs for further details';

        if ($action === 'addpkg' && str_contains(strtolower($reason), 'already exists')) {
            throw new \FOSSBilling\Core\Extension\Contract\Server\PackageExistsException($message, $placeholders);
        }

        throw new \FOSSBilling\Core\Extension\Contract\Server\Exception($message, $placeholders);
    }

    /**
     * Checks if a package exists on the WHM server.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Package $package the package to check
     * @param bool                                                $create  whether to create the package if it does not exist
     *
     * @throws \FOSSBilling\Core\Extension\Contract\Server\Exception if an error occurs during the request
     */
    private function checkPackageExists(\FOSSBilling\Core\Extension\Contract\Server\Package $package, bool $create = false): void
    {
        // Get the name of the package
        $name = $this->getPackageName($package);

        // Send a request to the WHM server to list the packages.
        // `want=all` lists every package on the system instead of only the
        // ones the API user may use during account creation (see #4560).
        $json = $this->request('listpkgs', ['want' => 'all']);
        $packages = $this->extractPackageList($json);

        // Check if the package exists
        $exists = false;
        foreach ($packages as $p) {
            if ((string) $this->getPackageField($p, ['name'], '') === $name) {
                $exists = true;

                break;
            }
        }

        // If the package does not exist and the $create parameter is true, create the package
        if (!$exists && $create) {
            $varHash = $this->buildPackageParams($package, $name);

            try {
                $this->request('addpkg', $varHash);
            } catch (\FOSSBilling\Core\Extension\Contract\Server\PackageExistsException) {
                // listpkgs only returns packages visible to the API user, while
                // addpkg fails globally when the name is taken. When the
                // package already exists (e.g. created manually or by another
                // user), sync its limits via editpkg instead of aborting the
                // account creation. See #4560.
                try {
                    $this->request('editpkg', $varHash);
                    $this->getLog()->info('Updated existing WHM package {package}', ['package' => $name]);
                } catch (\FOSSBilling\Core\Extension\Contract\Server\Exception $editException) {
                    // The package exists but cannot be edited (e.g. owned by
                    // another user). Account creation can still use it, so do
                    // not block activation - just log and continue.
                    $this->getLog()->warning('WHM package {package} already exists and could not be updated: {error}', ['package' => $name, 'error' => $editException->getMessage()]);
                }
            }
        }
    }

    /**
     * Builds the WHM API parameters for creating or updating a package.
     * addpkg and editpkg share the same shape, differing only in the verb.
     *
     * @return array<string, mixed>
     */
    private function buildPackageParams(\FOSSBilling\Core\Extension\Contract\Server\Package $package, string $name): array
    {
        return [
            'name' => $name,
            'quota' => $package->getQuota(),
            'bwlimit' => $package->getBandwidth(),
            'maxsub' => $package->getMaxSubdomains(),
            'maxpark' => $package->getMaxParkedDomains(),
            'maxaddon' => $package->getMaxDomains(),
            'maxftp' => $package->getMaxFtp(),
            'maxsql' => $package->getMaxSql(),
            'maxpop' => $package->getMaxPop(),
            'cgi' => $package->getCustomValue('cgi'),
            'cpmod' => $package->getCustomValue('cpmod'),
            'maxlst' => $package->getCustomValue('maxlst'),
            'hasshell' => $package->getCustomValue('hasshell'),
        ];
    }

    /**
     * Extracts the raw package entries from a listpkgs response.
     * Handles both the legacy `{"package": [...]}` shape and the modern
     * WHM API `{"data": {"pkg": [...]}}` shape.
     *
     * @return array<int, object>
     */
    private function extractPackageList(mixed $json): array
    {
        $raw = null;
        if (is_object($json)) {
            if (isset($json->package)) {
                $raw = $json->package;
            } elseif (isset($json->data->pkg)) {
                $raw = $json->data->pkg;
            }
        }

        if ($raw === null) {
            return [];
        }

        if (is_object($raw)) {
            return [$raw];
        }

        return is_array($raw) ? array_values($raw) : [];
    }

    /**
     * Case-insensitive field lookup for listpkgs entries, whose keys are
     * upper-case in the legacy API and lower-case in the modern WHM API.
     */
    private function getPackageField(mixed $pkg, array $candidates, mixed $default = null): mixed
    {
        if (!is_object($pkg)) {
            return $default;
        }

        $lowered = array_change_key_case(get_object_vars($pkg), CASE_LOWER);
        foreach ($candidates as $candidate) {
            $lookup = strtolower((string) $candidate);
            if (array_key_exists($lookup, $lowered)) {
                return $lowered[$lookup];
            }
        }

        return $default;
    }

    /**
     * Generates a package name based on the WHM server's username and the package's name.
     *
     * @param \FOSSBilling\Core\Extension\Contract\Server\Package $package the package for which to generate a name
     *
     * @return string the generated package name
     */
    private function getPackageName(\FOSSBilling\Core\Extension\Contract\Server\Package $package): string
    {
        return $this->_config['username'] . '_' . $package->getName();
    }
}
