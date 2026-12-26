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

use Box\Mod\Affiliate\Service;
use FOSSBilling\Core\Container\InjectionAwareInterface;
use FOSSBilling\Core\Http\App;
use Symfony\Component\HttpFoundation\Response;

class Client implements InjectionAwareInterface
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

    public function register(App &$app): void
    {
        $app->get('/affiliate', 'get_index', [], static::class);
        $app->get('/affiliate/ref/:code', 'get_ref', ['code' => '[A-Za-z0-9_-]+'], static::class);
    }

    public function get_index(App $app): string
    {
        $this->di['is_client_logged'];

        return $app->render('mod_affiliate_index');
    }

    public function get_ref(App $app, string $code): Response
    {
        /** @var Service $service */
        $service = $this->di['mod_service']('affiliate');
        $request = $this->di['request'];

        $ip = (string) ($request->getClientIp() ?? '');
        $userAgent = $request->headers->get('User-Agent');
        $referrer = $request->headers->get('Referer');
        $landingUrl = $request->getRequestUri();
        $requestedTarget = $request->query->get('to');

        $service->trackClick(
            $code,
            $ip,
            is_string($userAgent) ? $userAgent : null,
            is_string($referrer) ? $referrer : null,
            is_string($landingUrl) ? $landingUrl : null
        );

        $redirectUrl = $service->getRedirectTarget(is_string($requestedTarget) ? $requestedTarget : null);

        return $app->redirectUrl($redirectUrl, 302);
    }
}
