<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Support\Repository;

use Box\Mod\Staff\Entity\Admin;
use Box\Mod\Support\Entity\SupportTicket;
use Box\Mod\Support\Entity\SupportTicketAssignment;
use Box\Mod\Support\TicketPriority;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;
use FOSSBilling\Core\Doctrine\SearchQueryHelper;
use FOSSBilling\Core\Doctrine\SqlExpr;
use FOSSBilling\Core\SortOptions;

class SupportTicketRepository extends EntityRepository
{
    /**
     * Build a QueryBuilder for the admin ticket listing.
     *
     * Accepted keys in `$data`:
     *  - `id`                (int)     exact id match
     *  - `status`            (string)  exact status match
     *  - `priority`          (int)     exact priority match
     *  - `client_id`         (int)     filter by client
     *  - `auth`              (string)  client or guest author filter
     *  - `order_id`          (int)     filter by related order
     *  - `subject`           (string)  LIKE on subject
     *  - `content`           (string)  LIKE on ticket messages
     *  - `name`              (string)  LIKE on author name
     *  - `email`             (string)  LIKE on author email
     *  - `support_helpdesk_id` (int)   filter by helpdesk
     *  - `helpdesk_id`       (int)     filter by helpdesk (legacy alias)
     *  - `search`            (string)  LIKE on subject / author_email / author_name
     *  - `date_from`         (string)  created_at lower bound (Y-m-d)
     *  - `date_to`           (string)  created_at upper bound (Y-m-d)
     *  - `sort`              (string)  sort column: 'id', 'status', 'priority', 'subject', 'created_at' or 'updated_at'
     *  - `direction`         (string)  sort direction: 'ASC' or 'DESC'
     */
    public function getSearchQueryBuilder(array $data = []): QueryBuilder
    {
        $qb = $this->createQueryBuilder('t');

        if (!empty($data['id'])) {
            $qb->andWhere('t.id = :id')
                ->setParameter('id', (int) $data['id']);
        }

        if (!empty($data['status'])) {
            $qb->andWhere('t.status = :status')
                ->setParameter('status', $data['status']);
        }

        if (isset($data['priority']) && $data['priority'] !== '') {
            if (is_numeric($data['priority'])) {
                $qb->andWhere('t.priority = :priority')
                    ->setParameter('priority', (int) $data['priority']);
            } else {
                [$operator, $number] = TicketPriority::filter((string) $data['priority']);
                $qb->andWhere('t.priority ' . $operator . ' :priority')
                    ->setParameter('priority', $number);
            }
        }

        if (!empty($data['client_id'])) {
            $qb->andWhere('t.clientId = :client_id')
                ->setParameter('client_id', (int) $data['client_id']);
        }

        if (($data['auth'] ?? null) === 'guest') {
            $qb->andWhere('t.clientId IS NULL')
                ->andWhere('t.accessHash IS NOT NULL');
        } elseif (($data['auth'] ?? null) === 'client') {
            $qb->andWhere('t.clientId IS NOT NULL');
        }

        $name = is_string($data['name'] ?? null) ? trim($data['name']) : '';
        if ($name !== '') {
            $qb->andWhere('t.authorName LIKE :author_name ESCAPE \'!\'')
                ->setParameter('author_name', SearchQueryHelper::likeContains($name));
        }

        $email = is_string($data['email'] ?? null) ? trim($data['email']) : '';
        if ($email !== '') {
            $qb->andWhere('t.authorEmail LIKE :author_email ESCAPE \'!\'')
                ->setParameter('author_email', SearchQueryHelper::likeContains($email));
        }

        $subject = is_string($data['subject'] ?? null) ? trim($data['subject']) : '';
        if ($subject !== '') {
            $qb->andWhere('t.subject LIKE :filter_subject ESCAPE \'!\'')
                ->setParameter('filter_subject', SearchQueryHelper::likeContains($subject));
        }

        if (!empty($data['order_id'])) {
            $qb->andWhere('t.relType = :rel_type')
                ->andWhere('t.relId = :rel_id')
                ->setParameter('rel_type', SupportTicket::REL_TYPE_ORDER)
                ->setParameter('rel_id', (int) $data['order_id']);
        }

        $content = is_string($data['content'] ?? null) ? trim($data['content']) : '';
        if ($content !== '') {
            $qb->leftJoin('t.messages', 'filter_m')
                ->andWhere('filter_m.content LIKE :filter_content ESCAPE \'!\'')
                ->setParameter('filter_content', SearchQueryHelper::likeContains($content))
                ->distinct();
        }

        $helpdeskId = $data['support_helpdesk_id'] ?? $data['helpdesk_id'] ?? null;
        if ($helpdeskId !== null && $helpdeskId !== '') {
            $qb->andWhere('IDENTITY(t.helpdesk) = :helpdesk_id')
                ->setParameter('helpdesk_id', (int) $helpdeskId);
        }

        $search = is_string($data['search'] ?? null) || is_int($data['search'] ?? null) ? trim((string) $data['search']) : '';
        if ($search !== '') {
            if (is_numeric($search)) {
                $qb->andWhere('t.id = :ticket_id')
                    ->setParameter('ticket_id', (int) $search);
            } else {
                $qb->leftJoin('t.messages', 'search_m')
                    ->andWhere('(search_m.content LIKE :search ESCAPE \'!\' OR t.subject LIKE :search ESCAPE \'!\' OR t.authorEmail LIKE :search ESCAPE \'!\' OR t.authorName LIKE :search ESCAPE \'!\')')
                    ->setParameter('search', SearchQueryHelper::likeContains($search))
                    ->distinct();
            }
        }

        // The ticket API documents these filters as accepting any string parsable
        // by strtotime(), so relative dates keep working; anything unparsable
        // is ignored instead of throwing.
        $dateFrom = SearchQueryHelper::parseFlexibleDateTime($data['date_from'] ?? null, '00:00:00');
        if ($dateFrom !== null) {
            $qb->andWhere('t.createdAt >= :date_from')
                ->setParameter('date_from', $dateFrom);
        }

        $dateTo = SearchQueryHelper::parseFlexibleDateTime($data['date_to'] ?? null, '23:59:59');
        if ($dateTo !== null) {
            $qb->andWhere('t.createdAt <= :date_to')
                ->setParameter('date_to', $dateTo);
        }

        $sort = SortOptions::fromArray($data, [
            'id' => 't.id',
            'status' => 't.status',
            'priority' => 't.priority',
            'subject' => 't.subject',
            'created_at' => 't.createdAt',
            'updated_at' => 't.updatedAt',
        ]);

        // Apply assignment membership in SQL, before ticket filters and pagination.
        $assigned = $data['assigned_filter'] ?? null;
        if (is_int($assigned) || $assigned === 'any' || $assigned === 'none') {
            $assignments = $this->getEntityManager()->createQueryBuilder()
                ->select('a.ticketId')
                ->from(SupportTicketAssignment::class, 'a')
                ->innerJoin(Admin::class, 'ad', 'ON', 'ad.id = a.adminId')
                ->where("ad.status = 'active'")
                ->andWhere('ad.systemName IS NULL');
            if (is_int($assigned)) {
                $assignments->andWhere('a.adminId = :assigned_admin');
                $qb->setParameter('assigned_admin', $assigned);
            }
            $qb->andWhere('t.id ' . ($assigned === 'none' ? 'NOT IN' : 'IN') . ' (' . $assignments->getDQL() . ')');
        }

        // Pinned tickets first (staff list): the "With Selected" pin action.
        // Applies to the default newest-first order; an explicit column sort
        // wins so the sort headers keep working.
        $pinned = !empty($data['pinned_first'])
            ? array_slice(array_values(array_filter(array_map(intval(...), (array) $data['pinned_first']))), 0, 500)
            : [];
        if ($sort->isSorted()) {
            $qb->orderBy($sort->expression, $sort->direction);
            if ($sort->expression !== 't.id') {
                $qb->addOrderBy('t.id', $sort->direction);
            }
        } elseif ($pinned !== []) {
            $qb->addSelect('(CASE WHEN t.id IN (:pinned_ids) THEN 0 ELSE 1 END) AS HIDDEN pin_first')
                ->setParameter('pinned_ids', $pinned)
                ->orderBy('pin_first', \SortDirection::Ascending)
                ->addOrderBy('t.id', \SortDirection::Descending);
        } else {
            $qb->orderBy('t.id', \SortDirection::Descending);
        }

        return $qb;
    }

