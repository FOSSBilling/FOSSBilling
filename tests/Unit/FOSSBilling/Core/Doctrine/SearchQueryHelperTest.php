<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use FOSSBilling\Core\Doctrine\SearchQueryHelper;

test('escapes LIKE wildcards and the escape character', function (): void {
    expect(SearchQueryHelper::escapeLike('100%_off! now'))->toBe('100!%!_off!! now');
});

test('escapeLike leaves plain text untouched', function (): void {
    expect(SearchQueryHelper::escapeLike('Invoice overdue'))->toBe('Invoice overdue');
});

test('likeContains wraps the escaped value in wildcards', function (): void {
    expect(SearchQueryHelper::likeContains('50% off_sale!'))->toBe('%50!% off!_sale!!%');
});

test('parseDate maps a Y-m-d date to the given time of day', function (): void {
    expect(SearchQueryHelper::parseDate('2026-12-01', '00:00:00')?->format('Y-m-d H:i:s'))->toBe('2026-12-01 00:00:00');
    expect(SearchQueryHelper::parseDate('2026-12-03', '23:59:59')?->format('Y-m-d H:i:s'))->toBe('2026-12-03 23:59:59');
});

test('parseDate ignores empty and malformed values', function (mixed $value): void {
    expect(SearchQueryHelper::parseDate($value, '00:00:00'))->toBeNull();
})->with([
    'empty string' => [''],
    'whitespace' => ['  '],
    'null' => [null],
    'array' => [['2026-12-01']],
    'wrong format' => ['03/12/2026'],
    'impossible date' => ['2026-02-30'],
    'datetime instead of date' => ['2026-12-01 00:00:00'],
]);

test('parseFlexibleDateTime accepts relative and absolute dates', function (): void {
    expect(SearchQueryHelper::parseFlexibleDateTime('2026-12-01', '00:00:00')?->format('Y-m-d H:i:s'))->toBe('2026-12-01 00:00:00');
    expect(SearchQueryHelper::parseFlexibleDateTime('2026-12-03', '23:59:59')?->format('Y-m-d H:i:s'))->toBe('2026-12-03 23:59:59');
    expect(SearchQueryHelper::parseFlexibleDateTime('-1 week', '00:00:00'))->toBeInstanceOf(DateTimeImmutable::class);
    expect(SearchQueryHelper::parseFlexibleDateTime('2026-01-15 14:30', '00:00:00')?->format('Y-m-d H:i:s'))->toBe('2026-01-15 14:30:00');
});

test('parseFlexibleDateTime ignores empty and unparsable values', function (mixed $value): void {
    expect(SearchQueryHelper::parseFlexibleDateTime($value, '00:00:00'))->toBeNull();
})->with([
    'empty string' => [''],
    'whitespace' => ['  '],
    'null' => [null],
    'array' => [['2026-12-01']],
    'garbage' => ['not a date at all !!!'],
    'impossible date' => ['2026-02-30'],
    'impossible date in prose' => ['February 30 2026'],
]);

test('parseTimestamp preserves valid input verbatim', function (): void {
    expect(SearchQueryHelper::parseTimestamp('2026-01-15'))->toBe(strtotime('2026-01-15'));
    expect(SearchQueryHelper::parseTimestamp('2026-01-15 14:30'))->toBe(strtotime('2026-01-15 14:30'));
    expect(SearchQueryHelper::parseTimestamp('yesterday'))->toBe(strtotime('yesterday'));
});

test('parseTimestamp rejects malformed and impossible dates', function (mixed $value): void {
    expect(SearchQueryHelper::parseTimestamp($value))->toBeNull();
})->with([
    'empty string' => [''],
    'null' => [null],
    'array' => [['2026-01-15']],
    'garbage' => ['not a date at all !!!'],
    'impossible date' => ['2026-02-30'],
    'impossible date in prose' => ['February 30 2026'],
]);
