<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Servicehosting;

use Box\Mod\Client\Entity\Client;
use Box\Mod\Order\Entity\Order;
use Box\Mod\Product\Entity\Product;
use Box\Mod\Servicehosting\Entity\ServiceHosting;
use Box\Mod\Servicehosting\Entity\ServiceHostingHp;
use Box\Mod\Servicehosting\Entity\ServiceHostingServer;
use Box\Mod\Servicehosting\Repository\ServiceHostingHpRepository;
use Box\Mod\Servicehosting\Repository\ServiceHostingRepository;
use Box\Mod\Servicehosting\Repository\ServiceHostingServerRepository;
use FOSSBilling\Core\Api\DateTimeFormat;
use FOSSBilling\Core\Container\InjectionAwareInterface;
use FOSSBilling\Core\Doctrine\NamedLock;
use FOSSBilling\Core\Exception\BaseException;
use FOSSBilling\Core\Exception\InformationException;
use FOSSBilling\Core\SortOptions;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Finder\Finder;

class Service implements InjectionAwareInterface
{
    private const string PASSWORD_PLACEHOLDER = '********';

    public const string CREDENTIAL_KEEP_SENTINEL = '__KEEP__';

    protected ?\Pimple\Container $di = null;
    private Filesystem $filesystem;

    public function __construct()
    {
        $this->filesystem = new Filesystem();
    }

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
        if (isset($di['filesystem'])) {
            $this->filesystem = $di['filesystem'];
        }
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function getModulePermissions(): array
    {
        return [
            'manage_accounts' => [
                'type' => 'bool',
                'display_name' => __trans('Manage hosting accounts'),
                'description' => __trans('Allows the staff member to manage hosting accounts (change plan, password, domain, etc.).'),
            ],
            'view_servers' => [
                'type' => 'bool',
                'display_name' => __trans('View hosting servers'),
                'description' => __trans('Allows the staff member to view hosting server details.'),
            ],
            'manage_servers' => [
                'type' => 'bool',
                'display_name' => __trans('Manage hosting servers'),
                'description' => __trans('Allows the staff member to create, update, and delete hosting servers.'),
            ],
            'manage_plans' => [
                'type' => 'bool',
                'display_name' => __trans('Manage hosting plans'),
                'description' => __trans('Allows the staff member to create, update, and delete hosting plans.'),
            ],
        ];
    }

    private function logInfo(string $message): void
    {
        if ($this->di !== null && isset($this->di['logger'])) {
            $this->di['logger']->info($message);
        }
    }

    public function getCartProductTitle(Product $product, array $data): ?string
    {
        try {
            $data = array_merge($product->getConfig() ?? [], $data);
            [$sld, $tld] = $this->_getDomainTuple($data);

            return __trans(':hosting for :domain', [':hosting' => $product->getTitle(), ':domain' => $sld . $tld]);
        } catch (\Exception $e) {
            // should never occur, but in case
            $this->logInfo($e->getMessage());
        }

        return $product->getTitle();
    }

    /**
     * Validates order data for hosting products. When the product context is
     * provided (client-facing ordering paths), admin-controlled values are
     * additionally cross-checked against the product configuration.
     * Admin-created orders omit the context so staff can override them.
     */
    public function validateOrderData(array &$data, ?Product $product = null): void
    {
        if (!isset($data['server_id'])) {
            throw new InformationException('Hosting product is not configured completely. Configure server for hosting product.', null, 701);
        }
        if (!isset($data['hosting_plan_id'])) {
            throw new InformationException('Hosting product is not configured completely. Configure hosting plan for hosting product.', null, 702);
        }
        if (!isset($data['sld']) || empty($data['sld'])) {
            throw new InformationException('Domain name is invalid.', null, 703);
        }
        if (!isset($data['tld']) || empty($data['tld'])) {
            throw new InformationException('Domain extension is invalid.', null, 704);
        }

        if (($data['domain']['action'] ?? null) === 'subdomain') {
            $this->assertSubdomainAvailable($data['sld'], $data['tld']);
        }

        if ($product instanceof Product) {
            $this->assertAdminControlledValuesMatch($data, $product);
        }
    }

    /**
     * Defense-in-depth check for client-facing ordering paths: the merged
     * order config must not carry admin-controlled values (server_id,
     * hosting_plan_id, reseller) that differ from the product configuration.
     * This catches regressions in the client-settable-keys filter or future
     * code paths that merge untrusted input into order config.
     */
    private function assertAdminControlledValuesMatch(array $data, Product $product): void
    {
        $productConfig = $product->getConfig() ?? [];

        foreach (['server_id', 'hosting_plan_id'] as $key) {
            if ((int) ($data[$key] ?? 0) !== (int) ($productConfig[$key] ?? 0)) {
                throw new InformationException('The requested configuration does not match the selected product.', null, 705);
            }
        }

        if (\FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($data['reseller'] ?? false) !== \FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($productConfig['reseller'] ?? false)) {
            throw new InformationException('The requested configuration does not match the selected product.', null, 705);
        }
    }

    private function assertSubdomainAvailable(string $sld, string $tld): void
    {
        $query = 'SELECT COUNT(*)
            FROM service_hosting sh
            INNER JOIN client_order co ON co.service_id = sh.id AND co.service_type = :service_type
            WHERE LOWER(sh.sld) = LOWER(:sld)
                AND LOWER(sh.tld) = LOWER(:tld)
                AND co.status != :canceled_status';

        $count = (int) $this->di['em']->getConnection()->fetchOne($query, [
            'service_type' => \Box\Mod\Product\Service::HOSTING,
            'sld' => $sld,
            'tld' => $tld,
            'canceled_status' => Order::STATUS_CANCELED,
        ]);

        if ($count > 0) {
            throw new InformationException('This free subdomain is already in use.');
        }
    }

    public function previewProductConfiguration(Order $order): array
    {
        $orderService = $this->di['mod_service']('order');
        $model = $orderService->getOrderService($order);
        $config = $orderService->getConfig($order);
        $product = $this->di['em']->find(Product::class, $order->getProductId());
        $defaults = $product instanceof Product ? ($product->getConfig() ?? []) : [];
        $describe = function (array $values): array {
            $serverId = (int) ($values['server_id'] ?? 0);
            $planId = (int) ($values['hosting_plan_id'] ?? 0);
            $server = $this->getServiceHostingServerRepository()->find($serverId);
            $plan = $this->getServiceHostingHpRepository()->find($planId);

            return [
                'server_id' => $serverId,
                'server_name' => $server?->getName(),
                'hosting_plan_id' => $planId,
                'hosting_plan_name' => $plan?->getName(),
                'reseller' => \FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($values['reseller'] ?? false),
                'valid' => $server instanceof ServiceHostingServer && $plan instanceof ServiceHostingHp,
            ];
        };
        // A failed activation may have saved service settings that differ from the order config.
        if ($model instanceof ServiceHosting) {
            $config = [
                'server_id' => $model->getServiceHostingServer()?->getId(),
                'hosting_plan_id' => $model->getServiceHostingHp()?->getId(),
                'reseller' => $model->isReseller(),
            ];
        }
        $current = $describe($config);
        $proposed = $describe($defaults);
        $hasUsername = $model instanceof ServiceHosting && !empty($model->getUsername());

        return [
            'current' => $current,
            'proposed' => $proposed,
            'has_saved_username' => $hasUsername,
            'can_refresh' => $order->getServiceType() === 'hosting'
                && in_array($order->getStatus(), [Order::STATUS_PENDING_SETUP, Order::STATUS_FAILED_SETUP], true)
                && !$hasUsername && $product instanceof Product && $proposed['valid'],
        ];
    }

    public function refreshProductConfiguration(Order $order): bool
    {
        if ($order->getServiceType() !== 'hosting'
            || !in_array($order->getStatus(), [Order::STATUS_PENDING_SETUP, Order::STATUS_FAILED_SETUP], true)) {
            throw new InformationException('Only pending or failed hosting orders can refresh product configuration.');
        }

        $orderService = $this->di['mod_service']('order');
        $model = $orderService->getOrderService($order);
        if ($model instanceof ServiceHosting && !empty($model->getUsername())) {
            throw new InformationException('Refresh is blocked because this account has a saved username. Provisioning may have succeeded or failed; check the hosting server before changing its settings.');
        }

        $product = $this->di['em']->find(Product::class, $order->getProductId());
        if (!$product instanceof Product) {
            throw new InformationException('Product not found.');
        }
        $defaults = $product->getConfig() ?? [];
        $server = $this->getExistingServer((int) ($defaults['server_id'] ?? 0), 'Server from product configuration was not found');
        $plan = $this->getExistingHp((int) ($defaults['hosting_plan_id'] ?? 0), 'Hosting plan from product configuration was not found');
        $config = $orderService->getConfig($order);
        $config['server_id'] = $server->getId();
        $config['hosting_plan_id'] = $plan->getId();
        $config['reseller'] = \FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($defaults['reseller'] ?? false);

        // A failed activation may already have created the local service record.
        if ($model instanceof ServiceHosting) {
            $model->setServiceHostingServer($server);
            $model->setServiceHostingHp($plan);
            $model->setIp($server->getIp());
            $model->setReseller($config['reseller']);
        }
        $order->setConfig($config);
        $order->setUpdatedAt(new \DateTimeImmutable());
        $this->di['em']->flush();
        $this->di['logger']->info('Refreshed hosting provisioning configuration for order #{order_id}', ['order_id' => $order->getId()]);

        return true;
    }

