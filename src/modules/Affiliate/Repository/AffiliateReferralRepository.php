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

use Box\Mod\Affiliate\Entity\AffiliateReferral;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;

/**
 * @extends EntityRepository<AffiliateReferral>
 */
class AffiliateReferralRepository extends EntityRepository
{
    public function findOneByReferredClientId(int $referredClientId): ?AffiliateReferral
    {
        return $this->findOneBy(['referredClientId' => $referredClientId]);
    }

    public function countByAffiliateId(int $affiliateId): int
    {
        return (int) $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->andWhere('r.affiliateId = :affiliate_id')
            ->andWhere('r.status = :status')
            ->setParameter('affiliate_id', $affiliateId)
            ->setParameter('status', AffiliateReferral::STATUS_ACTIVE)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function countAll(): int
    {
        return (int) $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->andWhere('r.status = :status')
            ->setParameter('status', AffiliateReferral::STATUS_ACTIVE)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function getSearchQueryBuilder(array $filter = []): QueryBuilder
    {
        $qb = $this->createQueryBuilder('r');

        if (!empty($filter['affiliate_id'])) {
            $qb->andWhere('r.affiliateId = :affiliate_id')
                ->setParameter('affiliate_id', (int) $filter['affiliate_id']);
        }

        if (!empty($filter['referred_client_id'])) {
            $qb->andWhere('r.referredClientId = :referred_client_id')
                ->setParameter('referred_client_id', (int) $filter['referred_client_id']);
        }

        if (!empty($filter['status'])) {
            $qb->andWhere('r.status = :status')
                ->setParameter('status', (string) $filter['status']);
        }

        $qb->orderBy('r.id', 'DESC');

        return $qb;
    }
}
