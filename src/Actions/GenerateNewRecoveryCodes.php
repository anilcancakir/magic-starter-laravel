<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\GeneratesNewRecoveryCodes;
use AnilcanCakir\MagicStarter\Support\SignInStamp;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class GenerateNewRecoveryCodes implements GeneratesNewRecoveryCodes
{
    /**
     * Generate new recovery codes for the user.
     *
     * @return array<int, string>
     *
     * @throws AuthenticationException When the account was claimed or reset while this ran.
     */
    public function generate(mixed $user): array
    {
        $codes = Collection::times(
            (int) config('magic-starter.two_factor.recovery_codes_count', 8),
            fn () => Str::random(10) . '-' . Str::random(10),
        )->toArray();

        SignInStamp::guard($user, fn () => $user->forceFill([
            'two_factor_recovery_codes' => encrypt(json_encode($codes)),
        ])->save());

        return $codes;
    }
}
