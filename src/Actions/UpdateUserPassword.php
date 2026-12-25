<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Actions\Concerns\PromotesGuests;
use AnilcanCakir\MagicStarter\Contracts\RevokesApiTokens;
use AnilcanCakir\MagicStarter\Contracts\UpdatesUserPasswords;
use AnilcanCakir\MagicStarter\Enums\DeviceCodeStatus;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Models\DeviceCode;
use AnilcanCakir\MagicStarter\Support\PendingEmail;
use AnilcanCakir\MagicStarter\Support\SignInStamp;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Default password update action with current-password verification.
 */
class UpdateUserPassword implements UpdatesUserPasswords
{
    use PromotesGuests;

    /**
     * Validate and update the given user's password.
     *
     * With `pending-email` on, a change leaves only the session that made it.
     *
     * @param  Authenticatable  $user  The user whose password to update.
     * @param  array<string, mixed>  $input  The password data.
     *
     * @throws AuthenticationException When the account was claimed or reset while this ran, or, with
     *                                 `pending-email` on, its password was changed.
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

        if (Features::hasPendingEmailFeatures() && ! $isGuestWithoutPassword) {
            SignInStamp::guard($user, function (Model&Authenticatable $locked) use ($user, $password): void {
                $this->changeAndEndOthers($locked, $user, $password);
            });

            return;
        }

        // In one transaction: a guest with a password and an address would
        // still open to its device id.
        SignInStamp::guard($user, function () use ($user, $password): void {
            $user->update([
                'password' => $password,
            ]);

            $this->promoteQualifyingGuest($user->fresh());
        });
    }

    /**
     * Save the password on the locked row, end every sign-in but the caller's, and leave `$user` as if it had been
     * saved itself.
     */
    private function changeAndEndOthers(Model&Authenticatable $locked, Authenticatable $user, string $password): void
    {
        // 1. Write on the locked row: a pending change started since `$user` was
        //    loaded would look like none there. An override may have set more on
        //    the user before it called this action.
        $locked->setRawAttributes([
            ...$locked->getAttributes(),
            ...$user->getDirty(),
        ]);
        $locked->forceFill([
            'password' => $password,
        ])->setRememberToken(Str::random(60));
        PendingEmail::clear($locked);

        // A model event can stop the save, and then the old password still stands.
        if (! $locked->save()) {
            return;
        }

        $this->promoteQualifyingGuest($locked);

        // 2. An approval nobody polled yet would still sign its device in.
        if (Features::hasDeviceCodeFeatures()) {
            DeviceCode::query()
                ->where('user_id', $locked->getKey())
                ->where('status', DeviceCodeStatus::APPROVED)
                ->delete();
        }

        // 3. The tokens last, in the order a claim locks these rows.
        $this->revokeOtherTokens($user);

        // 4. Only now, so a revocation that fails leaves `$user` as the row is.
        $user->setRawAttributes([
            ...$user->getAttributes(),
            ...$locked->getAttributes(),
        ]);
        $user->syncChanges();
        $user->syncOriginal();
    }

    /**
     * Revoke every token but the one the user is signed in with; a cookie session has none, so every token goes.
     */
    private function revokeOtherTokens(Authenticatable $user): void
    {
        if (! method_exists($user, 'tokens')) {
            return;
        }

        $current = method_exists($user, 'currentAccessToken') ? $user->currentAccessToken() : null;
        $currentId = $current instanceof Model ? (string) $current->getKey() : null;
        $tokens = $user->tokens();
        $revoker = app(RevokesApiTokens::class);

        foreach ($tokens->pluck($tokens->getRelated()->getKeyName()) as $id) {
            if ((string) $id !== $currentId) {
                $revoker->revoke($user, (string) $id);
            }
        }
    }
}
