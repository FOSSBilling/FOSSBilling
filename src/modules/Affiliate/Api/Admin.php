<?php

declare(strict_types=1);

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Affiliate\Api;

use Box\Mod\Affiliate\Entity\Affiliate;
use Box\Mod\Affiliate\Entity\AffiliateCommission;
use Box\Mod\Affiliate\Entity\AffiliatePayout;
use Box\Mod\Affiliate\Entity\AffiliateReferral;
use Box\Mod\Affiliate\Service;
use FOSSBilling\Core\Api\AbstractApi;
use FOSSBilling\Core\Exception\InformationException;
use FOSSBilling\Core\Pagination\Options;
use FOSSBilling\Core\Validation\Api\RequiredParams;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class Admin extends AbstractApi
{
    public function get_overview(): array
    {
        $this->checkPermissions('affiliate', 'view');

        return $this->getAffiliateService()->getAdminOverviewStats();
    }

    public function get_list(array $data = []): array
    {
        $this->checkPermissions('affiliate', 'view');

        $service = $this->getAffiliateService();
        $qb = $service->getAffiliateRepository()->getSearchQueryBuilder($data);

        return $this->getDi()['pager']->paginateMappedQuery(
            $qb,
            Options::fromArray($data),
            static fn (Affiliate $affiliate): array => $service->toAffiliateApiArray($affiliate, true)
        );
    }

    #[RequiredParams(['id' => 'Affiliate ID was not passed'])]
    public function get(array $data): array
    {
        $this->checkPermissions('affiliate', 'view');

        $affiliate = $this->requireAffiliate((int) $data['id']);

        return $this->getAffiliateService()->toAffiliateApiArray($affiliate, true);
    }

    #[RequiredParams(['client_id' => 'Client ID was not passed'])]
    public function create(array $data): int
    {
        $this->checkPermissions('affiliate', 'manage_affiliates');

        $affiliate = $this->getAffiliateService()->enrollClient((int) $data['client_id'], $data, true);
        $this->getDi()['logger']->info('Created affiliate #{id} for client #{client_id}', [
            'id' => $affiliate->getId(),
            'client_id' => $affiliate->getClientId(),
        ]);

        return (int) $affiliate->getId();
    }

    #[RequiredParams(['id' => 'Affiliate ID was not passed'])]
    public function update(array $data): bool
    {
        $this->checkPermissions('affiliate', 'manage_affiliates');

        $affiliate = $this->requireAffiliate((int) $data['id']);
        $this->getAffiliateService()->updateAffiliate($affiliate, $data, true);
        $this->getDi()['logger']->info('Updated affiliate #{id}', ['id' => $affiliate->getId()]);

        return true;
    }

    #[RequiredParams(['id' => 'Affiliate ID was not passed'])]
    public function delete(array $data): bool
    {
        $this->checkPermissions('affiliate', 'manage_affiliates');

        $affiliate = $this->requireAffiliate((int) $data['id']);
        $id = $affiliate->getId();
        $this->getAffiliateService()->deleteAffiliate($affiliate);
        $this->getDi()['logger']->info('Deleted affiliate #{id}', ['id' => $id]);

        return true;
    }

    public function referral_get_list(array $data = []): array
    {
        $this->checkPermissions('affiliate', 'view');

        $service = $this->getAffiliateService();
        $qb = $service->getReferralRepository()->getSearchQueryBuilder($data);

        return $this->getDi()['pager']->paginateMappedQuery(
            $qb,
            Options::fromArray($data),
            static fn (AffiliateReferral $referral): array => $service->toReferralApiArray($referral, false)
        );
    }

    public function commission_get_list(array $data = []): array
    {
        $this->checkPermissions('affiliate', 'view');

        $service = $this->getAffiliateService();
        $qb = $service->getCommissionRepository()->getSearchQueryBuilder($data);

        return $this->getDi()['pager']->paginateMappedQuery(
            $qb,
            Options::fromArray($data),
            $service->toCommissionApiArray(...)
        );
    }

    #[RequiredParams([
        'affiliate_id' => 'Affiliate ID was not passed',
        'amount' => 'Commission amount was not passed',
    ])]
    public function commission_create(array $data): int
    {
        $this->checkPermissions('affiliate', 'manage_commissions');

        $affiliate = $this->requireAffiliate((int) $data['affiliate_id']);
        $commission = $this->getAffiliateService()->createManualCommission(
            $affiliate,
            (float) $data['amount'],
            (string) ($data['description'] ?? 'Manual commission adjustment'),
            (string) ($data['status'] ?? AffiliateCommission::STATUS_APPROVED)
        );

        $this->getDi()['logger']->info('Created manual affiliate commission #{id} for affiliate #{affiliate_id}', [
            'id' => $commission->getId(),
            'affiliate_id' => $affiliate->getId(),
        ]);

        return (int) $commission->getId();
    }

    #[RequiredParams([
        'id' => 'Commission ID was not passed',
        'status' => 'Commission status was not passed',
    ])]
    public function commission_update_status(array $data): bool
    {
        $this->checkPermissions('affiliate', 'manage_commissions');

        $service = $this->getAffiliateService();
        $commission = $service->getCommissionRepository()->find((int) $data['id']);
        if (!$commission instanceof AffiliateCommission) {
            throw new InformationException('Affiliate commission not found.');
        }

        $service->updateCommissionStatus($commission, (string) $data['status']);
        $this->getDi()['logger']->info('Updated affiliate commission #{id} status to {status}', [
            'id' => $commission->getId(),
            'status' => $commission->getStatus(),
        ]);

        return true;
    }

    public function commission_mature(): int
    {
        $this->checkPermissions('affiliate', 'manage_commissions');

        return $this->getAffiliateService()->maturePendingCommissions();
    }

    public function payout_get_list(array $data = []): array
    {
        $this->checkPermissions('affiliate', 'view');

        $service = $this->getAffiliateService();
        $qb = $service->getPayoutRepository()->getSearchQueryBuilder($data);

        return $this->getDi()['pager']->paginateMappedQuery(
            $qb,
            Options::fromArray($data),
            $service->toPayoutApiArray(...)
        );
    }

    #[RequiredParams(['affiliate_id' => 'Affiliate ID was not passed'])]
    public function payout_create(array $data): int
    {
        $this->checkPermissions('affiliate', 'manage_payouts');

        $affiliate = $this->requireAffiliate((int) $data['affiliate_id']);
        $method = (string) ($data['method'] ?? $affiliate->getPayoutMethod() ?? Affiliate::PAYOUT_METHOD_MANUAL);
        $markPaid = !isset($data['mark_paid']) || in_array(strtolower((string) $data['mark_paid']), ['1', 'true', 'yes', 'on'], true);

        $payout = $this->getAffiliateService()->adminCreatePayout(
            $affiliate,
            $method,
            isset($data['payout_details']) ? (string) $data['payout_details'] : null,
            $markPaid,
            isset($data['transaction_reference']) ? (string) $data['transaction_reference'] : null,
            isset($data['admin_note']) ? (string) $data['admin_note'] : null,
            false
        );

        $this->getDi()['logger']->info('Admin created affiliate payout #{id} for affiliate #{affiliate_id}', [
            'id' => $payout->getId(),
            'affiliate_id' => $affiliate->getId(),
        ]);

        return (int) $payout->getId();
    }

    #[RequiredParams(['id' => 'Payout ID was not passed'])]
    public function payout_mark_paid(array $data): bool
    {
        $this->checkPermissions('affiliate', 'manage_payouts');

        $payout = $this->requirePayout((int) $data['id']);
        $this->getAffiliateService()->markPayoutPaid(
            $payout,
            isset($data['transaction_reference']) ? (string) $data['transaction_reference'] : null,
            isset($data['admin_note']) ? (string) $data['admin_note'] : null
        );
        $this->getDi()['logger']->info('Marked affiliate payout #{id} as paid', ['id' => $payout->getId()]);

        return true;
    }

    #[RequiredParams(['id' => 'Payout ID was not passed'])]
    public function payout_reject(array $data): bool
    {
        $this->checkPermissions('affiliate', 'manage_payouts');

        $payout = $this->requirePayout((int) $data['id']);
        $this->getAffiliateService()->rejectPayout(
            $payout,
            isset($data['admin_note']) ? (string) $data['admin_note'] : null
        );
        $this->getDi()['logger']->info('Rejected affiliate payout #{id}', ['id' => $payout->getId()]);

        return true;
    }

    public function banner_get_list(): array
    {
        $this->checkPermissions('affiliate', 'view');

        return $this->getAffiliateService()->getBanners(false);
    }

    #[RequiredParams(['title' => 'Banner title was not passed'])]
    public function banner_create(array $data): int
    {
        $this->checkPermissions('affiliate', 'manage_affiliates');

        $id = $this->getAffiliateService()->createBanner($data);
        $this->getDi()['logger']->info('Created affiliate banner #{id}', ['id' => $id]);

        return $id;
    }

    #[RequiredParams(['id' => 'Banner ID was not passed'])]
    public function banner_update(array $data): bool
    {
        $this->checkPermissions('affiliate', 'manage_affiliates');

        $this->getAffiliateService()->updateBanner((int) $data['id'], $data);
        $this->getDi()['logger']->info('Updated affiliate banner #{id}', ['id' => (int) $data['id']]);

        return true;
    }

    #[RequiredParams(['id' => 'Banner ID was not passed'])]
    public function banner_delete(array $data): bool
    {
        $this->checkPermissions('affiliate', 'manage_affiliates');

        $this->getAffiliateService()->deleteBanner((int) $data['id']);
        $this->getDi()['logger']->info('Deleted affiliate banner #{id}', ['id' => (int) $data['id']]);

        return true;
    }

    public function banner_upload_image(): array
    {
        $this->checkPermissions('affiliate', 'manage_affiliates');

        $file = $this->getDi()['request']->files->get('banner_file');
        if (!$file instanceof UploadedFile) {
            throw new InformationException('No banner image file was uploaded.');
        }

        $result = $this->getAffiliateService()->uploadBannerImage($file);
        $this->getDi()['logger']->info('Uploaded affiliate banner image: {url}', ['url' => $result['image_url']]);

        return $result;
    }

    private function getAffiliateService(): Service
    {
        /** @var Service $service */
        $service = $this->getService();

        return $service;
    }

    private function requireAffiliate(int $id): Affiliate
    {
        $affiliate = $this->getAffiliateService()->getAffiliateRepository()->find($id);
        if (!$affiliate instanceof Affiliate) {
            throw new InformationException('Affiliate not found.');
        }

        return $affiliate;
    }

    private function requirePayout(int $id): AffiliatePayout
    {
        $payout = $this->getAffiliateService()->getPayoutRepository()->find($id);
        if (!$payout instanceof AffiliatePayout) {
            throw new InformationException('Affiliate payout not found.');
        }

        return $payout;
    }
}
