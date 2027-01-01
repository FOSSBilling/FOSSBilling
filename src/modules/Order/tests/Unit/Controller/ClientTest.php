<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use Box\Mod\Order\Controller\Client;
use FOSSBilling\Core\Exception\InformationException;
use FOSSBilling\Core\Http\App;

use function Tests\Helpers\container;

test('get configure product keeps existing id links working', function (): void {
    $controller = new Client();
    $di = container();
    $product = ['id' => 7, 'type' => 'custom'];

    $apiGuest = Mockery::mock();
    $apiGuest->shouldReceive('product_get')->once()->with(['id' => '7'])->andReturn($product);
    $apiGuest->shouldReceive('system_template_exists')->once()->with(['file' => 'mod_servicecustom_order.html.twig'])->andReturn(false);
    $di['api_guest'] = $apiGuest;
    $controller->setDi($di);

    $app = Mockery::mock(App::class);
    $app->shouldReceive('render')->once()->with('mod_order_product', ['product' => $product])->andReturn('rendered');

    expect($controller->get_configure_product($app, '7'))->toBe('rendered');
});

test('get configure product falls back to a numeric slug when no matching id exists', function (): void {
    $controller = new Client();
    $di = container();
    $product = ['id' => 9, 'type' => 'custom'];

    $apiGuest = Mockery::mock();
    $apiGuest->shouldReceive('product_get')->once()->with(['id' => '2026'])->andThrow(new InformationException('Product not found'));
    $apiGuest->shouldReceive('product_get')->once()->with(['slug' => '2026'])->andReturn($product);
    $apiGuest->shouldReceive('system_template_exists')->once()->with(['file' => 'mod_servicecustom_order.html.twig'])->andReturn(false);
    $di['api_guest'] = $apiGuest;
    $controller->setDi($di);

    $app = Mockery::mock(App::class);
    $app->shouldReceive('render')->once()->with('mod_order_product', ['product' => $product])->andReturn('rendered');

    expect($controller->get_configure_product($app, '2026'))->toBe('rendered');
});
