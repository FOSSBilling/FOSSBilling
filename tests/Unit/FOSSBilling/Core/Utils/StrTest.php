<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

// cspell:ignore Crème Straße strasse Όροι Χρήσης oroi chreses Привет мир privet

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
