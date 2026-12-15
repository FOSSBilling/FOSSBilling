<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Staff\Repository;

use Box\Mod\Staff\Entity\Admin;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;
use FOSSBilling\Core\Doctrine\SearchQueryHelper;
use FOSSBilling\Core\SortOptions;
use FOSSBilling\Core\Utils\Normalizer;

class AdminRepository extends EntityRepository
{
    public function getSearchQueryBuilder(array $data): QueryBuilder
    {
        $query = $this->createQueryBuilder('a');
        if (isset($data['id']) && $data['id'] !== '') {
            $query->andWhere('a.id = :id')->setParameter('id', (int) $data['id']);
        }
        $search = is_string($data['search'] ?? null) ? trim($data['search']) : '';
        if ($search !== '') {
            $query->andWhere('(a.name LIKE :search ESCAPE \'!\' OR a.email LIKE :search ESCAPE \'!\')')
                ->setParameter('search', SearchQueryHelper::likeContains($search));
        }
        if (!empty($data['status'])) {
            $query->andWhere('a.status = :status')->setParameter('status', $data['status']);
        }
        if (Normalizer::normalizeBoolean($data['no_cron'] ?? null, true)) {
            $query->andWhere('(a.systemName IS NULL OR a.systemName != :cron)')
                ->setParameter('cron', Admin::SYSTEM_CRON);
        }

        $sort = SortOptions::fromArray($data, [
            'id' => 'a.id',
            'email' => 'a.email',
            'name' => 'a.name',
            'status' => 'a.status',
            'created_at' => 'a.createdAt',
            'updated_at' => 'a.updatedAt',
        ]);
        $column = $sort->expression ?? 'a.id';
        $direction = $sort->isSorted() ? $sort->direction : \SortDirection::Ascending;
        $query->orderBy($column, $direction);
        if ($column !== 'a.id') {
            $query->addOrderBy('a.id', $direction);
        }

        return $query;
    }

    public function findOneByEmailAndActive(string $email): ?Admin
    {
        $admin = $this->findOneBy(['email' => $email, 'status' => Admin::STATUS_ACTIVE]);

        return $admin instanceof Admin ? $admin : null;
    }

    /**
     * @return array<int, string>
     */
    public function getIdNamePairs(): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT id, name FROM admin ORDER BY name ASC'
        );

        $pairs = [];
        foreach ($rows as $row) {
            $pairs[(int) $row['id']] = (string) $row['name'];
        }

        return $pairs;
    }

    public function findOneByApiToken(?string $apiToken): ?Admin
    {
        if ($apiToken === null || $apiToken === '') {
            return null;
        }

        $admin = $this->findOneBy(['apiToken' => $apiToken]);

        return $admin instanceof Admin ? $admin : null;
    }
}