    /**
     * @throws InformationException
     *
     * @todo
     */
    public function action_create(Order $order): ServiceHosting
    {
        $orderService = $this->di['mod_service']('order');
        $c = $orderService->getConfig($order);
        $this->validateOrderData($c);

        $server = $this->getExistingServer((int) $c['server_id'], 'Server from order configuration was not found');
        $hp = $this->getExistingHp((int) $c['hosting_plan_id'], 'Hosting plan from order configuration was not found');

        $model = new ServiceHosting();
        $model->setClientId((int) $order->getClientId());
        $model->setServiceHostingServer($server);
        $model->setServiceHostingHp($hp);
        $model->setSld($c['sld']);
        $model->setTld($c['tld']);
        $model->setIp($server->getIp());
        $model->setReseller(\FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($c['reseller'] ?? false));

        $this->di['em']->persist($model);
        $this->di['em']->flush();

        return $model;
    }

    /**
     * @throws BaseException
     */
    public function action_activate(Order $order, bool $queuedProvisioning = false): array
    {
        // Retrieve the service associated with the order
        $model = $this->_getOrderService($order);
        $step = $model->getProvisioningStep();
        $target = $model->getProvisioningTarget();
        $server = $model->getServiceHostingServer();
        if ($step !== null && $target !== null && $target !== $this->getProvisioningTarget($server)
            && $target !== $this->getProvisioningTarget($server, legacy: true)) {
            throw new InformationException('The hosting server connection changed after account creation was attempted. Restore the original connection settings before retrying.');
        }

        $model->setPass(self::PASSWORD_PLACEHOLDER);

        // Retrieve the order's configuration
        $orderService = $this->di['mod_service']('order');
        $config = $orderService->getConfig($order);

        // Retrieve the server manager for the order
        $serverManager = $this->_getServerManagerForOrder($model);

        $username = $model->getUsername();

        $adapter = null;
        $account = null;
        if ($step !== null) {
            if (empty($username)) {
                throw new BaseException('Cannot resume provisioning without an account username.');
            }
            [$adapter, $account] = $this->_getAM($model);
            if ($step === 'create') {
                $account->setPassword(!empty($config['password']) ? $config['password'] : \FOSSBilling\Core\Security\Credential::generatePassword($serverManager->getPasswordLength(), true));
            }
            $this->provisionAccount($model, $adapter, $account);
        } elseif (empty($username)) {
            $username = !empty($config['username']) ? $config['username'] : $serverManager->generateUsername($model->getSld() . $model->getTld());

            if (empty($config['import'])) {
                $pass = !empty($config['password']) ? $config['password'] : \FOSSBilling\Core\Security\Credential::generatePassword($serverManager->getPasswordLength(), true);
                [$adapter, $account] = $this->_getAM($model);
                $account->setUsername($username)->setPassword($pass);
                $this->provisionAccount($model, $adapter, $account, $queuedProvisioning);
            } else {
                $model->setUsername($username);
            }
        }

        // Sync failures must not undo provisioning or prevent importing an existing account.
        try {
            if ($adapter === null) {
                [$adapter, $account] = $this->_getAM($model);
            }

            $this->applySync($model, $adapter, $account);
        } catch (\Server_UnsupportedOperationException) {
            // Synchronization is optional for server managers.
        } catch (\Exception $e) {
            $this->di['logger']->warning('Skipped post-activation sync of hosting account {model_id}: {error}', ['model_id' => $model->getId(), 'error' => $e->getMessage()]);
        }

        // Save the service
        $this->di['em']->flush();

        // Return the username for post-activation flows without exposing the password.
        return [
            'username' => $model->getUsername(),
        ];
    }

    public function supportsResumableAccountCreation(Order $order, bool $alreadyQueued = false): bool
    {
        $config = $order->getConfig() ?? [];
        if (!empty($config['import'])) {
            return false;
        }

        $model = $this->di['mod_service']('order')->getOrderService($order);
        $server = $model instanceof ServiceHosting
            ? $model->getServiceHostingServer()
            : $this->getServiceHostingServerRepository()->find((int) ($config['server_id'] ?? 0));

        $manager = $server?->getManager();
        if ($manager === null) {
            return false;
        }

        try {
            $class = $this->di['server_manager_class']($manager);
            $hasCheckpoint = $model instanceof ServiceHosting && $model->getProvisioningStep() !== null;

            return $class !== null && $class::canResumeAccountCreation($this->getServerManagerOptions($server))
                && ($alreadyQueued || $hasCheckpoint || $class::isResumableAccountCreationEnabled($server->getConfig() ?? []));
        } catch (\Throwable) {
            // A broken adapter is reported at activation, after the payment is recorded.
            return false;
        }
    }

    /**
     * @throws BaseException
     *
     * @todo
     */
    public function action_renew(Order $order): bool
    {
        // Ensures the order has an active hosting service before renewal.
        $this->_getOrderService($order);

        return true;
    }

    /**
     * @throws BaseException
     */
    public function action_suspend(Order $order, ?string $reason = null): bool
    {
        $model = $this->_getOrderService($order);
        $this->assertProvisioningComplete($model);
        [$adapter, $account] = $this->_getAM($model);
        $account->setNote($reason);
        $adapter->suspendAccount($account);

        $this->di['em']->flush();

        return true;
    }

    /**
     * @throws BaseException
     */
    public function action_unsuspend(Order $order): bool
    {
        $model = $this->_getOrderService($order);
        $this->assertProvisioningComplete($model);
        [$adapter, $account] = $this->_getAM($model);
        $adapter->unsuspendAccount($account);

        $this->di['em']->flush();

        return true;
    }

    /**
     * @throws BaseException
     */
    public function action_cancel(Order $order): bool
    {
        $model = $this->_getOrderService($order);
        $this->assertProvisioningComplete($model);
        [$adapter, $account] = $this->_getAM($model);
        $adapter->cancelAccount($account);

        $this->di['em']->flush();

        return true;
    }

    /**
     * @throws BaseException
     */
    public function action_uncancel(Order $order): bool
    {
        $model = $this->_getOrderService($order);
        if ($model->getProvisioningStep() !== null) {
            $this->action_activate($order);

            return true;
        }

        $this->action_create($order);
        $model = $this->_getOrderService($order);

        // Retrieve the server manager for the order
        $serverManager = $this->_getServerManagerForOrder($model);

        // As we replace the password internally with asterisks, generate a new password
        $pass = \FOSSBilling\Core\Security\Credential::generatePassword($serverManager->getPasswordLength(), true);
        $model->setPass(self::PASSWORD_PLACEHOLDER);

        [$adapter, $account] = $this->_getAM($model);
        $account->setPassword($pass);
        $this->provisionAccount($model, $adapter, $account);

        // Save the service
        $this->di['em']->flush();

        return true;
    }

    private function provisionAccount(ServiceHosting $model, \Server_Manager $adapter, \Server_Account $account, bool $queuedProvisioning = false): void
    {
        $step = $model->getProvisioningStep();

        try {
            if ($step === null) {
                $this->startAccountProvisioning($model, $adapter, $account, $queuedProvisioning);
            }

            if ($adapter instanceof \Server_ProvisioningCheckpointInterface && $model->getProvisioningStep() !== null) {
                $context = $model->getProvisioningContext();
                $savePassword = $adapter->requiresSavedProvisioningPassword();
                $encryptedPassword = $context['encrypted_password'] ?? null;
                if ($context !== null && $savePassword) {
                    if (!is_string($encryptedPassword) || ($password = $this->di['crypt']->decrypt($encryptedPassword)) === false) {
                        throw new InformationException('The saved provisioning password could not be read. Review the hosting order before retrying.');
                    }
                    $account->setPassword($password);
                }
                unset($context['encrypted_password']);
                $adapter->provisionWithCheckpoint($account, $step, $model->getProvisioningIdentity(), function (string $nextStep, string $identity, ?array $nextContext = null) use ($model, $account, $savePassword, &$encryptedPassword): void {
                    if ($nextContext !== null && $savePassword) {
                        $encryptedPassword ??= $this->di['crypt']->encrypt((string) $account->getPassword());
                        $nextContext['encrypted_password'] = $encryptedPassword;
                    }
                    $model->setProvisioningStep($nextStep)->setProvisioningIdentity($identity)->setProvisioningContext($nextContext);
                    $this->di['em']->flush();
                }, $context);
            } elseif ($step !== null) {
                $adapter->resumeAccountProvisioning($account, $step);
            } elseif ($model->getProvisioningStep() !== null) {
                $this->createHostingAccount($adapter, $account);
            }
        } catch (\Server_PartialProvisioningException $e) {
            $model->setUsername($account->getUsername());
            $model->setProvisioningStep($e->nextStep);
            // Uncancel has no order-level failure flush, so save this checkpoint here.
            $this->di['em']->flush();

            throw $e;
        }

        $model->setUsername($account->getUsername());
        $model->setIp($account->getIp() ?? $model->getIp());
        $model->setProvisioningStep(null);
        $model->setProvisioningTarget(null);
        $model->setProvisioningIdentity(null);
        $model->setProvisioningContext(null);
    }

    /** @return array{token: string, action: string}|null */
    public function getProvisioningReview(Order $order): ?array
    {
        if ($order->getServiceType() !== 'hosting' || !in_array($order->getStatus(), [Order::STATUS_FAILED_SETUP, Order::STATUS_CANCELED], true)) {
            return null;
        }

        $model = $this->di['mod_service']('order')->getOrderService($order);

        $context = $model instanceof ServiceHosting ? $model->getProvisioningContext() : null;
        $token = $context['retry_token'] ?? null;

        return is_string($token) ? ['token' => $token, 'action' => (($context['retry_action'] ?? null) === 'confirm' ? 'confirm' : 'retry')] : null;
    }

