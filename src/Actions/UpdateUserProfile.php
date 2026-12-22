<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\UpdatesUserProfiles;
use AnilcanCakir\MagicStarter\Events\GuestConverted;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Rules\E164Phone;
use DateTimeZone;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Support\Facades\Event;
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
    /**
     * Validate and update the given user's profile information.
     *
     * @param  Authenticatable  $user  The user to update.
     * @param  array<string, mixed>  $input  The profile data.
     *
     * @throws ValidationException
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

        // 3. Capture original email before update — needed for change detection.
        $originalEmail = $user->email;

        // 3a. Update the user with validated attributes.
        $user->update($validated);

        // 3b. A new address is not proven yet. With `email-otp` this holds without
        //     `email-verification` too: an emailed code signs in to a verified
        //     account as it is, so one left verified would let its registrant wait
        //     in it for the owner of the address.
        $emailChanged = isset($validated['email']) && $validated['email'] !== $originalEmail;

        if ($emailChanged
            && (Features::hasEmailOtpFeatures()
                || (Features::hasEmailVerificationFeatures() && $user instanceof MustVerifyEmail))
        ) {
            // forceFill: the stub user does not mass-assign this column, and a
            // dropped reset would leave a new address marked verified.
            $user->forceFill(['email_verified_at' => null])->save();
        }

        if ($emailChanged && Features::hasEmailVerificationFeatures() && $user instanceof MustVerifyEmail) {
            $user->sendEmailVerificationNotification();
        }

        // 4. Check if guest user now qualifies for conversion.
        $fresh = $user->fresh();

        if ($fresh && (bool) $fresh->is_guest) {
            $hasEmail = ! empty($fresh->email);
            $hasPhone = ! empty($fresh->phone);
            $hasPassword = ! empty($fresh->password);

            if (($hasEmail || $hasPhone) && $hasPassword) {
                $this->promote($fresh);
            }
        }
    }

    /**
     * Turn a qualifying guest into a registered account.
     *
     * The device id is released rather than kept. It is an anonymous session key
     * that POST auth/guest accepts with no credential beside it, so an account
     * that has stopped being anonymous must stop answering to it: otherwise the
     * identifier is a password equivalent for a row that now holds an email, a
     * phone and whatever the consumer stores against it. The account reaches
     * itself through its own credentials from here.
     *
     * forceFill rather than update() because neither column is in the published
     * User stub's $fillable (making is_guest mass-assignable would let a crafted
     * payload flag any account as a guest), and mass assignment drops a guarded
     * attribute without erroring, so the promotion never landed on a real install.
     *
     * @param  Authenticatable  $user  The guest that now qualifies as registered.
     */
    private function promote(Authenticatable $user): void
    {
        $user->forceFill([
            'is_guest' => false,
            'device_id' => null,
        ])->save();

        Event::dispatch(new GuestConverted($user));
    }
}
