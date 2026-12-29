<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Client\Repository;

use Box\Mod\Client\Entity\Client;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;
use FOSSBilling\Core\Doctrine\SearchQueryHelper;
use FOSSBilling\Core\SortOptions;

class ClientRepository extends EntityRepository
{
    public function findOneByEmail(string $email): ?Client
    {
        $client = $this->findOneBy(['email' => $email]);

        return $client instanceof Client ? $client : null;
    }

    public function findOneByEmailAndActive(string $email): ?Client
    {
        $client = $this->findOneBy(['email' => $email, 'status' => Client::ACTIVE]);

        return $client instanceof Client ? $client : null;
    }

    public function findOneByApiToken(?string $apiToken): ?Client
    {
        if ($apiToken === null || $apiToken === '') {
            return null;
        }

        $client = $this->findOneBy(['apiToken' => $apiToken]);

        return $client instanceof Client ? $client : null;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<int, string>
     */
    public function getIdNamePairs(array $data = [], int $limit = 30): array
    {
        $clients = $this->getSearchQueryBuilder($data)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        $pairs = [];
        foreach ($clients as $client) {
            if (!$client instanceof Client) {
                continue;
            }

            $name = trim(($client->getFirstName() ?? '') . ' ' . ($client->getLastName() ?? ''));
            if ($client->getCompany()) {
                $name .= ' (' . $client->getCompany() . ')';
            }
            $pairs[(int) $client->getId()] = $name;
        }

        return $pairs;
    }

    public function getSearchQueryBuilder(array $data = []): QueryBuilder
    {
        $qb = $this->createQueryBuilder('c');

        $id = $data['id'] ?? null;
        $status = $data['status'] ?? null;
        $groupId = $data['group_id'] ?? null;

        if ($id !== null && $id !== '') {
            $qb->andWhere('(c.id = :id OR c.aid = :id)')
                ->setParameter('id', $id);
        }

        $name = is_string($data['name'] ?? null) ? trim($data['name']) : '';
        if ($name !== '') {
            $qb->andWhere('(c.firstName LIKE :name ESCAPE \'!\' OR c.lastName LIKE :name ESCAPE \'!\')')
                ->setParameter('name', SearchQueryHelper::likeContains($name));
        }

        $email = is_string($data['email'] ?? null) ? trim($data['email']) : '';
        if ($email !== '') {
            $qb->andWhere('c.email LIKE :email ESCAPE \'!\'')
                ->setParameter('email', SearchQueryHelper::likeContains($email));
        }

        $company = is_string($data['company'] ?? null) ? trim($data['company']) : '';
        if ($company !== '') {
            $qb->andWhere('c.company LIKE :company ESCAPE \'!\'')
                ->setParameter('company', SearchQueryHelper::likeContains($company));
        }

        if ($status) {
            $qb->andWhere('c.status = :status')
                ->setParameter('status', $status);
        }

        if ($groupId) {
            $qb->andWhere('EXISTS (SELECT 1 FROM ' . \Box\Mod\Client\Entity\ClientGroupMembership::class . ' m WHERE m.client = c AND IDENTITY(m.clientGroup) = :group_id)')
                ->setParameter('group_id', $groupId);
        }

        $createdAt = SearchQueryHelper::parseDate($data['created_at'] ?? null, '00:00:00');
        if ($createdAt !== null) {
            $qb->andWhere('c.createdAt >= :created_from AND c.createdAt < :created_to')
                ->setParameter('created_from', $createdAt)
                ->setParameter('created_to', $createdAt->modify('+1 day'));
        }

        $dateFrom = SearchQueryHelper::parseDate($data['date_from'] ?? null, '00:00:00');
        if ($dateFrom !== null) {
            $qb->andWhere('c.createdAt >= :date_from')
                ->setParameter('date_from', $dateFrom);
        }

        $dateTo = SearchQueryHelper::parseDate($data['date_to'] ?? null, '23:59:59');
        if ($dateTo !== null) {
            $qb->andWhere('c.createdAt <= :date_to')
                ->setParameter('date_to', $dateTo);
        }

        $search = is_string($data['search'] ?? null) || is_int($data['search'] ?? null) ? trim((string) $data['search']) : '';
        if ($search !== '') {
            if (is_numeric($search)) {
                $qb->andWhere('(c.id = :search_id OR c.aid = :search_id)')
                    ->setParameter('search_id', $search);
            } else {
                $qb->andWhere("(c.company LIKE :search ESCAPE '!' OR c.firstName LIKE :search ESCAPE '!' OR c.lastName LIKE :search ESCAPE '!' OR c.email LIKE :search ESCAPE '!' OR CONCAT(CONCAT(c.firstName, ' '), c.lastName) LIKE :search ESCAPE '!')")
                    ->setParameter('search', SearchQueryHelper::likeContains($search));
            }
        }

        $sort = SortOptions::fromArray($data, [
            'id' => 'c.id',
            'email' => 'c.email',
            'first_name' => 'c.firstName',
            'last_name' => 'c.lastName',
            'company' => 'c.company',
            'status' => 'c.status',
            'created_at' => 'c.createdAt',
            'updated_at' => 'c.updatedAt',
        ]);
        if ($sort->isSorted()) {
            $qb->orderBy($sort->expression, $sort->direction);
            if ($sort->expression !== 'c.id') {
                $qb->addOrderBy('c.id', $sort->direction);
            }
        } else {
            $qb->orderBy('c.createdAt', \SortDirection::Descending);
        }

        return $qb;
    }

    /**
     * @param list<int> $clientIds
     *
     * @return array<int, array{balance: float, group: ?string}>
     */
    public function getListContext(array $clientIds): array
    {
        if ($clientIds === []) {
            return [];
        }

        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT c.id, COALESCE(SUM(cb.amount), 0) AS balance
             FROM client c
             LEFT JOIN client_balance cb ON cb.client_id = c.id
             WHERE c.id IN (:ids)
             GROUP BY c.id',
            ['ids' => $clientIds],
            ['ids' => ArrayParameterType::INTEGER],
        );

        $groupRows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT cgm.client_id, cg.title
             FROM client_group_members cgm
             JOIN client_group cg ON cg.id = cgm.client_group_id
             WHERE cgm.client_id IN (:ids)
             ORDER BY cg.title ASC',
            ['ids' => $clientIds],
            ['ids' => ArrayParameterType::INTEGER],
        );

        $titles = [];
        foreach ($groupRows as $groupRow) {
            $titles[(int) $groupRow['client_id']][] = (string) $groupRow['title'];
        }

        $context = [];
        foreach ($rows as $row) {
            $clientId = (int) $row['id'];
            $context[$clientId] = [
                'balance' => (float) $row['balance'],
                'group' => isset($titles[$clientId]) ? implode(', ', $titles[$clientId]) : null,
            ];
        }

        return $context;
    }

    /**
     * @return array<string, int>
     */
    public function getStatusCounts(): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT status, COUNT(id) AS count FROM client GROUP BY status'
        );

        $counts = ['active' => 0, 'suspended' => 0, 'canceled' => 0];
        foreach ($rows as $row) {
            $counts[$row['status']] = (int) $row['count'];
        }

        return $counts;
    }
}
