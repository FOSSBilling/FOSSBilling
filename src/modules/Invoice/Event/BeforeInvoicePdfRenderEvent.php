<?php

declare(strict_types=1);

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 */

namespace Box\Mod\Invoice\Event;

use FOSSBilling\Core\Events\Event;

/** Allows a listener to supply PDF bytes for an invoice download or email attachment. */
final class BeforeInvoicePdfRenderEvent extends Event
{
    private ?string $content = null;

    public function __construct(public readonly int $invoiceId)
    {
    }

    public function setContent(string $content): void
    {
        if ($content === '') {
            throw new \InvalidArgumentException('Invoice PDF content cannot be empty.');
        }

        $this->content = $content;
        $this->stopPropagation();
    }

    public function getContent(): ?string
    {
        return $this->content;
    }
}
