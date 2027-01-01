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

use Box\Mod\Email\Entity\ActivityClientEmail;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;
use FOSSBilling\Core\Doctrine\SearchQueryHelper;
use FOSSBilling\Core\SortOptions;

class ActivityClientEmailRepository extends EntityRepository
{
    /**
     * Build a QueryBuilder for the per-client email history listing.
     *
     * Accepted keys in `$data`:
     *  - `id`        (int)     exact id match
     *  - `client_id` (int)     filter to one client
     *  - `sender`    (string)  LIKE on sender (`%`, `_` and the escape
     *    character are matched literally)
     *  - `recipient` (string)  LIKE on recipients (same escaping as `sender`)
     *  - `subject`   (string)  LIKE on subject (same escaping as `sender`)
     *  - `search`    (string)  LIKE on subject, sender, recipients, or content
     *    (same escaping as `sender`)
     *  - `date_from` (string)  Y-m-d, created_at lower bound
     *  - `date_to`   (string)  Y-m-d, created_at upper bound
     *
     * Empty and malformed values are ignored.
     */
    public function getSearchQueryBuilder(array $data = []): QueryBuilder
    {
        // Excludes the attachment_content blob: list responses only need has_attachment
        // (derived from attachmentName), and hydrating every PDF for a page of results
        // would pull megabytes into memory just to render a list.
        $qb = $this->createQueryBuilder('e')
            ->select('partial e.{id, clientId, sender, recipients, subject, contentHtml, contentText, attachmentName, attachmentMime, createdAt, updatedAt}');

        if (!empty($data['id'])) {
            $id = filter_var($data['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id !== false) {
                $qb->andWhere('e.id = :id')
                    ->setParameter('id', $id);
            }
        }

        if (!empty($data['client_id'])) {
            $clientId = filter_var($data['client_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($clientId !== false) {
                $qb->andWhere('e.clientId = :client_id')
                    ->setParameter('client_id', $clientId);
            }
        }

        $sender = is_string($data['sender'] ?? null) ? trim($data['sender']) : '';
        if ($sender !== '') {
            $qb->andWhere('e.sender LIKE :sender ESCAPE \'!\'')
                ->setParameter('sender', SearchQueryHelper::likeContains($sender));
        }

        $recipient = is_string($data['recipient'] ?? null) ? trim($data['recipient']) : '';
        if ($recipient !== '') {
            $qb->andWhere('e.recipients LIKE :recipient ESCAPE \'!\'')
                ->setParameter('recipient', SearchQueryHelper::likeContains($recipient));
        }

        $subject = is_string($data['subject'] ?? null) ? trim($data['subject']) : '';
        if ($subject !== '') {
            $qb->andWhere('e.subject LIKE :subject ESCAPE \'!\'')
                ->setParameter('subject', SearchQueryHelper::likeContains($subject));
        }

        $search = is_string($data['search'] ?? null) ? trim($data['search']) : '';
        if ($search !== '') {
            $qb->andWhere('(e.subject LIKE :search ESCAPE \'!\' OR e.sender LIKE :search ESCAPE \'!\' OR e.recipients LIKE :search ESCAPE \'!\' OR e.contentText LIKE :search ESCAPE \'!\' OR e.contentHtml LIKE :search ESCAPE \'!\')')
                ->setParameter('search', SearchQueryHelper::likeContains($search));
        }

        $dateFrom = SearchQueryHelper::parseDate($data['date_from'] ?? null, '00:00:00');
        if ($dateFrom !== null) {
            $qb->andWhere('e.createdAt >= :date_from')
                ->setParameter('date_from', $dateFrom);
        }

        $dateTo = SearchQueryHelper::parseDate($data['date_to'] ?? null, '23:59:59');
        if ($dateTo !== null) {
            $qb->andWhere('e.createdAt <= :date_to')
                ->setParameter('date_to', $dateTo);
        }

        $sort = SortOptions::fromArray($data, [
            'id' => 'e.id',
            'sender' => 'e.sender',
            'recipient' => 'e.recipients',
            'subject' => 'e.subject',
            'created_at' => 'e.createdAt',
            'updated_at' => 'e.updatedAt',
        ]);
        if ($sort->isSorted()) {
            $qb->orderBy($sort->expression, $sort->direction);
            if ($sort->expression !== 'e.id') {
                $qb->addOrderBy('e.id', $sort->direction);
            }
        } else {
            $qb->orderBy('e.id', \SortDirection::Descending);
        }

        return $qb;
    }

    /**
     * Find a single email owned by the given client.
     */
    public function findOneForClientById(int $clientId, int $id): ?ActivityClientEmail
    {
        return $this->findOneBy(['id' => $id, 'clientId' => $clientId]);
    }

    /**
     * Find a single email by id, throwing if it does not exist.
     */
    public function findOneByIdOrFail(int $id): ActivityClientEmail
    {
        $email = $this->find($id);
        if (!$email instanceof ActivityClientEmail) {
            throw new \FOSSBilling\Core\Exception\InformationException('Email not found');
        }

        return $email;
    }

    /**
     * Find a single email owned by the given client, throwing if it does not exist.
     */
    public function findOneForClientByIdOrFail(int $clientId, int $id): ActivityClientEmail
    {
        $email = $this->findOneForClientById($clientId, $id);
        if (!$email instanceof ActivityClientEmail) {
            throw new \FOSSBilling\Core\Exception\InformationException('Email not found');
        }

        return $email;
    }

    /**
     * @return ActivityClientEmail[]
     */
    public function findByClientId(int $clientId): array
    {
        return $this->findBy(['clientId' => $clientId]);
    }

    /**
     * Delete every email log row belonging to a client in a single query.
     *
     * Returns the number of deleted rows.
     */
    public function deleteByClientId(int $clientId): int
    {
        return (int) $this->getEntityManager()->createQueryBuilder()
            ->delete(ActivityClientEmail::class, 'e')
            ->where('e.clientId = :client_id')
            ->setParameter('client_id', $clientId)
            ->getQuery()
            ->execute();
    }
}
