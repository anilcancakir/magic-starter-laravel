<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Actions\Concerns\PromotesGuests;
use AnilcanCakir\MagicStarter\Contracts\UpdatesUserPasswords;
use AnilcanCakir\MagicStarter\Support\SignInStamp;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

/**
 * Default password update action with current-password verification.
 */
class UpdateUserPassword implements UpdatesUserPasswords
{
    use PromotesGuests;

    /**
     * Validate and update the given user's password.
     *
     * @param  Authenticatable  $user  The user whose password to update.
     * @param  array<string, mixed>  $input  The password data.
     *
     * @throws AuthenticationException When the account was claimed or reset while this ran.
     */
    public function update(Authenticatable $user, array $input): void
    {
        $isGuestWithoutPassword = (bool) ($user->is_guest ?? false) && empty($user->password);

        $rules = [
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ];

        if (! $isGuestWithoutPassword) {
            $rules['current_password'] = ['required', 'string'];
        }

        Validator::make($input, $rules)->after(function ($validator) use ($user, $input, $isGuestWithoutPassword): void {
            if (! $isGuestWithoutPassword && ! Hash::check((string) $input['current_password'], (string) $user->password)) {
                $validator->errors()->add(
                    'current_password',
                    __('magic-starter::auth.password.current_incorrect'),
                );
            }
        })->validate();

        $password = Hash::make($input['password']);

        // In one transaction: a guest with a password and an address would
        // still open to its device id.
        SignInStamp::guard($user, function () use ($user, $password): void {
            $user->update([
                'password' => $password,
            ]);

            $this->promoteQualifyingGuest($user->fresh());
        });
    }
}