    /**
     * Find a single ticket by id, throwing if it does not exist.
     */
    public function findOneByIdOrFail(int $id): SupportTicket
    {
        $ticket = $this->find($id);
        if (!$ticket instanceof SupportTicket) {
            throw new \FOSSBilling\Core\Exception\InformationException('Ticket not found');
        }

        return $ticket;
    }

    /**
     * Find a single ticket owned by the given client.
     */
    public function findOneByClient(int $clientId, int $id): ?SupportTicket
    {
        return $this->findOneBy(['id' => $id, 'clientId' => $clientId]);
    }

    /**
     * @return SupportTicket[]
     */
    public function findByClientId(int $clientId): array
    {
        return $this->findBy(['clientId' => $clientId]);
    }

    /**
     * @param list<int> $ids
     *
     * @return SupportTicket[]
     */
    public function findByIds(array $ids): array
    {
        return $ids === [] ? [] : $this->findBy(['id' => $ids]);
    }

    /**
     * Find a single ticket owned by the given client, throwing if it does not exist.
     */
    public function findOneByClientOrFail(int $clientId, int $id): SupportTicket
    {
        $ticket = $this->findOneByClient($clientId, $id);
        if (!$ticket instanceof SupportTicket) {
            // Coded so a client probing another client's ticket id gets a
            // 404 rather than a generic error.
            throw new \FOSSBilling\Core\Exception\InformationException('Ticket not found', [], 404);
        }

        return $ticket;
    }

