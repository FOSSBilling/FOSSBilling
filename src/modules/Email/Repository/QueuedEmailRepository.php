<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Email\Repository;

use Box\Mod\Email\Entity\QueuedEmail;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;
use FOSSBilling\Core\SortOptions;

class QueuedEmailRepository extends EntityRepository
{
    /**
     * Build a QueryBuilder for the email queue listing (admin UI).
     *
     * Accepted keys in `$data`:
     *  - `id`        (int)     exact id match
     *  - `client_id` (int)     filter to one client
     *  - `status`    (string)  exact status match; `pending` includes legacy `unsent`
     *  - `recipient` (string)  LIKE on recipient
     *  - `subject`   (string)  LIKE on subject
     *  - `tries`     (int)     exact attempt count, 0 included
     *  - `date_from` (string)  Y-m-d, created_at lower bound
     *  - `date_to`   (string)  Y-m-d, created_at upper bound
     *
     * Empty and malformed values are ignored.
     */
    public function getSearchQueryBuilder(array $data = []): QueryBuilder
    {
        $qb = $this->createQueryBuilder('q');

        $id = filter_var($data['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id !== false) {
            $qb->andWhere('q.id = :id')
                ->setParameter('id', $id);
        }

        if (!empty($data['status'])) {
            // Rows queued before the pending status existed still read "unsent"; the cron sends both alike.
            $statuses = $data['status'] === QueuedEmail::STATUS_PENDING
                ? [QueuedEmail::STATUS_PENDING, QueuedEmail::STATUS_UNSENT]
                : [$data['status']];
            $qb->andWhere('q.status IN (:status)')
                ->setParameter('status', $statuses);
        }

        $recipient = is_string($data['recipient'] ?? null) ? trim($data['recipient']) : '';
        if ($recipient !== '') {
            $qb->andWhere('q.recipient LIKE :recipient')
                ->setParameter('recipient', '%' . $recipient . '%');
        }

        $subject = is_string($data['subject'] ?? null) ? trim($data['subject']) : '';
        if ($subject !== '') {
            $qb->andWhere('q.subject LIKE :subject')
                ->setParameter('subject', '%' . $subject . '%');
        }

        $tries = filter_var($data['tries'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($tries !== false) {
            $qb->andWhere('q.tries = :tries')
                ->setParameter('tries', $tries);
        }

        $dateFrom = $this->parseDate($data['date_from'] ?? null, '00:00:00');
        if ($dateFrom !== null) {
            $qb->andWhere('q.createdAt >= :date_from')
                ->setParameter('date_from', $dateFrom);
        }

        $dateTo = $this->parseDate($data['date_to'] ?? null, '23:59:59');
        if ($dateTo !== null) {
            $qb->andWhere('q.createdAt <= :date_to')
                ->setParameter('date_to', $dateTo);
        }

        if (!empty($data['client_id'])) {
            $qb->andWhere('q.clientId = :client_id')
                ->setParameter('client_id', (int) $data['client_id']);
        }

        $sort = SortOptions::fromArray($data, [
            'subject' => 'q.subject',
            'recipient' => 'q.recipient',
            'sender' => 'q.sender',
            'to_name' => 'q.toName',
            'status' => 'q.status',
            'priority' => 'q.priority',
            'tries' => 'q.tries',
            'created_at' => 'q.createdAt',
            'updated_at' => 'q.updatedAt',
            'id' => 'q.id',
        ]);
        if ($sort->isSorted()) {
            $qb->orderBy($sort->expression, $sort->direction);
            if ($sort->expression !== 'q.id') {
                $qb->addOrderBy('q.id', $sort->direction);
            }
        } else {
            $qb->orderBy('q.priority', \SortDirection::Descending);
            $qb->addOrderBy('q.id', \SortDirection::Ascending);
        }

        return $qb;
    }

    /**
     * Return the batch of pending queue items the cron should attempt to send.
     *
     * Items are ordered by priority (highest first) and by ID (FIFO within a
     * priority bucket). Includes legacy `unsent`, `pending`, and `failed`
     * status so that transient failures and pre-migration rows get attempted.
     *
     * @return QueuedEmail[]
     */
    public function findDueBatch(int $limit = 50): array
    {
        $qb = $this->createQueryBuilder('q')
            ->andWhere('q.status IN (:statuses)')
            ->setParameter('statuses', [QueuedEmail::STATUS_UNSENT, QueuedEmail::STATUS_PENDING, QueuedEmail::STATUS_FAILED])
            ->orderBy('q.priority', \SortDirection::Descending)
            ->addOrderBy('q.id', \SortDirection::Ascending);

        if ($limit > 0) {
            $qb->setMaxResults($limit);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * A `Y-m-d` date at the given time, or null for anything else, so a
     * malformed or impossible date (2026-02-30) is ignored rather than thrown.
     */
    private function parseDate(mixed $value, string $time): ?\DateTimeImmutable
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value . ' ' . $time);

        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }
}
