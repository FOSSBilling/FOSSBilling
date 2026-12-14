<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use FOSSBilling\Core\Api\DateTimeFormat;

test('uses the legacy API date-time format for supported inputs', function (DateTimeInterface|string|null $value, ?string $expected): void {
    expect(DateTimeFormat::format($value))->toBe($expected);
})->with([
    'date-time object with offset and microseconds' => [new DateTimeImmutable('2026-07-19T10:00:00.234567+05:30'), '2026-07-19 10:00:00'],
    'legacy date-time' => ['2026-07-19 10:00:00', '2026-07-19 10:00:00'],
    'raw SQL with microseconds' => ['2026-07-19 10:00:00.234567', '2026-07-19 10:00:00'],
    'ISO 8601 offset' => ['2026-07-19T10:00:00+05:30', '2026-07-19 10:00:00'],
    'ISO 8601 UTC' => ['2026-07-19T10:00:00Z', '2026-07-19 10:00:00'],
    'date only' => ['2026-07-19', '2026-07-19'],
    'legacy zero date' => ['0000-00-00 00:00:00', '0000-00-00 00:00:00'],
    'unrecognized historical value' => ['unknown', 'unknown'],
    'empty' => ['', ''],
    'null' => [null, null],
]);

test('formats only explicitly selected date-time fields without adding missing fields', function (): void {
    $row = [
        'created_at' => '2026-07-19 10:00:00.123456',
        'updated_at' => null,
        'description' => '2026-07-19T10:00:00Z',
        'config' => ['created_at' => '2026-07-19T10:00:00Z'],
    ];

    expect(DateTimeFormat::formatFields($row, 'created_at', 'updated_at', 'deleted_at'))
        ->toBe(array_replace($row, ['created_at' => '2026-07-19 10:00:00']));
});
