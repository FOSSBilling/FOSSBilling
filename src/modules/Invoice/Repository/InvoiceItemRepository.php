<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Invoice\Repository;

use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Invoice\Entity\InvoiceItem;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;

class InvoiceItemRepository extends EntityRepository
{
    /** Strip leading zeros and compare the remaining bytes as text. */
    public static function normalizedLegacyOrderReference(Connection $connection, string $reference): string
    {
        $platform = $connection->getDatabasePlatform();

        return match (true) {
            $platform instanceof AbstractMySQLPlatform => "TRIM(LEADING CAST('0' AS BINARY) FROM CAST($reference AS BINARY))",
            $platform instanceof PostgreSQLPlatform => "LTRIM($reference, '0') COLLATE \"C\"",
            default => "LTRIM($reference, '0') COLLATE BINARY",
        };
    }

    public static function orderIdAsReference(Connection $connection, string $orderId): string
    {
        return $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform ? "CAST($orderId AS BINARY)" : "CAST($orderId AS TEXT)";
    }

    /** Match historical payment evidence with optional trailing ASCII spaces. */
    public static function normalizedLegacyPaidOrderReference(Connection $connection, string $reference): string
    {
        return self::normalizedLegacyOrderReference($connection, "RTRIM($reference)");
    }

    /**
     * @return InvoiceItem[]
     */
    public function findByInvoiceId(int $invoiceId): array
    {
        return $this->findBy(['invoice' => $this->getEntityManager()->getReference(Invoice::class, $invoiceId)]);
    }

    /**
     * The amounts on the lines of the given invoices, for callers that total
     * many invoices at once.
     *
     * @param list<int> $invoiceIds
     *
     * @return array<int, list<array{price: string|null, quantity: int|null, taxed: bool|null}>> lines keyed by invoice id
     */
    public function getLineAmountsByInvoiceIds(array $invoiceIds): array
    {
        if ($invoiceIds === []) {
            return [];
        }

        $rows = $this->createQueryBuilder('ii')
            ->select('IDENTITY(ii.invoice) AS invoice_id, ii.price AS price, ii.quantity AS quantity, ii.taxed AS taxed')
            ->where('IDENTITY(ii.invoice) IN (:invoice_ids)')
            ->setParameter('invoice_ids', $invoiceIds)
            ->orderBy('ii.id', \SortDirection::Ascending)
            ->getQuery()
            ->getArrayResult();

        $lines = [];
        foreach ($rows as $row) {
            $lines[(int) $row['invoice_id']][] = ['price' => $row['price'], 'quantity' => $row['quantity'], 'taxed' => $row['taxed']];
        }

        return $lines;
    }

    /** Refresh managed items from a current read while holding the invoice lock. */
    public function refreshForSettlement(int $invoiceId): void
    {
        $this->createQueryBuilder('i')->where('IDENTITY(i.invoice) = :invoiceId')
            ->setParameter('invoiceId', $invoiceId)
            ->orderBy('i.id', \SortDirection::Ascending)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }

    /** @return list<string|null> */
    public function getActivationInvoiceStatuses(int $orderId): array
    {
        $connection = $this->getEntityManager()->getConnection();
        $legacy = self::normalizedLegacyPaidOrderReference($connection, 'rel_id');
        $reference = self::orderIdAsReference($connection, ':reference');
        $params = [
            'type' => InvoiceItem::TYPE_ORDER,
            'task' => InvoiceItem::TASK_ACTIVATE,
            'orderId' => $orderId,
            'reference' => (string) $orderId,
        ];

        return $connection->fetchFirstColumn(
            "SELECT DISTINCT status FROM invoice_item
             WHERE invoice_id IS NOT NULL AND type = :type AND task = :task
               AND (order_id = :orderId OR (order_id IS NULL AND $legacy = $reference))",
            $params,
        );
    }

    /**
     * @param list<int> $orderIds
     *
     * @return list<int>
     */
    public function findQueuedActivationOrderIds(array $orderIds): array
    {
        $connection = $this->getEntityManager()->getConnection();
        $typed = self::orderIdAsReference($connection, 'ii.order_id');
        $legacy = self::normalizedLegacyOrderReference($connection, 'ii.rel_id');
        // A queued invoice job owns the item even if a refund has since changed the invoice's status.
        $ids = $connection->fetchFirstColumn(
            "SELECT DISTINCT COALESCE($typed, $legacy) FROM invoice_item ii JOIN invoice i ON i.id = ii.invoice_id
             WHERE ii.type = :type AND ii.task = :task AND ii.status = :queued
               AND (ii.order_id IN (:orderIds) OR (ii.order_id IS NULL AND $legacy IN (:references)))",
            [
                'orderIds' => $orderIds,
                'references' => array_map(strval(...), $orderIds),
                'type' => InvoiceItem::TYPE_ORDER,
                'task' => InvoiceItem::TASK_ACTIVATE,
                'queued' => InvoiceItem::STATUS_QUEUED,
            ],
            ['orderIds' => ArrayParameterType::INTEGER, 'references' => ArrayParameterType::STRING],
        );

        return array_map(intval(...), $ids);
    }

