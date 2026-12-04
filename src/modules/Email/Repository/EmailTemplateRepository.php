<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Email\Repository;

use Box\Mod\Email\Entity\EmailTemplate;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;
use FOSSBilling\Core\Doctrine\SearchQueryHelper;
use FOSSBilling\Core\SortOptions;

class EmailTemplateRepository extends EntityRepository
{
    /**
     * Build a QueryBuilder for the email template listing (admin UI).
     *
     * Accepted keys in `$data`:
     *  - `id`       (int)     exact id match
     *  - `code`     (string)  LIKE on the action code (`%`, `_` and the escape
     *    character are matched literally)
     *  - `category` (string)  LIKE on the category (same escaping as `code`)
     *  - `enabled`  (bool)    filter by enabled state
     *  - `type`     (string)  `custom` for custom templates, anything else for stock ones
     *  - `search`   (string)  LIKE on action code, subject, content, category
     *    or description (same escaping as `code`)
     *
     * Empty and malformed values are ignored.
     */
    public function getSearchQueryBuilder(array $data): QueryBuilder
    {
        $qb = $this->createQueryBuilder('t');

        if (!empty($data['id'])) {
            $id = filter_var($data['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id !== false) {
                $qb->andWhere('t.id = :id')
                    ->setParameter('id', $id);
            }
        }

        $code = is_string($data['code'] ?? null) ? trim($data['code']) : '';
        if ($code !== '') {
            $qb->andWhere('t.actionCode LIKE :code ESCAPE \'!\'')
                ->setParameter('code', SearchQueryHelper::likeContains($code));
        }

        $category = is_string($data['category'] ?? null) ? trim($data['category']) : '';
        if ($category !== '') {
            $qb->andWhere('COALESCE(t.category, \'\') LIKE :category ESCAPE \'!\'')
                ->setParameter('category', SearchQueryHelper::likeContains($category));
        }

        if (array_key_exists('enabled', $data) && $data['enabled'] !== '' && $data['enabled'] !== null) {
            $qb->andWhere('t.enabled = :enabled')
                ->setParameter('enabled', (bool) $data['enabled']);
        }

        if (!empty($data['type'])) {
            $qb->andWhere('t.isCustom = :is_custom')
                ->setParameter('is_custom', $data['type'] === 'custom');
        }

        $search = is_string($data['search'] ?? null) ? trim($data['search']) : '';
        if ($search !== '') {
            $qb->andWhere('(t.actionCode LIKE :search ESCAPE \'!\' OR COALESCE(t.subject, \'\') LIKE :search ESCAPE \'!\' OR COALESCE(t.content, \'\') LIKE :search ESCAPE \'!\' OR COALESCE(t.category, \'\') LIKE :search ESCAPE \'!\' OR COALESCE(t.description, \'\') LIKE :search ESCAPE \'!\')')
                ->setParameter('search', SearchQueryHelper::likeContains($search));
        }

        $sort = SortOptions::fromArray($data, [
            'code' => 't.actionCode',
            'category' => 't.category',
            'subject' => 't.subject',
            'enabled' => 't.enabled',
            'id' => 't.id',
        ]);
        if ($sort->isSorted()) {
            $qb->orderBy($sort->expression, $sort->direction);
            if ($sort->expression !== 't.id') {
                $qb->addOrderBy('t.id', $sort->direction);
            }
        } else {
            $qb->orderBy('t.category', \SortDirection::Ascending);
            $qb->addOrderBy('t.actionCode', \SortDirection::Ascending);
        }

        return $qb;
    }

    public function findOneByActionCode(string $code): ?EmailTemplate
    {
        return $this->findOneBy(['actionCode' => $code]);
    }

    public function setAllEnabled(bool $enabled): int
    {
        return $this->createQueryBuilder('t')
            ->update()
            ->set('t.enabled', ':enabled')
            ->setParameter('enabled', $enabled)
            ->getQuery()
            ->execute();
    }

    public function countBroken(): int
    {
        return (int) $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->where('t.lastError IS NOT NULL')
            ->getQuery()
            ->getSingleScalarResult();
    }
}
