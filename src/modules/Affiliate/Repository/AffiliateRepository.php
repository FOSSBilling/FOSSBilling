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

use Box\Mod\Affiliate\Entity\Affiliate;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;

/**
 * @extends EntityRepository<Affiliate>
 */
class AffiliateRepository extends EntityRepository
{
    public function findOneByClientId(int $clientId): ?Affiliate
    {
        return $this->findOneBy(['clientId' => $clientId]);
    }

    public function findOneByCode(string $code): ?Affiliate
    {
        return $this->findOneBy(['code' => $code]);
    }

    public function getSearchQueryBuilder(array $filter = []): QueryBuilder
    {
        $qb = $this->createQueryBuilder('a');

        if (!empty($filter['id'])) {
            $qb->andWhere('a.id = :id')
                ->setParameter('id', (int) $filter['id']);
        }

        if (!empty($filter['client_id'])) {
            $qb->andWhere('a.clientId = :client_id')
                ->setParameter('client_id', (int) $filter['client_id']);
        }

        if (!empty($filter['status'])) {
            $qb->andWhere('a.status = :status')
                ->setParameter('status', (string) $filter['status']);
        }

        if (!empty($filter['code'])) {
            $qb->andWhere('a.code = :code')
                ->setParameter('code', (string) $filter['code']);
        }

        if (!empty($filter['search'])) {
            $qb->andWhere('(a.code LIKE :search OR a.notes LIKE :search OR a.payoutDetails LIKE :search)')
                ->setParameter('search', '%' . trim((string) $filter['search']) . '%');
        }

        $qb->orderBy('a.id', 'DESC');

        return $qb;
    }

    public function countByStatus(?string $status = null): int
    {
        $qb = $this->createQueryBuilder('a')
            ->select('COUNT(a.id)');

        if ($status !== null) {
            $qb->andWhere('a.status = :status')
                ->setParameter('status', $status);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }
}
