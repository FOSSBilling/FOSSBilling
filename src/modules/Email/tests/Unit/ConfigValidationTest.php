<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 */

use Box\Mod\Email\Service;
use FOSSBilling\Core\Exception\InformationException;

test('validateConfig accepts network custom DSNs when the custom mailer is selected', function (string $dsn): void {
    $service = new Service();

    expect(fn () => $service->validateConfig(['mailer' => 'custom', 'custom_dsn' => $dsn]))
        ->not->toThrow(InformationException::class);
})->with([
    'null' => ['null://null'],
    'smtp' => ['smtp://user:pass@smtp.example.com:587'],
    'smtps' => ['smtps://smtp.example.com:465'],
    'sendgrid' => ['sendgrid://apikey@default'],
]);

test('validateConfig ignores a stale custom DSN when another mailer is selected', function (): void {
    $service = new Service();

    expect(fn () => $service->validateConfig([
        'mailer' => 'smtp',
        'smtp_host' => 'smtp.example.com',
        'custom_dsn' => 'sendmail://default?command=/bin/sh -t',
    ]))->not->toThrow(InformationException::class);
});

test('validateConfig allows saving custom mailer without a DSN', function (?string $dsn): void {
    $service = new Service();

    $config = ['mailer' => 'custom'];
    if ($dsn !== null) {
        $config['custom_dsn'] = $dsn;
    }

    expect(fn () => $service->validateConfig($config))->not->toThrow(InformationException::class);
})->with([
    'missing' => [null],
    'empty' => [''],
    'whitespace' => ['   '],
]);

test('validateConfig rejects local command transports', function (): void {
    $service = new Service();

    expect(fn () => $service->validateConfig(['mailer' => 'custom', 'custom_dsn' => 'sendmail://default']))
        ->toThrow(InformationException::class);
});

test('validateConfig rejects a non-string custom DSN', function (): void {
    $service = new Service();

    expect(fn () => $service->validateConfig(['mailer' => 'custom', 'custom_dsn' => ['sendmail://default']]))
        ->toThrow(InformationException::class);
});
