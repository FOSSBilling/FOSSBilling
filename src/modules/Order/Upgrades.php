<?php

declare(strict_types=1);

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Order;

use Box\Mod\Client\Entity\Client;
use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Invoice\Entity\InvoiceItem;
use Box\Mod\Order\Entity\Order;
use Box\Mod\Product\Entity\Product;
use Box\Mod\Servicehosting\Entity\ServiceHosting;
use Box\Mod\Servicehosting\Entity\ServiceHostingHp;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use FOSSBilling\Core\Exception\InformationException;
use Pimple\Container;

class Upgrades
{
    public const string TABLE = 'client_order_upgrade';

    public const string STATUS_PENDING = 'pending';
    public const string STATUS_APPLYING = 'applying';
    public const string STATUS_APPLIED = 'applied';
    public const string STATUS_FAILED = 'failed';
    public const string STATUS_CANCELLED = 'cancelled';

    /** @var \WeakMap<Connection, true>|null */
    private static ?\WeakMap $ensuredConnections = null;

    /**
     * Ensures the upgrade tracking table exists across MySQL, PostgreSQL, and SQLite.
     */
    public static function ensureTables(Container $di): void
    {
        /** @var Connection $db */
        $db = $di['em']->getConnection();
        self::$ensuredConnections ??= new \WeakMap();
        if (isset(self::$ensuredConnections[$db])) {
            return;
        }

        $schemaManager = $db->createSchemaManager();
        if ($schemaManager->tablesExist([self::TABLE])) {
            self::$ensuredConnections[$db] = true;

            return;
        }

        if ($db->isTransactionActive()) {
            throw new \LogicException('Upgrade schema initialization must run outside an active database transaction.');
        }

        $table = Table::editor()
            ->setUnquotedName(self::TABLE)
            ->setColumns(
                Column::editor()->setUnquotedName('id')->setTypeName(Types::BIGINT)->setAutoincrement(true)->create(),
                Column::editor()->setUnquotedName('order_id')->setTypeName(Types::BIGINT)->create(),
                Column::editor()->setUnquotedName('client_id')->setTypeName(Types::BIGINT)->create(),
                Column::editor()->setUnquotedName('kind')->setTypeName(Types::STRING)->setLength(20)->create(),
                Column::editor()->setUnquotedName('from_product_id')->setTypeName(Types::BIGINT)->create(),
                Column::editor()->setUnquotedName('from_title')->setTypeName(Types::STRING)->setLength(255)->setDefaultValue('')->create(),
                Column::editor()->setUnquotedName('from_period')->setTypeName(Types::STRING)->setLength(10)->create(),
                Column::editor()->setUnquotedName('from_price')->setTypeName(Types::DECIMAL)->setPrecision(18)->setScale(2)->create(),
                Column::editor()->setUnquotedName('from_expires_at')->setTypeName(Types::DATETIME_IMMUTABLE)->create(),
                Column::editor()->setUnquotedName('to_product_id')->setTypeName(Types::BIGINT)->create(),
                Column::editor()->setUnquotedName('to_title')->setTypeName(Types::STRING)->setLength(255)->setDefaultValue('')->create(),
                Column::editor()->setUnquotedName('to_period')->setTypeName(Types::STRING)->setLength(10)->create(),
                Column::editor()->setUnquotedName('to_price')->setTypeName(Types::DECIMAL)->setPrecision(18)->setScale(2)->create(),
                Column::editor()->setUnquotedName('to_expires_at')->setTypeName(Types::DATETIME_IMMUTABLE)->create(),
                Column::editor()->setUnquotedName('days_left')->setTypeName(Types::INTEGER)->create(),
                Column::editor()->setUnquotedName('days_total')->setTypeName(Types::INTEGER)->create(),
                Column::editor()->setUnquotedName('credit')->setTypeName(Types::DECIMAL)->setPrecision(18)->setScale(2)->create(),
                Column::editor()->setUnquotedName('charge')->setTypeName(Types::DECIMAL)->setPrecision(18)->setScale(2)->create(),
                Column::editor()->setUnquotedName('amount')->setTypeName(Types::DECIMAL)->setPrecision(18)->setScale(2)->create(),
                Column::editor()->setUnquotedName('currency')->setTypeName(Types::STRING)->setLength(10)->setDefaultValue('')->create(),
                Column::editor()->setUnquotedName('invoice_id')->setTypeName(Types::BIGINT)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('status')->setTypeName(Types::STRING)->setLength(20)->setDefaultValue(self::STATUS_PENDING)->create(),
                Column::editor()->setUnquotedName('error')->setTypeName(Types::TEXT)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('created_at')->setTypeName(Types::DATETIME_IMMUTABLE)->create(),
                Column::editor()->setUnquotedName('claimed_at')->setTypeName(Types::DATETIME_IMMUTABLE)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('applied_at')->setTypeName(Types::DATETIME_IMMUTABLE)->setNotNull(false)->create()
            )
            ->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create()
            )
            ->setIndexes(
                Index::editor()->setUnquotedName('client_order_upgrade_order_status_idx')->setUnquotedColumnNames('order_id', 'status')->create(),
                Index::editor()->setUnquotedName('client_order_upgrade_status_idx')->setUnquotedColumnNames('status')->create(),
                Index::editor()->setUnquotedName('client_order_upgrade_invoice_idx')->setUnquotedColumnNames('invoice_id')->create()
            )
            ->create();

