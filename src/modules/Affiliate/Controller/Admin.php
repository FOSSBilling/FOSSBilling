<?php

declare(strict_types=1);

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Affiliate\Controller;

use FOSSBilling\Core\Container\InjectionAwareInterface;
use FOSSBilling\Core\Http\App;

class Admin implements InjectionAwareInterface
{
    protected ?\Pimple\Container $di = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function fetchNavigation(): array
    {
        return [
            'subpages' => [
                [
                    'location' => 'products',
                    'index' => 140,
                    'label' => __trans('Affiliates'),
                    'uri' => $this->di['url']->adminLink('affiliate'),
                    'class' => '',
                ],
            ],
        ];
    }

    public function register(App &$app): void
    {
        $app->get('/affiliate', 'get_index', [], static::class);
        $app->get('/affiliate/manage/:id', 'get_manage', ['id' => '[0-9]+'], static::class);
    }

    public function get_index(App $app): string
    {
        $this->di['is_admin_logged'];
        $this->di['mod_service']('Staff')->checkPermissionsAndThrowException('affiliate', 'view');

        return $app->render('mod_affiliate_index');
    }

    public function get_manage(App $app, string $id): string
    {
        $this->di['is_admin_logged'];
        $this->di['mod_service']('Staff')->checkPermissionsAndThrowException('affiliate', 'view');
        $api = $this->di['api_admin'];
        $affiliate = $api->affiliate_get(['id' => (int) $id]);

        return $app->render('mod_affiliate_manage', ['affiliate' => $affiliate]);
    }
}
