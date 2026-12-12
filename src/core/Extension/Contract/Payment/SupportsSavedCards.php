<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace FOSSBilling\Core\Extension\Contract\Payment;

use Box\Mod\Invoice\Entity\Invoice;

/**
 * A gateway that keeps a reusable payment method on file and can charge it
 * without the client being present (saved cards, PayPal billing agreements,
 * vaulted PayPal accounts). Core's SavedCards service drives the whole flow —
 * scheduling, locking, receipt recovery — through this surface instead of
 * naming adapter classes.
 *
 * Transitional: implementations are still allowed to reach the container
 * (database, invoice pricing) the way the legacy adapters did. The narrow
 * direction is provider-only methods taking plain data; `chargeSavedCard()`
 * still taking the Box invoice is the known leftover, not the pattern to
 * copy. See `Gateway`, which is already container-free.
 */
interface SupportsSavedCards
{
    public function gatewayId(): int;

    public function testMode(): bool;

    /**
     * The client's method for automatic charges, if they kept one: {payment_method, card, auto_pay_at}.
     *
     * @return array{payment_method: string, card: string, auto_pay_at: string}|null
     */
    public function savedCard(int $clientId): ?array;

    /**
     * Charge the client's saved method for an invoice, off session.
     *
     * @param string $attempt names the try, so each one is its own idempotent charge
     *
     * @return string the provider's payment reference
     */
    public function chargeSavedCard(Invoice $invoice, string $attempt): string;
}
