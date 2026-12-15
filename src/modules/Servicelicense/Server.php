<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Servicelicense;

use Box\Mod\Servicelicense\Entity\ServiceLicense;
use FOSSBilling\Core\Api\DateTimeFormat;

class Server implements \FOSSBilling\Core\Container\InjectionAwareInterface
{
    private array $_result = [
        'licensed_to' => null,
        'created_at' => null,
        'expires_at' => null,
        'valid' => false,
    ];

    protected ?\Pimple\Container $di = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function process($data): array
    {
        $data = is_array($data) ? $data : (json_decode($data ?? '', true) ?: []);

        if (empty($data)) {
            throw new \LogicException('Invalid request. Parameters missing?', 1000);
        }

        if (!isset($data['license']) || empty($data['license'])) {
            throw new \LogicException('License key is not present in call', 1001);
        }

        $service = $this->di['mod_service']('servicelicense');
        $model = $this->di['em']->getRepository(ServiceLicense::class)->findByLicenseKey($data['license']);

        if (!$model instanceof ServiceLicense) {
            throw new \LogicException('Your license key is invalid.', 1005);
        }

        $model->setPingedAt(new \DateTimeImmutable());
        $this->di['em']->flush();

        if (!isset($data['host']) || empty($data['host'])) {
            throw new \LogicException('Host key is not present in call', 1002);
        }

        if (!isset($data['version']) || empty($data['version'])) {
            throw new \LogicException('Version key is not present in call', 1003);
        }

        if (!isset($data['path']) || empty($data['path'])) {
            throw new \LogicException('Path key is not present in call', 1004);
        }

        $ip = $this->di['request']->getClientIp();
        $host = $data['host'];
        $version = $data['version'];
        $path = $data['path'];

        if (!$service->isLicenseActive($model)) {
            throw new \LogicException('License is not active', 1006);
        }

        if (!$service->isValidIp($model, $ip)) {
            throw new \LogicException(sprintf('Ip "%s" is not allowed for this license', $ip), 1007);
        }

        if (!$service->isValidHost($model, $host)) {
            throw new \LogicException(sprintf('Host "%s" is not allowed for this license', $host), 1008);
        }

        if (!$service->isValidVersion($model, $version)) {
            throw new \LogicException(sprintf('Version "%s" is invalid for this license', $version), 1009);
        }

        if (!$service->isValidPath($model, $path)) {
            throw new \LogicException(sprintf('Software install path "%s" is invalid for this license', $path), 1010);
        }

        $this->_result['licensed_to'] = $service->getOwnerName($model);
        $this->_result['created_at'] = DateTimeFormat::format($model->getCreatedAt());
        $this->_result['expires_at'] = $service->getExpirationDate($model);
        $this->_result['valid'] = true;

        $array = $service->getAdditionalParams($model, $data);
        if (!empty($array)) {
            foreach ($array as $k => $v) {
                $this->_result[$k] = $v;
            }
        }

        return $this->_result;
    }
}