    /** Commit approval under the order lifecycle lock before any provider calls. */
    public function approveProvisioningRetry(Order $order, mixed $token, bool $uncanceling = false): void
    {
        $expectedStatus = $uncanceling ? Order::STATUS_CANCELED : Order::STATUS_FAILED_SETUP;
        if ($order->getServiceType() !== 'hosting' || $order->getStatus() !== $expectedStatus) {
            throw new InformationException('The hosting order is no longer awaiting review.');
        }

        $model = $this->_getOrderService($order);
        $this->di['em']->refresh($model);
        $context = $model->getProvisioningContext();
        $current = $context['retry_token'] ?? null;
        if ($current === null || !is_string($token) || !hash_equals($current, $token)) {
            throw new InformationException('The hosting setup attempt changed. Review the current attempt before continuing.');
        }

        unset($context['retry_token']);
        $context['retry_approved'] = true;
        $model->setProvisioningContext($context);
    }

    private function getProvisioningTarget(?ServiceHostingServer $server, bool $legacy = false): string
    {
        $manager = $server?->getManager();
        $class = !$legacy && $manager !== null ? $this->di['server_manager_class']($manager) : null;
        $port = \FOSSBilling\Core\Utils\Normalizer::normalizePort($server?->getPort());
        $secure = (bool) $server?->isSecure();
        $username = $server?->getUsername();

        // Pin the configured endpoint and API identity while allowing credential rotation.
        return hash('sha256', json_encode([
            $manager,
            strtolower((string) $server?->getHostname()),
            ...($class !== null ? $class::provisioningTarget($port, $secure, $username) : [$port, $secure, $username]),
        ], JSON_THROW_ON_ERROR));
    }

    private function createHostingAccount(\Server_Manager $adapter, \Server_Account $account): void
    {
        if ($adapter->createAccount($account) === false) {
            throw new BaseException('The server manager did not create the hosting account.');
        }
    }

    private function startAccountProvisioning(ServiceHosting $model, \Server_Manager $adapter, \Server_Account $account, bool $queuedProvisioning): void
    {
        $start = function () use ($model, $adapter, $account, $queuedProvisioning): void {
            $prepared = $queuedProvisioning ? $adapter->prepareQueuedAccountCreation($account) : $adapter->prepareAccountCreation($account);
            if ($prepared) {
                $model->setUsername($account->getUsername());
                $model->setProvisioningStep('create');
                $model->setProvisioningTarget($this->getProvisioningTarget($model->getServiceHostingServer()));
                $this->di['em']->flush();
            } elseif ($queuedProvisioning) {
                throw new InformationException('The hosting server could not prepare resumable account creation for the queued order.');
            } else {
                $this->createHostingAccount($adapter, $account);
            }
        };

        $server = $model->getServiceHostingServer();
        $serverId = $server?->getId();
        if ($serverId === null || !$adapter::supportsResumableAccountCreation()) {
            $start();

            return;
        }

        $username = strtolower((string) $account->getUsername());
        $connection = $this->di['em']->getConnection();
        if ($connection->isTransactionActive()) {
            throw new \LogicException('Hosting provisioning requires a committed checkpoint before account creation.');
        }
        $lock = 'fb:hosting-account:' . hash('sha1', $serverId . ':' . $username);
        if (!NamedLock::acquire($connection, $lock)) {
            throw new InformationException('This hosting username is already being checked. Retry activation.');
        }

        try {
            // A second order must not claim the same identity while a create request is unresolved.
            if ($connection->fetchOne(
                'SELECT 1 FROM service_hosting WHERE service_hosting_server_id = ? AND LOWER(username) = ? AND provisioning_step IS NOT NULL LIMIT 1',
                [$serverId, $username],
            ) !== false) {
                throw new InformationException('This hosting username is already reserved by an unfinished setup.');
            }
            $start();
        } finally {
            NamedLock::release($connection, $lock);
        }
    }

    public function action_delete(Order $order, bool $forceDelete = false): void
    {
        $orderService = $this->di['mod_service']('order');
        $service = $orderService->getOrderService($order);
        if ($service instanceof ServiceHosting) {
            // cancel if not canceled
            if ($order->getStatus() != Order::STATUS_CANCELED) {
                try {
                    $this->action_cancel($order);
                } catch (\Exception $e) {
                    if (!$forceDelete) {
                        throw $e;
                    }
                    $this->di['logger']->info('Remote cancel failed during forced delete, removing local service: {message}', ['message' => $e->getMessage()]);
                }
            }
            $this->di['em']->remove($service);
            $this->di['em']->flush();
        }
    }

    public function changeAccountPlan(Order $order, ServiceHosting $model, ServiceHostingHp $hp): bool
    {
        $this->assertProvisioningComplete($model);
        $model->setServiceHostingHp($hp);
        if ($this->_performOnService($order)) {
            $package = $this->getServerPackage($hp);
            [$adapter, $account] = $this->_getAM($model);
            $adapter->changeAccountPackage($account, $package);
        }

        $this->di['em']->flush();
        $this->di['logger']->info('Changed hosting plan of account #{model_id}', ['model_id' => $model->getId()]);

        return true;
    }

    public function changeAccountUsername(Order $order, ServiceHosting $model, $data): bool
    {
        $this->assertProvisioningComplete($model);
        if (!isset($data['username']) || empty($data['username'])) {
            throw new InformationException('Account username is missing or is invalid');
        }

        $u = strtolower((string) $data['username']);

        if ($this->_performOnService($order)) {
            [$adapter, $account] = $this->_getAM($model);
            $adapter->changeAccountUsername($account, $u);
        }

        $model->setUsername($u);
        $this->di['em']->flush();

        $this->di['logger']->info('Changed hosting account {model_id} username', ['model_id' => $model->getId()]);

        return true;
    }

    public function changeAccountIp(Order $order, ServiceHosting $model, $data): bool
    {
        $this->assertProvisioningComplete($model);
        if (!isset($data['ip']) || empty($data['ip'])) {
            throw new InformationException('Account IP address is missing or is invalid');
        }

        $ip = $data['ip'];

        if ($this->_performOnService($order)) {
            [$adapter, $account] = $this->_getAM($model);
            $adapter->changeAccountIp($account, $ip);
        }

        $model->setIp($ip);
        $this->di['em']->flush();
        $this->di['logger']->info('Changed hosting account {model_id} ip', ['model_id' => $model->getId()]);

        return true;
    }

    public function changeAccountDomain(Order $order, ServiceHosting $model, $data): bool
    {
        $this->assertProvisioningComplete($model);
        if (
            !isset($data['tld']) || empty($data['tld'])
            || !isset($data['sld']) || empty($data['sld'])
        ) {
            throw new InformationException('Domain SLD or TLD is missing');
        }

        $sld = $data['sld'];
        $tld = $data['tld'];

        if ($this->_performOnService($order)) {
            [$adapter, $account] = $this->_getAM($model);
            $adapter->changeAccountDomain($account, $sld . $tld);
        }

        $model->setSld($sld);
        $model->setTld($tld);
        $this->di['em']->flush();
        $this->di['logger']->info('Changed hosting account {model_id} domain', ['model_id' => $model->getId()]);

        return true;
    }

    public function changeAccountPassword(Order $order, ServiceHosting $model, $data): bool
    {
        $this->assertProvisioningComplete($model);
        if (
            !isset($data['password']) || !isset($data['password_confirm'])
            || $data['password'] != $data['password_confirm']
        ) {
            throw new InformationException('Account password is missing or is invalid');
        }

        $newPassword = $data['password'];

        if ($this->_performOnService($order)) {
            [$adapter, $account] = $this->_getAM($model);
            $adapter->changeAccountPassword($account, $newPassword);
        }

        $model->setPass(self::PASSWORD_PLACEHOLDER);
        $this->di['em']->flush();
        $this->di['logger']->info('Changed hosting account {model_id} password', ['model_id' => $model->getId()]);

        return true;
    }

    public function sync(Order $order, ServiceHosting $model): bool
    {
        $this->assertProvisioningComplete($model);
        [$adapter, $account] = $this->_getAM($model);
        $this->applySync($model, $adapter, $account);

        $this->di['em']->flush();
        $this->di['logger']->info('Synchronizing hosting account {model_id} with server', ['model_id' => $model->getId()]);

        return true;
    }

    private function assertProvisioningComplete(ServiceHosting $model): void
    {
        if ($model->getProvisioningStep() !== null) {
            throw new InformationException('This hosting account has an unfinished setup. Check the server and finish activation before managing it.');
        }
    }

    private function applySync(ServiceHosting $model, \Server_Manager $adapter, \Server_Account $account): void
    {
        $updated = $adapter->synchronizeAccount($account);

        // Keep stored values when a manager returns an incomplete account.
        if (!empty($updated->getUsername()) && $updated->getUsername() !== $model->getUsername()) {
            $model->setUsername($updated->getUsername());
        } elseif (empty($updated->getUsername()) && !empty($model->getUsername())) {
            $this->di['logger']->warning('Server reported no username for hosting account {model_id}, keeping the stored one', ['model_id' => $model->getId()]);
        }

        if (!empty($updated->getIp()) && $updated->getIp() !== $model->getIp()) {
            $model->setIp($updated->getIp());
        } elseif (empty($updated->getIp()) && !empty($model->getIp())) {
            $this->di['logger']->warning('Server reported no IP for hosting account {model_id}, keeping the stored one', ['model_id' => $model->getId()]);
        }
    }

