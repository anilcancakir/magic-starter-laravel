<?php

namespace AnilcanCakir\MagicStarter\Support;

/**
 * The numbers of the `device_code` config block, each read as a positive int.
 *
 * Laravel merges a published config one level deep, so a host's `device_code` block replaces the shipped one whole
 * and every key it leaves out reads as null. Cast to int that is 0: a code that expires at once, a poll with no
 * spacing, no backoff, a token expired on arrival. A missing, null or non-positive value therefore falls back to the
 * shipped default.
 */
final class DeviceCodeConfig
{
    /**
     * Seconds a code pair lives.
     */
    public static function codeTtl(): int
    {
        return self::positive('code_ttl', 600);
    }

    /**
     * Seconds a device is told to keep between polls.
     */
    public static function interval(): int
    {
        return self::positive('interval', 5);
    }

    /**
     * Seconds added to the interval for a poll that came too early.
     */
    public static function slowDownStep(): int
    {
        return self::positive('slow_down_step', 5);
    }

    /**
     * Minutes the minted token lives (ninety days by default).
     */
    public static function tokenLifetimeMinutes(): int
    {
        return self::positive('token_lifetime_minutes', 129600);
    }

    private static function positive(string $key, int $default): int
    {
        $value = (int) config('magic-starter.device_code.' . $key);

        return $value > 0 ? $value : $default;
    }
}
