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

use Box\Mod\Affiliate\Service;
use FOSSBilling\Core\Api\AbstractApi;

class Guest extends AbstractApi
{
    public function is_enabled(): bool
    {
        return $this->getAffiliateService()->isEnabled();
    }

    public function get_program_info(): array
    {
        $service = $this->getAffiliateService();
        $config = $service->getConfig();

        return [
            'enabled' => $service->isEnabled(),
            'commission_type' => (string) $config['commission_type'],
            'commission_value' => (float) $config['commission_value'],
            'commission_recurring' => in_array(strtolower((string) $config['commission_recurring']), ['1', 'true', 'yes', 'on'], true),
            'minimum_payout' => (float) $config['minimum_payout'],
            'cookie_lifetime_days' => (int) $config['cookie_lifetime_days'],
            'currency' => $service->getBaseCurrencyCode(),
            'terms_text' => (string) ($config['terms_text'] ?? ''),
        ];
    }

    private function getAffiliateService(): Service
    {
        /** @var Service $service */
        $service = $this->getService();

        return $service;
    }
}
