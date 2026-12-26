<?php

declare(strict_types=1);

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Affiliate\Repository;

use Box\Mod\Affiliate\Entity\AffiliateCommission;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;

/**
 * @extends EntityRepository<AffiliateCommission>
 */
class AffiliateCommissionRepository extends EntityRepository
{
    public function existsForAffiliateAndInvoiceItem(int $affiliateId, int $invoiceId, int $invoiceItemId): bool
    {
        return (int) $this->createQueryBuilder('c')
            ->select('COUNT(c.id)')
            ->andWhere('c.affiliateId = :affiliate_id')
            ->andWhere('c.invoiceId = :invoice_id')
            ->andWhere('c.invoiceItemId = :invoice_item_id')
            ->setParameter('affiliate_id', $affiliateId)
            ->setParameter('invoice_id', $invoiceId)
            ->setParameter('invoice_item_id', $invoiceItemId)
            ->getQuery()
            ->getSingleScalarResult() > 0;
    }

    /**
     * @return AffiliateCommission[]
     */
    public function findByInvoiceId(int $invoiceId): array
    {
        return $this->findBy(['invoiceId' => $invoiceId]);
    }

    /**
     * @return AffiliateCommission[]
     */
    public function findMaturePending(\DateTimeImmutable $now): array
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.status = :status')
            ->andWhere('c.availableAt IS NOT NULL')
            ->andWhere('c.availableAt <= :now')
            ->setParameter('status', AffiliateCommission::STATUS_PENDING)
            ->setParameter('now', $now)
            ->orderBy('c.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return AffiliateCommission[]
     */
    public function findApprovedUnpaidByAffiliateId(int $affiliateId): array
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.affiliateId = :affiliate_id')
            ->andWhere('c.status = :status')
            ->andWhere('c.payoutId IS NULL')
            ->setParameter('affiliate_id', $affiliateId)
            ->setParameter('status', AffiliateCommission::STATUS_APPROVED)
            ->orderBy('c.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return AffiliateCommission[]
     */
    public function findByPayoutId(int $payoutId): array
    {
        return $this->findBy(['payoutId' => $payoutId]);
    }

    public function sumAmountByAffiliateAndStatus(int $affiliateId, string $status, bool $onlyUnassigned = false): float
    {
        $qb = $this->createQueryBuilder('c')
            ->select('COALESCE(SUM(c.amount), 0)')
            ->andWhere('c.affiliateId = :affiliate_id')
            ->andWhere('c.status = :status')
            ->setParameter('affiliate_id', $affiliateId)
            ->setParameter('status', $status);

        if ($onlyUnassigned) {
            $qb->andWhere('c.payoutId IS NULL');
        }

        return round((float) $qb->getQuery()->getSingleScalarResult(), 4);
    }

    public function sumAmountByStatus(?string $status = null): float
    {
        $qb = $this->createQueryBuilder('c')
            ->select('COALESCE(SUM(c.amount), 0)');

        if ($status !== null) {
            $qb->andWhere('c.status = :status')
                ->setParameter('status', $status);
        }

        return round((float) $qb->getQuery()->getSingleScalarResult(), 4);
    }

    public function getSearchQueryBuilder(array $filter = []): QueryBuilder
    {
        $qb = $this->createQueryBuilder('c');

        if (!empty($filter['id'])) {
            $qb->andWhere('c.id = :id')
                ->setParameter('id', (int) $filter['id']);
        }

        if (!empty($filter['affiliate_id'])) {
            $qb->andWhere('c.affiliateId = :affiliate_id')
                ->setParameter('affiliate_id', (int) $filter['affiliate_id']);
        }

        if (!empty($filter['invoice_id'])) {
            $qb->andWhere('c.invoiceId = :invoice_id')
                ->setParameter('invoice_id', (int) $filter['invoice_id']);
        }

        if (!empty($filter['status'])) {
            $qb->andWhere('c.status = :status')
                ->setParameter('status', (string) $filter['status']);
        }

        if (!empty($filter['payout_id'])) {
            $qb->andWhere('c.payoutId = :payout_id')
                ->setParameter('payout_id', (int) $filter['payout_id']);
        }

        if (!empty($filter['search'])) {
            $qb->andWhere('c.description LIKE :search')
                ->setParameter('search', '%' . trim((string) $filter['search']) . '%');
        }

        $qb->orderBy('c.id', 'DESC');

        return $qb;
    }
}
