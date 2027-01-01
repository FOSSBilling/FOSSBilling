<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Product\Repository;

use Box\Mod\Product\Entity\Promo;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;
use FOSSBilling\Core\Doctrine\SearchQueryHelper;
use FOSSBilling\Core\Doctrine\SqlExpr;
use FOSSBilling\Core\SortOptions;

class PromoRepository extends EntityRepository
{
    public function getSearchQueryBuilder(array $data): QueryBuilder
    {
        $qb = $this->createQueryBuilder('p');
        $now = new \DateTimeImmutable();

        if (!empty($data['id'])) {
            $qb->andWhere('p.id = :id')
                ->setParameter('id', (int) $data['id']);
        }

        $search = is_string($data['search'] ?? null) ? trim($data['search']) : '';
        if ($search !== '') {
            $qb->andWhere('p.code LIKE :search ESCAPE \'!\'')
                ->setParameter('search', SearchQueryHelper::likeContains($search));
        }

        if (array_key_exists('auto_apply', $data) && $data['auto_apply'] !== '' && $data['auto_apply'] !== null) {
            $qb->andWhere('p.autoApply = :autoApply')
                ->setParameter('autoApply', (bool) $data['auto_apply']);
        }

        switch ($data['status'] ?? null) {
            case 'active':
                $qb->andWhere('p.active = :active')
                    ->andWhere('(p.startAt IS NULL OR p.startAt <= :now)')
                    ->andWhere('(p.endAt IS NULL OR p.endAt >= :now)')
                    ->setParameter('active', true)
                    ->setParameter('now', $now);

                break;

            case 'not-started':
                $qb->andWhere('p.startAt IS NOT NULL')
                    ->andWhere('p.startAt > :now')
                    ->setParameter('now', $now);

                break;

            case 'expired':
                $qb->andWhere('p.endAt IS NOT NULL')
                    ->andWhere('p.endAt < :now')
                    ->setParameter('now', $now);

                break;
        }

        $sort = SortOptions::fromArray($data, [
            'id' => 'p.id',
            'code' => 'p.code',
            'type' => 'p.type',
            'value' => 'p.value',
            'active' => 'p.active',
            'priority' => 'p.priority',
            'start_at' => 'p.startAt',
            'end_at' => 'p.endAt',
            'created_at' => 'p.createdAt',
            'updated_at' => 'p.updatedAt',
        ]);
        if ($sort->isSorted()) {
            $qb->orderBy($sort->expression, $sort->direction);
            if ($sort->expression !== 'p.id') {
                $qb->addOrderBy('p.id', $sort->direction);
            }
        } else {
            $qb->orderBy('p.id', \SortDirection::Ascending);
        }

        return $qb;
    }

    public function findActiveByCode(string $code): ?Promo
    {
        return $this->findOneBy([
            'code' => $code,
            'active' => true,
        ], [
            'id' => 'ASC',
        ]);
    }

    /**
     * @return list<Promo>
     */
    public function findAutoApplyPromos(): array
    {
        $now = new \DateTimeImmutable();

        return $this->createQueryBuilder('p')
            ->where('p.active = :active')
            ->andWhere('p.autoApply = :autoApply')
            ->andWhere('(p.startAt IS NULL OR p.startAt <= :now)')
            ->andWhere('(p.endAt IS NULL OR p.endAt >= :now)')
            ->setParameter('active', true)
            ->setParameter('autoApply', true)
            ->setParameter('now', $now)
            ->orderBy('p.priority', \SortDirection::Descending)
            ->addOrderBy('p.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    public function incrementUsageIfAvailable(int $promoId, \DateTimeInterface $updatedAt): int
    {
        return $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE promo SET used = COALESCE(used, 0) + 1, updated_at = ? WHERE id = ? AND (maxuses = 0 OR maxuses IS NULL OR maxuses > COALESCE(used, 0))',
            [$updatedAt->format('Y-m-d H:i:s'), $promoId]
        );
    }

    public function decrementUsage(int $promoId, int $count, \DateTimeInterface $updatedAt): int
    {
        $connection = $this->getEntityManager()->getConnection();
        $newUsed = SqlExpr::greatestOfTwo($connection, 'COALESCE(used, 0) - ?', '0');

        return $connection->executeStatement(
            "UPDATE promo SET used = {$newUsed}, updated_at = ? WHERE id = ?",
            [$count, $updatedAt->format('Y-m-d H:i:s'), $promoId]
        );
    }

    public function countLinkedOrdersByPromoId(int $promoId): int
    {
        return (int) $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT COUNT(id) FROM client_order WHERE promo_id = ?',
            [$promoId]
        );
    }
}
