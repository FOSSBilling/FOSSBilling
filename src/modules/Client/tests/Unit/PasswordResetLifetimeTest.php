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
