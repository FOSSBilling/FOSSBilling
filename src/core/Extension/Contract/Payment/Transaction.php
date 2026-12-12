<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace FOSSBilling\Core\Extension\Contract\Payment;

class Transaction
{
    final public const string STATUS_UNKNOWN = 'unknown';
    final public const string STATUS_PENDING = 'pending';
    final public const string STATUS_COMPLETE = 'complete';
    final public const string STATUS_SUCCEEDED = 'succeeded';
    final public const string STATUS_FAILED = 'failed';

    final public const string TXTYPE_PAYMENT = 'payment';
    final public const string TXTYPE_REFUND = 'refund';
    final public const string TXTYPE_SUBSCR_CREATE = 'subscription_create';
    final public const string TXTYPE_SUBSCR_CANCEL = 'subscription_cancel';
    final public const string TXTYPE_UNKNOWN = 'unknown';

    private $id;
    private string $type = self::TXTYPE_UNKNOWN;
    private string $status = self::STATUS_UNKNOWN;
    private $currency;
    private $amount;
    private $subscription_id;

    /**
     * Set the transaction ID.
     *
     * @param mixed $param the transaction ID
     *
     * @return $this the current object, for method chaining
     */
    public function setId(mixed $param)
    {
        $this->id = $param;

        return $this;
    }

    /**
     * Get the transaction ID.
     *
     * @return mixed the transaction ID
     */
    public function getId()
    {
        return $this->id;
    }

    /**
     * Set the transaction status.
     *
     * @param string $param the transaction status
     *
     * @return $this the current object, for method chaining
     */
    public function setStatus($param)
    {
        $this->status = $param;

        return $this;
    }

    /**
     * Get the transaction status.
     *
     * @return string the transaction status
     */
    public function getStatus(): string
    {
        return $this->status;
    }

    /**
     * Set the transaction type.
     *
     * @param string $param the transaction type
     *
     * @return $this the current object, for method chaining
     */
    public function setType($param)
    {
        $this->type = $param;

        return $this;
    }

    /**
     * Get the transaction type.
     *
     * @return string the transaction type
     */
    public function getType(): string
    {
        return $this->type;
    }

    /**
     * Set the transaction currency.
     *
     * @param string $param the transaction currency
     *
     * @return $this the current object, for method chaining
     */
    public function setCurrency($param)
    {
        $this->currency = $param;

        return $this;
    }

    /**
     * Get the transaction currency.
     *
     * @return string the transaction currency
     */
    public function getCurrency()
    {
        return $this->currency;
    }

    /**
     * Set the transaction amount.
     *
     * @param float $param the transaction amount
     *
     * @return $this the current object, for method chaining
     */
    public function setAmount($param)
    {
        $this->amount = $param;

        return $this;
    }

    /**
     * Get the transaction amount.
     *
     * @return float the transaction amount
     */
    public function getAmount()
    {
        return $this->amount;
    }

    /**
     * Set the ID of the subscription associated with the transaction.
     *
     * @param string $param the subscription ID
     *
     * @return $this the current object, for method chaining
     */
    public function setSubscriptionId($param)
    {
        $this->subscription_id = $param;

        return $this;
    }

    /**
     * Get the ID of the subscription associated with the transaction.
     *
     * @return string the subscription ID
     */
    public function getSubscriptionId()
    {
        return $this->subscription_id;
    }
}
