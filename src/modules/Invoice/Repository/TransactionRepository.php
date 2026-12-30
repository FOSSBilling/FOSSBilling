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
use Box\Mod\Invoice\Entity\PayGateway;
use Box\Mod\Invoice\Entity\Transaction;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;
use FOSSBilling\Core\Doctrine\SearchQueryHelper;
use FOSSBilling\Core\SortOptions;

class TransactionRepository extends EntityRepository
{
    /**
     * @param list<int> $invoiceIds
     *
     * @return array<int, float> processed-transaction sums keyed by invoice id
     */
    public function getProcessedSumsByInvoiceIds(array $invoiceIds): array
    {
        if ($invoiceIds === []) {
            return [];
        }

        $rows = $this->createQueryBuilder('t')
            ->select('IDENTITY(t.invoice) AS invoice_id, SUM(t.amount) AS amount, t.currency, i.currency AS invoice_currency')
            ->join('t.invoice', 'i')
            ->where('IDENTITY(t.invoice) IN (:invoice_ids)')
            ->andWhere('t.status = :status')
            ->setParameter('invoice_ids', $invoiceIds)
            ->setParameter('status', Transaction::STATUS_PROCESSED)
            ->groupBy('t.invoice', 't.currency', 'i.currency')
            ->getQuery()
            ->getScalarResult();

        $sums = [];
        foreach ($rows as $row) {
            if ((float) $row['amount'] != 0.0 && ($row['currency'] === null || $row['currency'] === '' || strcasecmp($row['currency'], (string) $row['invoice_currency']) !== 0)) {
                throw new \FOSSBilling\Core\Exception\InformationException('A processed payment currency does not match its invoice and needs staff reconciliation.');
            }
            $id = (int) $row['invoice_id'];
            $sums[$id] = round(($sums[$id] ?? 0.0) + (float) $row['amount'], 2);
        }

        return $sums;
    }

    /**
     * Verified payment total received on an invoice read from one
     * consistent snapshot: processed transactions plus verified gateway
     * receipts whose transactions are deferred (received/processing/error).
     * A processed payment whose currency does not match the invoice is
     * refused for staff reconciliation, as with getProcessedSumsByInvoiceIds().
     */
    public function getPaymentSumForInvoice(int $invoiceId): float
    {
        $connection = $this->getEntityManager()->getConnection();
        $txTable = $connection->quoteSingleIdentifier('transaction');
        $row = $connection->fetchAssociative(
            "SELECT
                COALESCE((SELECT SUM(t.amount) FROM {$txTable} t WHERE t.invoice_id = ? AND t.status = ?), 0) AS processed_amount,
                COALESCE((SELECT COUNT(*) FROM {$txTable} m JOIN invoice mi ON mi.id = m.invoice_id WHERE m.invoice_id = ? AND m.status = ? AND m.amount <> 0 AND (m.currency IS NULL OR m.currency = '' OR LOWER(m.currency) <> LOWER(COALESCE(mi.currency, '')))), 0) AS mismatches,
                COALESCE((SELECT SUM(b.amount) FROM client_balance b JOIN {$txTable} d ON d.id = b.gateway_transaction_id WHERE d.invoice_id = ? AND d.status IN (?, ?, ?) AND b.gateway_receipt_key IS NOT NULL), 0) AS deferred_amount",
            [
                $invoiceId,
                Transaction::STATUS_PROCESSED,
                $invoiceId,
                Transaction::STATUS_PROCESSED,
                $invoiceId,
                Transaction::STATUS_RECEIVED,
                Transaction::STATUS_PROCESSING,
                Transaction::STATUS_ERROR,
            ],
            [
                \Doctrine\DBAL\ParameterType::INTEGER,
                \Doctrine\DBAL\ParameterType::STRING,
                \Doctrine\DBAL\ParameterType::INTEGER,
                \Doctrine\DBAL\ParameterType::STRING,
                \Doctrine\DBAL\ParameterType::INTEGER,
                \Doctrine\DBAL\ParameterType::STRING,
                \Doctrine\DBAL\ParameterType::STRING,
                \Doctrine\DBAL\ParameterType::STRING,
            ],
        );
        if (!is_array($row)) {
            return 0.0;
        }
        if ((int) ($row['mismatches'] ?? 0) > 0) {
            throw new \FOSSBilling\Core\Exception\InformationException('A processed payment currency does not match its invoice and needs staff reconciliation.');
        }

        return round((float) ($row['processed_amount'] ?? 0.0) + (float) ($row['deferred_amount'] ?? 0.0), 2);
    }