    private function _getDomainOrderId(ServiceHosting $model)
    {
        $orderService = $this->di['mod_service']('order');
        $o = $orderService->getServiceOrder($model);
        if ($o instanceof Order) {
            $c = $orderService->getConfig($o);
            if (isset($c['domain']) && isset($c['domain']['action'])) {
                $action = $c['domain']['action'];
                if ($action == 'register' || $action == 'transfer') {
                    return $orderService->getRelatedOrderIdByType($o, 'domain');
                }
            }
        }

        return null;
    }

    private function _performOnService(Order $order): bool
    {
        // If the order matches any of the following status, we should prevent actions such as PW resets or username changes from being performed
        $badStatus = [
            Order::STATUS_FAILED_SETUP,
            Order::STATUS_PENDING_SETUP,
            Order::STATUS_SUSPENDED,
            Order::STATUS_CANCELED,
        ];

        if (in_array($order->getStatus(), $badStatus)) {
            return false;
        }

        $expiresAt = $order->getExpiresAt();
        if ($expiresAt !== null && $expiresAt->getTimestamp() <= time()) {
            return false;
        }

        return true;
    }

    /**
     * @throws BaseException
     */
    private function _getServerManagerForOrder(ServiceHosting $model)
    {
        $server = $this->getExistingServer((int) $model->getServiceHostingServer()?->getId(), 'Server not found');

        return $this->getServerManager($server);
    }

    public function _getAM(ServiceHosting $model, ?ServiceHostingHp $hp = null): array
    {
        if (!$hp instanceof ServiceHostingHp) {
            $hp = $this->getExistingHp((int) $model->getServiceHostingHp()?->getId(), 'Hosting plan not found');
        }

        $server = $this->getExistingServer((int) $model->getServiceHostingServer()?->getId(), 'Server not found');
        $client = $this->di['em']->getRepository(Client::class)->find($model->getClientId())
            ?? throw new BaseException('Client not found');

        $server_client = new \Server_Client();
        $server_client
            ->setEmail($client->getEmail())
            ->setFirstName($client->getFirstName())
            ->setLastName($client->getLastName())
            ->setFullName($client->getFullName())
            ->setCompany($client->getCompany())
            ->setStreet($client->getAddress1())
            ->setZip($client->getPostcode())
            ->setCity($client->getCity())
            ->setState($client->getState())
            ->setCountry($client->getCountry())
            ->setTelephone($client->getPhone());

        $package = $this->getServerPackage($hp);
        $server_account = new \Server_Account();
        $server_account
            ->setClient($server_client)
            ->setPackage($package)
            ->setUsername($model->getUsername())
            ->setReseller(\FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($model->isReseller()))
            ->setDomain($model->getSld() . $model->getTld())
            ->setPassword($model->getPass())
            ->setNs1($server->getNs1())
            ->setNs2($server->getNs2())
            ->setNs3($server->getNs3())
            ->setNs4($server->getNs4())
            ->setIp($model->getIp());

        $orderService = $this->di['mod_service']('order');
        $order = $orderService->getServiceOrder($model);
        if ($order instanceof Order) {
            $adapter = $this->getServerManagerWithLog($server, $order);
        } else {
            $adapter = $this->getServerManager($server);
        }

        return [$adapter, $server_account];
    }

    public function toApiArray(ServiceHosting $model, $deep = false, $identity = null): array
    {
        $serviceHostingServerModel = $this->getExistingServer((int) $model->getServiceHostingServer()?->getId(), 'Server not found');
        $serviceHostingHpModel = $this->getExistingHp((int) $model->getServiceHostingHp()?->getId(), 'Hosting plan not found');
        $server = $this->toHostingServerApiArray($serviceHostingServerModel, $deep, $identity);
        $hp = $this->toHostingHpApiArray($serviceHostingHpModel, $deep, $identity);

        return [
            'ip' => $model->getIp(),
            'sld' => $model->getSld(),
            'tld' => $model->getTld(),
            'domain' => $model->getSld() . $model->getTld(),
            'username' => $model->getUsername(),
            'reseller' => $model->isReseller(),
            'server' => $server,
            'hosting_plan' => $hp,
            'domain_order_id' => $this->_getDomainOrderId($model),
        ];
    }

    public function toHostingServerApiArray(ServiceHostingServer $model, $deep = false, $identity = null): array
    {
        [$cpanel_url, $whm_url] = $this->getManagerUrls($model);
        $result = [
            'name' => $model->getName(),
            'hostname' => $model->getHostname(),
            'ip' => $model->getIp(),
            'ns1' => $model->getNs1(),
            'ns2' => $model->getNs2(),
            'ns3' => $model->getNs3(),
            'ns4' => $model->getNs4(),
            'cpanel_url' => $cpanel_url,
            'reseller_cpanel_url' => $whm_url,
        ];

        if ($identity instanceof \Box\Mod\Staff\Entity\Admin) {
            $result['id'] = $model->getId();
            $result['active'] = $model->isActive();
            $result['secure'] = $model->isSecure();
            $result['assigned_ips'] = $model->getAssignedIps() ?? [];
            $result['status_url'] = $model->getStatusUrl();
            $result['max_accounts'] = $model->getMaxAccounts();
            $result['manager'] = $model->getManager();
            $result['config'] = $model->getConfig() ?? [];
            $result['port'] = \FOSSBilling\Core\Utils\Normalizer::normalizePort($model->getPort());
            $result['passwordLength'] = $model->getPasswordLength();
            $result['created_at'] = DateTimeFormat::format($model->getCreatedAt());
            $result['updated_at'] = DateTimeFormat::format($model->getUpdatedAt());

            $secretFields = $this->getServerManagerSecretFields((string) $model->getManager());
            foreach ($secretFields as $field) {
                $raw = $this->getServerSecretField($model, $field);
                $result[$field] = null;
                $result[$field . '_set'] = $raw !== null && $raw !== '';
            }
            $result['secret_fields'] = $secretFields;
        }

        return $result;
    }

    public function toHostingAccountApiArray(ServiceHosting $model, $deep = false, $identity = null): array
    {
        $result = [
            'id' => $model->getId(),
            'sld' => $model->getSld(),
            'tld' => $model->getTld(),
            'client_id' => $model->getClientId(),
            'server_id' => $model->getServiceHostingServer()?->getId(),
            'plan_id' => $model->getServiceHostingHp()?->getId(),
            'reseller' => $model->isReseller(),
        ];

        if ($identity instanceof \Box\Mod\Staff\Entity\Admin) {
            $result['ip'] = $model->getIp();
            $result['username'] = $model->getUsername();
            $result['created_at'] = DateTimeFormat::format($model->getCreatedAt());
            $result['updated_at'] = DateTimeFormat::format($model->getUpdatedAt());
        }

        return $result;
    }

    /**
     * Enrich a page of hosting-account search results with orders and clients in batches.
     */
    public function getAccountsBatchForApi(array $accounts, $identity = null): array
    {
        if (empty($accounts)) {
            return [];
        }

        $serviceIds = array_values(array_unique(array_map(
            intval(...),
            array_filter(array_column($accounts, 'id'), is_numeric(...)),
        )));

        $orderIdsByServiceId = [];
        if (!empty($serviceIds)) {
            $placeholders = implode(',', array_fill(0, count($serviceIds), '?'));
            $orderRows = $this->di['em']->getConnection()->fetchAllAssociative(
                "SELECT id, service_id FROM client_order WHERE service_type = ? AND service_id IN ($placeholders) ORDER BY id ASC",
                array_merge(['hosting'], $serviceIds),
            );
            foreach ($orderRows as $orderRow) {
                $serviceId = (int) $orderRow['service_id'];
                $orderIdsByServiceId[$serviceId] ??= (int) $orderRow['id'];
            }
        }

        $ordersById = [];
        if (!empty($orderIdsByServiceId)) {
            $orderService = $this->di['mod_service']('order');
            $orders = $orderService->getBatchForApi(array_values($orderIdsByServiceId), $identity);
            foreach ($orders as $order) {
                $ordersById[(int) $order['id']] = $order;
            }
        }

        $result = [];
        foreach ($accounts as $account) {
            $accountData = $this->hostingAccountSearchResultToApiArray($account, $identity);
            $orderId = $orderIdsByServiceId[(int) $account['id']] ?? null;
            if ($orderId === null || !isset($ordersById[$orderId])) {
                $accountData['order'] = null;
                $result[] = $accountData;

                continue;
            }

            $order = $ordersById[$orderId];
            $accountData['client'] = $order['client'];
            unset($order['client']);
            $accountData['order'] = $order;
            $result[] = $accountData;
        }

        return $result;
    }

    private function hostingAccountSearchResultToApiArray(array $account, $identity = null): array
    {
        $result = [
            'id' => $account['id'],
            'sld' => $account['sld'],
            'tld' => $account['tld'],
            'client_id' => $account['client_id'],
            'server_id' => $account['service_hosting_server_id'],
            'plan_id' => $account['service_hosting_hp_id'],
            'reseller' => $account['reseller'],
        ];

        if ($identity instanceof \Box\Mod\Staff\Entity\Admin) {
            $result['ip'] = $account['ip'];
            $result['username'] = $account['username'];
            $result['created_at'] = DateTimeFormat::format($account['created_at']);
            $result['updated_at'] = DateTimeFormat::format($account['updated_at']);
        }

        return $result;
    }

