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
use Box\Mod\Affiliate\Entity\AffiliatePayout;
use Box\Mod\Affiliate\Entity\AffiliateReferral;
use Box\Mod\Affiliate\Service;
use Box\Mod\Client\Entity\Client as ClientEntity;
use FOSSBilling\Core\Api\AbstractApi;
use FOSSBilling\Core\Exception\InformationException;
use FOSSBilling\Core\Pagination\Options;

class Client extends AbstractApi
{
    public function get(): array
    {
        $service = $this->getAffiliateService();
        $clientId = $this->getClientId();
        $affiliate = $service->getAffiliateRepository()->findOneByClientId($clientId);
        $config = $service->getConfig();

        return [
            'enrolled' => $affiliate instanceof Affiliate,
            'affiliate' => $affiliate instanceof Affiliate ? $service->toAffiliateApiArray($affiliate, true) : null,
            'program' => [
                'enabled' => $service->isEnabled(),
                'auto_approve' => in_array(strtolower((string) $config['auto_approve']), ['1', 'true', 'yes', 'on'], true),
                'commission_type' => (string) $config['commission_type'],
                'commission_value' => (float) $config['commission_value'],
                'commission_recurring' => in_array(strtolower((string) $config['commission_recurring']), ['1', 'true', 'yes', 'on'], true),
                'commission_delay_days' => (int) $config['commission_delay_days'],
                'minimum_payout' => (float) $config['minimum_payout'],
                'cookie_lifetime_days' => (int) $config['cookie_lifetime_days'],
                'allow_credit_payout' => in_array(strtolower((string) $config['allow_credit_payout']), ['1', 'true', 'yes', 'on'], true),
                'allow_manual_payout' => in_array(strtolower((string) $config['allow_manual_payout']), ['1', 'true', 'yes', 'on'], true),
                'payout_mode' => (string) ($config['payout_mode'] ?? 'builtin'),
                'payout_contact_url' => $service->getPayoutContactUrl(),
                'currency' => $service->getBaseCurrencyCode(),
                'terms_text' => (string) ($config['terms_text'] ?? ''),
            ],
        ];
    }

    public function enroll(array $data = []): array
    {
        $service = $this->getAffiliateService();
        $affiliate = $service->enrollClient($this->getClientId(), [
            'payout_method' => $data['payout_method'] ?? null,
            'payout_details' => $data['payout_details'] ?? null,
        ], false);

        return $service->toAffiliateApiArray($affiliate, true);
    }

    public function update_payout_settings(array $data = []): bool
    {
        $service = $this->getAffiliateService();
        if (!$service->isEnabled()) {
            throw new InformationException('The affiliate program is currently disabled.');
        }

        $affiliate = $this->requireOwnAffiliate();
        $service->updateAffiliate($affiliate, [
            'payout_method' => $data['payout_method'] ?? null,
            'payout_details' => $data['payout_details'] ?? null,
        ], false);

        return true;
    }

    public function referral_get_list(array $data = []): array
    {
        $affiliate = $this->requireOwnAffiliate();
        $service = $this->getAffiliateService();
        $data['affiliate_id'] = $affiliate->getId();

        return $this->getDi()['pager']->paginateMappedQuery(
            $service->getReferralRepository()->getSearchQueryBuilder($data),
            Options::fromArray($data),
            static fn (AffiliateReferral $referral): array => $service->toReferralApiArray($referral, true)
        );
    }

    public function commission_get_list(array $data = []): array
    {
        $affiliate = $this->requireOwnAffiliate();
        $service = $this->getAffiliateService();
        $data['affiliate_id'] = $affiliate->getId();

        return $this->getDi()['pager']->paginateMappedQuery(
            $service->getCommissionRepository()->getSearchQueryBuilder($data),
            Options::fromArray($data),
            $service->toCommissionApiArray(...)
        );
    }

    public function payout_get_list(array $data = []): array
    {
        $affiliate = $this->requireOwnAffiliate();
        $service = $this->getAffiliateService();
        $data['affiliate_id'] = $affiliate->getId();

        return $this->getDi()['pager']->paginateMappedQuery(
            $service->getPayoutRepository()->getSearchQueryBuilder($data),
            Options::fromArray($data),
            static fn (AffiliatePayout $payout): array => $payout->toApiArray()
        );
    }

    public function payout_request(array $data = []): array
    {
        $affiliate = $this->requireOwnAffiliate();
        $method = (string) ($data['method'] ?? $affiliate->getPayoutMethod() ?? Affiliate::PAYOUT_METHOD_CREDIT);
        $details = isset($data['payout_details']) ? (string) $data['payout_details'] : null;

        $payout = $this->getAffiliateService()->requestPayout($affiliate, $method, $details);

        return $payout->toApiArray();
    }

    public function banner_get_list(): array
    {
        $affiliate = $this->requireOwnAffiliate();

        return $this->getAffiliateService()->getBanners(true, $affiliate);
    }

    private function getAffiliateService(): Service
    {
        /** @var Service $service */
        $service = $this->getService();

        return $service;
    }

    private function getClientId(): int
    {
        $identity = $this->getIdentity();
        if ($identity instanceof ClientEntity) {
            return (int) $identity->getId();
        }

        throw new InformationException('Client identity not found.');
    }

    private function requireOwnAffiliate(): Affiliate
    {
        $affiliate = $this->getAffiliateService()->getAffiliateRepository()->findOneByClientId($this->getClientId());
        if (!$affiliate instanceof Affiliate) {
            throw new InformationException('You are not enrolled in the affiliate program.');
        }

        return $affiliate;
    }
}
