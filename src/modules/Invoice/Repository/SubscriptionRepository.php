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

use Box\Mod\Invoice\Entity\Subscription;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;
use FOSSBilling\Core\Doctrine\SearchQueryHelper;
use FOSSBilling\Core\SortOptions;

class SubscriptionRepository extends EntityRepository
{
    /**
     * Find a subscription by its gateway subscription id (`sid`).
     * Mirrors the legacy `findOne('Subscription', 'sid = :sid', ...)`.
     */
    public function findOneBySid(string $sid): ?Subscription
    {
        $subscription = $this->findOneBy(['sid' => $sid]);

        return $subscription instanceof Subscription ? $subscription : null;
    }

    public function existsByGatewayId(int $gatewayId): bool
    {
        return (bool) $this->createQueryBuilder('s')
            ->select('1')
            ->andWhere('IDENTITY(s.payGateway) = :gateway_id')
            ->setParameter('gateway_id', $gatewayId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Build a QueryBuilder for subscription searches/listings.
     *
     * @param array $data optional filters: search, id, sid, status, gateway_id,
     *                    client_id, currency, invoice_id, date_from, date_to,
     *                    sort, direction
     */
    public function getSearchQueryBuilder(array $data = []): QueryBuilder
    {
        $qb = $this->createQueryBuilder('s');

        $status = $data['status'] ?? null;
        if ($status) {
            $qb->andWhere('s.status = :status')->setParameter('status', $status);
        }

        $gatewayId = $data['gateway_id'] ?? null;
        if ($gatewayId) {
            $qb->andWhere('IDENTITY(s.payGateway) = :gateway_id')->setParameter('gateway_id', (int) $gatewayId);
        }

        $clientId = $data['client_id'] ?? null;
        if ($clientId) {
            $qb->andWhere('s.clientId = :client_id')->setParameter('client_id', (int) $clientId);
        }

        $currency = $data['currency'] ?? null;
        if ($currency) {
            $qb->andWhere('s.currency = :currency')->setParameter('currency', $currency);
        }

        $invoiceId = $data['invoice_id'] ?? null;
        if ($invoiceId) {
            $qb->andWhere('s.relType = :invoice_rel_type AND s.relId = :invoice_id')
                ->setParameter('invoice_rel_type', 'invoice')
                ->setParameter('invoice_id', (int) $invoiceId);
        }

        $dateFrom = $data['date_from'] ?? null;
        $from = null;
        if (is_int($dateFrom) || (is_string($dateFrom) && ctype_digit(trim($dateFrom)))) {
            $from = (new \DateTimeImmutable())->setTimestamp((int) $dateFrom);
        } elseif (is_string($dateFrom)) {
            $from = SearchQueryHelper::parseDate(trim($dateFrom), '00:00:00');
        }
        if ($from !== null) {
            $qb->andWhere('s.createdAt >= :date_from')->setParameter('date_from', $from->format('Y-m-d H:i:s'));
        }

        $dateTo = $data['date_to'] ?? null;
        $to = null;
        if (is_int($dateTo) || (is_string($dateTo) && ctype_digit(trim($dateTo)))) {
            $to = (new \DateTimeImmutable())->setTimestamp((int) $dateTo);
        } elseif (is_string($dateTo)) {
            $to = SearchQueryHelper::parseDate(trim($dateTo), '23:59:59');
        }
        if ($to !== null) {
            $qb->andWhere('s.createdAt <= :date_to')->setParameter('date_to', $to->format('Y-m-d H:i:s'));
        }

        $search = $data['search'] ?? null;
        if ($search) {
            $qb->andWhere('(s.sid = :search OR s.id = :search_id)')
                ->setParameter('search', $search)
                ->setParameter('search_id', (int) $search);
        }

        $id = $data['id'] ?? null;
        if ($id) {
            $qb->andWhere('s.id = :id')->setParameter('id', (int) $id);
        }

        $sid = $data['sid'] ?? null;
        if ($sid) {
            $qb->andWhere('s.sid = :sid')->setParameter('sid', $sid);
        }

        $sort = SortOptions::fromArray($data, [
            'id' => 's.id',
            'sid' => 's.sid',
            'status' => 's.status',
            'currency' => 's.currency',
            'period' => 's.period',
            'amount' => 's.amount',
            'created_at' => 's.createdAt',
            'updated_at' => 's.updatedAt',
        ]);
        if ($sort->isSorted()) {
            $qb->orderBy($sort->expression, $sort->direction);
            if ($sort->expression !== 's.id') {
                $qb->addOrderBy('s.id', $sort->direction);
            }
        } else {
            $qb->orderBy('s.id', \SortDirection::Descending);
        }

        return $qb;
    }
}