        $schemaManager->createTable($table);
        self::$ensuredConnections[$db] = true;
    }

    /**
     * Retrieves any pending upgrade waiting for payment on this order.
     *
     * @return array<string, mixed>|null
     */
    public static function waiting(Container $di, int $orderId): ?array
    {
        self::ensureTables($di);
        /** @var Connection $db */
        $db = $di['em']->getConnection();

        $row = $db->fetchAssociative(
            'SELECT u.*, i.hash AS invoice_hash, i.status AS invoice_status
             FROM ' . self::TABLE . ' u
             LEFT JOIN invoice i ON i.id = u.invoice_id
             WHERE u.order_id = ? AND u.status = ?
             ORDER BY u.id DESC LIMIT 1',
            [$orderId, self::STATUS_PENDING]
        );

        if ($row === false) {
            return null;
        }

        if ($row['invoice_id'] !== null && ($row['invoice_status'] === null || $row['invoice_status'] === Invoice::STATUS_CANCELED)) {
            $db->executeStatement('UPDATE ' . self::TABLE . ' SET status = ? WHERE id = ?', [self::STATUS_CANCELLED, $row['id']]);

            return null;
        }

        return $row;
    }

    /**
     * Calculates available upgrade and downgrade options for an active order.
     *
     * @return array{available: bool, reason: string, current: array<string, mixed>, options: list<array<string, mixed>>, waiting: array<string, mixed>|null}
     */
    public static function options(Container $di, Order $order, ?string $now = null): array
    {
        self::ensureTables($di);
        $now ??= date('Y-m-d H:i:s');

        $orderId = (int) $order->getId();
        $status = (string) $order->getStatus();
        $quantity = max(1, (int) ($order->getQuantity() ?? 1));
        $unitPrice = (float) ($order->getPrice() ?? 0);
        $discount = max(0.0, (float) ($order->getDiscount() ?? 0));
        $effectiveCurrentTotal = max(0.0, round($unitPrice * $quantity - $discount, 2));
        $orderPeriod = (string) ($order->getPeriod() ?? '');
        $expiresAtObj = $order->getExpiresAt();
        $orderExpiresAt = $expiresAtObj instanceof \DateTimeInterface ? $expiresAtObj->format('Y-m-d H:i:s') : '';
        $activatedAtObj = $order->getActivatedAt();
        $anchor = $activatedAtObj instanceof \DateTimeInterface ? $activatedAtObj->format('Y-m-d H:i:s') : null;
        $productId = (int) ($order->getProductId() ?? 0);
        $serviceType = (string) ($order->getServiceType() ?? '');
        $currency = (string) ($order->getCurrency() ?? '');
        $orderTitle = (string) ($order->getTitle() ?? '');

        $current = [
            'product_id' => $productId,
            'title' => $orderTitle,
            'product_title' => $orderTitle,
            'order_title' => $orderTitle,
            'period' => $orderPeriod,
            'price' => $effectiveCurrentTotal,
            'unit_price' => $unitPrice,
            'quantity' => $quantity,
            'expires_at' => $orderExpiresAt,
            'currency' => $currency,
        ];

        $waiting = self::waiting($di, $orderId);
        if ($waiting !== null) {
            return [
                'available' => false,
                'reason' => __trans('An upgrade of this service is waiting for payment.'),
                'current' => $current,
                'options' => [],
                'waiting' => $waiting,
            ];
        }

        if ($status !== Order::STATUS_ACTIVE) {
            return [
                'available' => false,
                'reason' => __trans('Only active services can be upgraded or downgraded.'),
                'current' => $current,
                'options' => [],
                'waiting' => null,
            ];
        }

        if (self::hasPendingCancellation($di, $order)) {
            return [
                'available' => false,
                'reason' => __trans('This service has a pending cancellation and cannot be upgraded or downgraded.'),
                'current' => $current,
                'options' => [],
                'waiting' => null,
            ];
        }

        if ($orderPeriod === '' || $orderExpiresAt === '') {
            return [
                'available' => false,
                'reason' => __trans('This service does not have a recurring billing cycle.'),
                'current' => $current,
                'options' => [],
                'waiting' => null,
            ];
        }

        $rate = self::resolveCurrencyRate($di, $currency);
        if ($rate === null) {
            return [
                'available' => false,
                'reason' => __trans('Currency conversion rate is not configured.'),
                'current' => $current,
                'options' => [],
                'waiting' => null,
            ];
        }

        $productRepo = $di['em']->getRepository(Product::class);
        $currentProduct = $productRepo->find($productId);
        if (!$currentProduct instanceof Product) {
            return [
                'available' => false,
                'reason' => __trans('Current product not found.'),
                'current' => $current,
                'options' => [],
                'waiting' => null,
            ];
        }

        $currentProductTitle = (string) ($currentProduct->getTitle() ?? '');
        if ($currentProductTitle !== '') {
            $current['title'] = $currentProductTitle;
            $current['product_title'] = $currentProductTitle;
        }

        $productService = $di['mod_service']('product');
        $upgradablePairs = $productService->getUpgradablePairs($currentProduct);
        $upgradablePairs[$currentProduct->getId()] = $currentProduct->getTitle();

        $currentConfig = $currentProduct->getConfig() ?? [];
        $currentOrderConfig = $order->getConfig() ?? [];

        try {
            $currentPricing = $productService->getProductPricingArray($currentProduct);
        } catch (\Throwable) {
            $currentPricing = [];
        }
        $currentRecurrent = is_array($currentPricing['recurrent'] ?? null) ? $currentPricing['recurrent'] : [];

        $options = [];

        foreach ($upgradablePairs as $targetId => $targetTitle) {
            $targetProductId = (int) $targetId;
            $targetProduct = $productRepo->find($targetProductId);
            if (!$targetProduct instanceof Product || $targetProduct->getType() !== $serviceType) {
                continue;
            }

            if ($targetProductId !== $productId) {
                if ($targetProduct->getStatus() !== 'enabled') {
                    continue;
                }
                if ($targetProduct->isAddon() && $order->isGroupMaster()) {
                    continue;
                }
                if ($targetProduct->isStockControl() && $targetProduct->getQuantityInStock() < $quantity) {
                    continue;
                }
            }

            $targetConfig = $targetProduct->getConfig() ?? [];

            if ($serviceType === 'hosting') {
                $currentServerId = (int) ($currentOrderConfig['server_id'] ?? $currentConfig['server_id'] ?? 0);
                $targetServerId = (int) ($targetConfig['server_id'] ?? 0);
                $targetHpId = (int) ($targetConfig['hosting_plan_id'] ?? 0);

                if ($targetHpId <= 0 || ($currentServerId > 0 && $targetServerId > 0 && $currentServerId !== $targetServerId)) {
                    continue;
                }
            }

            try {
                $pricing = $productService->getProductPricingArray($targetProduct);
            } catch (\Throwable) {
                continue;
            }
            $recurrent = is_array($pricing['recurrent'] ?? null) ? $pricing['recurrent'] : [];

            foreach ($recurrent as $periodCode => $info) {
                if (empty($info['enabled'])) {
                    continue;
                }

                $baseUnitPrice = (float) ($info['price'] ?? 0);
                if ($baseUnitPrice <= 0) {
                    continue;
                }

                $normalizedPeriod = strtoupper(trim((string) $periodCode));
                if ($targetProductId === $productId && $normalizedPeriod === strtoupper(trim($orderPeriod))) {
                    continue;
                }

                $newUnitPrice = round($baseUnitPrice * $rate, 2);
                $newTotalPrice = round($newUnitPrice * $quantity, 2);
                if ($newUnitPrice <= 0 || $newTotalPrice <= 0) {
                    continue;
                }

                $currentProductNewCyclePrice = null;
                if (!empty($currentRecurrent[$periodCode]['enabled'])) {
                    $currentBaseCycleUnit = (float) ($currentRecurrent[$periodCode]['price'] ?? 0);
                    if ($currentBaseCycleUnit > 0) {
                        $currentProductNewCyclePrice = round($currentBaseCycleUnit * $rate * $quantity, 2);
                    }
                }

                try {
                    $quote = Proration::quote(
                        $effectiveCurrentTotal,
                        $orderPeriod,
                        $orderExpiresAt,
                        $newTotalPrice,
                        (string) $periodCode,
                        $now,
                        $currentProductNewCyclePrice,
                        $anchor
                    );
                } catch (\Throwable) {
                    continue;
                }

                $options[] = [
                    'product_id' => $targetProductId,
                    'title' => (string) $targetTitle,
                    'period' => (string) $periodCode,
                    'price' => $newTotalPrice,
                    'unit_price' => $newUnitPrice,
                    'kind' => $quote['kind'],
                    'same_cycle' => $quote['same_cycle'],
                    'days_left' => $quote['days_left'],
                    'days_total' => $quote['days_total'],
                    'credit' => $quote['credit'],
                    'charge' => $quote['charge'],
                    'amount' => $quote['amount'],
                    'new_expires_at' => $quote['new_expires_at'],
                ];
            }
        }

        return [
            'available' => $options !== [],
            'reason' => $options !== [] ? '' : __trans('No upgrade options are currently available for this service.'),
            'current' => $current,
            'options' => $options,
            'waiting' => null,
        ];
    }

    /**
     * Requests an upgrade or downgrade for a service under the order lifecycle lock.
     *
     * @return array{id: int, status: string, amount: float, invoice_hash: string|null}
     */
    public static function request(Container $di, Order $order, int $productId, string $period, ?string $now = null): array
    {
        self::ensureTables($di);
        $now ??= date('Y-m-d H:i:s');
        /** @var Connection $db */
        $db = $di['em']->getConnection();
        if ($db->isTransactionActive()) {
            throw new InformationException('Service upgrades require a committed transaction before processing.');
        }

        $orderId = (int) $order->getId();
        $orderService = $di['mod_service']('Order');

        return $orderService->withLifecycleLock($orderId, function () use ($di, $db, $order, $orderId, $productId, $period, $now): array {
            if ($di['em']->contains($order)) {
                $di['em']->refresh($order);
            }

            $options = self::options($di, $order, $now);
            if (!$options['available']) {
                throw new InformationException($options['reason']);
            }

            $normalizedPeriod = strtoupper(trim($period));
            $chosen = null;
            foreach ($options['options'] as $opt) {
                if ($opt['product_id'] === $productId && strtoupper(trim((string) $opt['period'])) === $normalizedPeriod) {
                    $chosen = $opt;

                    break;
                }
            }

            if ($chosen === null) {
                throw new InformationException('This change is not available for this service.');
            }

            $clientId = (int) $order->getClientId();
            $orderPeriod = (string) $order->getPeriod();
            $orderPrice = (float) $order->getPrice();
            $expiresAtObj = $order->getExpiresAt();
            $orderExpiresAt = $expiresAtObj instanceof \DateTimeInterface ? $expiresAtObj->format('Y-m-d H:i:s') : $now;
            $orderTitle = (string) $order->getTitle();
            $currency = (string) ($order->getCurrency() ?? '');

            $client = $di['em']->getRepository(Client::class)->find($clientId);
            if (!$client instanceof Client) {
                throw new InformationException('Client not found');
            }

            $productRepo = $di['em']->getRepository(Product::class);
            $fromProduct = $productRepo->find((int) $order->getProductId());
            $targetProduct = $productRepo->find($productId);
            $serviceSld = null;
            $serviceTld = null;
            if ($order->getServiceType() === 'hosting') {
                $existingService = $di['mod_service']('order')->getOrderService($order);
                if ($existingService instanceof ServiceHosting) {
                    $serviceSld = $existingService->getSld();
                    $serviceTld = $existingService->getTld();
                }
            }
            $resolvedOrderTitle = $targetProduct instanceof Product
                ? self::resolveTargetOrderTitle($di, $orderTitle, $fromProduct, $targetProduct, $order->getConfig() ?? [], $serviceSld, $serviceTld)
                : mb_substr((string) $chosen['title'], 0, 255);

            $db->insert(self::TABLE, [
                'order_id' => $orderId,
                'client_id' => $clientId,
                'kind' => $chosen['kind'],
                'from_product_id' => (int) $order->getProductId(),
                'from_title' => mb_substr($orderTitle, 0, 255),
                'from_period' => $orderPeriod,
                'from_price' => $orderPrice,
                'from_expires_at' => $orderExpiresAt,
                'to_product_id' => $productId,
                'to_title' => $resolvedOrderTitle,
                'to_period' => $chosen['period'],
                'to_price' => $chosen['unit_price'],
                'to_expires_at' => $chosen['new_expires_at'],
                'days_left' => $chosen['days_left'],
                'days_total' => $chosen['days_total'],
                'credit' => $chosen['credit'],
                'charge' => $chosen['charge'],
                'amount' => $chosen['amount'],
                'currency' => $currency,
                'status' => self::STATUS_PENDING,
                'created_at' => $now,
            ]);
            $upgradeId = (int) $db->lastInsertId();

            // Positive amount: prepare draft invoice, link upgrade record, then issue invoice
            if ($chosen['amount'] > 0) {
                $invoiceService = $di['mod_service']('invoice');
                $clientService = $di['mod_service']('client');

                $invoice = $invoiceService->prepareInvoice($client, [
                    'items' => [[
                        'type' => InvoiceItem::TYPE_ORDER,
                        'task' => InvoiceItem::TASK_UPGRADE,
                        'rel_id' => (string) $orderId,
                        'title' => sprintf('Upgrade: %s (%s) to %s (%s)', $orderTitle, $orderPeriod, $chosen['title'], $chosen['period']),
                        'price' => $chosen['amount'],
                        'quantity' => 1,
                        'taxed' => (bool) $clientService->isClientTaxable($client),
                    ]],
                ]);

                $invoiceId = (int) $invoice->getId();
                $db->update(self::TABLE, ['invoice_id' => $invoiceId], ['id' => $upgradeId]);

                try {
                    if (!$invoiceService->issueInvoice($invoice, ['id' => $invoiceId])) {
                        throw new InformationException('Invoice issuance was deferred because the order is awaiting recovery.');
                    }
                } catch (\Throwable $e) {
                    $db->update(
                        self::TABLE,
                        ['status' => self::STATUS_CANCELLED, 'error' => mb_substr($e->getMessage(), 0, 2000)],
                        ['id' => $upgradeId]
                    );
                    if (!$invoice->isIssued() && $invoice->getStatus() === Invoice::STATUS_UNPAID) {
                        try {
                            $invoiceService->rmInvoice($invoice, true);
                        } catch (\Throwable) {
                            // Keep cancellation state recorded even if draft cleanup fails.
                        }
                    }

                    throw $e;
                }

                $currentStatus = (string) $db->fetchOne('SELECT status FROM ' . self::TABLE . ' WHERE id = ?', [$upgradeId]);

                return [
                    'id' => $upgradeId,
                    'status' => $currentStatus !== '' ? $currentStatus : self::STATUS_PENDING,
                    'amount' => (float) $chosen['amount'],
                    'invoice_hash' => $currentStatus === self::STATUS_APPLIED ? null : (string) $invoice->getHash(),
                ];
            }

            // Amount <= 0 (Downgrade or zero-difference change): apply first; credit is granted inside apply() only on success
            if (!self::applyUnlocked($di, $upgradeId, $now)) {
                $error = (string) $db->fetchOne('SELECT error FROM ' . self::TABLE . ' WHERE id = ?', [$upgradeId]);

                throw new InformationException($error !== '' ? $error : 'Failed to apply the service plan change.');
            }

            $finalStatus = (string) $db->fetchOne('SELECT status FROM ' . self::TABLE . ' WHERE id = ?', [$upgradeId]);

            return [
                'id' => $upgradeId,
                'status' => $finalStatus,
                'amount' => (float) $chosen['amount'],
                'invoice_hash' => null,
            ];
        });
    }

    /**
     * Callback triggered when an upgrade invoice item is executed after payment.
     */
    public static function onPaidForInvoice(Container $di, int $invoiceId, int $orderId, ?string $now = null): bool
    {
        self::ensureTables($di);
        /** @var Connection $db */
        $db = $di['em']->getConnection();

        $upgradeId = $db->fetchOne(
            'SELECT id FROM ' . self::TABLE . ' WHERE invoice_id = ? AND order_id = ? ORDER BY id DESC LIMIT 1',
            [$invoiceId, $orderId]
        );

        if ($upgradeId === false) {
            return false;
        }

        return self::onPaid($di, (int) $upgradeId, $now);
    }

    /**
     * Callback triggered when the upgrade invoice is marked as paid.
     */
    public static function onPaid(Container $di, int $upgradeId, ?string $now = null): bool
    {
        self::ensureTables($di);
        /** @var Connection $db */
        $db = $di['em']->getConnection();

        $row = $db->fetchAssociative(
            'SELECT u.status, i.status AS invoice_status
             FROM ' . self::TABLE . ' u
             LEFT JOIN invoice i ON i.id = u.invoice_id
             WHERE u.id = ?',
            [$upgradeId]
        );

        if ($row === false) {
            return false;
        }

        if ($row['status'] === self::STATUS_APPLIED) {
            return true;
        }

        if (!in_array($row['status'], [self::STATUS_PENDING, self::STATUS_FAILED], true) || $row['invoice_status'] !== Invoice::STATUS_PAID) {
            return false;
        }

        return self::apply($di, $upgradeId, $now);
    }

    /**
     * Retries a failed upgrade from the admin panel after validating payment state.
     */
    public static function retry(Container $di, int $upgradeId, ?string $now = null): bool
    {
        self::ensureTables($di);
        /** @var Connection $db */
        $db = $di['em']->getConnection();

        $row = $db->fetchAssociative(
            'SELECT u.id, u.order_id, u.invoice_id, u.status, u.amount, i.status AS invoice_status
             FROM ' . self::TABLE . ' u
             LEFT JOIN invoice i ON i.id = u.invoice_id
             WHERE u.id = ?',
            [$upgradeId]
        );

        if ($row === false) {
            throw new InformationException('Upgrade record was not found.');
        }

        if ($row['status'] !== self::STATUS_FAILED) {
            throw new InformationException('Only failed upgrades can be retried.');
        }

        if (($row['invoice_id'] !== null || (float) $row['amount'] > 0) && $row['invoice_status'] !== Invoice::STATUS_PAID) {
            throw new InformationException('The upgrade invoice must be paid before retrying.');
        }

        if (!self::apply($di, $upgradeId, $now)) {
            $error = (string) $db->fetchOne('SELECT error FROM ' . self::TABLE . ' WHERE id = ?', [$upgradeId]);

            throw new InformationException($error !== '' ? $error : 'Failed to apply upgrade.');
        }

        if ($row['invoice_id'] !== null) {
            $db->executeStatement(
                'UPDATE invoice_item SET status = ?, attempts = 0 WHERE invoice_id = ? AND task = ? AND status = ?',
                [InvoiceItem::STATUS_EXECUTED, (int) $row['invoice_id'], InvoiceItem::TASK_UPGRADE, InvoiceItem::STATUS_FAILED]
            );
        }

        return true;
    }

    /**
     * Applies an upgrade or downgrade to the service and order under the order lifecycle lock.
     */
    public static function apply(Container $di, int $upgradeId, ?string $now = null): bool
    {
        self::ensureTables($di);
        /** @var Connection $db */
        $db = $di['em']->getConnection();
        if ($db->isTransactionActive()) {
            throw new InformationException('Applying a service upgrade requires a committed transaction before external actions.');
        }

        $orderId = $db->fetchOne('SELECT order_id FROM ' . self::TABLE . ' WHERE id = ?', [$upgradeId]);
        if ($orderId === false) {
            return false;
        }

        $orderService = $di['mod_service']('Order');

        return $orderService->withLifecycleLock((int) $orderId, fn (): bool => self::applyUnlocked($di, $upgradeId, $now));
    }

    /**
     * History of upgrades for an order.
     *
     * @return list<array<string, mixed>>
     */
    public static function history(Container $di, int $orderId): array
    {
        self::ensureTables($di);

        return $di['em']->getConnection()->fetchAllAssociative(
            'SELECT * FROM ' . self::TABLE . ' WHERE order_id = ? ORDER BY id DESC',
            [$orderId]
        );
    }

    private static function applyUnlocked(Container $di, int $upgradeId, ?string $now = null): bool
    {
        $now ??= date('Y-m-d H:i:s');
        /** @var Connection $db */
        $db = $di['em']->getConnection();

        $row = $db->fetchAssociative(
            'SELECT u.*, i.status AS invoice_status
             FROM ' . self::TABLE . ' u
             LEFT JOIN invoice i ON i.id = u.invoice_id
             WHERE u.id = ?',
            [$upgradeId]
        );

        if ($row === false) {
            return false;
        }

        if ($row['status'] === self::STATUS_APPLIED) {
            return true;
        }

        if (($row['invoice_id'] !== null || (float) $row['amount'] > 0) && $row['invoice_status'] !== Invoice::STATUS_PAID) {
            return false;
        }

        $claimed = $db->executeStatement(
            'UPDATE ' . self::TABLE . ' SET status = ?, claimed_at = ? WHERE id = ? AND status IN (?, ?)',
            [self::STATUS_APPLYING, $now, $upgradeId, self::STATUS_PENDING, self::STATUS_FAILED]
        );

        if ($claimed !== 1) {
            return false;
        }

        $orderId = (int) $row['order_id'];

        try {
            $order = $di['em']->getRepository(Order::class)->find($orderId);
            if (!$order instanceof Order) {
                throw new InformationException('The service order was not found.');
            }
            if ($di['em']->contains($order)) {
                $di['em']->refresh($order);
            }

            if ($order->getStatus() !== Order::STATUS_ACTIVE) {
                throw new InformationException('Only active services can be upgraded or downgraded.');
            }

            $targetProduct = $di['em']->getRepository(Product::class)->find((int) $row['to_product_id']);
            if (!$targetProduct instanceof Product) {
                throw new InformationException('The target product was not found.');
            }

            $targetConfig = $targetProduct->getConfig() ?? [];
            $serviceSld = null;
            $serviceTld = null;

            // 1. Move hosting account plan on the remote server first (before crediting balance or mutating local billing state)
            if ($order->getServiceType() === 'hosting') {
                $hpId = (int) ($targetConfig['hosting_plan_id'] ?? 0);
                if ($hpId <= 0) {
                    throw new InformationException('The target hosting product has no hosting plan configured.');
                }
                $hp = $di['em']->getRepository(ServiceHostingHp::class)->find($hpId);
                if (!$hp instanceof ServiceHostingHp) {
                    throw new InformationException('The target hosting plan was not found.');
                }
                $service = $di['mod_service']('order')->getOrderService($order);
                if (!$service instanceof ServiceHosting) {
                    throw new InformationException('The active hosting service record was not found.');
                }
                $serviceSld = $service->getSld();
                $serviceTld = $service->getTld();
                $di['mod_service']('servicehosting')->changeAccountPlan($order, $service, $hp);
            }

            $fromProduct = $di['em']->getRepository(Product::class)->find((int) $row['from_product_id']);
            $resolvedOrderTitle = self::resolveTargetOrderTitle(
                $di,
                (string) ($order->getTitle() ?? ''),
                $fromProduct,
                $targetProduct,
                $order->getConfig() ?? [],
                $serviceSld,
                $serviceTld
            );

            // 2. Void or remove any superseded single-order unpaid renewal invoice
            $upgradeInvoiceId = $row['invoice_id'] !== null ? (int) $row['invoice_id'] : null;
            $unpaidInvoiceId = $order->getUnpaidInvoiceId();
            if ($unpaidInvoiceId !== null && $unpaidInvoiceId !== $upgradeInvoiceId) {
                self::voidSupersededRenewalInvoice($di, $unpaidInvoiceId, $orderId, $upgradeId);
            }

            // 3. Persist order updates, grant any downgrade credit idempotently, and mark upgrade applied in one transaction
            $di['em']->wrapInTransaction(function () use ($di, $db, $order, $row, $targetConfig, $resolvedOrderTitle, $upgradeId, $upgradeInvoiceId, $orderId, $now): void {
                if ($order->getUnpaidInvoiceId() !== null && $order->getUnpaidInvoiceId() !== $upgradeInvoiceId) {
                    $order->setUnpaidInvoiceId(null);
                }

                $orderConfig = $order->getConfig() ?? [];
                if ($order->getServiceType() === 'hosting' && isset($targetConfig['hosting_plan_id'])) {
                    $orderConfig['hosting_plan_id'] = $targetConfig['hosting_plan_id'];
                    if (isset($targetConfig['server_id'])) {
                        $orderConfig['server_id'] = $targetConfig['server_id'];
                    }
                }

                $newUnitPrice = (float) $row['to_price'];
                $quantity = max(1, (int) ($order->getQuantity() ?? 1));
                $order->setProductId((int) $row['to_product_id']);
                $order->setTitle($resolvedOrderTitle);
                $order->setPrice($newUnitPrice);
                $order->setPeriod((string) $row['to_period']);
                if (!empty($row['to_expires_at'])) {
                    $order->setExpiresAt(new \DateTimeImmutable((string) $row['to_expires_at']));
                }
                if ($order->getDiscount() !== null && (float) $order->getDiscount() > 0) {
                    $cappedDiscount = min((float) $order->getDiscount(), round($newUnitPrice * $quantity, 2));
                    $order->setDiscount($cappedDiscount);
                }
                $order->setConfig($orderConfig);
                $order->setUpdatedAt(new \DateTimeImmutable($now));

                $di['em']->persist($order);

                $amount = (float) $row['amount'];
                if ($amount < 0) {
                    $clientId = (int) $row['client_id'];
                    $alreadyCredited = $db->fetchOne(
                        'SELECT 1 FROM client_balance WHERE client_id = ? AND type = ? AND rel_id = ? LIMIT 1',
                        [$clientId, 'upgrade_credit', (string) $upgradeId]
                    );
                    if ($alreadyCredited === false) {
                        $client = $di['em']->getRepository(Client::class)->find($clientId);
                        if (!$client instanceof Client) {
                            throw new InformationException('Client not found');
                        }
                        $di['mod_service']('client')->addFunds(
                            $client,
                            abs($amount),
                            sprintf('Downgrade credit for order #%d', $orderId),
                            ['type' => 'upgrade_credit', 'rel_id' => (string) $upgradeId]
                        );
                    }
                }

                $di['em']->flush();

                $db->update(
                    self::TABLE,
                    ['to_title' => $resolvedOrderTitle, 'status' => self::STATUS_APPLIED, 'applied_at' => $now, 'error' => null],
                    ['id' => $upgradeId]
                );
            });

            $di['logger']->info(sprintf('Order #%d upgraded to product #%d (%s)', $orderId, (int) $row['to_product_id'], (string) $row['to_period']));

            return true;
        } catch (\Throwable $e) {
            $db->update(
                self::TABLE,
                ['status' => self::STATUS_FAILED, 'error' => mb_substr($e->getMessage(), 0, 2000)],
                ['id' => $upgradeId]
            );

            $di['logger']->error(sprintf('Failed to apply upgrade #%d for order #%d: %s', $upgradeId, $orderId, $e->getMessage()));

            return false;
        }
    }

    private static function voidSupersededRenewalInvoice(Container $di, int $unpaidInvoiceId, int $orderId, int $upgradeId): void
    {
        /** @var Connection $db */
        $db = $di['em']->getConnection();
        $unpaidInvoice = $di['em']->getRepository(Invoice::class)->find($unpaidInvoiceId);
        if (!$unpaidInvoice instanceof Invoice || $unpaidInvoice->getStatus() !== Invoice::STATUS_UNPAID) {
            return;
        }

        // Do not void a merged invoice that also bills other orders.
        $otherOrderLine = $db->fetchOne(
            'SELECT 1 FROM invoice_item WHERE invoice_id = ? AND type = ? AND (order_id IS NULL OR order_id <> ?) LIMIT 1',
            [$unpaidInvoiceId, InvoiceItem::TYPE_ORDER, $orderId]
        );
        if ($otherOrderLine !== false) {
            return;
        }

        $invoiceService = $di['mod_service']('invoice');
        if ($invoiceService->isInvoiceCancellable($unpaidInvoice)) {
            $invoiceService->cancelInvoice($unpaidInvoice, [
                'reason' => sprintf('Superseded by service upgrade #%d.', $upgradeId),
            ]);
        } elseif (!$unpaidInvoice->isIssued()
            && $unpaidInvoice->getCreditNoteForInvoiceId() === null
            && $unpaidInvoice->getDebitNoteForInvoiceId() === null
            && $unpaidInvoice->getReplacesInvoiceId() === null
            && $unpaidInvoice->getReplacedByInvoiceId() === null
        ) {
            $invoiceService->rmInvoice($unpaidInvoice, true);
        }
    }

    private static function hasPendingCancellation(Container $di, Order $order): bool
    {
        $orderId = (int) $order->getId();
        /** @var Connection $db */
        $db = $di['em']->getConnection();
        if (DeletionRecovery::isHeld($db, $orderId, true)) {
            return true;
        }

        $cancelRequestService = $di['mod_service']('Order', 'CancelRequest');
        if ($cancelRequestService->pending($order) !== null) {
            return true;
        }

        $orderService = $di['mod_service']('Order');
        $meta = $orderService->getOrderMetaRepository()->getPairsForOrder($orderId);

        return ($meta[Service::META_CANCEL_AT_PERIOD_END] ?? null) === '1'
            || in_array($meta[Service::META_SCHEDULED_CANCEL_CLAIM] ?? null, ['1', '2'], true);
    }

    private static function resolveCurrencyRate(Container $di, string $currency): ?float
    {
        if ($currency === '') {
            return 1.0;
        }

        $currencyService = $di['mod_service']('currency');
        $rate = $currencyService->getCurrencyRepository()->getRateByCode($currency);
        if ($rate === null || $rate <= 0.0) {
            return null;
        }

        return $rate;
    }

    /**
     * Resolves the upgraded order title using the product's standard order title format
     * (preserving the domain name or custom prefix/suffix from the original service title).
     *
     * @param array<string, mixed> $orderConfig
     */
    private static function resolveTargetOrderTitle(
        Container $di,
        string $currentOrderTitle,
        ?Product $fromProduct,
        Product $targetProduct,
        array $orderConfig,
        ?string $sld = null,
        ?string $tld = null,
    ): string {
        $targetTitle = (string) ($targetProduct->getTitle() ?? '');
        $titleConfig = $orderConfig;
        if ($targetProduct->getType() === 'hosting' && !isset($titleConfig['domain']['action']) && $sld !== null && $sld !== '' && $tld !== null && $tld !== '') {
            $titleConfig['domain'] = [
                'action' => 'owndomain',
                'owndomain_sld' => $sld,
                'owndomain_tld' => str_starts_with($tld, '.') ? $tld : '.' . $tld,
            ];
        }

        $productService = $di['mod_service']('product');
        $generatedFromTitle = null;
        $generatedTargetTitle = null;

        try {
            if ($fromProduct instanceof Product) {
                $generatedFromTitle = $productService->getCartProductTitle($fromProduct, $titleConfig);
            }
            $generatedTargetTitle = $productService->getCartProductTitle($targetProduct, $titleConfig);
        } catch (\Throwable) {
            // Keep fallback title resolution if product module service is unavailable
        }

        if ($fromProduct instanceof Product) {
            $fromTitle = (string) ($fromProduct->getTitle() ?? '');
            if ($generatedFromTitle !== null && $generatedFromTitle !== '' && $currentOrderTitle === $generatedFromTitle && $generatedTargetTitle !== null && $generatedTargetTitle !== '') {
                return mb_substr($generatedTargetTitle, 0, 255);
            }
            if ($fromTitle !== '' && $currentOrderTitle !== '' && $currentOrderTitle !== $fromTitle) {
                $pos = strpos($currentOrderTitle, $fromTitle);
                if ($pos !== false) {
                    $replaced = substr_replace($currentOrderTitle, $targetTitle, $pos, strlen($fromTitle));

                    return mb_substr($replaced, 0, 255);
                }
            }
        }

        if ($generatedTargetTitle !== null && $generatedTargetTitle !== '' && $generatedTargetTitle !== $targetTitle) {
            return mb_substr($generatedTargetTitle, 0, 255);
        }

        return mb_substr($targetTitle, 0, 255);
    }
}
