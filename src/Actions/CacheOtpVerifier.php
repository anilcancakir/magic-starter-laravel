<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\VerifiesOtpCodes;
use AnilcanCakir\MagicStarter\Support\KeyedHash;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use SensitiveParameter;

/**
 * OTP verifier implementation using the system cache.
 *
 * A code passes once and is dead after twice `otp.max_guesses` wrong guesses.
 * The routes give one address `otp.max_guesses` per code, so nobody burns the
 * code of somebody else alone. Both rules rest on one cache write each, never
 * on a read followed by a write, so requests racing on one code cannot pass it
 * twice or guess past the limit where the store increments and adds atomically
 * (Redis, Memcached, database); the file store does not.
 */
class CacheOtpVerifier implements VerifiesOtpCodes
{
    /**
     * How long a sent code can be verified, in seconds.
     */
    public const TTL_SECONDS = 300;

    /**
     * The cache key a recipient's current code is stored under.
     *
     * The recipient is hashed: a key turns up in logs and traces, and an email may be longer than a store's key.
     *
     * @param  string  $recipient  A phone number in E.164 format or a lower-cased email address.
     */
    public static function key(string $recipient): string
    {
        return 'otp_' . KeyedHash::of($recipient);
    }

    /**
     * The cache key of the random id of a recipient's latest send, which names its guess limit.
     *
     * It outlives a used code on purpose: the limiter shows its count, and one
     * that restarted with the use would tell a stranger that an account exists.
     *
     * @param  string  $recipient  A phone number in E.164 format or a lower-cased email address.
     */
    public static function sendKey(string $recipient): string
    {
        return self::key($recipient) . '_send';
    }

    /**
     * Verify an OTP code for a recipient.
     *
     * @param  string  $recipient  A phone number in E.164 format or a lower-cased email address.
     * @param  string  $code  The OTP code to verify.
     * @return bool True if verification succeeds, false otherwise.
     */
    public function verify(string $recipient, #[SensitiveParameter] string $code): bool
    {
        $key = self::key($recipient);
        $storedCode = Cache::get($key);

        if (! is_string($storedCode)) {
            return false;
        }

        // 1. Take a guess before comparing, so parallel guesses share one count.
        //    It is counted per code: a newly sent one starts from zero.
        $attempt = KeyedHash::of($recipient . '|' . $storedCode);
        $guesses = RateLimiter::hit('otp_guesses_' . $attempt, self::TTL_SECONDS);

        if ($guesses > 2 * (int) config('magic-starter.otp.max_guesses', 5)) {
            return false;
        }

        if (! hash_equals($storedCode, $code)) {
            return false;
        }

        // 2. Only one request can add the marker, so only one spends the code.
        if (! Cache::add('otp_spent_' . $attempt, true, self::TTL_SECONDS)) {
            return false;
        }

        // 3. A code sent since the read above is another one, and stays.
        if (Cache::get($key) === $storedCode) {
            Cache::forget($key);
        }

        return true;
    }
}
