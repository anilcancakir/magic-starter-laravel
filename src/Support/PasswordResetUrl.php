<?php

namespace AnilcanCakir\MagicStarter\Support;

use SensitiveParameter;

/**
 * Builds the link of a password reset mail: the client's reset page, or this host's without a frontend URL.
 */
final class PasswordResetUrl
{
    public static function to(string $email, #[SensitiveParameter] string $token): string
    {
        // Was `config('magic-starter.frontend_url', config('app.frontend_url'))`,
        // whose fallback never fired: the key is PRESENT and empty rather than
        // missing, and Laravel's default argument only covers missing. So a
        // blank env produced the RELATIVE `/auth/reset-password?token=...`, and
        // a locked-out customer could not get back in from the mail.
        $frontendUrl = FrontendUrl::baseOrNull() ?? rtrim(url('/'), '/');

        // Encoded, because a `+` in the address would reach the client as a space.
        return "{$frontendUrl}/auth/reset-password?" . http_build_query([
            'token' => $token,
            'email' => $email,
        ], '', '&', PHP_QUERY_RFC3986);
    }
}
