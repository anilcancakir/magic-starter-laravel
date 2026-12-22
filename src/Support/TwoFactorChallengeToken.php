<?php

namespace AnilcanCakir\MagicStarter\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * The encrypted `two_factor_token` that stands between the first and the second factor.
 *
 * The endpoint and its limiter read it in one place, so both judge a token the same way.
 */
final class TwoFactorChallengeToken
{
    /**
     * @param  array{user_id: int|string, expires_at: int, stamp: string, ...}  $payload  `stamp` is the user's {@see SignInStamp}.
     */
    public static function issue(array $payload): string
    {
        return Crypt::encryptString((string) json_encode($payload));
    }

    /**
     * The payload, or null for a token this app did not encrypt.
     *
     * A value the app encrypted for something else decrypts too: it reads as an
     * expired challenge that names nobody.
     *
     * @return array{user_id: int|string|null, expires_at: int, stamp: string|null, ...}|null
     */
    public static function read(#[\SensitiveParameter] string $token): ?array
    {
        try {
            $payload = json_decode(Crypt::decryptString($token), true);
        } catch (DecryptException) {
            return null;
        }

        $payload = is_array($payload) ? $payload : [];
        $userId = $payload['user_id'] ?? null;
        $expiresAt = $payload['expires_at'] ?? null;
        $stamp = $payload['stamp'] ?? null;

        return [
            ...$payload,
            'user_id' => is_int($userId) || is_string($userId) ? $userId : null,
            'expires_at' => is_int($expiresAt) ? $expiresAt : 0,
            'stamp' => is_string($stamp) ? $stamp : null,
        ];
    }

    /**
     * @param  array{expires_at: int, ...}  $payload
     */
    public static function hasExpired(array $payload): bool
    {
        return now()->timestamp > $payload['expires_at'];
    }
}
