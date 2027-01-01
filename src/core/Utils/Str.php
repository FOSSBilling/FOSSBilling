<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace FOSSBilling\Core\Utils;

final class Str
{
    private const int MAX_SLUG_LENGTH = 255;

    public static function slug(string $str): string
    {
        // Without this, every byte outside ASCII is stripped and a Greek or Cyrillic title gets an empty slug.
        $transliterated = transliterator_transliterate('Any-Latin; Latin-ASCII', $str);
        if ($transliterated !== false) {
            $str = $transliterated;
        }

        $str = strtolower(trim($str));
        $str = preg_replace('/[^a-z0-9-]/', '-', $str);
        $str = preg_replace('/-+/', '-', (string) $str);
        $str = trim((string) $str, '-');

        // Transliteration can expand input (e.g. ß -> ss); stay within VARCHAR(255).
        return rtrim(substr($str, 0, self::MAX_SLUG_LENGTH), '-');
    }

    public static function toCamelCase(string $str, bool $capitalizeFirstChar = false): ?string
    {
        if ($capitalizeFirstChar) {
            $str[0] = strtoupper($str[0]);
        }
        $func = fn ($c): string => strtoupper($c[1]);

        return preg_replace_callback('/-([a-z])/', $func, $str);
    }

    public static function fromCamelCase(string $str): ?string
    {
        $str[0] = strtolower($str[0]);
        $func = fn ($c): string => '-' . strtolower($c[1]);

        return preg_replace_callback('/([A-Z])/', $func, $str);
    }
}