    /**
     * Find a single ticket by its public access hash, optionally restricted
     * to a null client (i.e. guest tickets).
     */
    public function findOneByAccessHash(string $hash, ?int $clientId = null): ?SupportTicket
    {
        $qb = $this->createQueryBuilder('t')
            ->andWhere('t.accessHash = :hash')
            ->setParameter('hash', $hash);

        if ($clientId === null) {
            $qb->andWhere('t.clientId IS NULL');
        } else {
            $qb->andWhere('t.clientId = :cid')
                ->setParameter('cid', $clientId);
        }

        return $qb->getQuery()->getOneOrNullResult();
    }

    /**
     * Return the N most recent tickets, used by the dashboard widget.
     *
     * @return SupportTicket[]
     */
    public function findLatest(int $limit = 10): array
    {
        return $this->createQueryBuilder('t')
            ->orderBy('t.id', \SortDirection::Descending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Find the first unassigned ticket matching a `rel_type / rel_id / rel_task`
     * triple. Used by SupportTicket to coalesce duplicate automated tickets
     * (e.g. multiple "order cancel" requests for the same order).
     */
    public function findOneUnassignedByRel(string $relType, int $relId, string $relTask): ?SupportTicket
    {
        return $this->createQueryBuilder('t')
            ->andWhere('t.relType = :rel_type')
            ->andWhere('t.relId = :rel_id')
            ->andWhere('t.relTask = :rel_task')
            ->andWhere('t.clientId IS NULL')
            ->setParameter('rel_type', $relType)
            ->setParameter('rel_id', $relId)
            ->setParameter('rel_task', $relTask)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function hasPendingTaskForClient(int $clientId, int $relId, string $relType, string $relTask): bool
    {
        return $this->findOneBy([
            'clientId' => $clientId,
            'relId' => $relId,
            'relType' => $relType,
            'relTask' => $relTask,
            'relStatus' => SupportTicket::REL_STATUS_PENDING,
        ]) instanceof SupportTicket;
    }

    /**
     * Count tickets whose status is in the supplied set.
     *
     * @param string ...$statuses One or more status values
     */
    public function countByStatus(string ...$statuses): int
    {
        $qb = $this->createQueryBuilder('t')
            ->select('COUNT(t.id)');

        if ($statuses !== []) {
            $qb->andWhere('t.status IN (:statuses)')
                ->setParameter('statuses', $statuses);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Return a `[status => count]` map covering all tickets, grouped by status.
     *
     * @return array<string, int>
     */
    public function countGroupedByStatus(): array
    {
        $result = $this->createQueryBuilder('t')
            ->select('t.status, COUNT(t.id) AS cnt')
            ->groupBy('t.status')
            ->getQuery()
            ->getArrayResult();

        $counts = [];
        foreach ($result as $row) {
            $counts[(string) $row['status']] = (int) $row['cnt'];
        }

        return $counts;
    }

    /**
     * Return on_hold tickets whose helpdesk close_after window has elapsed.
     *
     * Implemented via DBAL because the predicate mixes a column argument into
     * `DATE_ADD(... INTERVAL ... HOUR)`, which is awkward to express in DQL.
     * The result is returned as associative rows to stay consistent with the
     * previous RedBean-based return shape.
     *
     * @return list<array<string, mixed>>
     */
    public function findExpiredOnHold(\DateTimeInterface $now): array
    {
        $connection = $this->getEntityManager()->getConnection();
        // sh.close_after is per-row (each helpdesk sets its own window), so it can't be reduced
        // to a single bound parameter the way :now can - see SqlExpr::addHours().
        $expiresAt = SqlExpr::addHours($connection, 'st.updated_at', 'sh.close_after');

        $sql = "SELECT st.*
                FROM support_ticket AS st
                    LEFT JOIN support_helpdesk sh ON sh.id = st.support_helpdesk_id
                WHERE st.status = :status
                  AND {$expiresAt} < :now
                ORDER BY st.id ASC";

        return $connection->fetchAllAssociative($sql, [
            'status' => SupportTicket::STATUS_ONHOLD,
            'now' => $now->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Return raw ticket rows (associative arrays) for the supplied id list.
     *
     * Used by the performance-sensitive batch fetcher in
     * {@see \Box\Mod\Support\Service::getBatchForApi()}, which renders many
     * tickets at once for the client-area listing and intentionally avoids
     * hydrating entities for that path.
     *
     * @param list<int> $ids
     *
     * @return list<array<string, mixed>>
     */
    public function findBatchRowsByIds(array $ids): array
    {
        if (empty($ids)) {
            return [];
        }

        return $this->getEntityManager()->getConnection()
            ->fetchAllAssociative(
                'SELECT * FROM support_ticket WHERE id IN (:ids)',
                ['ids' => $ids],
                ['ids' => \Doctrine\DBAL\ArrayParameterType::INTEGER]
            );
    }

    /**
     * Count how many active (open / on_hold) tickets reference a given order id.
     */
    public function countActiveTicketsForOrder(int $orderId): int
    {
        return (int) $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->andWhere('t.relType = :type')
            ->andWhere('t.relId = :rid')
            ->andWhere('t.status IN (:statuses)')
            ->setParameter('type', SupportTicket::REL_TYPE_ORDER)
            ->setParameter('rid', $orderId)
            ->setParameter('statuses', [SupportTicket::STATUS_OPEN, SupportTicket::STATUS_ONHOLD])
            ->getQuery()
            ->getSingleScalarResult();
    }
}
