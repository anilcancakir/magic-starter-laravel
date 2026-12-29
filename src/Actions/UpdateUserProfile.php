<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Actions\Concerns\PromotesGuests;
use AnilcanCakir\MagicStarter\Contracts\UpdatesUserProfiles;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Notifications\EmailAddressInUseNotification;
use AnilcanCakir\MagicStarter\Notifications\PendingEmailNotification;
use AnilcanCakir\MagicStarter\Rules\E164Phone;
use AnilcanCakir\MagicStarter\Support\MailLocale;
use AnilcanCakir\MagicStarter\Support\PendingEmail;
use AnilcanCakir\MagicStarter\Support\SignInStamp;
use AnilcanCakir\MagicStarter\Support\UserPassword;
use AnilcanCakir\MagicStarter\Support\VerificationUrl;
use DateTimeZone;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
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
 *
 * With Features::pendingEmail() enabled a new address is not saved: it
 * waits as a {@see PendingEmail} until the code or link mailed to it
 * comes back, except in a {@see PendingEmail::withoutProof()} write.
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
        $holdsEmail = PendingEmail::isRequired();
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
                // A pending address is checked when it is proven, so the answer tells nothing about it.
                ...$holdsEmail ? [] : [Rule::unique($userTable, 'email')->ignore($user->getAuthIdentifier())],
            ],
        ];

        // 1a. Guest users may set a password during profile upgrade.
        //     Non-guest users must use the dedicated PUT /user/password endpoint,
        //     and with a pending email so does a guest that has a password.
        if ($isGuest && ! ($holdsEmail && UserPassword::isSet($user))) {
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
            $input['email'] = $holdsEmail ? PendingEmail::normalise($input['email']) : Str::lower($input['email']);
        }

        $validated = Validator::make($input, $rules)->validate();

        // 2. Hash password if present, then strip confirmation before saving.
        if (! empty($validated['password'])) {
            $validated['password'] = Hash::make($validated['password']);
        }
        unset($validated['password_confirmation']);

        // 2a. A new address waits to be proven instead of being saved.
        [$validated, $newAddress] = $holdsEmail
            ? $this->holdBackEmail($user, $validated)
            : [$validated, null];
        $pending = null;

        // 3. Write on the locked row, never through `$user`: another request may
        //    have verified or changed the address since it was loaded, and a reset
        //    that looks like no change against the old values is not saved.
        $emailChanged = SignInStamp::guard(
            $user,
            function (Model&Authenticatable $locked) use ($user, $validated, $newAddress, &$pending): bool {
                return $this->write($locked, $user, $validated, $newAddress, $pending);
            },
        );

        if ($pending !== null) {
            $this->mailPendingEmail($user, $pending);
        }

        if ($emailChanged && Features::hasEmailVerificationFeatures() && $user instanceof MustVerifyEmail) {
            $user->sendEmailVerificationNotification();
        }
    }

    /**
     * Split the input into what is saved now and the new address that has to be proven first.
     *
     * It is judged against `$user`, as the request judged whether to ask for a proof. An address that is not new is
     * left out too: a swap may have committed since `$user` was loaded, and no proof was asked for undoing it.
     *
     * @param  array<string, mixed>  $validated
     * @return array{array<string, mixed>, string|null}
     */
    private function holdBackEmail(Authenticatable $user, array $validated): array
    {
        if (! array_key_exists('email', $validated)) {
            return [$validated, null];
        }

        // An override may have filled the user with the input already, and what it set is saved as it is.
        if ($user instanceof Model && $user->isDirty('email')) {
            $user->setAttribute('email', $user->getOriginal('email'));
        }

        $email = (string) $validated['email'];
        $changes = PendingEmail::changes($user, $email);
        unset($validated['email']);

        if ($changes && $email === '') {
            return [[...$validated, 'email' => null], null];
        }

        return [$validated, $changes ? $email : null];
    }

    /**
     * Mail the new address its code or link, or tell its owner when another account holds it.
     *
     * One query and one queued mail either way: the request must not show which of the two it was.
     */
    private function mailPendingEmail(Authenticatable $user, PendingEmail $pending): void
    {
        $notification = Features::hasEmailOtpFeatures()
            ? new PendingEmailNotification(code: $pending->secret)
            : new PendingEmailNotification(link: VerificationUrl::to(
                $user->getAuthIdentifier(),
                (string) $pending->secret,
                $pending->expiresAt,
            ));

        if (PendingEmail::isUsed($user, $pending->address)) {
            $notification = new EmailAddressInUseNotification;
        }

        $recipient = Notification::route('mail', $pending->address);

        $recipient->notify($notification->locale(MailLocale::for($recipient)));
    }

    /**
     * Save the input on the locked row, and leave `$user` as if it had been saved itself.
     *
     * @param  array<string, mixed>  $validated
     * @param  string|null  $newAddress  The address to start a pending change to.
     * @param  PendingEmail|null  $pending  Set to the change that was started and saved.
     * @return bool Whether the account has a new address; false when a model event stopped the save.
     */
    private function write(
        Model&Authenticatable $locked,
        Authenticatable $user,
        array $validated,
        ?string $newAddress,
        ?PendingEmail &$pending,
    ): bool {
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
        //    in it for the owner of the address. So does a mailed social link,
        //    which is offered for a verified account alone.
        if ($emailChanged
            && (Features::hasEmailOtpFeatures()
                || Features::hasSocialLinkConfirmationFeatures()
                || (Features::hasEmailVerificationFeatures() && $locked instanceof MustVerifyEmail))
        ) {
            // forceFill: the stub user does not mass-assign this column, and a
            // dropped reset would leave a new address marked verified.
            $locked->forceFill(['email_verified_at' => null]);
        }

        // 2a. Without an address there is nothing to move from, and the account may
        //     have moved to the new one already. An address saved at once is what
        //     staff decided, so a change started before it is over.
        if (array_key_exists('email', $validated) && $locked->isDirty('email')) {
            PendingEmail::clear($locked);
        }

        $started = $newAddress !== null
            && PendingEmail::normalise((string) $locked->getAttribute('email')) !== $newAddress
                ? PendingEmail::start($locked, $newAddress)
                : null;

        if (! $locked->save()) {
            return false;
        }

        $pending = $started;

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
