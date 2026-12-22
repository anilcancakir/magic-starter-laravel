<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Actions\Concerns\PromotesGuests;
use AnilcanCakir\MagicStarter\Contracts\SetsUserPasswords;
use AnilcanCakir\MagicStarter\Social\SocialSignInRefused;
use AnilcanCakir\MagicStarter\Support\SignInStamp;
use AnilcanCakir\MagicStarter\Support\UserPassword;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

/**
 * Default action writing a password-less account's first password.
 */
class SetUserPassword implements SetsUserPasswords
{
    use PromotesGuests;

    /**
     * Validate and save the user's first password.
     *
     * @param  array<string, mixed>  $input  `password` and `password_confirmation`
     *
     * @throws SocialSignInRefused
     * @throws AuthenticationException When the account was claimed or reset while this ran.
     */
    public function set(Authenticatable $user, array $input): void
    {
        // 1. The same rules as a password change, minus the current password
        //    there is none of.
        Validator::make($input, [
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ])->validate();

        SignInStamp::guard($user, function (Model&Authenticatable $locked) use ($input): void {
            // 2. Read the password under a row lock, so of two concurrent first
            //    passwords exactly one lands and the other is refused.
            if (UserPassword::isSet($locked)) {
                throw new SocialSignInRefused('password_already_set');
            }

            // 3. Hash and save.
            $locked->update([
                'password' => Hash::make((string) $input['password']),
            ]);

            // 4. A guest with an address is an account from here. In the same
            //    transaction: with a password set, no retry would reach this.
            $this->promoteQualifyingGuest($locked);
        });
    }
}