    private function _getDomainTuple($data): array
    {
        $required = [
            'domain' => 'Hosting product must have domain configuration',
        ];
        $this->di['validator']->checkRequiredParamsForArray($required, $data);

        $required = [
            'action' => 'Domain action is missing',
        ];
        $this->di['validator']->checkRequiredParamsForArray($required, $data['domain']);

        [$sld, $tld] = [null, null];

        if ($data['domain']['action'] == 'owndomain') {
            $required = [
                'owndomain_sld' => 'Hosting product must have defined owndomain_sld parameter',
                'owndomain_tld' => 'Hosting product must have defined owndomain_tld parameter',
            ];
            $this->di['validator']->checkRequiredParamsForArray($required, $data['domain']);

            $sld = $data['domain']['owndomain_sld'];
            $tld = str_contains((string) $data['domain']['owndomain_tld'], '.') ? $data['domain']['owndomain_tld'] : '.' . $data['domain']['owndomain_tld'];
        }

        if ($data['domain']['action'] == 'subdomain') {
            $required = [
                'subdomain_sld' => 'Subdomain name is required.',
                'subdomain_base_domain' => 'Hosting product must have a subdomain base domain configured',
            ];
            $this->di['validator']->checkRequiredParamsForArray($required, $data['domain'] + $data);

            $subdomain = strtolower(trim((string) $data['domain']['subdomain_sld']));
            $baseDomain = strtolower(trim(trim((string) $data['subdomain_base_domain']), '.'));

            if (!$this->di['validator']->isSldValid($subdomain)) {
                throw new InformationException('Subdomain name is invalid.');
            }

            if (!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])$/i', $baseDomain)) {
                throw new InformationException('Subdomain base domain is invalid.');
            }

