<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace FOSSBilling\Core\Doctrine;

/**
 * Shared input handling for Doctrine search listings (`getSearchQueryBuilder()`).
 *
 * Every admin list filter that turns user input into a `LIKE` pattern must
 * escape it with {@see self::escapeLike()} and declare `ESCAPE '!'` on each
 * `LIKE` in the DQL, so `%`, `_` and the escape character match literally:
 *
 *     $qb->andWhere('e.subject LIKE :subject ESCAPE \'!\'')
 *        ->setParameter('subject', SearchQueryHelper::likeContains($subject));
 */
final class SearchQueryHelper
{
    /**
     * Escape character used by {@see self::escapeLike()}.
     *
     * `!` is used instead of the SQL-default backslash so neither the DQL
     * string literal nor any platform's string handling needs extra quoting.
     */
    public const string LIKE_ESCAPE = '!';

    /**
     * Escape a user-supplied value for use inside a LIKE pattern.
     *
     * `%`, `_` and the {@see self::LIKE_ESCAPE escape character} itself are
     * prefixed with it so they match literally; every LIKE using its result
     * must declare `ESCAPE '!'`.
     */
    public static function escapeLike(string $value): string
    {
        $escape = self::LIKE_ESCAPE;

        return str_replace(
            [$escape, '%', '_'],
            [$escape . $escape, $escape . '%', $escape . '_'],
            $value
        );
    }

    /**
     * Wrap an escaped value in `%...%` for a "contains" LIKE search.
     */
    public static function likeContains(string $value): string
    {
        return '%' . self::escapeLike($value) . '%';
    }

    /**
     * A `Y-m-d` date at the given time, or null for anything else, so a
     * malformed or impossible date (2026-02-30) is ignored rather than thrown.
     */
    public static function parseDate(mixed $value, string $time): ?\DateTimeImmutable
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value . ' ' . $time);

        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }

    /**
     * A date-time from freeform user input, or null when it cannot be parsed.
     *
     * Unlike {@see self::parseDate()}, this accepts anything PHP's date parser
     * understands (including relative formats such as `-1 week`), for the few
     * filters whose API documents strtotime-parsable input. Anything else —
     * including arrays, blank strings and impossible dates — is ignored
     * rather than thrown.
     */
    public static function parseFlexibleDateTime(mixed $value, string $time): ?\DateTimeImmutable
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        $value = trim($value);

        // Calendar dates are always validated strictly so an impossible date
        // like 2026-02-30 is rejected instead of rolling over into March.
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            return self::parseDate($value, $time);
        }

        // Try the day-boundary default first, preserving the previous behavior
        // for date-only and relative inputs; fall back to the raw input so an
        // explicit time like "2026-01-15 14:30" is honored instead of dropped.
        // Rollover warnings (e.g. February 30) reject the candidate.
        foreach ([$value . ' ' . $time, $value] as $candidate) {
            try {
                $parsed = new \DateTimeImmutable($candidate);
            } catch (\Exception) {
                continue;
            }

            $errors = \DateTimeImmutable::getLastErrors();
            if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
                continue;
            }

            return $parsed;
        }

        return null;
    }

    /**
     * A Unix timestamp from freeform user input, or null when it cannot be parsed.
     *
     * Y-m-d input is validated strictly so an impossible date like 2026-02-30
     * is rejected instead of rolling over into March; anything else goes
     * through PHP's date parser (with rollover warnings rejected) so relative
     * dates keep working. Time-of-day input is preserved verbatim.
     */
    public static function parseTimestamp(mixed $value): ?int
    {
        if (!is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            return self::parseDate($value, '00:00:00')?->getTimestamp();
        }

        try {
            $parsed = new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }

        $errors = \DateTimeImmutable::getLastErrors();
        if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
            return null;
        }

        return $parsed->getTimestamp();
    }
}
