<?php

declare(strict_types=1);

namespace Box\Mod\Client;

final class PasswordResetLifetime
{
    public const int DEFAULT_MINUTES = 15;

    public const int MAX_MINUTES = 1440;

    public static function minutes(array $config): int
    {
        $minutes = filter_var($config['password_reset_lifetime_minutes'] ?? null, FILTER_VALIDATE_INT);

        return $minutes !== false && $minutes >= 1 && $minutes <= self::MAX_MINUTES ? $minutes : self::DEFAULT_MINUTES;
    }

    public static function seconds(array $config): int
    {
        return self::minutes($config) * 60;
    }

    public static function minutesFromDi(mixed $di): int
    {
        $config = [];
        if (is_object($di) && isset($di['mod_config'])) {
            $resolved = $di['mod_config']('client');
            $config = is_array($resolved) ? $resolved : [];
        }

        return self::minutes($config);
    }

    public static function secondsFromDi(mixed $di): int
    {
        return self::minutesFromDi($di) * 60;
    }
}
