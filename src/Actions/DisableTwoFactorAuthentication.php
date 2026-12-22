<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\DisablesTwoFactorAuthentication;
use AnilcanCakir\MagicStarter\Support\SignInStamp;
use Illuminate\Auth\AuthenticationException;

class DisableTwoFactorAuthentication implements DisablesTwoFactorAuthentication
{
    /**
     * Disable two factor authentication for the user.
     *
     * @throws AuthenticationException When the account was claimed or reset while this ran.
     */
    public function disable(mixed $user): void
    {
        SignInStamp::guard($user, fn () => $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save());
    }
}
