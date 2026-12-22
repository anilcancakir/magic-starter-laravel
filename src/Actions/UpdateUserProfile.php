<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Actions\Concerns\PromotesGuests;
use AnilcanCakir\MagicStarter\Contracts\UpdatesUserProfiles;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Rules\E164Phone;
use AnilcanCakir\MagicStarter\Support\SignInStamp;
use DateTimeZone;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/**
 * Default profile update action with optional extended fields.
 *
 * When Features::extendedProfile() is enabled, also validates/stores
 * phone, timezone, and locale fields. Guest users may also set a
 * password during profile upgrade (single-call flow).
 */
class UpdateUserProfile implements UpdatesUserProfiles
{
    use PromotesGuests;

    /**
     * Validate and update the given user's profile information.
     *
     * @param  Authenticatable  $user  The user to update.
     * @param  array<string, mixed>  $input  The profile data.
     *
     * @throws ValidationException
     * @throws AuthenticationException When the account was claimed or reset while this ran.
     */
    public function update(Authenticatable $user, array $input): void
    {
        // 1. Build validation rules based on enabled features.
        $isGuest = (bool) ($user->is_guest ?? false);
        $userTable = (new (MagicStarter::userModel()))->getTable();
        $rules = [
            'name' => [
                'sometimes',
                'required',
                'string',
                'min:2',
                'max:255',
            ],
            'email' => [
                'nullable',
                'email',
                'max:255',
                Rule::unique($userTable, 'email')->ignore($user->getAuthIdentifier()),
            ],
        ];

        // 1a. Guest users may set a password during profile upgrade.
        //     Non-guest users must use the dedicated PUT /user/password endpoint.
        if ($isGuest) {
            $rules['password'] = [
                'nullable',
                'string',
                Password::min(8)->letters()->numbers()->mixedCase(),
                'confirmed',
            ];
            $rules['password_confirmation'] = [
                'nullable',
                'string',
            ];
        }

        if (Features::hasExtendedProfileFeatures()) {
            $rules['phone'] = [
                'nullable',
                'string',
                'max:20',
                new E164Phone,
                ...Features::phoneSignsIn() && ($input['phone'] ?? null) !== $user->getAttribute('phone')
                    ? [Rule::unique($userTable, 'phone')]
                    : [],
            ];
            $rules['locale'] = [
                'nullable',
                'string',
                Rule::in(
                    config(
                        'magic-starter.supported_locales',
                        ['en'],
                    ),
                ),
            ];
        }

        if (Features::hasTimezoneOrExtendedProfileFeatures()) {
            $rules['timezone'] = [
                'nullable',
                'string',
                Rule::in(DateTimeZone::listIdentifiers()),
            ];
        }

        // 1b. Normalize the email so `unique` and the stored row compare lower-case values.
        if (is_string($input['email'] ?? null)) {
            $input['email'] = Str::lower($input['email']);
        }

        $validated = Validator::make($input, $rules)->validate();

        // 2. Hash password if present, then strip confirmation before saving.
        if (! empty($validated['password'])) {
            $validated['password'] = Hash::make($validated['password']);
        }
        unset($validated['password_confirmation']);

        // 3. Write on the locked row, never through `$user`: another request may
        //    have verified or changed the address since it was loaded, and a reset
        //    that looks like no change against the old values is not saved.
        $emailChanged = SignInStamp::guard(
            $user,
            fn (Model&Authenticatable $locked): bool => $this->write($locked, $user, $validated),
        );

        if ($emailChanged && Features::hasEmailVerificationFeatures() && $user instanceof MustVerifyEmail) {
            $user->sendEmailVerificationNotification();
        }
    }

    /**
     * Save the input on the locked row, and leave `$user` as if it had been saved itself.
     *
     * @param  array<string, mixed>  $validated
     * @return bool Whether the account has a new address; false when a model event stopped the save.
     */
    private function write(Model&Authenticatable $locked, Authenticatable $user, array $validated): bool
    {
        // 1. An override may have set more on the user before it called this action.
        $locked->setRawAttributes([
            ...$locked->getAttributes(),
            ...$user->getDirty(),
        ]);
        $locked->fill($validated);

        $emailChanged = isset($validated['email']) && $locked->isDirty('email');

        // 2. A new address is not proven yet. With `email-otp` this holds without
        //    `email-verification` too: an emailed code signs in to a verified
        //    account as it is, so one left verified would let its registrant wait
        //    in it for the owner of the address.
        if ($emailChanged
            && (Features::hasEmailOtpFeatures()
                || (Features::hasEmailVerificationFeatures() && $locked instanceof MustVerifyEmail))
        ) {
            // forceFill: the stub user does not mass-assign this column, and a
            // dropped reset would leave a new address marked verified.
            $locked->forceFill(['email_verified_at' => null]);
        }

        if (! $locked->save()) {
            return false;
        }

        // 3. A guest that now has an address and a password is an account from
        //    here, before the mail: until then its device id still opens the row.
        $this->promoteQualifyingGuest($locked);

        // 4. The caller goes on with `$user`, and may ask it what changed. It can
        //    hold more than the columns, a count it loaded for example.
        $user->setRawAttributes([
            ...$user->getAttributes(),
            ...$locked->getAttributes(),
        ]);
        $user->syncChanges();
        $user->syncOriginal();

        return $emailChanged;
    }
}
