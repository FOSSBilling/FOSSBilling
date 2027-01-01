<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace FOSSBilling\Core\Api;

final class DateTimeFormat
{
    private const string FORMAT = 'Y-m-d H:i:s';

    /**
     * Serialize a known API date-time field at second precision, preserving its wall-clock time.
     * Historic empty or unrecognized values are passed through for compatibility.
     *
     * @return ($value is null ? null : string)
     */
    public static function format(\DateTimeInterface|string|null $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format(self::FORMAT);
        }

        // Strip fractional seconds and offsets from preformatted date-times.
        if ($value !== null && preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?$/D', $value, $parts)) {
            return $parts[1] . ' ' . $parts[2];
        }

        return $value;
    }

    /** Format the named date-time columns of a raw response row. */
    public static function formatFields(array $row, string ...$fields): array
    {
        foreach ($fields as $field) {
            if (isset($row[$field])) {
                $row[$field] = self::format($row[$field]);
            }
        }

        return $row;
    }
}
