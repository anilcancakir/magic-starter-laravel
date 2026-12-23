<?php

namespace AnilcanCakir\MagicStarter\Support;

use Illuminate\Support\Facades\Cache;

/**
 * The network addresses a right one-time code was entered from, per recipient.
 *
 * Only somebody who reads the recipient's messages can enter one, so such an
 * address asks for codes on a share of its own ({@see OtpDayLimit}). It is kept
 * whether or not an account holds the recipient, in the cache alone: the latest
 * five addresses, hashed, each for thirty days from its last right code.
 */
final class KnownOtpSenders
{
    private const SECONDS = 30 * 86400;

    private const MAX_ADDRESSES = 5;

    /**
     * @param  'email'|'phone'  $channel
     * @param  string  $recipient  A phone number in E.164 format or a lower-cased email address.
     * @param  string  $ip  The address the right code came from.
     */
    public static function remember(string $channel, string $recipient, string $ip): void
    {
        $key = self::key(KeyedHash::of($channel . '|' . $recipient));
        $address = KeyedHash::of(NetworkAddress::key($ip));

        // Two right codes at one moment may lose one address, which costs it only its share.
        $addresses = [$address => now()->getTimestamp() + self::SECONDS] + self::live($key);

        Cache::put($key, array_slice($addresses, 0, self::MAX_ADDRESSES, true), self::SECONDS);
    }

    /**
     * @param  string  $recipient  The recipient as a limiter key, hashed: channel, `|` and address.
     * @param  string  $sender  The sender as {@see NetworkAddress::key()} reads it.
     */
    public static function has(string $recipient, string $sender): bool
    {
        return array_key_exists(KeyedHash::of($sender), self::live(self::key($recipient)));
    }

    /**
     * The addresses not yet expired by their hash, the latest first.
     *
     * @return array<string, int>
     */
    private static function live(string $key): array
    {
        $now = now()->getTimestamp();

        return array_filter(
            (array) Cache::get($key, []),
            static fn (int $expiresAt): bool => $expiresAt > $now,
        );
    }

    private static function key(string $recipient): string
    {
        return 'magic-starter-otp-known|' . $recipient;
    }
}
