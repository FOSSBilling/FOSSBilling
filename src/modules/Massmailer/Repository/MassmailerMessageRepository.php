<?php

declare(strict_types=1);

/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Massmailer\Repository;

use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;
use FOSSBilling\Core\Doctrine\SearchQueryHelper;
use FOSSBilling\Core\SortOptions;

class MassmailerMessageRepository extends EntityRepository
{
    public function getSearchQueryBuilder(array $data): QueryBuilder
    {
        $qb = $this->createQueryBuilder('m');

        $id = $data['id'] ?? null;
        if ($id !== null && $id !== '') {
            $qb->andWhere('m.id = :id')
                ->setParameter('id', (int) $id);
        }

        $status = $data['status'] ?? null;
        if ($status !== null && $status !== '') {
            $qb->andWhere('m.status = :status')
                ->setParameter('status', $status);
        }

        $search = is_string($data['search'] ?? null) ? trim($data['search']) : '';
        if ($search !== '') {
            $qb->andWhere('(m.subject LIKE :search ESCAPE \'!\' OR m.content LIKE :search ESCAPE \'!\' OR m.fromEmail LIKE :search ESCAPE \'!\' OR m.fromName LIKE :search ESCAPE \'!\')')
                ->setParameter('search', SearchQueryHelper::likeContains($search));
        }

        $sort = SortOptions::fromArray($data, [
            'id' => 'm.id',
            'subject' => 'm.subject',
            'status' => 'm.status',
            'from_email' => 'm.fromEmail',
            'from_name' => 'm.fromName',
            'sent_at' => 'm.sentAt',
            'created_at' => 'm.createdAt',
            'updated_at' => 'm.updatedAt',
        ]);
        if ($sort->isSorted()) {
            $qb->orderBy($sort->expression, $sort->direction);
            if ($sort->expression !== 'm.id') {
                $qb->addOrderBy('m.id', $sort->direction);
            }
        } else {
            $qb->orderBy('m.createdAt', \SortDirection::Descending);
        }

        return $qb;
    }
}
