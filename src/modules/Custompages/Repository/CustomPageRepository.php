<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Custompages\Repository;

use Box\Mod\Custompages\Entity\CustomPage;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;
use FOSSBilling\Core\Doctrine\SearchQueryHelper;
use FOSSBilling\Core\SortOptions;

class CustomPageRepository extends EntityRepository
{
    /**
     * Build a QueryBuilder for searching custom pages with optional filters.
     *
     * @param array $data filters: 'id', 'slug', 'search'
     */
    public function getSearchQueryBuilder(array $data): QueryBuilder
    {
        $qb = $this->createQueryBuilder('p');

        if (!empty($data['id'])) {
            $qb->andWhere('p.id = :id')
                ->setParameter('id', (int) $data['id']);
        }

        $slug = is_string($data['slug'] ?? null) ? trim($data['slug']) : '';
        if ($slug !== '') {
            $qb->andWhere('p.slug LIKE :slug ESCAPE \'!\'')
                ->setParameter('slug', SearchQueryHelper::likeContains($slug));
        }

        $search = is_string($data['search'] ?? null) ? trim($data['search']) : '';
        if ($search !== '') {
            $qb->andWhere('(p.title LIKE :q ESCAPE \'!\' OR p.slug LIKE :q ESCAPE \'!\' OR p.description LIKE :q ESCAPE \'!\' OR p.keywords LIKE :q ESCAPE \'!\' OR p.content LIKE :q ESCAPE \'!\')')
                ->setParameter('q', SearchQueryHelper::likeContains($search));
        }

        $sort = SortOptions::fromArray($data, [
            'id' => 'p.id',
            'title' => 'p.title',
            'slug' => 'p.slug',
            'created_at' => 'p.createdAt',
            'updated_at' => 'p.updatedAt',
        ]);
        if ($sort->isSorted()) {
            $qb->orderBy($sort->expression, $sort->direction);
            if ($sort->expression !== 'p.id') {
                $qb->addOrderBy('p.id', $sort->direction);
            }
        } else {
            $qb->orderBy('p.id', \SortDirection::Descending);
        }

        return $qb;
    }

    /**
     * Find a custom page by its slug.
     */
    public function findOneBySlug(string $slug): ?CustomPage
    {
        return $this->findOneBy(['slug' => $slug]);
    }

    /**
     * Find a custom page by slug, excluding a given id.
     *
     * Used by the update path to detect slug conflicts against other pages,
     * mirroring the legacy `WHERE slug = ? AND id <> ?` check.
     */
    public function findOneBySlugExcludingId(string $slug, int $id): ?CustomPage
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.slug = :slug')
            ->andWhere('p.id != :id')
            ->setParameter('slug', $slug)
            ->setParameter('id', $id)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Delete custom pages by a list of IDs in one go.
     *
     * @param int[] $ids
     *
     * @return int Number of affected rows
     */
    public function deleteByIds(array $ids): int
    {
        return (int) $this->createQueryBuilder('p')
            ->delete()
            ->where('p.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->execute();
    }
}
