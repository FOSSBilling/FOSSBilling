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

use Box\Mod\Invoice\Entity\PayGateway;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;
use FOSSBilling\Core\Doctrine\SearchQueryHelper;
use FOSSBilling\Core\SortOptions;

class PayGatewayRepository extends EntityRepository
{
    /**
     * @return PayGateway[]
     */
    public function findEnabledOrderedByIdDesc(): array
    {
        return $this->findBy(['enabled' => true], ['id' => 'DESC']);
    }

    /**
     * Find a single enabled gateway by its adapter code (the `gateway` column).
     */
    public function findEnabledByGateway(string $gateway): ?PayGateway
    {
        $result = $this->findOneBy(['gateway' => $gateway, 'enabled' => true]);

        return $result instanceof PayGateway ? $result : null;
    }

    /**
     * Build a QueryBuilder for the gateway search/listing.
     *
     * @param array $data optional filters: search, enabled, allow_single,
     *                    allow_recurrent, test_mode, sort, direction
     */
    public function getSearchQueryBuilder(array $data = []): QueryBuilder
    {
        $qb = $this->createQueryBuilder('pg');

        $search = is_string($data['search'] ?? null) ? trim($data['search']) : '';
        if ($search !== '') {
            $qb->andWhere('(pg.name LIKE :search ESCAPE \'!\' OR pg.gateway LIKE :search ESCAPE \'!\')')
                ->setParameter('search', SearchQueryHelper::likeContains($search));
        }

        $enabled = $data['enabled'] ?? null;
        if ($enabled !== null && $enabled !== '') {
            $qb->andWhere('pg.enabled = :enabled')
                ->setParameter('enabled', \FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($enabled));
        }

        $allowSingle = $data['allow_single'] ?? null;
        if ($allowSingle !== null && $allowSingle !== '') {
            $qb->andWhere('pg.allowSingle = :allow_single')
                ->setParameter('allow_single', \FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($allowSingle));
        }

        $allowRecurrent = $data['allow_recurrent'] ?? null;
        if ($allowRecurrent !== null && $allowRecurrent !== '') {
            $qb->andWhere('pg.allowRecurrent = :allow_recurrent')
                ->setParameter('allow_recurrent', \FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($allowRecurrent));
        }

        $testMode = $data['test_mode'] ?? null;
        if ($testMode !== null && $testMode !== '') {
            $qb->andWhere('pg.testMode = :test_mode')
                ->setParameter('test_mode', \FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($testMode));
        }

        $sort = SortOptions::fromArray($data, [
            'id' => 'pg.id',
            'title' => 'pg.name',
            'code' => 'pg.gateway',
        ]);
        if ($sort->isSorted()) {
            $qb->orderBy($sort->expression, $sort->direction);
            if ($sort->expression !== 'pg.id') {
                $qb->addOrderBy('pg.id', $sort->direction);
            }
        } else {
            $qb->orderBy('pg.gateway', \SortDirection::Ascending);
        }

        return $qb;
    }
}
