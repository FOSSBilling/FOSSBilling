<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use Box\Mod\Cron\Service;
use Doctrine\DBAL\DriverManager;
use FOSSBilling\Config;

use function Tests\Helpers\container;

class CronServiceApiDouble
{
    public ?string $method = null;
    public mixed $params = null;
    public array $methods = [];
    public ?string $throwOn = null;

    public function __call(string $method, array $arguments): void
    {
        $this->method = $method;
        $this->params = $arguments[0] ?? null;
        $this->methods[] = $method;
        if ($method === $this->throwOn) {
            throw new RuntimeException("Failed to run {$method}");
        }
    }
}

test('getDi returns dependency injection container', function (): void {
    $di = container();
    $service = new Service();
    $service->setDi($di);
    $getDi = $service->getDi();
    expect($getDi)->toEqual($di);
});

test('getCronInfo formats the last execution timestamp', function (): void {
    $systemServiceMock = Mockery::mock(Box\Mod\System\Service::class);
    $systemServiceMock->shouldReceive('getParamValue')
        ->once()->with('last_cron_exec')->andReturn('2026-07-19 10:00:00.123456');

    $di = container();
    $di['mod_service'] = $di->protect(fn ($name): Mockery\MockInterface => $systemServiceMock);
    $service = new Service();
    $service->setDi($di);

    expect($service->getCronInfo())->toHaveKey('last_cron_exec', '2026-07-19 10:00:00');
});

test('getLastExecutionTime returns string timestamp', function (): void {
    $systemServiceMock = Mockery::mock(Box\Mod\System\Service::class);
    $systemServiceMock->shouldReceive('getParamValue')
        ->atLeast()->once()
        ->andReturn('2012-12-12 12:12:12');

    $di = container();
    $di['mod_service'] = $di->protect(fn ($name): Mockery\MockInterface => $systemServiceMock);
    $service = new Service();
    $service->setDi($di);

    $result = $service->getLastExecutionTime();
    expect($result)->toBeString();
});

test('isLate returns boolean indicating if cron execution is late', function (): void {
    $serviceMock = Mockery::mock(Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $serviceMock->shouldReceive('getLastExecutionTime')
        ->atLeast()->once()
        ->andReturn(date('Y-m-d H:i:s'));

    $result = $serviceMock->isLate();
    expect($result)->toBeBool();
    expect($result)->toBeFalse();
});

test('exec passes empty array when cron task has no params', function (): void {
    $service = new Service();
    $api = new CronServiceApiDouble();

    $method = new ReflectionMethod(Service::class, '_exec');
    ob_start();
    $method->invoke($service, $api, 'invoice_batch_pay_with_credits');
    ob_end_clean();

    expect($api->method)->toBe('invoice_batch_pay_with_credits');
    expect($api->params)->toBe([]);
});

test('session cleanup removes expired sessions even without a creation timestamp', function (): void {
    $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

    try {
        $connection->executeStatement('CREATE TABLE session (id TEXT PRIMARY KEY, modified_at INTEGER, created_at INTEGER)');
        $now = time();
        $maxAge = $now - Config::getProperty('security.session_lifespan', 7200);
        $sessions = [
            ['id' => 'expired-single-request', 'modified_at' => $maxAge - 60, 'created_at' => null],
            ['id' => 'active-single-request', 'modified_at' => $now, 'created_at' => null],
            ['id' => 'expired-idle', 'modified_at' => $maxAge - 60, 'created_at' => $now],
            ['id' => 'expired-age', 'modified_at' => $now, 'created_at' => $maxAge - 60],
            ['id' => 'active', 'modified_at' => $now, 'created_at' => $now],
            ['id' => 'legacy-expired', 'modified_at' => null, 'created_at' => $maxAge - 60],
        ];
        foreach ($sessions as $session) {
            $connection->insert('session', $session);
        }

        $db = Mockery::mock(Box_Database::class);
        $db->shouldReceive('exec')->once()->andReturnUsing(
            function (string $sql, array $params) use ($connection): int {
                $bindings = [];
                foreach ($params as $name => $value) {
                    $bindings[ltrim($name, ':')] = $value;
                }

                return $connection->executeStatement($sql, $bindings);
            },
        );
        $di = container();
        $di['db'] = $db;
        $service = new Service();
        $service->setDi($di);

        $removed = (new ReflectionMethod(Service::class, 'clearOldSessions'))->invoke($service);

        expect($removed)->toBe(4)
            ->and($connection->fetchFirstColumn('SELECT id FROM session ORDER BY id'))
            ->toBe(['active', 'active-single-request']);
    } finally {
        $connection->close();
    }
});

test('runCrons isolates failures in core batch tasks', function (string $failedTask): void {
    $updateFinalization = Mockery::mock();
    $updateFinalization->shouldReceive('isRequired')->once()->andReturnFalse();

    $eventsManager = Mockery::mock('\\Box_EventManager');
    $eventsManager->shouldReceive('fire')->twice();

    $systemService = Mockery::mock(Box\Mod\System\Service::class);
    $systemService->shouldReceive('setParamValue')
        ->once()
        ->with('last_cron_exec', Mockery::type('string'), true);

    $db = Mockery::mock('\\Box_Database');
    $db->shouldReceive('exec')->once()->andReturn(0);

    $api = new CronServiceApiDouble();
    $api->throwOn = $failedTask;
    $di = container();
    $di['api_system'] = $api;
    $di['db'] = $db;
    $di['events_manager'] = $eventsManager;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['mod_service'] = $di->protect(fn (): Mockery\MockInterface => $systemService);
    $di['update_finalization'] = $updateFinalization;

    $service = new Service();
    $service->setDi($di);

    ob_start();
    $result = $service->runCrons();
    ob_end_clean();

    $positions = array_flip($api->methods);
    expect($result)->toBeFalse()
        ->and($positions['invoice_batch_generate'])
        ->toBeLessThan($positions['invoice_batch_send_reminders'])
        ->and($positions['invoice_batch_send_reminders'])
        ->toBeLessThan($positions['invoice_batch_invoke_due_event'])
        ->and($api->methods)->toContain('email_batch_sendmail');
})->with([
    'invoice generation' => 'invoice_batch_generate',
    'invoice reminders' => 'invoice_batch_send_reminders',
    'invoice due events' => 'invoice_batch_invoke_due_event',
    'order suspension' => 'order_batch_suspend_expired',
    'order cancellation' => 'order_batch_cancel_suspended',
    'order cancellation (unpaid)' => 'order_batch_cancel_unpaid',
    'support ticket auto-close' => 'support_batch_ticket_auto_close',
    'password reminder expiry' => 'client_batch_expire_password_reminders',
    'cart expiry' => 'cart_batch_expire',
    'email queue' => 'email_batch_sendmail',
]);

test('runCrons restores the previous cron context when update finalization interrupts execution', function (): void {
    $updateFinalization = Mockery::mock()->shouldIgnoreMissing();
    $updateFinalization->shouldReceive('isRequired')->once()->andReturn(true);

    $di = container();
    $di['update_finalization'] = $updateFinalization;

    $service = new Service();
    $service->setDi($di);

    try {
        $service->runCrons();
    } catch (FOSSBilling\InformationException) {
        // Expected: update finalization is pending, cron tasks are skipped.
    }

    expect(isset($di['is_cron']))->toBeFalse();
});
