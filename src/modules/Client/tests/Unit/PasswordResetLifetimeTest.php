<?php

declare(strict_types=1);

use Box\Mod\Client\PasswordResetLifetime;

test('password reset lifetime defaults to fifteen minutes', function (): void {
    expect(PasswordResetLifetime::seconds([]))->toBe(900);
});

test('password reset lifetime accepts a configured number of minutes', function (): void {
    expect(PasswordResetLifetime::seconds(['password_reset_lifetime_minutes' => '60']))->toBe(3600);
});

test('password reset lifetime rejects invalid values', function (mixed $value): void {
    expect(PasswordResetLifetime::seconds(['password_reset_lifetime_minutes' => $value]))->toBe(900);
})->with([0, -1, 1441, 'abc', '1.5']);

test('password reset lifetime exposes minutes and DI helpers', function (): void {
    expect(PasswordResetLifetime::minutes(['password_reset_lifetime_minutes' => '60']))->toBe(60)
        ->and(PasswordResetLifetime::minutes([]))->toBe(15)
        ->and(PasswordResetLifetime::minutesFromDi(null))->toBe(15)
        ->and(PasswordResetLifetime::secondsFromDi(null))->toBe(900);

    $di = new Pimple\Container();
    $di['mod_config'] = $di->protect(fn (string $name): array => ['password_reset_lifetime_minutes' => '30']);

    expect(PasswordResetLifetime::minutesFromDi($di))->toBe(30)
        ->and(PasswordResetLifetime::secondsFromDi($di))->toBe(1800);
});
