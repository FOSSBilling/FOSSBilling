<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Invoice\Repository;

use Box\Mod\Client\Entity\Client;
use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Invoice\Entity\InvoiceItem;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use FOSSBilling\Core\Doctrine\RowLock;
use FOSSBilling\Core\Doctrine\SearchQueryHelper;
use FOSSBilling\Core\SortOptions;

class InvoiceRepository extends EntityRepository
{
    /**
     * Lightweight id selection for notification batches that reload each row.
     *
     * @param list<int> $states
     *
     * @return list<int>
     */
    public function findIdsByIssueNotificationState(array $states): array
    {
        if ($states === []) {
            return [];
        }

        return array_map(intval(...), $this->createQueryBuilder('i')
            ->select('i.id')
            ->where('i.issueNotificationState IN (:states)')
            ->setParameter('states', $states)
            ->getQuery()
            ->getSingleColumnResult());
    }

    public function findByHash(?string $hash): ?Invoice
    {
        if ($hash === null || $hash === '') {
            return null;
        }

        $invoice = $this->findOneBy(['hash' => $hash]);

        return $invoice instanceof Invoice ? $invoice : null;
    }

    public function existsByGatewayId(int $gatewayId): bool
    {
        return (bool) $this->createQueryBuilder('i')
            ->select('1')
            ->andWhere('IDENTITY(i.gateway) = :gateway_id')
            ->setParameter('gateway_id', $gatewayId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Build a QueryBuilder for invoice searches/listings.
     *
     * Mirrors the legacy `Box\Mod\Invoice\Service::getSearchQuery` filters,
     * returning the Invoice entity directly so the caller can use
     * `paginateMappedQuery` and skip the per-row `find()` lookup that the
     * raw-SQL path required.
     *
     * @param array $data optional filters: search, id, nr, client_id, client,
     *                    status, issued, currency, created_at, date_from,
     *                    date_to, paid_at, order_id, sort, direction
     */
    public function getSearchQueryBuilder(array $data = []): QueryBuilder
    {
        $qb = $this->createQueryBuilder('i');

        $orderId = $data['order_id'] ?? null;
        if ($orderId) {
            $qb->andWhere('i.id IN (SELECT IDENTITY(ii.invoice) FROM ' . InvoiceItem::class . ' ii WHERE ii.relId = :order_id AND ii.type = :item_type)')
                ->setParameter('order_id', (int) $orderId)
                ->setParameter('item_type', InvoiceItem::TYPE_ORDER);
        }

        $id = $data['id'] ?? null;
        if ($id) {
            $qb->andWhere('i.id = :id')->setParameter('id', (int) $id);
        }

        $idNr = $data['nr'] ?? null;
        if ($idNr) {
            $qb->andWhere('(i.id = :id_nr OR i.nr = :id_nr)')->setParameter('id_nr', $idNr);
        }

        $issued = $data['issued'] ?? null;
        if ($issued !== null && $issued !== '') {
            $qb->andWhere('i.issued = :issued')->setParameter('issued', \FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($issued));
        }

        $status = $data['status'] ?? null;
        if ($status) {
            $qb->andWhere('i.status = :status')->setParameter('status', $status);
        }

        $currency = $data['currency'] ?? null;
        if ($currency) {
            $qb->andWhere('i.currency = :currency')->setParameter('currency', $currency);
        }

        $clientId = $data['client_id'] ?? null;
        if ($clientId) {
            $qb->andWhere('i.clientId = :client_id')->setParameter('client_id', (int) $clientId);
        }

        $client = is_string($data['client'] ?? null) ? trim($data['client']) : '';
        if ($client !== '') {
            $qb->andWhere('i.clientId IN (SELECT c.id FROM ' . Client::class . ' c WHERE c.firstName LIKE :client_search ESCAPE \'!\' OR c.lastName LIKE :client_search ESCAPE \'!\' OR c.id = :client OR c.email = :client)')
                ->setParameter('client_search', SearchQueryHelper::escapeLike($client) . '%')
                ->setParameter('client', $client);
        }

        $createdAt = SearchQueryHelper::parseDate($data['created_at'] ?? null, '00:00:00');
        if ($createdAt !== null) {
            $qb->andWhere('i.createdAt >= :created_at_start AND i.createdAt < :created_at_end')
                ->setParameter('created_at_start', $createdAt->format('Y-m-d H:i:s'))
                ->setParameter('created_at_end', $createdAt->modify('+1 day')->format('Y-m-d H:i:s'));
        }

        $dateFrom = SearchQueryHelper::parseDate($data['date_from'] ?? null, '00:00:00');
        if ($dateFrom !== null) {
            $qb->andWhere('i.createdAt >= :date_from')
                ->setParameter('date_from', $dateFrom->format('Y-m-d H:i:s'));
        }

        $dateTo = SearchQueryHelper::parseDate($data['date_to'] ?? null, '23:59:59');
        if ($dateTo !== null) {
            $qb->andWhere('i.createdAt <= :date_to')
                ->setParameter('date_to', $dateTo->format('Y-m-d H:i:s'));
        }

        $paidAt = SearchQueryHelper::parseDate($data['paid_at'] ?? null, '00:00:00');
        if ($paidAt !== null) {
            $qb->andWhere('i.paidAt >= :paid_at_start AND i.paidAt < :paid_at_end')
                ->setParameter('paid_at_start', $paidAt->format('Y-m-d H:i:s'))
                ->setParameter('paid_at_end', $paidAt->modify('+1 day')->format('Y-m-d H:i:s'));
        }

        $search = is_string($data['search'] ?? null) ? trim($data['search']) : '';
        if ($search !== '') {
            $searchNumeric = (int) preg_replace('/[^0-9]/', '', $search);
            $qb->andWhere('(i.id = :search_numeric_id OR i.nr LIKE :search_like ESCAPE \'!\' OR i.id LIKE :search ESCAPE \'!\' OR i.id IN (SELECT IDENTITY(ii.invoice) FROM ' . InvoiceItem::class . ' ii WHERE ii.title LIKE :search_like ESCAPE \'!\'))')
                ->setParameter('search_numeric_id', $searchNumeric)
                ->setParameter('search_like', SearchQueryHelper::likeContains($search))
                ->setParameter('search', SearchQueryHelper::escapeLike($search));
        }

        $sort = SortOptions::fromArray($data, [
            'id' => 'i.id',
            'nr' => 'i.nr',
            'status' => 'i.status',
            'currency' => 'i.currency',
            'created_at' => 'i.createdAt',
            'updated_at' => 'i.updatedAt',
            'paid_at' => 'i.paidAt',
            'due_at' => 'i.dueAt',
        ]);
        if ($sort->isSorted()) {
            $qb->orderBy($sort->expression, $sort->direction);
            if ($sort->expression !== 'i.id') {
                $qb->addOrderBy('i.id', $sort->direction);
            }
        } else {
            $qb->orderBy('i.id', \SortDirection::Descending);
        }

        return $qb;
    }

    /**
     * Unpaid, non-deposit invoices of the given clients, oldest first.
     *
     * Deposit (Add funds) invoices are excluded: their payments top up the
     * balance itself rather than wait on the invoice.
     *
     * @param list<int> $clientIds
     *
     * @return list<array{id: int, client_id: int, taxrate: float}>
     */
    public function findUnpaidNonDepositRowsByClientIds(array $clientIds, int $exceptInvoiceId = 0): array
    {
        if ($clientIds === []) {
            return [];
        }

        $qb = $this->createQueryBuilder('i')
            ->select('i.id AS id, i.clientId AS client_id, i.taxrate AS taxrate')
            ->where('i.clientId IN (:client_ids)')
            ->andWhere('i.status = :unpaid')
            ->andWhere('NOT EXISTS (SELECT 1 FROM ' . InvoiceItem::class . ' ii WHERE ii.invoice = i AND ii.type = :deposit)')
            ->setParameter('client_ids', $clientIds)
            ->setParameter('unpaid', Invoice::STATUS_UNPAID)
            ->setParameter('deposit', InvoiceItem::TYPE_DEPOSIT)
            ->orderBy('i.id', \SortDirection::Ascending);

        if ($exceptInvoiceId > 0) {
            $qb->andWhere('i.id != :except_id')
                ->setParameter('except_id', $exceptInvoiceId);
        }

        $rows = [];
        foreach ($qb->getQuery()->getScalarResult() as $row) {
            $rows[] = [
                'id' => (int) $row['id'],
                'client_id' => (int) $row['client_id'],
                'taxrate' => (float) ($row['taxrate'] ?? 0),
            ];
        }

        return $rows;
    }

    /**
     * Issued invoices still waiting for payment, with the client they belong to.
     *
     * Invoices holding only deposit (Add funds) lines are left out: an unpaid
     * top-up request is not owed by the client. An issued subscription renewal
     * keeps its `subscriptionPaymentDraft` flag but is owed like any other.
     *
     * @return list<array{id: int, client_id: int|null, currency: string|null, taxrate: string|null, due_at: \DateTimeImmutable|null, first_name: string|null, last_name: string|null, company: string|null}>
     */
    public function findReceivableRows(): array
    {
        $item = 'SELECT 1 FROM ' . InvoiceItem::class;

        return $this->createQueryBuilder('i')
            ->select('i.id AS id, i.clientId AS client_id, i.currency AS currency, i.taxrate AS taxrate, i.dueAt AS due_at')
            ->addSelect('c.firstName AS first_name, c.lastName AS last_name, c.company AS company')
            ->leftJoin(Client::class, 'c', Join::ON, 'c.id = i.clientId')
            ->where('i.status = :unpaid')
            ->andWhere('i.issued = true')
            ->andWhere('i.creditNoteForInvoiceId IS NULL')
            ->andWhere('i.replacedByInvoiceId IS NULL')
            ->andWhere("(NOT EXISTS ({$item} di WHERE di.invoice = i AND di.type = :deposit) OR EXISTS ({$item} si WHERE si.invoice = i AND (si.type <> :deposit OR si.type IS NULL)))")
            ->setParameter('unpaid', Invoice::STATUS_UNPAID)
            ->setParameter('deposit', InvoiceItem::TYPE_DEPOSIT)
            ->orderBy('i.id', \SortDirection::Ascending)
            ->getQuery()
            ->getArrayResult();
    }

    /**
     * Aggregate invoice-item totals for the given invoice ids.
     *
     * Replaces the correlated subqueries (`list_subtotal`,
     * `list_taxable_subtotal`) of the legacy summary search with one grouped
     * query bounded by the page size. Invoices without items do not appear in
     * the result; callers default missing ids to zero.
     *
     * @param int[] $invoiceIds
     *
     * @return array<int, array{subtotal: float, taxable_subtotal: float}> keyed by invoice id
     */
    public function getInvoiceTotals(array $invoiceIds): array
    {
        if ($invoiceIds === []) {
            return [];
        }

        $qb = $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(ii.invoice) AS invoice_id, SUM(COALESCE(ii.price, 0) * COALESCE(ii.quantity, 1)) AS subtotal, SUM(CASE WHEN ii.taxed = true THEN (COALESCE(ii.price, 0) * COALESCE(ii.quantity, 1)) ELSE 0 END) AS taxable_subtotal')
            ->from(InvoiceItem::class, 'ii')
            ->where('IDENTITY(ii.invoice) IN (:invoice_ids)')
            ->setParameter('invoice_ids', $invoiceIds)
            ->groupBy('ii.invoice');

        $totals = [];
        foreach ($qb->getQuery()->getScalarResult() as $row) {
            $totals[(int) $row['invoice_id']] = [
                'subtotal' => (float) $row['subtotal'],
                'taxable_subtotal' => (float) $row['taxable_subtotal'],
            ];
        }

        return $totals;
    }

    /**
     * Must be called within a transaction, held for as long as the status is acted on.
     */
    public function lockAndGetStatus(int $invoiceId): ?string
    {
        if (!$this->getEntityManager()->getConnection()->isTransactionActive()) {
            throw new \FOSSBilling\Core\Exception\BaseException('Invoice status cannot be locked outside of a transaction.');
        }

        $state = $this->lockAndGetState($invoiceId);

        return $state['status'] ?? null;
    }

    /**
     * Must be called within a transaction, held for as long as the state is acted on.
     *
     * @return array{status: string, issued: bool}|null
     */
    public function lockAndGetState(int $invoiceId): ?array
    {
        $connection = $this->getEntityManager()->getConnection();

        if (!$connection->isTransactionActive()) {
            throw new \FOSSBilling\Core\Exception\BaseException('Invoice state cannot be locked outside of a transaction.');
        }

        $row = $connection->fetchAssociative(
            'SELECT status, issued FROM invoice WHERE id = :id' . RowLock::suffix($connection),
            ['id' => $invoiceId],
        );

        if ($row === false) {
            return null;
        }

        return [
            'status' => (string) $row['status'],
            'issued' => $connection->convertToPHPValue($row['issued'], Types::BOOLEAN) ?? false,
        ];
    }

    /**
     * @return Invoice[]
     */
    public function findPaid(): array
    {
        return $this->findBy(['status' => Invoice::STATUS_PAID], ['id' => 'DESC']);
    }

    /**
     * @return Invoice[]
     */
    public function findByClientId(int $clientId): array
    {
        return $this->findBy(['clientId' => $clientId]);
    }

    /**
     * Issued, unpaid invoices that have not been reminded and were
     * created before the given cutoff timestamp.
     *
     * @return Invoice[]
     */
    public function findUnpaidIssuedNotRemindedBefore(int $cutoffTimestamp): array
    {
        $cutoff = (new \DateTimeImmutable())->setTimestamp($cutoffTimestamp);

        return $this->createQueryBuilder('i')
            ->andWhere('i.status = :status')
            ->andWhere('i.issued = true')
            ->andWhere('i.remindedAt IS NULL')
            ->andWhere('i.createdAt < :cutoff')
            ->setParameter('status', Invoice::STATUS_UNPAID)
            ->setParameter('cutoff', $cutoff)
            ->getQuery()
            ->getResult();
    }

    /**
     * Paid invoices that contain an invoice item referencing the given
     * rel_id (typically an order id).
     *
     * @return Invoice[]
     */
    public function findPaidByRelId(string|int $relId): array
    {
        return $this->createQueryBuilder('i')
            ->andWhere('i.status = :status')
            ->andWhere('i.id IN (SELECT IDENTITY(ii.invoice) FROM ' . InvoiceItem::class . ' ii WHERE ii.relId = :relId AND ii.type = :type)')
            ->setParameter('status', Invoice::STATUS_PAID)
            ->setParameter('relId', (string) $relId)
            ->setParameter('type', InvoiceItem::TYPE_ORDER)
            ->getQuery()
            ->getResult();
    }

    /**
     * Unpaid invoices whose due date is more than the given number of days
     * in the past. Used by the cron cleanup that expires stale unpaid
     * invoices.
     *
     * @return Invoice[]
     */
    public function findUnpaidOlderThan(int $days): array
    {
        return $this->createQueryBuilder('i')
            ->andWhere('i.status = :status')
            ->andWhere('i.dueAt IS NOT NULL')
            ->andWhere('DATE_DIFF(CURRENT_TIMESTAMP(), i.dueAt) > :days')
            // Nor an invoice whose bank debit is clearing: its orders are kept with it.
            ->andWhere('NOT EXISTS (SELECT 1 FROM ' . \Box\Mod\Invoice\Entity\Transaction::class . ' pp WHERE pp.invoice = i AND pp.status = \'received\' AND pp.txnStatus = \'processing\' AND pp.createdAt > :pending_since)')
            ->setParameter('status', Invoice::STATUS_UNPAID)
            ->setParameter('days', $days)
            ->setParameter('pending_since', new \DateTimeImmutable('-21 days'))
            ->getQuery()
            ->getResult();
    }

    /**
     * Unpaid invoices currently set to the given payment gateway. Used when
     * a gateway is turned off to move them to a replacement.
     *
     * @return Invoice[]
     */
    public function findUnpaidByGatewayId(int $gatewayId): array
    {
        return $this->createQueryBuilder('i')
            ->andWhere('i.status = :status')
            ->andWhere('IDENTITY(i.gateway) = :gateway_id')
            ->setParameter('status', Invoice::STATUS_UNPAID)
            ->setParameter('gateway_id', $gatewayId)
            ->getQuery()
            ->getResult();
    }

    /**
     * Latest invoice that has a non-null nr — fallback for invoice
     * number generation.
     */
    public function findLatestWithNr(): ?Invoice
    {
        $result = $this->createQueryBuilder('i')
            ->andWhere('i.nr IS NOT NULL')
            ->orderBy('i.id', \SortDirection::Descending)
            ->setMaxResults(1)
            ->getQuery()
            ->getResult();

        return $result[0] ?? null;
    }
}
