<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Servicedomain\Api;

use Box\Mod\Servicedomain\Entity\Tld;
use FOSSBilling\Core\Utils\Normalizer;
use FOSSBilling\Core\Validation\Api\RequiredParams;

/**
 * Domain service management.
 */
class Guest extends \FOSSBilling\Core\Api\AbstractApi
{
    /**
     * Get configured TLDs which can be ordered. Shows only enabled TLDs.
     *
     * @optional bool $allow_register - filter by registration flag. Recognized truthy values (1, true, '1', 'true', 'yes', 'on') show only registrable TLDs; recognized falsy values (0, false, '0', 'false', 'no', 'off', '') show only non-registrable ones. Unrecognized values behave as truthy; omit to disable filtering
     * @optional bool $allow_transfer - filter by transfer flag. Recognized truthy values (1, true, '1', 'true', 'yes', 'on') show only transferable TLDs; recognized falsy values (0, false, '0', 'false', 'no', 'off', '') show only non-transferable ones. Unrecognized values behave as truthy; omit to disable filtering
     *
     * @return array - list of TLDs
     */
    public function tlds($data = []): array
    {
        $allow_register = $data['allow_register'] ?? null;
        $allow_transfer = $data['allow_transfer'] ?? null;

        $criteria = ['active' => true];

        if ($allow_register !== null) {
            $criteria['allowRegister'] = Normalizer::normalizeBoolean($allow_register, true);
        }

        if ($allow_transfer !== null) {
            $criteria['allowTransfer'] = Normalizer::normalizeBoolean($allow_transfer, true);
        }

        $tlds = $this->getDi()['em']->getRepository(Tld::class)->findBy($criteria, ['id' => 'ASC']);
        $result = [];
        foreach ($tlds as $model) {
            $result[] = $this->getService()->tldToApiArray($model);
        }

        return $result;
    }

    /**
     * Get TLD pricing information.
     *
     * @return array
     */
    #[RequiredParams(['tld' => 'TLD is missing'])]
    public function pricing($data)
    {
        $model = $this->getService()->tldFindOneByTld($data['tld']);
        if (!$model instanceof Tld) {
            throw new \FOSSBilling\Core\Exception\InformationException('TLD not found');
        }

        if (!$model->isActive()) {
            throw new \FOSSBilling\Core\Exception\InformationException('TLD is not active.');
        }

        return $this->getService()->tldToApiArray($model);
    }

    /**
     * Check if domain is available for registration. Domain registrar must be
     * configured in order to get correct results.
     *
     * @return true
     */
    #[RequiredParams([
        'tld' => 'TLD is missing',
        'sld' => 'SLD is missing',
    ])]
    public function check($data): bool
    {
        $this->getDi()['rate_limiter']->consumeOrThrow('domain_lookup_ip', $this->getIp());

        $sld = (string) $data['sld'];
        $validator = $this->getDi()['validator'];
        if (!$validator->isSldValid($sld)) {
            throw new \FOSSBilling\Core\Exception\InformationException('Domain :domain is invalid', [':domain' => $sld]);
        }

        $tld = $this->getService()->tldFindOneByTld($data['tld']);
        if (!$tld instanceof Tld) {
            throw new \FOSSBilling\Core\Exception\InformationException('Domain availability could not be determined. TLD is not configured.');
        }
        if (!$tld->isActive()) {
            throw new \FOSSBilling\Core\Exception\InformationException('Domain availability could not be determined. TLD is not active.');
        }

        if (!$this->getService()->isDomainAvailable($tld, $sld)) {
            throw new \FOSSBilling\Core\Exception\InformationException('Domain is not available.');
        }

        return true;
    }

    /**
     * Check if domain can be transferred. Domain registrar must be
     * configured in order to get correct results.
     *
     * @return true
     */
    #[RequiredParams([
        'tld' => 'TLD is missing',
        'sld' => 'SLD is missing',
    ])]
    public function can_be_transferred($data): bool
    {
        $this->getDi()['rate_limiter']->consumeOrThrow('domain_lookup_ip', $this->getIp());

        $tld = $this->getService()->tldFindOneByTld($data['tld']);
        if (!$tld instanceof Tld) {
            throw new \FOSSBilling\Core\Exception\InformationException('TLD is not configured.');
        }
        if (!$tld->isActive()) {
            throw new \FOSSBilling\Core\Exception\InformationException('TLD is not active.');
        }
        if (!$this->getService()->canBeTransferred($tld, $data['sld'])) {
            throw new \FOSSBilling\Core\Exception\InformationException('Domain cannot be transferred.');
        }

        return true;
    }
}
