<?php

namespace AnilcanCakir\MagicStarter\Support;

/**
 * Names a person's address, number or device in a cache or limiter key without spelling it.
 *
 * Keyed with the application key, because a plain hash of a phone number is found by hashing every number. The
 * value changes with that key, so use it only for entries that may be lost.
 */
final class KeyedHash
{
    public static function of(string $value): string
    {
        return hash_hmac('sha256', $value, (string) config('app.key'));
    }
}
