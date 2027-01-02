<?php

declare(strict_types=1);

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Affiliate\Repository;

use Box\Mod\Affiliate\Entity\AffiliatePayout;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;

/**
 * @extends EntityRepository<AffiliatePayout>
 */
class AffiliatePayoutRepository extends EntityRepository
{
    public function hasPendingByAffiliateId(int $affiliateId): bool
    {
        return (int) $this->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->andWhere('p.affiliateId = :affiliate_id')
            ->andWhere('p.status = :status')
            ->setParameter('affiliate_id', $affiliateId)
            ->setParameter('status', AffiliatePayout::STATUS_PENDING)
            ->getQuery()
            ->getSingleScalarResult() > 0;
    }

    public function sumAmountByStatus(?string $status = null): float
    {
        $qb = $this->createQueryBuilder('p')
            ->select('COALESCE(SUM(p.amount), 0)');

        if ($status !== null) {
            $qb->andWhere('p.status = :status')
                ->setParameter('status', $status);
        }

        return round((float) $qb->getQuery()->getSingleScalarResult(), 4);
    }

    public function countByStatus(?string $status = null): int
    {
        $qb = $this->createQueryBuilder('p')
            ->select('COUNT(p.id)');

        if ($status !== null) {
            $qb->andWhere('p.status = :status')
                ->setParameter('status', $status);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    public function getSearchQueryBuilder(array $filter = []): QueryBuilder
    {
        $qb = $this->createQueryBuilder('p');

        if (!empty($filter['id'])) {
            $qb->andWhere('p.id = :id')
                ->setParameter('id', (int) $filter['id']);
        }

        if (!empty($filter['affiliate_id'])) {
            $qb->andWhere('p.affiliateId = :affiliate_id')
                ->setParameter('affiliate_id', (int) $filter['affiliate_id']);
        }

        if (!empty($filter['status'])) {
            $qb->andWhere('p.status = :status')
                ->setParameter('status', (string) $filter['status']);
        }

        if (!empty($filter['method'])) {
            $qb->andWhere('p.method = :method')
                ->setParameter('method', (string) $filter['method']);
        }

        $qb->orderBy('p.id', 'DESC');

        return $qb;
    }
}
