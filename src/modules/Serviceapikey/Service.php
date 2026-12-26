<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Serviceapikey;

use Box\Mod\Order\Entity\Order;
use Box\Mod\Product\Entity\Product;
use Box\Mod\Serviceapikey\Entity\ServiceApiKey;
use FOSSBilling\Core\Api\DateTimeFormat;
use FOSSBilling\Core\Container\InjectionAwareInterface;

class Service implements InjectionAwareInterface
{
    protected ?\Pimple\Container $di = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function getModulePermissions(): array
    {
        return [
            'manage' => [
                'type' => 'bool',
                'display_name' => __trans('Manage API keys'),
                'description' => __trans('Allows the staff member to update and reset API keys.'),
            ],
        ];
    }

    /**
     * Top-level cart-config keys a client is authorized to set when ordering
     * an API-key product. Admin-controlled fields (length, split, case, etc.)
     * are stripped from client input before the merge.
     *
     * @return list<string>
     */
    public function clientSettableConfigKeys(): array
    {
        return ['period', 'quantity'];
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
        return ['length', 'split', 'split_interval', 'case'];
    }

    public function attachOrderConfig(Product $product, array $data): array
    {
        $config = $product->getConfig() ?? [];

        return array_merge($config, $data);
    }

    /**
     * @param Order $order with client_id and config properties
     */
    public function action_create(Order $order): ServiceApiKey
    {
        $model = new ServiceApiKey();
        $model->setClientId((int) $order->getClientId());
        $model->setConfig($order->getConfig());

        $this->di['em']->persist($model);
        $this->di['em']->flush();

        return $model;
    }

    public function action_activate(Order $order): bool
    {
        $model = $this->_getService($order);
        $config = $order->getConfig();
        $model->setApiKey($this->generateKey($config));

        $this->di['em']->flush();

        return true;
    }

    public function action_suspend(Order $order): bool
    {
        $this->_getService($order);

        return true;
    }

    public function action_unsuspend(Order $order): bool
    {
        $this->_getService($order);

        return true;
    }

    public function action_cancel(Order $order): bool
    {
        return $this->action_suspend($order);
    }

    public function action_uncancel(Order $order): bool
    {
        return $this->action_unsuspend($order);
    }

    public function action_delete(Order $order, bool $forceDelete = false): void
    {
        $model = $this->_getService($order, false);
        if ($model instanceof ServiceApiKey) {
            $this->di['em']->remove($model);
            $this->di['em']->flush();
        }
    }

    public function toApiArray(ServiceApiKey $model): array
    {
        return [
            'id' => $model->getId(),
            'created_at' => DateTimeFormat::format($model->getCreatedAt()),
            'updated_at' => DateTimeFormat::format($model->getUpdatedAt()),
            'api_key' => $model->getApiKey(),
            'config' => $model->getConfig(),
        ];
    }

    /**
     * Checks if an API key is valid or not.
     *
     *                    - 'key' What API key to check
     */
    public function isValid(array $data): bool
    {
        if (empty($data['key'])) {
            throw new \FOSSBilling\Core\Exception\BaseException('You must provide an API key to check it\'s validity.');
        }

        $model = $this->getRepository()->findByApiKey($data['key']);
        if ($model === null) {
            throw new \FOSSBilling\Core\Exception\BaseException('API key does not exist');
        }

        return $this->isActive($model);
    }

    /**
     * Used to reset an API key using the API key generator.
     *
     * @param array $data An array containing what API key to reset. At least one of the possible identification methods must be provided.
     *                    - int 'order_id' (optional) The ID of the API key to rest.
     *                    - string 'key' (optional) The API key to reset.
     */
    public function resetApiKey(array $data): bool
    {
        if (empty($data['key']) && empty($data['order_id'])) {
            throw new \FOSSBilling\Core\Exception\BaseException('You must provide either the API key or API key order ID in order to reset it.');
        } elseif (!empty($data['order_id'])) {
            $order = $this->getOrderRepository()->find($data['order_id']);
            if ($order === null) {
                throw new \FOSSBilling\Core\Exception\BaseException('Order not found');
            }

            $orderService = $this->di['mod_service']('order');
            $model = $orderService->getOrderService($order);
        } else {
            $model = $this->getRepository()->findByApiKey($data['key']);
        }

        if (!$model instanceof ServiceApiKey) {
            throw new \FOSSBilling\Core\Exception\BaseException('API key does not exist');
        }

        $client = null;
        if ($this->di['auth']->isClientLoggedIn()) {
            $client = $this->di['loggedin_client'];
        }

        if (!is_null($client) && $client->getId() !== $model->getClientId()) {
            throw new \FOSSBilling\Core\Exception\BaseException('API key does not exist');
        }

        if (!$this->isActive($model)) {
            throw new \FOSSBilling\Core\Exception\InformationException('Order is not active');
        }

        $config = $model->getConfig();

        $model->setApiKey($this->generateKey($config));
        $this->di['em']->flush();

        return true;
    }

