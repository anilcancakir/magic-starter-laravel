<?php

namespace AnilcanCakir\MagicStarter\Support;

use DateTimeInterface;
use Illuminate\Support\Facades\URL;

/**
 * Builds the link of a mail that proves an address: the client's verify page when a frontend URL is configured, the
 * signed API route otherwise.
 */
final class VerificationUrl
{
    /**
     * The client page replays `id`, `hash`, `expires` and `signature` against the
     * API route. The signature is RELATIVE (path and expiry, not host), matching
     * the route's `signed:relative`: the mail goes out from whichever host the
     * request came in on, and the staff panel resends from its own, so an
     * absolute signature bound the link to a host the client never calls. The
     * link used to keep the API path and swap only the host, which sent the
     * customer to `<client>/api/v1/email/verify/...`, a path no client serves.
     *
     * @param  mixed  $id  The user's primary key.
     * @param  string  $hash  What the route checks the link by.
     */
    public static function to(mixed $id, string $hash, DateTimeInterface $expiresAt): string
    {
        // 1. Sign the API route's path and expiry.
        $parameters = [
            'id' => $id,
            'hash' => $hash,
        ];
        $signedPath = URL::temporarySignedRoute(
            'verification.verify',
            $expiresAt,
            $parameters,
            absolute: false,
        );

        // 2. Without a client, the API answers the link itself.
        $frontendUrl = FrontendUrl::baseOrNull();

        if ($frontendUrl === null) {
            return url($signedPath);
        }

        // 3. Hand the client what it needs to replay the signed request.
        parse_str((string) parse_url($signedPath, PHP_URL_QUERY), $signature);

        return $frontendUrl . '/auth/verify-email?' . http_build_query([
            ...$parameters,
            'expires' => $signature['expires'],
            'signature' => $signature['signature'],
        ]);
    }
}
