<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

/**
 * Orders management.
 */

namespace Box\Mod\Order\Api;

use Box\Mod\Client\Entity\Client as ClientEntity;
use Box\Mod\Order\Entity\Order;
use Box\Mod\Order\Repository\OrderRepository;
use FOSSBilling\Core\Api\DateTimeFormat;
use FOSSBilling\Core\Exception\InformationException;
use FOSSBilling\Core\Pagination\Options;
use FOSSBilling\Core\Validation\Api\RequiredParams;
use Symfony\Component\HttpFoundation\Response;

class Admin extends \FOSSBilling\Core\Api\AbstractApi
{
    protected function getOrderRepository(): OrderRepository
    {
        // Fetch through the current manager on every call: a deletion in
        // this request can replace the manager, and a cached repository
        // would keep loading targets through the closed one. Doctrine
        // caches repositories within each manager.
        return $this->getDi()['em']->getRepository(Order::class);
    }

    /**
     * Get order details.
     *
     * @return array
     */
    public function get($data)
    {
        $this->checkPermissions('order', 'view');

        $deep = isset($data['deep']) ? (bool) $data['deep'] : true;
        $order = $this->_getOrder($data);

        return $this->getService()->toApiArray($order, $deep, $this->getIdentity());
    }

    /**
     * Return paginated list of orders.
     *
     * @optional string $date_from - show only order places after this date
     * @optional string $date_to - show only order places till this date
     * @optional string $sort - sort by one of: id, status, title, created_at, updated_at
     * @optional string $direction - sort direction: ASC or DESC
     *
     * @return array
     */
    public function get_list($data)
    {
        $this->checkPermissions('order', 'view');

        $orderConfig = $this->getDi()['mod']('order')->getConfig();
        $data['hide_addons'] = (isset($orderConfig['show_addons']) && $orderConfig['show_addons']) ? 0 : 1;

        return $this->getService()->getPaginatedList($data, $this->getIdentity());
    }

