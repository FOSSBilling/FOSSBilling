<?php

declare(strict_types=1);

namespace Box\Mod\Client;

final class PasswordResetLifetime
{
    public const int DEFAULT_MINUTES = 15;

    public static function seconds(array $config): int
    {
        $minutes = filter_var($config['password_reset_lifetime_minutes'] ?? null, FILTER_VALIDATE_INT);

        return ($minutes !== false && $minutes >= 1 && $minutes <= 1440 ? $minutes : self::DEFAULT_MINUTES) * 60;
    }
}