    public function existsByGatewayId(int $gatewayId): bool
    {
        return (bool) $this->createQueryBuilder('t')
            ->select('1')
            ->andWhere('IDENTITY(t.gateway) = :gateway_id')
            ->setParameter('gateway_id', $gatewayId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Detaches (rather than deletes) transactions from a soon-to-be-removed invoice - a
     * transaction is a real record of a payment attempt/event and, like
     * client_order.unpaid_invoice_id, shouldn't be destroyed just because the invoice it
     * once pointed to was.
     *
     * With $anonymize (client-erasure path only), personal data is scrubbed from the
     * surviving rows - client IP, raw gateway payloads, free-text notes and error output -
     * while the financial record (amounts, gateway, txn id, status, dates) is kept for the
     * books. Ordinary invoice deletion leaves the rows untouched: the client still exists
     * and the admin still needs them intact.
     */
    public function detachFromInvoice(int $invoiceId, bool $anonymize = false): int
    {
        $connection = $this->getEntityManager()->getConnection();
        $data = ['invoice_id' => null];
        if ($anonymize) {
            $data += ['ip' => null, 'ipn' => null, 'note' => null, 'error' => null, 'output' => null];
        }

        // `transaction` is a reserved word: Connection::update() does not quote the table, so
        // the bare name is a syntax error on SQLite. Quote it portably instead.
        return (int) $connection->update($connection->quoteSingleIdentifier('transaction'), $data, ['invoice_id' => $invoiceId]);
    }

    /**
     * Build a QueryBuilder for transaction searches/listings.
     *
     * Mirrors the legacy `Box\Mod\Invoice\ServiceTransaction::getSearchQuery`
     * filters and returns the Transaction entity together with the gateway
     * name and code, so the caller can use `paginateMappedQuery` and skip the per-row
     * gateway lookup that `ServiceTransaction::toApiArray` would perform.
     * Each result row hydrates as `[0 => Transaction, 'gateway' => string|null, 'gateway_code' => string|null]`.
     *
     * @param array $data optional filters: id, search, invoice_hash, invoice_id,
     *                    gateway_id, client_id, status, currency, type, txn_id,
     *                    date_from, date_to, sort, direction
     */
    public function getSearchQueryBuilder(array $data = []): QueryBuilder
    {
        $qb = $this->createQueryBuilder('t')
            ->addSelect('pg.name AS gateway')
            ->addSelect('pg.gateway AS gateway_code')
            ->leftJoin('t.gateway', 'pg');

        $id = $data['id'] ?? null;
        if ($id) {
            $qb->andWhere('t.id = :id')->setParameter('id', (int) $id);
        }

        $status = $data['status'] ?? null;
        if ($status) {
            $qb->andWhere('t.status = :status')->setParameter('status', $status);
        }

        $invoiceHash = $data['invoice_hash'] ?? null;
        if ($invoiceHash) {
            $qb->andWhere('IDENTITY(t.invoice) IN (SELECT i.id FROM ' . Invoice::class . ' i WHERE i.hash = :hash)')
                ->setParameter('hash', $invoiceHash);
        }

        $invoiceId = $data['invoice_id'] ?? null;
        if ($invoiceId) {
            $qb->andWhere('IDENTITY(t.invoice) = :invoice_id')->setParameter('invoice_id', (int) $invoiceId);
        }

        $gatewayId = $data['gateway_id'] ?? null;
        if ($gatewayId) {
            $qb->andWhere('IDENTITY(t.gateway) = :gateway_id')->setParameter('gateway_id', (int) $gatewayId);
        }

        $clientId = $data['client_id'] ?? null;
        if ($clientId) {
            $qb->andWhere('IDENTITY(t.invoice) IN (SELECT i.id FROM ' . Invoice::class . ' i WHERE i.clientId = :client_id)')
                ->setParameter('client_id', (int) $clientId);
        }

        $currency = $data['currency'] ?? null;
        if ($currency) {
            $qb->andWhere('t.currency = :currency')->setParameter('currency', $currency);
        }

        $type = $data['type'] ?? null;
        if ($type) {
            $qb->andWhere('t.type = :type')->setParameter('type', $type);
        }

        $txnId = $data['txn_id'] ?? null;
        if ($txnId) {
            $qb->andWhere('t.txnId = :txn_id')->setParameter('txn_id', $txnId);
        }

        $dateFrom = SearchQueryHelper::parseDate($data['date_from'] ?? null, '00:00:00');
        if ($dateFrom !== null) {
            $qb->andWhere('t.createdAt >= :date_from')
                ->setParameter('date_from', $dateFrom->format('Y-m-d H:i:s'));
        }

        $dateTo = SearchQueryHelper::parseDate($data['date_to'] ?? null, '23:59:59');
        if ($dateTo !== null) {
            $qb->andWhere('t.createdAt <= :date_to')
                ->setParameter('date_to', $dateTo->format('Y-m-d H:i:s'));
        }

        $search = is_string($data['search'] ?? null) ? trim($data['search']) : '';
        if ($search !== '') {
            // CONCAT coerces native JSON and numeric IDs to text for portable LIKE searches.
            $qb->andWhere("(t.note LIKE :note ESCAPE '!' OR CONCAT(IDENTITY(t.invoice), '') LIKE :search_invoice_id ESCAPE '!' OR t.txnId LIKE :search_txn_id ESCAPE '!' OR LOWER(CONCAT(t.ipn, '')) LIKE :ipn ESCAPE '!')")
                ->setParameter('note', SearchQueryHelper::likeContains($search))
                ->setParameter('search_invoice_id', SearchQueryHelper::likeContains($search))
                ->setParameter('search_txn_id', SearchQueryHelper::likeContains($search))
                ->setParameter('ipn', SearchQueryHelper::likeContains(mb_strtolower($search)));
        }

        $sort = SortOptions::fromArray($data, [
            'id' => 't.id',
            'status' => 't.status',
            'currency' => 't.currency',
            'type' => 't.type',
            'txn_id' => 't.txnId',
            'amount' => 't.amount',
            'gateway' => 'pg.name',
            'created_at' => 't.createdAt',
            'updated_at' => 't.updatedAt',
        ]);
        if ($sort->isSorted()) {
            $qb->orderBy($sort->expression, $sort->direction);
            if ($sort->expression !== 't.id') {
                $qb->addOrderBy('t.id', $sort->direction);
            }
        } else {
            $qb->orderBy('t.id', \SortDirection::Descending);
        }

        return $qb;
    }

    /**
     * Find a transaction by gateway transaction id and gateway id.
     * Mirrors the legacy `findOne('Transaction', 'txn_id = ? AND gateway_id = ?', ...)`.
     */
    public function findOneByTxnIdAndGatewayId(string $txnId, int $gatewayId): ?Transaction
    {
        $transaction = $this->findOneBy(['txnId' => $txnId, 'gateway' => $this->getEntityManager()->getReference(PayGateway::class, $gatewayId)]);

        return $transaction instanceof Transaction ? $transaction : null;
    }

    /**
     * Find a transaction by gateway id and IPN hash.
     * Mirrors the legacy `findOne('Transaction', 'gateway_id = ? AND ipn_hash = ?', ...)`.
     */
    public function findOneByGatewayIdAndIpnHash(int $gatewayId, string $ipnHash): ?Transaction
    {
        $transaction = $this->findOneBy(['gateway' => $this->getEntityManager()->getReference(PayGateway::class, $gatewayId), 'ipnHash' => $ipnHash]);

        return $transaction instanceof Transaction ? $transaction : null;
    }

    /**
     * Find a bank debit still clearing: a received or locally failed transaction whose gateway
     * status is still processing, excluding a given id. Used by the Stripe
     * adapter to settle a clearing payment once the gateway answers it.
     */
    public function findClearingByTxnId(string $txnId, int $gatewayId, int $excludeId): ?Transaction
    {
        return $this->createQueryBuilder('t')
            ->andWhere('t.txnId = :txn_id')
            ->andWhere('IDENTITY(t.gateway) = :gateway_id')
            ->andWhere('t.id != :exclude_id')
            ->andWhere('t.status IN (:statuses)')
            ->andWhere('t.txnStatus = :txn_status')
            ->setParameter('txn_id', $txnId)
            ->setParameter('gateway_id', $gatewayId)
            ->setParameter('exclude_id', $excludeId)
            ->setParameter('statuses', [Transaction::STATUS_RECEIVED, Transaction::STATUS_ERROR])
            ->setParameter('txn_status', 'processing')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Find an active (received/processing/processed) transaction with the
     * given gateway transaction id and gateway id, excluding a given id.
     *
     * Used by the Stripe adapter to detect a competing transaction recorded by
     * a webhook arriving before the redirect flow (or vice versa).
     * Mirrors `findOne('Transaction', 'txn_id = :txn_id AND gateway_id = :gateway_id AND id != :id AND status IN (:s1, :s2, :s3)', ...)`.
     */
    public function findActiveByTxnIdAndGatewayId(string $txnId, int $gatewayId, int $excludeId): ?Transaction
    {
        if ($this->ownsRecordedGatewayReceipt($excludeId, $txnId, $gatewayId)) {
            return null;
        }

        return $this->competingTransactionQuery($txnId, $gatewayId, $excludeId, [
            Transaction::STATUS_RECEIVED,
            Transaction::STATUS_PROCESSING,
            Transaction::STATUS_PROCESSED,
        ])->getQuery()->getOneOrNullResult();
    }

    /**
     * Find a processing or processed transaction with the given gateway
     * transaction id, optionally filtered by gateway id and excluding a given
     * id. Used by the Stripe adapter for redirect/webhook deduplication.
     */
    public function findProcessingOrProcessedByTxnId(string $txnId, ?int $gatewayId = null, ?int $excludeId = null): ?Transaction
    {
        if ($excludeId !== null && $this->ownsRecordedGatewayReceipt($excludeId, $txnId, $gatewayId)) {
            return null;
        }

        return $this->competingTransactionQuery($txnId, $gatewayId, $excludeId, [
            Transaction::STATUS_PROCESSING,
            Transaction::STATUS_PROCESSED,
        ])->getQuery()->getOneOrNullResult();
    }

    private function ownsRecordedGatewayReceipt(int $id, string $txnId, ?int $gatewayId): bool
    {
        $connection = $this->getEntityManager()->getConnection();
        $table = $connection->quoteSingleIdentifier('transaction');

        return $connection->fetchOne(
            "SELECT b.id FROM client_balance b JOIN $table t ON t.id = b.gateway_transaction_id WHERE t.id = :id AND t.txn_id = :txn_id AND (:any_gateway = 1 OR t.gateway_id = :gateway_id) LIMIT 1",
            ['id' => $id, 'txn_id' => $txnId, 'any_gateway' => $gatewayId === null ? 1 : 0, 'gateway_id' => $gatewayId],
        ) !== false;
    }

    /**
     * Build the QueryBuilder shared by the competing-transaction lookups
     * (Stripe redirect/webhook deduplication).
     *
     * @param string[] $statuses
     */
    public function competingTransactionQuery(string $txnId, ?int $gatewayId, ?int $excludeId, array $statuses): QueryBuilder
    {
        $qb = $this->createQueryBuilder('t')
            ->where('t.txnId = :txn_id')
            ->andWhere('t.status IN (:statuses)')
            ->setParameter('txn_id', $txnId)
            ->setParameter('statuses', $statuses)
            ->setMaxResults(1);

        if ($gatewayId !== null) {
            $qb->andWhere('IDENTITY(t.gateway) = :gateway_id')
                ->setParameter('gateway_id', $gatewayId);
        }

        if ($excludeId !== null) {
            $qb->andWhere('t.id != :exclude_id')
                ->setParameter('exclude_id', $excludeId);
        }

        return $qb;
    }
}