    public function hasRemainingPaidActivationQuantity(int $invoiceId, int $itemId): bool
    {
        return $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT 1 FROM invoice_item item JOIN invoice i ON i.id = item.invoice_id
             WHERE i.id = :invoiceId AND i.status = :paid AND item.id = :itemId AND item.status = :queued
               AND COALESCE(item.quantity, 1) > (
                   SELECT COALESCE(SUM(credit.quantity), 0)
                   FROM invoice note JOIN invoice_item credit ON credit.invoice_id = note.id
                   WHERE note.credit_note_for_invoice_id = i.id AND credit.refunded_item_id = item.id
               )',
            [
                'invoiceId' => $invoiceId,
                'itemId' => $itemId,
                'paid' => Invoice::STATUS_PAID,
                'queued' => InvoiceItem::STATUS_QUEUED,
            ],
        ) !== false;
    }

    public function completePaidActivationItems(int $orderId): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $legacyReference = self::normalizedLegacyPaidOrderReference($connection, 'rel_id');
        $reference = self::orderIdAsReference($connection, ':reference');
        $connection->executeStatement(
            "UPDATE invoice_item SET status = :executed, updated_at = :updated
             WHERE type = :type AND task = :task
               AND (order_id = :orderId OR (order_id IS NULL AND $legacyReference = $reference))
               AND status IN (:payment, :setup, :queued, :failed)
               AND invoice_id IN (SELECT id FROM invoice WHERE status = :paid)",
            [
                'executed' => InvoiceItem::STATUS_EXECUTED,
                'updated' => date('Y-m-d H:i:s'),
                'type' => InvoiceItem::TYPE_ORDER,
                'task' => InvoiceItem::TASK_ACTIVATE,
                'orderId' => $orderId,
                'reference' => (string) $orderId,
                'payment' => InvoiceItem::STATUS_PENDING_PAYMENT,
                'setup' => InvoiceItem::STATUS_PENDING_SETUP,
                'queued' => InvoiceItem::STATUS_QUEUED,
                'failed' => InvoiceItem::STATUS_FAILED,
                'paid' => Invoice::STATUS_PAID,
            ],
        );
    }

    public function findPaidPendingRenewal(int $orderId): ?InvoiceItem
    {
        $connection = $this->getEntityManager()->getConnection();
        $legacyReference = self::normalizedLegacyPaidOrderReference($connection, 'ii.rel_id');
        $id = $connection->fetchOne(
            "SELECT ii.id FROM invoice_item ii INNER JOIN invoice i ON i.id = ii.invoice_id
             WHERE ii.type = :type AND ii.task = :task
               AND (ii.order_id = :order_id OR (ii.order_id IS NULL AND $legacyReference = :legacy_order_id))
               AND ii.status IN (:pending, :failed) AND i.status = :paid
             ORDER BY ii.id LIMIT 1",
            [
                'type' => InvoiceItem::TYPE_ORDER,
                'task' => InvoiceItem::TASK_RENEW,
                'order_id' => $orderId,
                'legacy_order_id' => (string) $orderId,
                'pending' => InvoiceItem::STATUS_PENDING_SETUP,
                'failed' => InvoiceItem::STATUS_FAILED,
                'paid' => Invoice::STATUS_PAID,
            ],
        );
        $item = $id === false ? null : $this->find((int) $id);

        return $item instanceof InvoiceItem ? $item : null;
    }

    /**
     * First invoice item of the given type for an invoice (legacy
     * RedBeanPHP `findOne` first-match semantics).
     */
    public function findOneByInvoiceIdAndType(int $invoiceId, string $type): ?InvoiceItem
    {
        $item = $this->findOneBy(['invoice' => $this->getEntityManager()->getReference(Invoice::class, $invoiceId), 'type' => $type]);

        return $item instanceof InvoiceItem ? $item : null;
    }

    /**
     * @return InvoiceItem[]
     */
    public function findFailed(): array
    {
        return $this->findBy(['status' => InvoiceItem::STATUS_FAILED], ['id' => 'DESC']);
    }

    /**
     * Build a QueryBuilder for invoice-item searches/listings.
     *
     * @param array $data filter and pagination parameters (unused for now)
     */
    public function getSearchQueryBuilder(array $data = []): QueryBuilder
    {
        return $this->createQueryBuilder('ii')
            ->orderBy('ii.id', \SortDirection::Descending);
    }
}
