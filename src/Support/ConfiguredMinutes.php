<?php

namespace AnilcanCakir\MagicStarter\Support;

/**
 * Reads the token limits a host sets in minutes.
 */
final class ConfiguredMinutes
{
    /**
     * The value of `magic-starter.<key>`, or null when it sets no limit.
     *
     * Anything that is not a positive whole number of minutes sets none: null,
     * zero, an empty env var (it arrives as `""`) and a key a published config
     * predates.
     */
    public static function for(string $key): ?int
    {
        $value = config("magic-starter.{$key}");
        $minutes = is_numeric($value) ? (int) $value : 0;

        return $minutes > 0 ? $minutes : null;
    }
}
