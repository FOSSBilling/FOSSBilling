<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

// cspell:ignore Crème Straße strasse ß Όροι Χρήσης oroi chreses Привет мир privet ０

use FOSSBilling\Core\Utils\Str;

test('slugs transliterate letters outside ASCII', function (string $title, string $slug): void {
    expect(Str::slug($title))->toBe($slug);
})->with([
    'ASCII is unchanged' => ['Terms of Service!', 'terms-of-service'],
    'accents' => ['Café Crème', 'cafe-creme'],
    'German sharp s' => ['Straße', 'strasse'],
    'Greek' => ['Όροι Χρήσης', 'oroi-chreses'],
    'Cyrillic' => ['Привет мир', 'privet-mir'],
]);

test('slugs preserve a transliterated zero', function (): void {
    expect(Str::slug('０'))->toBe('0');
});

test('slugs are capped at 255 characters', function (string $title, string $expected): void {
    expect(Str::slug($title))->toBe($expected);
})->with([
    'long ASCII' => [str_repeat('a', 300), str_repeat('a', 255)],
    'transliteration expansion' => [str_repeat('ß', 200), str_repeat('s', 255)],
    'trailing hyphen' => [str_repeat('a', 254) . ' b', str_repeat('a', 254)],
]);