    /**
     * Used to update an API key, but prevents changing the API key so we can ensure they use the reset function.
     *
     * @param array $data An array containing what API key to update and what info to update.
     *                    - int 'order_id' The order ID of the API key to update.
     *                    - array 'config' (optional) The new config to attach to the API key.
     */
    public function updateApiKey(array $data): bool
    {
        if (empty($data['order_id'])) {
            throw new \FOSSBilling\Core\Exception\BaseException('You must provide the API key order ID in order to update it.');
        }

        $order = $this->getOrderRepository()->find($data['order_id']);
        if ($order === null) {
            throw new \FOSSBilling\Core\Exception\BaseException('Order not found');
        }

        $orderService = $this->di['mod_service']('order');
        $model = $orderService->getOrderService($order);

        if (!$model instanceof ServiceApiKey) {
            throw new \FOSSBilling\Core\Exception\BaseException('API key does not exist');
        }

        if (isset($data['api_key']) && $model->getApiKey() !== $data['api_key']) {
            throw new \FOSSBilling\Core\Exception\BaseException('To change the API key, please use the reset function rather than updating it.');
        }

        $config = $data['config'] ?? $model->getConfig();
        $model->setConfig($config);
        $this->di['em']->flush();

        return true;
    }

    /**
     * Creates the database structure to store the API keys in.
     */
    public function install(): bool
    {
        // Raw MySQL-only DDL here (backticks, ENGINE=InnoDB) would fail outright on
        // PostgreSQL/SQLite. On MySQL, the pre-cutover schema doesn't create service_apikey either -
        // UpdatePatcher::patch111() does, as a startup-safety-net fix - so this hook is already
        // redundant there and only load-bearing on PG/SQLite fresh installs where nothing else
        // creates the table. SchemaSynchronizer::syncEntities() creates (or catches up) just
        // this module's own table from current metadata, additively and safely, scoped so
        // installing this one extension never reports every *other* table in the app as missing.
        \FOSSBilling\Core\Doctrine\SchemaSynchronizer::syncEntities($this->di['em'], [ServiceApiKey::class]);

        return true;
    }

    /**
     * Removes the API keys from the database.
     */
    public function uninstall(): bool
    {
        // No backticks: PostgreSQL doesn't recognize them as identifier quoting (a parse error,
        // not a no-op), unlike the install() hook above's now-portable path.
        $this->di['em']->getConnection()->executeStatement('DROP TABLE IF EXISTS service_apikey');

        return true;
    }

    /**
     * Generates a new API using PHP's built-in cryptographically secure random_bytes to ensure the API keys are truly random and not predictable.
     *
     * @param array $config (optional) An array of configuration options. All configuration keys are optional.
     *                      - int 'length' How long of an API key to generate.
     *                      - bool 'split' True to enable splitting of the API key using dashes. Does not count towards the total key length.
     *                      - int 'split_interval' How often the API key should be split with dashes. Example: 8 for every 8 characters.
     *                      - string 'case' What capitalization should be used for the generated API key. 'lower', 'upper', or 'mixed'.
     */
    private function generateKey(array $config = []): string
    {
        $length = $config['length'] ?? 32;
        $split = $config['split'] ?? true;
        $splitLength = $config['split_interval'] ?? 8;
        $case = $config['case'] ?? 'upper';

        $i = 0;
        do {
            // Try 10 times to generate a unique API key. Fail if we are unable to.
            if ($i++ >= 10) {
                throw new \FOSSBilling\Core\Exception\BaseException('Maximum number of iterations reached while generating API key');
            }

            // Generate random bytes half the length of the configured length, as the length will doubled when converted to a hex string.
            $randomBytes = random_bytes((int) ceil($length / 2));
            $apiKey = substr(bin2hex($randomBytes), 0, $length);

            if ($split) {
                $apiKey = chunk_split($apiKey, $splitLength, '-');
                $apiKey = rtrim($apiKey, '-');
            }

            switch ($case) {
                case 'lower':
                    // Do nothing, the API key generated will be lowercase by default.
                    break;
                case 'upper':
                    $apiKey = strtoupper($apiKey);

                    break;
                case 'mixed':
                    $characters = str_split($apiKey);
                    $result = '';

                    foreach ($characters as $character) {
                        if (random_int(0, 1) <= 0.5) {
                            $character = strtoupper($character);
                        }

                        $result .= $character;
                    }
                    $apiKey = $result;

                    break;
                default:
                    throw new \FOSSBilling\Core\Exception\BaseException("Unknown uppercase option ':case:'. API generator only accepts 'lower', 'upper', or 'mixed'.", [':case:' => $case]);
            }
        } while ($this->getRepository()->findByApiKey($apiKey) !== null);

        return $apiKey;
    }

    private function isActive(ServiceApiKey $model): bool
    {
        $order = $this->getOrderRepository()->findOneBy([
            'serviceId' => $model->getId(),
            'serviceType' => \Box\Mod\Product\Service::APIKEY,
        ]);
        if (!$order instanceof Order) {
            throw new \FOSSBilling\Core\Exception\BaseException('API key does not exist');
        }

        if ($order->getStatus() !== Order::STATUS_ACTIVE) {
            return false;
        }

        $expiresAt = $order->getExpiresAt();
        if ($expiresAt !== null && $expiresAt->getTimestamp() <= time()) {
            return false;
        }

        return true;
    }

    private function _getService(Order $order, bool $required = true): ?ServiceApiKey
    {
        $orderService = $this->di['mod_service']('order');
        $model = $orderService->getOrderService($order);
        if (!$model instanceof ServiceApiKey) {
            if ($required) {
                throw new \FOSSBilling\Core\Exception\BaseException('Could not find active service');
            }

            return null;
        }

        return $model;
    }

    private function getRepository()
    {
        return $this->di['em']->getRepository(ServiceApiKey::class);
    }

    private function getOrderRepository()
    {
        return $this->di['em']->getRepository(Order::class);
    }
}
