<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Actions\Concerns\NamesAccounts;
use AnilcanCakir\MagicStarter\Contracts\CreatesUsers;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Models\NewsletterSubscriber;
use AnilcanCakir\MagicStarter\Support\RequestLocaleDetector;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Default user creation action with optional feature-gated fields.
 *
 * When Features::extendedProfile() is enabled, stores locale and timezone.
 * When Features::newsletterSubscription() is enabled, records the newsletter consent of a ticked box.
 * Supports phone-based registration: when `phone` is provided without `email`, email stays null.
 * With `registration.requires_name` off, a missing `name` is stored as a one-time code sign-up stores it.
 *
 * `email_verified_at` in the input is trusted: it marks an address the caller has already proved
 * (the registration endpoint sets it when an invitation link reached the mailbox), and a set one
 * skips the verification mail. Never pass request input through with that key.
 */
class CreateUser implements CreatesUsers
{
    use NamesAccounts;

    /**
     * Validate and create a newly registered user.
     *
     * @param  array<string, mixed>  $input  The registration data.
     * @return Authenticatable The created user instance.
     *
     * @throws ValidationException
     */
    public function create(array $input): Authenticatable
    {
        // 1. Build validation rules based on enabled features.
        // Phone-based registration: email is optional when phone is provided.
        $isPhoneBased = isset($input['phone']) && ! isset($input['email']);

        $rules = [
            'name' => [
                ...Features::registrationRequiresName() ? [] : ['sometimes'],
                'required',
                'string',
                'max:255',
            ],
            'email' => $isPhoneBased
                ? ['nullable', 'string', 'email', 'max:255']
                : [
                    'required',
                    'string',
                    'email',
                    'max:255',
                    Rule::unique((new (MagicStarter::userModel()))->getTable(), 'email'),
                ],
            'password' => ['required', 'string', 'min:8'],
            'email_verified_at' => ['nullable', 'date'],
        ];

        if (Features::hasExtendedProfileFeatures()) {
            $rules['locale'] = ['nullable', 'string', 'max:5'];
        }

        if (Features::hasTimezoneOrExtendedProfileFeatures()) {
            $rules['timezone'] = ['nullable', 'string', 'timezone'];
        }

        if (Features::hasNewsletterSubscriptionFeatures()) {
            $rules['subscribe_newsletter'] = ['nullable', 'boolean'];
        }

        // 1a. Normalize the email so `unique` and the stored row compare lower-case values,
        //     whoever called: the register endpoint and a consumer's own code alike.
        if (is_string($input['email'] ?? null)) {
            $input['email'] = Str::lower($input['email']);
        }

        $validated = Validator::make($input, $rules)->validate();

        // 2. Build user attributes.
        $attributes = [
            'name' => $validated['name'] ?? $this->accountName(null, $validated['email'] ?? null),
            'password' => Hash::make($validated['password']),
        ];

        // 2a. Set email only when provided — phone-based users have null email.
        if (! $isPhoneBased) {
            $attributes['email'] = $validated['email'];
        }

        // 2b. Set phone fields when provided.
        if (isset($input['phone'])) {
            $attributes['phone'] = $input['phone'];
        }

        if (Features::hasExtendedProfileFeatures()) {
            $defaults = config('magic-starter.defaults', []);
            $request = request();

            // 2c. Auto-detect locale from request headers, falling back to config defaults.
            $detectedLocale = $request
                ? RequestLocaleDetector::detectLocale($request)
                : null;

            $attributes['locale'] = Arr::get($validated, 'locale')
                ?? $detectedLocale
                ?? ($defaults['locale'] ?? 'en');
        }

        if (Features::hasTimezoneOrExtendedProfileFeatures()) {
            $defaults ??= config('magic-starter.defaults', []);
            $request ??= request();

            // 2d. Auto-detect timezone from request headers, falling back to config defaults.
            $detectedTimezone = $request
                ? RequestLocaleDetector::detectTimezone($request)
                : null;

            $attributes['timezone'] = Arr::get($validated, 'timezone')
                ?? $detectedTimezone
                ?? ($defaults['timezone'] ?? 'UTC');
        }

        // 3. Create the user via dynamic model resolution. A proved address is forced past the
        //    mass-assignment guard because the published User stub keeps `email_verified_at` out of `$fillable`.
        $userModel = MagicStarter::userModel();
        $user = $userModel::query()->make($attributes);
        $verifiedAt = Arr::get($validated, 'email_verified_at');

        if ($verifiedAt !== null) {
            $user->forceFill([
                'email_verified_at' => $verifiedAt,
            ]);
        }

        $user->save();

        // 4. Record the newsletter consent when the feature is enabled and the box was ticked.
        if (Features::hasNewsletterSubscriptionFeatures()
            && Arr::get($validated, 'subscribe_newsletter', false)
            && $user->email !== null
        ) {
            NewsletterSubscriber::subscribeUser($user, 'registration');
        }

        // 5. Send email verification notification when feature is enabled.
        //    Skip an address the caller already proved (email_verified_at set) and phone-only users.
        if (Features::hasEmailVerificationFeatures()
            && $user->email !== null
            && $user->email_verified_at === null
            && $user instanceof MustVerifyEmail
        ) {
            $user->sendEmailVerificationNotification();
        }

        return $user;
    }
}
