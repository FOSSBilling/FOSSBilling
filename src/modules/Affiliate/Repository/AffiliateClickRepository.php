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

use Box\Mod\Affiliate\Entity\AffiliateClick;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;

/**
 * @extends EntityRepository<AffiliateClick>
 */
class AffiliateClickRepository extends EntityRepository
{
    public function findRecentByAffiliateAndIpHash(int $affiliateId, string $ipHash, \DateTimeImmutable $since): ?AffiliateClick
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.affiliateId = :affiliate_id')
            ->andWhere('c.ipHash = :ip_hash')
            ->andWhere('c.createdAt >= :since')
            ->setParameter('affiliate_id', $affiliateId)
            ->setParameter('ip_hash', $ipHash)
            ->setParameter('since', $since)
            ->orderBy('c.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function countByAffiliateId(int $affiliateId): int
    {
        return (int) $this->createQueryBuilder('c')
            ->select('COUNT(c.id)')
            ->andWhere('c.affiliateId = :affiliate_id')
            ->setParameter('affiliate_id', $affiliateId)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function countAll(): int
    {
        return (int) $this->createQueryBuilder('c')
            ->select('COUNT(c.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function getSearchQueryBuilder(array $filter = []): QueryBuilder
    {
        $qb = $this->createQueryBuilder('c');

        if (!empty($filter['affiliate_id'])) {
            $qb->andWhere('c.affiliateId = :affiliate_id')
                ->setParameter('affiliate_id', (int) $filter['affiliate_id']);
        }

        $qb->orderBy('c.id', 'DESC');

        return $qb;
    }
}
