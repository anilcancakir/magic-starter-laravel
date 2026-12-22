<?php

namespace AnilcanCakir\MagicStarter\Actions\Concerns;

use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Support\RequestLocaleDetector;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Attributes of an account created without a password, by a social sign-in or a
 * one-time code.
 */
trait BuildsPasswordlessAccounts
{
    /**
     * Build the new user's attributes.
     *
     * Locale and timezone are written only when the feature that ships their
     * column is on, matching `CreateUser`.
     *
     * @param  Request  $request  read for the new user's locale and timezone
     * @return array<string, mixed>
     */
    private function passwordlessAttributes(
        ?string $name,
        ?string $email,
        bool $emailVerified,
        Request $request,
    ): array {
        $defaults = config('magic-starter.defaults', []);

        $attributes = [
            'name' => $this->accountName($name, $email),
            'email' => $email,
            'password' => null,
            'email_verified_at' => $emailVerified ? now() : null,
        ];

        if (Features::hasExtendedProfileFeatures()) {
            $attributes['locale'] = RequestLocaleDetector::detectLocale($request)
                ?? ($defaults['locale'] ?? 'en');
        }

        if (Features::hasTimezoneOrExtendedProfileFeatures()) {
            $attributes['timezone'] = RequestLocaleDetector::detectTimezone($request)
                ?? ($defaults['timezone'] ?? 'UTC');
        }

        return $attributes;
    }

    /**
     * The given name, else the address's local part, because the `name` column is required.
     */
    private function accountName(?string $name, ?string $email): string
    {
        $name = trim((string) $name);

        if ($name !== '') {
            return $name;
        }

        $localPart = Str::before((string) $email, '@');

        return $localPart !== '' ? $localPart : 'User';
    }
}