    /**
     * Place new order for client. Admin is able to order disabled products.
     *
     * @optional array $config - Depending on product type, you may need to pass product configuration options
     * @optional int $quantity - Quantity of products to order. Default 1
     * @optional float $price - Overridden unit price in default currency. Default is product price for selected period.
     * @optional string $group_id - Order group id. Assign order to be as an addon for other order
     * @optional string $currency - Order currency. If not passed, default is used
     * @optional string $title - Order title. If not passed, product title is used
     * @optional bool $activate - activate immediately
     * @optional string $invoice_option - Options: "no-invoice", "issue-invoice"; Default: no-invoice
     * @optional bool $mark_invoice_paid - Mark the generated invoice as paid after the order is created
     * @optional int $gateway_id - Payment gateway to associate with the invoice when mark_invoice_paid is used
     * @optional string $transactionId - Custom transaction ID to use when the selected gateway is Custom
     * @optional string $created_at - date when order was created. Default: now
     * @optional string $updated_at - date when order was updated. Default: now
     * @optional string $promo_code - promo code to apply to the order (takes precedence over promo_id)
     * @optional int $promo_id - promo ID to apply to the order
     *
     * @return int
     */
    #[RequiredParams([
        'client_id' => 'Client ID was not passed',
        'product_id' => 'Product ID was not passed',
    ])]
    public function create($data)
    {
        $this->checkPermissions('order', 'manage');

        if ((isset($data['promo_code']) && trim((string) $data['promo_code']) !== '') || !empty($data['promo_id'])) {
            $this->checkPermissions('product', 'manage_promos');
        }

        $markInvoicePaid = \FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($data['mark_invoice_paid'] ?? false);
        $data['mark_invoice_paid'] = $markInvoicePaid;

        if ($markInvoicePaid) {
            $this->checkPermissions('invoice');

            if (($data['invoice_option'] ?? 'no-invoice') !== 'issue-invoice') {
                throw new InformationException('Marking an invoice as paid requires the order to issue an invoice.');
            }

            $this->getDi()['mod_service']('Invoice')->validateAdminMarkAsPaidRequest($data);
        }

        $client = $this->di['em']->getRepository(ClientEntity::class)->find($data['client_id'])
            ?? throw new InformationException('Client not found');
        $product = $this->di['mod_service']('product')->findProductById((int) $data['product_id']);

        return $this->getService()->createOrder($client, $product, $data);
    }

    /**
     * Update order settings.
     *
     * @optional string $period - Order billing period, ie: 1Y
     * @optional string $expires_at - Order expiration date, ie: 2022-12-29
     * @optional string $activated_at - Order activation date, ie: 2022-12-29
     * @optional string $title - new order title
     * @optional string $price - new order price, new invoice will be issued with this amount
     * @optional string $status - manual orders status change. Does not perform action on service
     * @optional string $reason - order status change reason
     * @optional string $notes - order notes
     * @optional array  $meta - list of meta properties
     * @optional int $suspension_grace_days - per-order grace period override; empty inherits the product setting
     * @optional bool $merge_renewals - per-order renewal merge override: 1 to always merge, 0 to never merge, absent inherits the client preference then the global setting
     *
     * @return bool
     */
    public function update($data)
    {
        $this->checkPermissions('order', 'manage');

        $order = $this->_getOrder($data);

        return $this->getService()->updateOrder($order, $data);
    }

    /**
     * Activate order depending on current status.
     *
     * @optional bool $force - Skip order status checking. Force activate even active order
     * @optional string $addon_activation_attempt - Attempt staff verified did not activate the add-on
     * @optional string $provisioning_retry_token - Requeue a reviewed hosting setup after staff verify its outcome
     *
     * @return bool
     */
    public function activate($data)
    {
        $this->checkPermissions('order', 'manage');

        $order = $this->_getOrder($data);

        return $this->getService()->activateOrder($order, $data);
    }

    /** Confirm that the provider already activated an add-on whose outcome was uncertain. */
    public function confirm_addon_activation($data): bool
    {
        $this->checkPermissions('order', 'manage');

        return $this->getService()->confirmAddonActivation($this->_getOrder($data), $data['addon_activation_attempt'] ?? null);
    }

    /**
     * Activate order depending on current status.
     *
     * @return bool
     */
    public function renew($data)
    {
        $this->checkPermissions('order', 'manage');

        $order = $this->_getOrder($data);

        if ($order->getStatus() == Order::STATUS_PENDING_SETUP || $order->getStatus() == Order::STATUS_FAILED_SETUP) {
            return $this->activate($data);
        }

        return $this->getService()->renewOrder($order, $data);
    }

    /**
     * Suspend order.
     *
     * @optional string $reason - Suspension reason message
     * @optional bool $skip_event - Skip dispatching lifecycle events
     *
     * @return bool
     */
    public function suspend($data)
    {
        $this->checkPermissions('order', 'manage');

        $order = $this->_getOrder($data);
        $skip_event = \FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($data['skip_event'] ?? false);

        $reason = $data['reason'] ?? null;

        return $this->getService()->suspendFromOrder($order, $reason, $skip_event);
    }

    /**
     * Unsuspend suspended order.
     *
     * @return bool
     */
    public function unsuspend($data)
    {
        $this->checkPermissions('order', 'manage');

        $order = $this->_getOrder($data);
        if ($order->getStatus() != Order::STATUS_SUSPENDED) {
            throw new InformationException('Only suspended orders can be unsuspended');
        }

        return $this->getService()->unsuspendFromOrder($order);
    }

    /**
     * Cancel order.
     *
     * @optional bool $skip_event - Skip dispatching lifecycle events
     * @optional bool $cancel_at_period_end - Keep the order active until its gateway subscription ends
     *
     * @return bool
     */
    public function cancel($data)
    {
        $this->checkPermissions('order', 'manage');

        $order = $this->_getOrder($data);
        $skip_event = \FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($data['skip_event'] ?? false);
        $cancelAtPeriodEnd = \FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($data['cancel_at_period_end'] ?? false);

        $reason = $data['reason'] ?? null;

        if ($cancelAtPeriodEnd) {
            return $this->getService()->scheduleCancellationFromOrder($order, $reason);
        }

        return $this->getService()->cancelFromOrder($order, $reason, $skip_event);
    }

    /** Resolve an interrupted scheduled cancellation after checking the service provider. */
    #[RequiredParams(['id' => 'Order ID is missing', 'decision' => 'Review decision is missing'])]
    public function review_scheduled_cancellation($data): bool
    {
        $this->checkPermissions('order', 'manage');

        return $this->getService()->reviewScheduledCancellation($this->_getOrder($data), (string) $data['decision']);
    }

    /**
     * Check whether an order's active gateway subscription supports cancellation at period end.
     */
    public function can_cancel_at_period_end($data): bool
    {
        $this->checkPermissions('order', 'view');

        $order = $this->_getOrder($data);
        $subscriptionService = $this->getDi()['mod_service']('Invoice', 'Subscription');

        return $subscriptionService->canCancelAtPeriodEndForOrder($order);
    }

    /**
     * Uncancel canceled order.
     *
     * @optional string $provisioning_retry_token - Approve the reviewed hosting setup from a previous uncancel attempt
     *
     * @return bool
     */
    public function uncancel($data)
    {
        $this->checkPermissions('order', 'manage');

        $order = $this->_getOrder($data);
        if ($order->getStatus() != Order::STATUS_CANCELED) {
            throw new InformationException('Only canceled orders can be uncanceled');
        }

        return $this->getService()->uncancelFromOrder($order, $data['provisioning_retry_token'] ?? null);
    }

    /**
     * Delete order.
     *
     * @optional bool $delete_addons - Remove addons also. Default false.
     * @optional bool $force_delete - remove the local service even if remote cancellation fails. Default false.
     *
     * @return bool
     */
    public function delete($data)
    {
        $this->checkPermissions('order', 'manage');

        $order = $this->_getOrder($data);
        $delete_addons = \FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($data['delete_addons'] ?? false);
        $forceDelete = \FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($data['force_delete'] ?? false);

        $addons = $delete_addons ? $this->getService()->getOrderAddonsList($order) : [];

        // Preflight the billing grants for the whole set before deleting
        // anything, so a combined deletion cannot remove add-ons and only
        // then be refused on the parent. Targets sharing an invoice are
        // evaluated together: co-targets must not hide each other's
        // supplier products from the dependency check.
        $targets = array_merge($addons, [$order]);
        $targetIdsByInvoice = [];
        foreach ($targets as $target) {
            if ($target->getUnpaidInvoiceId() !== null) {
                $targetIdsByInvoice[$target->getUnpaidInvoiceId()][] = (int) $target->getId();
            }
        }
        foreach ($targets as $deletionTarget) {
            $linkedInvoiceId = $deletionTarget->getUnpaidInvoiceId();
            $linkedInvoice = $linkedInvoiceId !== null ? $this->di['em']->getRepository(\Box\Mod\Invoice\Entity\Invoice::class)->find($linkedInvoiceId) : null;
            if ($linkedInvoiceId !== null && $linkedInvoice instanceof \Box\Mod\Invoice\Entity\Invoice && $linkedInvoice->getStatus() === \Box\Mod\Invoice\Entity\Invoice::STATUS_UNPAID && $this->di['mod_service']('Invoice')->invoiceHasSiblingDiscount((int) $linkedInvoiceId, (int) $deletionTarget->getId(), $targetIdsByInvoice[$linkedInvoiceId] ?? [])) {
                $this->checkPermissions('invoice', 'manage_invoices');
                $this->checkPermissions('product', 'manage_promos');

                break;
            }
        }

        if ($addons !== []) {
            return $this->getService()->deleteFromOrderSet(array_merge($addons, [$order]), $forceDelete, true);
        }

        return $this->getService()->deleteFromOrder($order, $forceDelete, true);
    }

    /**
     * Suspend all expired orders.
     *
     * @return bool
     */
    public function batch_suspend_expired($data)
    {
        $this->checkPermissions('order', 'manage');

        return $this->getService()->batchSuspendExpired();
    }

    /**
     * Send final warnings for orders due to be suspended within 24 hours.
     *
     * @return bool
     */
    public function batch_send_suspension_warnings($data)
    {
        $this->checkPermissions('order', 'manage');

        return $this->getService()->batchSendSuspensionWarnings();
    }

    /**
     * Cancel all suspended orders.
     * Configure how many days suspended order should be kept before canceling.
     *
     * @return bool
     */
    public function batch_cancel_suspended($data)
    {
        $this->checkPermissions('order', 'manage');

        return $this->getService()->batchCancelSuspended();
    }

    /**
     * Remove pending-setup orders whose linked invoice has been unpaid past its due date for too long.
     * Configure how many days an unpaid order should be kept before it is removed.
     *
     * @return bool
     */
    public function batch_cancel_unpaid($data)
    {
        $this->checkPermissions('order', 'manage');

        return $this->getService()->batchCancelUnpaid();
    }

    /**
     * Accept waiting cancellation requests when automatic processing is on.
     *
     * @return bool
     */
    public function batch_process_cancel_requests($data)
    {
        $this->checkPermissions('order', 'manage');

        return $this->di['mod_service']('Order', 'CancelRequest')->runAutoProcess();
    }

    /**
     * The waiting cancellation requests, oldest first.
     *
     * @return array
     */
    public function cancel_request_list($data)
    {
        $this->checkPermissions('order', 'view');

        return $this->di['mod_service']('Order', 'CancelRequest')->pendingList();
    }

    /**
     * The waiting cancellation request of an order, or null.
     *
     * @return array|null
     */
    public function cancel_request_get($data)
    {
        $this->checkPermissions('order', 'view');

        $request = $this->di['mod_service']('Order', 'CancelRequest')->pending($this->_getOrder($data));

        return $request === null ? null : $this->di['mod_service']('Order', 'CancelRequest')->toApiArray($request);
    }

    /**
     * Accepts a cancellation request: the service is cancelled now or at the
     * end of its period.
     */
    #[RequiredParams(['id' => 'Request ID was not passed'])]
    public function cancel_request_accept($data): bool
    {
        $this->checkPermissions('order', 'manage');
        $this->di['mod_service']('Order', 'CancelRequest')->accept($this->cancelRequestId($data['id'] ?? null));

        return true;
    }

    /**
     * Stops a cancellation request; the service is not cancelled.
     */
    #[RequiredParams(['id' => 'Request ID was not passed'])]
    public function cancel_request_stop($data): bool
    {
        $this->checkPermissions('order', 'manage');
        $this->di['mod_service']('Order', 'CancelRequest')->stop($this->cancelRequestId($data['id'] ?? null));

        return true;
    }

    private function cancelRequestId(mixed $id): int
    {
        if ((!is_int($id) && !is_string($id)) || filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            throw new InformationException('A positive cancellation request ID is required.');
        }

        return (int) $id;
    }

    /**
     * Update order config.
     *
     * @return bool
     */
    #[RequiredParams(['config' => 'Order config not passed'])]
    public function update_config($data)
    {
        $this->checkPermissions('order', 'manage');

        $order = $this->_getOrder($data);

        $config = $data['config'] ?? null;
        if (!is_array($config)) {
            throw new \FOSSBilling\Core\Exception\BaseException('Order config not passed');
        }

        return $this->getService()->updateOrderConfig($order, $config);
    }

    /**
     * Get order service data.
     *
     * @return array
     */
    public function service($data)
    {
        $this->checkPermissions('order', 'view');

        $order = $this->_getOrder($data);

        return $this->getService()->getOrderServiceData($order, $this->getIdentity());
    }

    /**
     * Get paginated order statuses history list.
     *
     * @optional string $sort - sort by one of: id, status, created_at
     * @optional string $direction - sort direction: ASC or DESC
     *
     * @return array
     */
    public function status_history_get_list($data)
    {
        $this->checkPermissions('order', 'view');

        $order = $this->_getOrder($data);

        $data['client_order_id'] = $order->getId();

        [$sql, $bindings] = $this->getService()->getOrderStatusSearchQuery($data);

        $pager = $this->getDi()['pager']->getPaginatedResultSet($sql, $bindings, Options::fromArray($data));
        $pager['list'] = array_map(
            static fn (array $row): array => DateTimeFormat::formatFields($row, 'created_at', 'updated_at'),
            $pager['list'],
        );

        return $pager;
    }

    /**
     * Add order status history change.
     *
     * @return array
     */
    #[RequiredParams(['status' => 'Order status was not passed'])]
    public function status_history_add($data)
    {
        $this->checkPermissions('order', 'manage');

        $order = $this->_getOrder($data);

        $notes = $data['notes'] ?? null;

        return $this->getService()->orderStatusAdd($order, $data['status'], $notes);
    }

    /**
     * Remove order status history item.
     *
     * @return bool
     */
    #[RequiredParams(['id' => 'Order history line ID was not passed'])]
    public function status_history_delete($data)
    {
        $this->checkPermissions('order', 'manage');

        return $this->getService()->orderStatusRm($data['id']);
    }

    /**
     * Return order statuses codes with counter.
     *
     * @return array
     */
    public function get_statuses()
    {
        $this->checkPermissions('order', 'view');

        return $this->getService()->counter();
    }

    /**
     * Return available invoice options.
     */
    public function get_invoice_options($data): array
    {
        $this->checkPermissions('order', 'view');

        return [
            'issue-invoice' => __trans('Automatically Issue Renewal Invoices'),
            'no-invoice' => __trans('Issue Invoices Manually'),
        ];
    }

    /**
     * Return order statuses codes with titles.
     */
    public function get_status_pairs($data): array
    {
        $this->checkPermissions('order', 'view');

        return [
            Order::STATUS_PENDING_SETUP => 'Pending Setup',
            Order::STATUS_FAILED_SETUP => 'Setup Failed',
            Order::STATUS_ACTIVE => 'Active',
            Order::STATUS_SUSPENDED => 'Suspended',
            Order::STATUS_CANCELED => 'Canceled',
        ];
    }

    /**
     * Return order addons list.
     */
    public function addons($data): array
    {
        $this->checkPermissions('order', 'view');

        $model = $this->_getOrder($data);
        $list = $this->getService()->getOrderAddonsList($model);
        $result = [];
        foreach ($list as $order) {
            $result[] = $this->getService()->toApiArray($order);
        }

        return $result;
    }

    protected function _getOrder($data)
    {
        $required = [
            'id' => 'Order ID was not passed',
        ];
        $this->getDi()['validator']->checkRequiredParamsForArray($required, $data);

        $order = $this->getOrderRepository()->find((int) $data['id']);
        if (!$order instanceof Order) {
            throw new InformationException('Order Not Found');
        }

        return $order;
    }

    /**
     * Deletes orders with given IDs.
     *
     * @optional bool $delete_addons - Remove addons also. Default false.
     */
    #[RequiredParams(['ids' => 'Order IDs were not passed'])]
    public function batch_delete($data): bool
    {
        $this->checkPermissions('order', 'manage');

        $delete_addons = \FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($data['delete_addons'] ?? false);

        foreach ($data['ids'] as $id) {
            $this->delete(['id' => $id, 'delete_addons' => $delete_addons]);
        }

        return true;
    }

    public function export_csv($data): Response
    {
        $this->checkPermissions('order', 'view');
        $this->checkPermissions('order', 'export');

        $data['headers'] ??= [];

        return $this->getService()->exportCSV($data['headers']);
    }
}