            $sld = $subdomain;
            $tld = '.' . $baseDomain;
        }

        if ($data['domain']['action'] == 'register') {
            $required = [
                'register_sld' => 'Hosting product must have defined register_sld parameter',
                'register_tld' => 'Hosting product must have defined register_tld parameter',
            ];
            $this->di['validator']->checkRequiredParamsForArray($required, $data['domain']);

            $sld = $data['domain']['register_sld'];
            $tld = $data['domain']['register_tld'];
        }

        if ($data['domain']['action'] == 'transfer') {
            $required = [
                'transfer_sld' => 'Hosting product must have defined transfer_sld parameter',
                'transfer_tld' => 'Hosting product must have defined transfer_tld parameter',
            ];
            $this->di['validator']->checkRequiredParamsForArray($required, $data['domain']);

            $sld = $data['domain']['transfer_sld'];
            $tld = $data['domain']['transfer_tld'];
        }

        return [$sld, $tld];
    }

    public function update(ServiceHosting $model, array $data): bool
    {
        if (isset($data['username']) && !empty($data['username'])) {
            $model->setUsername($data['username']);
        }

        if (isset($data['ip']) && !empty($data['ip'])) {
            $model->setIp($data['ip']);
        }

        $this->di['em']->flush();

        $this->di['logger']->info('Updated hosting account {model_id} without sending actions to server', ['model_id' => $model->getId()]);

        return true;
    }

    public function getServerManagers(): array
    {
        $serverManagers = [];

        foreach ($this->_getServerManagers() as $serverManager) {
            $config = $this->getServerManagerConfig($serverManager);

            // Skip managers whose config cannot be loaded (missing class,
            // broken file, no form definition): the admin templates read
            // `manager.label`, so an empty config would crash the page.
            if ($config !== []) {
                $serverManagers[$serverManager] = $config;
            }
        }

        return $serverManagers;
    }

    private function _getServerManagers(): array
    {
        $files = [];

        $finder = new Finder();
        $finder->files()->in(Path::join(PATH_LIBRARY, 'Server', 'Manager'))->name('*.php');
        $finder->sortByName();

        foreach ($finder as $file) {
            $files[] = $file->getFilenameWithoutExtension();
        }

        return $files;
    }

    public function getServerManagerConfig($manager)
    {
        // Only ever load files belonging to a known server manager. $manager
        // ultimately comes from admin-supplied input (server_create/server_update),
        // so without this whitelist check a path-traversal value could reach
        // require_once below.
        if (!in_array($manager, $this->_getServerManagers(), true)) {
            return [];
        }

        $filename = Path::join(PATH_LIBRARY, 'Server', 'Manager', "{$manager}.php");
        if (!$this->filesystem->exists($filename)) {
            return [];
        }

        $classname = 'Server_Manager_' . $manager;
        if (!class_exists($classname)) {
            try {
                require_once $filename;
            } catch (\Throwable) {
                return [];
            }
        }

        $method = 'getForm';
        if (!is_callable($classname . '::' . $method)) {
            return [];
        }

        return call_user_func([$classname, $method]);
    }

    /**
     * Returns the credential field names for a given server manager.
     * Combines the manager's own declarations with a defensive name-based
     * fallback so a future manager that forgets to mark a field is still
     * masked correctly.
     *
     * @return string[]
     */
    public function getServerManagerSecretFields(string $manager): array
    {
        $secrets = ['password', 'accesshash'];

        // Same whitelist requirement as getServerManagerConfig() — $manager is
        // admin-supplied and must not be usable to require_once an arbitrary file.
        if (!in_array($manager, $this->_getServerManagers(), true)) {
            return array_values(array_unique($secrets));
        }

        $filename = Path::join(PATH_LIBRARY, 'Server', 'Manager', "{$manager}.php");
        if (!$this->filesystem->exists($filename)) {
            return array_values(array_unique($secrets));
        }

        $classname = 'Server_Manager_' . $manager;
        if (!class_exists($classname)) {
            try {
                require_once $filename;
            } catch (\Throwable) {
                return array_values(array_unique($secrets));
            }
        }

        if (is_callable($classname . '::getSecretFields')) {
            $declared = call_user_func([$classname, 'getSecretFields']);
            if (is_array($declared)) {
                $secrets = array_merge($secrets, $declared);
            }
        }

        $form = $this->getServerManagerConfig($manager);
        $formFields = $form['form']['credentials']['fields'] ?? [];
        foreach ($formFields as $field) {
            if (!is_array($field)) {
                continue;
            }
            if (!empty($field['secret']) && !empty($field['name'])) {
                $secrets[] = (string) $field['name'];
            }
        }

        return array_values(array_unique($secrets));
    }

    public function getServerPairs(): array
    {
        $sql = 'SELECT id, name
                FROM service_hosting_server
                ORDER BY id ASC';
        $rows = $this->di['em']->getConnection()->fetchAllAssociative($sql);

        $result = [];
        foreach ($rows as $record) {
            $result[$record['id']] = $record['name'];
        }

        return $result;
    }

    public function getServersSearchQuery($data): array
    {
        $sort = SortOptions::fromArray(is_array($data) ? $data : [], [
            'id' => 'id',
            'name' => 'name',
            'ip' => 'ip',
            'hostname' => 'hostname',
        ]);
        $orderBy = $sort->toOrderByClause('id') ?? 'id ASC';
        $sql = "SELECT *
                FROM service_hosting_server
                ORDER BY {$orderBy}";

        return [$sql, []];
    }

    public function getAccountsSearchQuery($data): array
    {
        $sql = 'SELECT * FROM service_hosting';
        $params = [];

        $serverID = $data['server_id'] ?? null;

        if (!empty($serverID)) {
            $sql = $sql . ' WHERE service_hosting_server_id = :server_id';
            $params['server_id'] = $serverID;
        }

        $sort = SortOptions::fromArray(is_array($data) ? $data : [], [
            'id' => 'id',
            'username' => 'username',
            'sld' => 'sld',
            'tld' => 'tld',
            'ip' => 'ip',
            'created_at' => 'created_at',
        ]);
        $orderBy = $sort->toOrderByClause('id') ?? 'id ASC';
        $sql = $sql . " ORDER BY {$orderBy}";

        return [$sql, $params];
    }

    public function createServer($name, $ip, $manager, $data): ?int
    {
        if (!in_array($manager, $this->_getServerManagers(), true)) {
            throw new BaseException('Server manager :manager is not a valid server manager', [':manager' => $manager]);
        }

        $class = $this->di['server_manager_class']($manager);
        $config = ($data['config'] ?? []) + ($class === null ? [] : $class::newServerConfig($data['accesshash'] ?? null));
        $this->validateServerProvisioningCredentials($manager, $config, $data['username'] ?? null, $data['accesshash'] ?? null);
        $model = new ServiceHostingServer();
        $model->setName($name);
        $model->setIp($ip);

        $model->setHostname($data['hostname'] ?? null);
        $assigned_ips = $data['assigned_ips'] ?? '';
        if (!empty($assigned_ips)) {
            $model->setAssignedIps(self::processAssignedIPs($assigned_ips));
        }

        $model->setActive(\FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($data['active'] ?? true));
        $model->setStatusUrl($data['status_url'] ?? null);
        $model->setMaxAccounts(isset($data['max_accounts']) ? (int) $data['max_accounts'] : null);

        $model->setNs1($data['ns1'] ?? null);
        $model->setNs2($data['ns2'] ?? null);
        $model->setNs3($data['ns3'] ?? null);
        $model->setNs4($data['ns4'] ?? null);

        $model->setManager($manager);
        $model->setUsername($data['username'] ?? null);
        $model->setPassword($data['password'] ?? null);
        $model->setAccesshash($data['accesshash'] ?? null);
        $normalizedPort = \FOSSBilling\Core\Utils\Normalizer::normalizePort($data['port'] ?? null);
        $model->setPort($normalizedPort !== null ? (string) $normalizedPort : null);
        $model->setConfig($config === [] ? ($data['config'] ?? null) : $config);
        $model->setPasswordLength(is_numeric($data['passwordLength'] ?? '') ? intval($data['passwordLength']) : null);
        $model->setSecure(\FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($data['secure'] ?? true));

        if ($this->requiresProvisioningConnectionTest($manager, $config) && $this->testConnection($model) === false) {
            throw new InformationException('The hosting server connection test failed.');
        }

        $this->di['em']->persist($model);
        $this->di['em']->flush();

        $newId = $model->getId();

        $this->di['logger']->info('Added new hosting server {server_id}', ['server_id' => $newId]);

        return $newId;
    }

    public function deleteServer(ServiceHostingServer $model): bool
    {
        $id = $model->getId();
        $this->di['em']->remove($model);
        $this->di['em']->flush();
        $this->di['logger']->info('Deleted hosting server {id}', ['id' => $id]);

        return true;
    }

    public function updateServer(ServiceHostingServer $model, array $data): bool
    {
        $manager = $data['manager'] ?? $model->getManager();
        if (isset($data['manager']) && !in_array($manager, $this->_getServerManagers(), true)) {
            throw new BaseException('Server manager :manager is not a valid server manager', [':manager' => $manager]);
        }
        $username = $this->normalizeCredential('username', $data['username'] ?? null, $model->getUsername(), $model->getId(), false);
        $accesshash = $this->normalizeCredential('accesshash', $data['accesshash'] ?? null, $model->getAccesshash(), $model->getId(), false);
        $managerChanged = $manager !== $model->getManager();
        $submittedConfig = $data['config'] ?? [];
        $config = $model->getConfig() ?? [];
        if ($managerChanged) {
            unset($config['async_provisioning']);
        }
        $config = array_replace($config, $submittedConfig);
        $port = \FOSSBilling\Core\Utils\Normalizer::normalizePort($data['port'] ?? null);
        $secure = array_key_exists('secure', $data) ? \FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($data['secure']) : $model->isSecure();
        if ($manager !== null) {
            $this->validateServerProvisioningCredentials($manager, $config, $username, $accesshash);
            if ($this->requiresProvisioningConnectionTest($manager, $config)) {
                $existing = $this->getServerManagerOptions($model);
                $updated = [
                    'host' => $data['hostname'] ?? $model->getHostname(),
                    'port' => $port ?? $existing['port'],
                    'secure' => $secure,
                    'username' => $username,
                    'password' => $this->normalizeCredential('password', $data['password'] ?? null, $model->getPassword(), $model->getId(), false),
                    'accesshash' => $accesshash,
                ];
                if ($managerChanged
                    || !$this->requiresProvisioningConnectionTest($manager, $existing['config'])
                    || array_replace($existing, $updated) !== $existing
                    || \FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($config['tls_verify'] ?? true, true)
                        !== \FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($existing['config']['tls_verify'] ?? true, true)) {
                    if ($this->buildServerManager($manager, $updated + ['config' => $config] + $existing)->testConnection() === false) {
                        throw new InformationException('The hosting server connection test failed.');
                    }
                }
            }
        }

        $keyChanged = $model->getId() !== null && $username !== $model->getUsername();
        $previousTarget = $keyChanged ? $this->getProvisioningTarget($model) : null;
        $legacyTarget = $keyChanged ? $this->getProvisioningTarget($model, legacy: true) : null;
        $model->setName($data['name'] ?? $model->getName());
        $model->setIp($data['ip'] ?? $model->getIp());
        $model->setHostname($data['hostname'] ?? $model->getHostname());

        $assigned_ips = $data['assigned_ips'] ?? '';
        if (!empty($assigned_ips)) {
            $model->setAssignedIps(self::processAssignedIPs($assigned_ips));
        }

        $model->setActive(array_key_exists('active', $data) ? \FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($data['active']) : $model->isActive());
        $model->setStatusUrl($data['status_url'] ?? $model->getStatusUrl());
        $model->setMaxAccounts(array_key_exists('max_accounts', $data) ? ($data['max_accounts'] !== null ? (int) $data['max_accounts'] : null) : $model->getMaxAccounts());
        $model->setNs1($data['ns1'] ?? $model->getNs1());
        $model->setNs2($data['ns2'] ?? $model->getNs2());
        $model->setNs3($data['ns3'] ?? $model->getNs3());
        $model->setNs4($data['ns4'] ?? $model->getNs4());
        if (isset($data['manager'])) {
            $model->setManager($manager);
        }
        $model->setPort($port !== null ? (string) $port : $model->getPort());
        if ($submittedConfig !== [] || $managerChanged) {
            $model->setConfig($config);
        }
        $model->setSecure($secure);
        $model->setUsername($username);
        $model->setPassword($this->normalizeCredential('password', $data['password'] ?? null, $model->getPassword(), $model->getId(), true));
        $model->setAccesshash($this->normalizeCredential('accesshash', $data['accesshash'] ?? null, $model->getAccesshash(), $model->getId(), true));
        $model->setPasswordLength(is_numeric($data['passwordLength'] ?? '') ? intval($data['passwordLength']) : $model->getPasswordLength());

        if ($legacyTarget !== $previousTarget && $this->getProvisioningTarget($model) === $previousTarget) {
            // Rebind only legacy checkpoints on the same endpoint when the credential ID changes.
            foreach ($this->getServiceHostingRepository()->findBy(['serviceHostingServer' => $model, 'provisioningTarget' => $legacyTarget]) as $hosting) {
                if ($hosting->getProvisioningStep() !== null) {
                    $hosting->setProvisioningTarget($previousTarget);
                }
            }
        }
        $this->di['em']->flush();

        $this->di['logger']->info('Update hosting server {model_id}', ['model_id' => $model->getId()]);

        return true;
    }

    private function validateServerProvisioningCredentials(string $manager, array $config, ?string $username, ?string $accesshash): void
    {
        $class = $this->di['server_manager_class']($manager);
        if ($class !== null && $class::isResumableAccountCreationEnabled($config)) {
            $class::validateResumableAccountCreationCredentials($username, $accesshash);
        }
    }

    private function requiresProvisioningConnectionTest(string $manager, array $config): bool
    {
        $class = $this->di['server_manager_class']($manager);

        return $class !== null && $class::requiresProvisioningConnectionTest() && $class::isResumableAccountCreationEnabled($config);
    }

    /**
     * Returns the value to store for a credential field. Blank, whitespace-only
     * or {@see CREDENTIAL_KEEP_SENTINEL} inputs preserve the existing value;
     * everything else replaces it. When `$audit` is true a successful rotation
     * of `password` or `accesshash` is logged (the value itself is never logged).
     */
    private function normalizeCredential(string $field, mixed $incoming, mixed $existing, mixed $serverId, bool $audit): mixed
    {
        if ($incoming === null || !is_scalar($incoming)) {
            return $existing;
        }

        $incoming = (string) $incoming;

        if (trim($incoming) === '' || $incoming === self::CREDENTIAL_KEEP_SENTINEL) {
            return $existing;
        }

        if ($audit && $incoming !== $existing) {
            $adminId = $this->di['loggedin_admin']->getId() ?? 'unknown';
            $this->di['logger']->info('Rotated {field} for hosting server {server_id} by admin {admin_id}', ['field' => $field, 'server_id' => (string) $serverId, 'admin_id' => (string) $adminId]);
        }

        return $incoming;
    }

    /**
     * @throws BaseException
     */
    public function getServerManager(ServiceHostingServer $model)
    {
        if (empty($model->getManager())) {
            throw new BaseException('Invalid server manager. Server was not configured properly.', null, 654);
        }

        return $this->buildServerManager($model->getManager(), $this->getServerManagerOptions($model));
    }

    private function getServerManagerOptions(ServiceHostingServer $model): array
    {
        return [
            'ip' => $model->getIp(),
            'host' => $model->getHostname(),
            'port' => \FOSSBilling\Core\Utils\Normalizer::normalizePort($model->getPort()),
            'config' => $model->getConfig() ?? [],
            'secure' => $model->isSecure(),
            'username' => $model->getUsername(),
            'password' => $model->getPassword(),
            'accesshash' => $model->getAccesshash(),
            'passwordLength' => $model->getPasswordLength(),
        ];
    }

    private function buildServerManager(string $managerName, #[\SensitiveParameter] array $options): \Server_Manager
    {
        $manager = $this->di['server_manager']($managerName, $options);

        if (!$manager instanceof \Server_Manager) {
            throw new BaseException('Server manager :adapter is invalid.', [':adapter' => $managerName]);
        }

        return $manager;
    }

    /**
     * @throws \Server_Exception
     * @throws BaseException
     */
    public function testConnection(ServiceHostingServer $model)
    {
        $manager = $this->getServerManager($model);

        return $manager->testConnection();
    }

    public function getHpPairs(): array
    {
        $sql = 'SELECT id, name
                FROM service_hosting_hp';
        $rows = $this->di['em']->getConnection()->fetchAllAssociative($sql);
        $result = [];
        foreach ($rows as $record) {
            $result[$record['id']] = $record['name'];
        }

        return $result;
    }

    /**
     * Hosting plan id => name pairs scoped to plans referenced by the
     * configuration of at least one enabled hosting product, for exposure
     * through client-facing APIs. Use getHpPairs() for the full list.
     *
     * @return array<int, string>
     */
    public function getOrderableHpPairs(): array
    {
        $products = $this->di['em']->getRepository(Product::class)->findBy([
            'type' => \Box\Mod\Product\Service::HOSTING,
            'active' => true,
            'status' => 'enabled',
            'isAddon' => false,
        ]);

        $planIds = [];
        foreach ($products as $product) {
            $config = $product->getConfig();
            if (is_array($config) && isset($config['hosting_plan_id'])) {
                $planIds[(int) $config['hosting_plan_id']] = true;
            }
        }

        if ($planIds === []) {
            return [];
        }

        $plans = $this->di['em']->getRepository(ServiceHostingHp::class)->findBy(['id' => array_keys($planIds)]);
        $pairs = [];
        foreach ($plans as $plan) {
            $pairs[$plan->getId()] = (string) $plan->getName();
        }

        return $pairs;
    }

    public function getHpSearchQuery($data): array
    {
        $sort = SortOptions::fromArray(is_array($data) ? $data : [], [
            'id' => 'id',
            'name' => 'name',
        ]);
        $orderBy = $sort->toOrderByClause('id') ?? 'id asc';
        $sql = "SELECT *
                FROM service_hosting_hp
                ORDER BY {$orderBy}";

        return [$sql, []];
    }

    public function getServerUsageStats(ServiceHostingServer $server): array
    {
        $serviceIds = $this->di['em']->getConnection()->fetchFirstColumn(
            'SELECT id FROM service_hosting WHERE service_hosting_server_id = ?',
            [(int) $server->getId()]
        );

        return $this->splitActiveOrphanedIds($serviceIds);
    }

    public function getHpUsageStats(ServiceHostingHp $plan): array
    {
        $serviceIds = $this->di['em']->getConnection()->fetchFirstColumn(
            'SELECT id FROM service_hosting WHERE service_hosting_hp_id = ?',
            [(int) $plan->getId()]
        );

        return $this->splitActiveOrphanedIds($serviceIds);
    }

    private function splitActiveOrphanedIds(array $serviceIds): array
    {
        $serviceIds = array_map(intval(...), $serviceIds);
        if ($serviceIds === []) {
            return ['total' => 0, 'active' => 0, 'orphaned' => 0, 'orphanedIds' => []];
        }

        $placeholders = implode(',', array_fill(0, count($serviceIds), '?'));
        $activeIds = $this->di['em']->getConnection()->fetchFirstColumn(
            "SELECT DISTINCT service_id FROM client_order WHERE service_type = ? AND service_id IN ($placeholders)",
            array_merge([\Box\Mod\Product\Service::HOSTING], $serviceIds)
        );
        $activeIds = array_map(intval(...), $activeIds);
        $orphanedIds = array_values(array_diff($serviceIds, $activeIds));

        return [
            'total' => count($serviceIds),
            'active' => count($activeIds),
            'orphaned' => count($orphanedIds),
            'orphanedIds' => $orphanedIds,
        ];
    }

    public function detachOrphanedServerUsages(ServiceHostingServer $server): int
    {
        $stats = $this->getServerUsageStats($server);
        if ($stats['orphanedIds'] === []) {
            return 0;
        }

        $orphans = $this->getServiceHostingRepository()->findBy(['id' => $stats['orphanedIds']]);
        foreach ($orphans as $orphan) {
            $orphan->setServiceHostingServer(null);
        }
        $this->di['em']->flush();
        $this->di['logger']->info('Detached {count} orphaned service hostings from hosting server {id}', ['count' => count($orphans), 'id' => $server->getId()]);

        return count($orphans);
    }

    public function detachOrphanedHpUsages(ServiceHostingHp $plan): int
    {
        $stats = $this->getHpUsageStats($plan);
        if ($stats['orphanedIds'] === []) {
            return 0;
        }

        $orphans = $this->getServiceHostingRepository()->findBy(['id' => $stats['orphanedIds']]);
        foreach ($orphans as $orphan) {
            $orphan->setServiceHostingHp(null);
        }
        $this->di['em']->flush();
        $this->di['logger']->info('Detached {count} orphaned service hostings from hosting plan {id}', ['count' => count($orphans), 'id' => $plan->getId()]);

        return count($orphans);
    }

    /**
     * @throws InformationException
     */
    public function deleteHp(ServiceHostingHp $model): bool
    {
        $id = $model->getId();
        $stats = $this->getHpUsageStats($model);
        if ($stats['active'] > 0) {
            throw new InformationException('Cannot remove hosting plan which has active accounts');
        }
        if ($stats['orphaned'] > 0) {
            throw new InformationException('Cannot remove hosting plan which has orphaned accounts; detach them first');
        }
        $this->di['em']->remove($model);
        $this->di['em']->flush();
        $this->di['logger']->info('Deleted hosting plan {id}', ['id' => $id]);

        return true;
    }

    public function toHostingHpApiArray(ServiceHostingHp $model, $deep = false, $identity = null): array
    {
        return [
            'id' => $model->getId(),

            'name' => $model->getName(),
            'bandwidth' => $model->getBandwidth(),
            'quota' => $model->getQuota(),

            'max_ftp' => $model->getMaxFtp(),
            'max_sql' => $model->getMaxSql(),
            'max_pop' => $model->getMaxPop(),
            'max_sub' => $model->getMaxSub(),
            'max_park' => $model->getMaxPark(),
            'max_addon' => $model->getMaxAddon(),
            'config' => $model->getConfig(),

            'created_at' => DateTimeFormat::format($model->getCreatedAt()),
            'updated_at' => DateTimeFormat::format($model->getUpdatedAt()),
        ];
    }

    public function updateHp(ServiceHostingHp $model, array $data): bool
    {
        $model->setName($data['name'] ?? $model->getName());
        $model->setBandwidth($data['bandwidth'] ?? $model->getBandwidth());
        $model->setQuota($data['quota'] ?? $model->getQuota());
        $model->setMaxAddon($data['max_addon'] ?? $model->getMaxAddon());
        $model->setMaxFtp($data['max_ftp'] ?? $model->getMaxFtp());
        $model->setMaxSql($data['max_sql'] ?? $model->getMaxSql());
        $model->setMaxPop($data['max_pop'] ?? $model->getMaxPop());
        $model->setMaxSub($data['max_sub'] ?? $model->getMaxSub());
        $model->setMaxPark($data['max_park'] ?? $model->getMaxPark());

        /* add new config value to hosting plan */
        $config = $model->getConfig() ?? [];

        $inConfig = $data['config'] ?? null;

        if (is_array($inConfig)) {
            foreach ($inConfig as $key => $val) {
                if (empty($val)) {
                    unset($config[$key]);
                } else {
                    $config[$key] = $val;
                }
            }
        }

        $newConfigName = $data['new_config_name'] ?? null;
        $newConfigValue = $data['new_config_value'] ?? null;
        if (!empty($newConfigName) && !empty($newConfigValue)) {
            $config[$newConfigName] = $newConfigValue;
        }

        $model->setConfig($config);
        $this->di['em']->flush();

        $this->di['logger']->info('Updated hosting plan {model_id}', ['model_id' => $model->getId()]);

        return true;
    }

    public function createHp($name, $data): ?int
    {
        $model = new ServiceHostingHp();
        $model->setName($name);

        $model->setBandwidth((string) ($data['bandwidth'] ?? 1024 * 1024));
        $model->setQuota((string) ($data['quota'] ?? 1024 * 1024));

        $model->setMaxAddon((string) ($data['max_addon'] ?? 1));
        $model->setMaxPark((string) ($data['max_park'] ?? 1));
        $model->setMaxSub((string) ($data['max_sub'] ?? 1));
        $model->setMaxPop((string) ($data['max_pop'] ?? 1));
        $model->setMaxSql((string) ($data['max_sql'] ?? 1));
        $model->setMaxFtp((string) ($data['max_ftp'] ?? 1));

        $this->di['em']->persist($model);
        $this->di['em']->flush();

        $newId = $model->getId();

        $this->di['logger']->info('Added new hosting plan {plan_id}', ['plan_id' => $newId]);

        return $newId;
    }

    public function getServerPackage(ServiceHostingHp $model): \Server_Package
    {
        $config = $model->getConfig();
        if (!is_array($config)) {
            $config = [];
        }

        $p = new \Server_Package();
        $p->setCustomValues($config)
            ->setMaxFtp($model->getMaxFtp())
            ->setMaxSql($model->getMaxSql())
            ->setMaxPop($model->getMaxPop())
            ->setMaxSubdomains($model->getMaxSub())
            ->setMaxParkedDomains($model->getMaxPark())
            ->setMaxDomains($model->getMaxAddon())
            ->setBandwidth($model->getBandwidth())
            ->setQuota($model->getQuota())
            ->setName($model->getName());

        return $p;
    }

    /**
     * @throws BaseException
     */
    public function getServerManagerWithLog(ServiceHostingServer $model, Order $order)
    {
        $manager = $this->getServerManager($model);

        $order_service = $this->di['mod_service']('order');
        $log = $order_service->getLogger($order);
        $manager->setLog($log);

        return $manager;
    }

    /**
     * Returns both the standard and reseller login URLs.
     * Will not generate SSO links.
     *
     * @return string[]|false[]
     */
    public function getManagerUrls(ServiceHostingServer $model): array
    {
        try {
            $m = $this->getServerManager($model);

            return [$m->getLoginUrl(null), $m->getResellerLoginUrl(null)];
        } catch (\Throwable $e) {
            // Adapter messages and stack arguments may contain credentials.
            $this->di['logger']->error('Failed to retrieve control panel URLs.', [
                'server_id' => $model->getId(),
                'manager' => $model->getManager(),
                'exception_class' => $e::class,
                'exception_file' => $e->getFile(),
                'exception_line' => $e->getLine(),
            ]);
        }

        return [false, false];
    }

    /**
     * Generates either a reseller or standard login link for a given order.
     * If the server manager supports SSO, an SSO link will be returned.
     */
    public function generateLoginUrl(ServiceHosting $model): string
    {
        $this->assertProvisioningComplete($model);
        [$adapter, $account] = $this->_getAM($model);

        // IP-bound SSO is opt-in: only adapters declaring Server_SsoClientIpInterface
        // consume the visitor address, whichever flow binds its SSO session to it.
        if ($adapter instanceof \Server_SsoClientIpInterface) {
            $adapter->setSsoClientIp($this->di['request']->getClientIp());
        }

        if ($model->isReseller()) {
            return $adapter->getResellerLoginUrl($account);
        }

        return $adapter->getLoginUrl($account);
    }

    /**
     * Top-level cart-config keys a client is authorized to set when ordering
     * a hosting product. Admin-controlled fields (hosting_plan_id, server_id,
     * reseller, subdomain_base_domain, etc.) are stripped from client input
     * before the merge.
     *
     * @return list<string>
     */
    public function clientSettableConfigKeys(): array
    {
        return ['period', 'domain', 'quantity', 'multiple'];
    }

    /**
     * Top-level cart-config keys controlled by the product configuration.
     * Order-form field names colliding with these keys are never accepted
     * from client input, even when absent from the stored product config.
     *
     * @return list<string>
     */
    public function adminControlledConfigKeys(): array
    {
        return [
            'server_id',
            'hosting_plan_id',
            'reseller',
            'sld',
            'tld',
            'allow_domain_register',
            'allow_domain_transfer',
            'allow_domain_own',
            'allow_subdomain',
            'subdomain_base_domain',
            'free_domain',
            'free_transfer',
            'free_tlds',
            'free_domain_periods',
            'free_domain_renewals',
            'import',
            'username',
            'password',
        ];
    }

    public function attachOrderConfig(Product $product, array $data): array
    {
        $c = $product->getConfig() ?? [];

        // Nested domain config is client-settable as a whole, so drop any
        // admin-only free-domain offer keys smuggled inside it before merging.
        if (isset($data['domain']) && is_array($data['domain'])) {
            unset(
                $data['domain']['free_domain'],
                $data['domain']['free_transfer'],
                $data['domain']['free_tlds'],
                $data['domain']['free_domain_periods'],
                $data['domain']['free_domain_renewals']
            );
        }

        $data = array_merge($c, $data);
        if (($data['domain']['action'] ?? null) === 'subdomain' && array_key_exists('subdomain_base_domain', $c)) {
            $data['subdomain_base_domain'] = $c['subdomain_base_domain'];
        }

        if (isset($data['domain']['action'])) {
            $this->validateDomainAction($data, $c);

            [$sld, $tld] = $this->_getDomainTuple($data);
            $data['sld'] = $sld;
            $data['tld'] = $tld;
        }

        return $data;
    }

    /**
     * Validates that the requested domain action is allowed for this product.
     *
     * @param array $data          The order data containing domain configuration
     * @param array $productConfig The product configuration
     *
     * @throws InformationException if the domain action is not allowed
     */
    private function validateDomainAction(array $data, array $productConfig): void
    {
        $action = $data['domain']['action'];

        // When unset, hosting products allow all domain actions.
        $allowRegister = $productConfig['allow_domain_register'] ?? true;
        $allowTransfer = $productConfig['allow_domain_transfer'] ?? true;
        $allowOwn = $productConfig['allow_domain_own'] ?? true;
        $allowSubdomain = $productConfig['allow_subdomain'] ?? false;

        match ($action) {
            'register' => $allowRegister || throw new InformationException('Domain registration is not available for this product.'),
            'transfer' => $allowTransfer || throw new InformationException('Domain transfer is not available for this product.'),
            'owndomain' => $allowOwn || throw new InformationException('Using your own domain is not allowed for this product.'),
            'subdomain' => ($allowSubdomain && !empty($productConfig['subdomain_base_domain']))
                || throw new InformationException('Subdomain ordering is not available for this product.'),
            default => throw new InformationException('Invalid domain action specified.'),
        };
    }

    public function getDomainProductFromConfig(Product $product, array &$data): bool|array
    {
        $data = $this->attachOrderConfig($product, $data);
        $this->validateOrderData($data, $product);

        $c = $product->getConfig() ?? [];

        $dc = $data['domain'] ?? null;

        // Hosting can be ordered without domain fields (e.g. API orders
        // carrying only sld/tld): there is no domain action to attach
        // a product for.
        if (!is_array($dc) || ($dc['action'] ?? null) === null) {
            return false;
        }

        $action = $dc['action'];

        if ($action == 'subdomain') {
            return false;
        }

        $drepo = $this->di['mod_service']('servicedomain');
        $drepo->validateOrderData($dc);
        if ($action == 'owndomain') {
            return false;
        }

        // Defense in depth mirroring assertAdminControlledValuesMatch(): the
        // nested input was already stripped in attachOrderConfig(), but the
        // bundled copy must never carry client-supplied offer keys even if
        // that filter regresses. Only the product config below may grant one.
        unset(
            $dc['free_domain'],
            $dc['free_transfer'],
            $dc['free_tlds'],
            $dc['free_domain_periods'],
            $dc['free_domain_renewals']
        );

        if (isset($c['free_domain']) && $c['free_domain']) {
            $dc['free_domain'] = true;
        }

        if (isset($c['free_transfer']) && $c['free_transfer']) {
            $dc['free_transfer'] = true;
        }

        if (isset($c['free_tlds'])) {
            $dc['free_tlds'] = $c['free_tlds'];
        }

        if (isset($c['free_domain_periods'])) {
            $dc['free_domain_periods'] = $c['free_domain_periods'];
        }

        $table = $this->di['mod_service']('product');
        $d = $table->getMainDomainProduct();
        if (!$d instanceof Product) {
            throw new BaseException('Could not find main domain product');
        }

        return ['product' => $d, 'config' => $dc];
    }

    public function getFreeTlds(Product $product, $identity = null): array
    {
        $config = $product->getConfig() ?? [];
        $freeTlds = $config['free_tlds'] ?? [];
        $serviceDomainService = $this->di['mod_service']('Servicedomain');
        $result = [];
        $seen = [];
        foreach ((array) $freeTlds as $tld) {
            if (!is_string($tld) || $tld === '') {
                continue;
            }

            try {
                $model = $serviceDomainService->tldFindOneByTld($tld);
            } catch (InformationException) {
                continue;
            }
            if (!$model instanceof \Box\Mod\Servicedomain\Entity\Tld) {
                continue;
            }
            $id = $model->getId();
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $result[] = $serviceDomainService->tldToApiArray($model, $identity);
        }

        if (empty($result)) {
            $tlds = $this->di['em']->getRepository(\Box\Mod\Servicedomain\Entity\Tld::class)
                ->findBy(['active' => true, 'allowRegister' => true], ['id' => 'ASC']);
            foreach ($tlds as $model) {
                $result[] = $serviceDomainService->tldToApiArray($model, $identity);
            }
        }

        return $result;
    }

    /**
     * Post-processing for the assigned IPs.
     * The data from the server management form (/admin/servicehosting/server/{id}) sends the data like this:
     * assigned_ips: "10.0.0.1\n10.0.0.2\n"
     * As you see, it isn't really an array, it also doesn't filter out empty lines and whitespaces at all.
     *
     * We can't rely on it as-is. So we need to make sure only the valid IP addresses are going inside the array.
     * We'll split on any type of line break (\n, \r\n, or \r) and make sure each IP address is valid.
     *
     * @param string $assigned_ips Raw string from the form data (example form: /admin/servicehosting/server/{ip})
     *
     * @return array List of filtered valid IP addresses
     */
    public static function processAssignedIPs(string $assigned_ips): array
    {
        // Split the input by any type of line break (\n, \r\n, or \r)
        $array = preg_split('/\r\n|\r|\n/', $assigned_ips);

        // Trim each entry and remove any empty strings
        $array = array_map(trim(...), $array);
        $array = array_filter($array, fn ($ip): bool => $ip !== '');

        // Validate that each entry is a valid IP address (works both with IPv4 and IPv6)
        $array = array_filter($array, fn ($ip): bool => (bool) filter_var($ip, FILTER_VALIDATE_IP));

        return array_values($array);
    }

    private function getServerSecretField(ServiceHostingServer $model, string $field): ?string
    {
        return match ($field) {
            'password' => $model->getPassword(),
            'accesshash' => $model->getAccesshash(),
            'username' => $model->getUsername(),
            default => null,
        };
    }

    private function _getOrderService(Order $order): ServiceHosting
    {
        $orderService = $this->di['mod_service']('order');
        $model = $orderService->getOrderService($order);
        if (!$model instanceof ServiceHosting) {
            throw new BaseException('Order :id has no active service', [':id' => $order->getId()]);
        }

        return $model;
    }

    private function getExistingServer(int $id, string $message): ServiceHostingServer
    {
        $server = $this->getServiceHostingServerRepository()->find($id);
        if (!$server instanceof ServiceHostingServer) {
            throw new BaseException($message);
        }

        return $server;
    }

    private function getExistingHp(int $id, string $message): ServiceHostingHp
    {
        $hp = $this->getServiceHostingHpRepository()->find($id);
        if (!$hp instanceof ServiceHostingHp) {
            throw new BaseException($message);
        }

        return $hp;
    }

    private function getServiceHostingRepository(): ServiceHostingRepository
    {
        return $this->di['em']->getRepository(ServiceHosting::class);
    }

    private function getServiceHostingHpRepository(): ServiceHostingHpRepository
    {
        return $this->di['em']->getRepository(ServiceHostingHp::class);
    }

    private function getServiceHostingServerRepository(): ServiceHostingServerRepository
    {
        return $this->di['em']->getRepository(ServiceHostingServer::class);
    }
}
