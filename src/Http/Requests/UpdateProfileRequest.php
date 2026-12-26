<?php

namespace AnilcanCakir\MagicStarter\Http\Requests;

use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Http\Requests\Concerns\ConfirmsIdentity;
use AnilcanCakir\MagicStarter\Http\Requests\Concerns\MergesApplicationRules;
use AnilcanCakir\MagicStarter\Http\Requests\Concerns\NormalizesEmailInput;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Rules\E164Phone;
use AnilcanCakir\MagicStarter\Support\PendingEmail;
use DateTimeZone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;

/**
 * Validates a profile save. With the `pending-email` feature a new address also needs the caller's identity
 * confirmed, and one that another account holds is accepted like any other.
 */
class UpdateProfileRequest extends FormRequest
{
    use ConfirmsIdentity;
    use MergesApplicationRules;
    use NormalizesEmailInput;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the profile update request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $user = $this->user();
        $isGuest = $user && (bool) ($user->is_guest ?? false);
        $holdsEmail = Features::hasPendingEmailFeatures();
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
                ...$holdsEmail ? [] : [Rule::unique($userTable, 'email')->ignore($user?->id)],
            ],
            'phone' => [
                'nullable',
                'string',
                'max:20',
                new E164Phone,
                // Only a new number: accounts that already share one can save the rest.
                ...Features::phoneSignsIn() && $this->input('phone') !== $user?->getAttribute('phone')
                    ? [Rule::unique($userTable, 'phone')]
                    : [],
            ],
            'timezone' => [
                'nullable',
                'string',
                Rule::in(DateTimeZone::listIdentifiers()),
            ],
            'locale' => [
                'nullable',
                'string',
                Rule::in(
                    config(
                        'magic-starter.supported_locales',
                        ['en'],
                    ),
                ),
            ],
        ];

        if ($this->changesHeldEmail()) {
            $rules = [...$rules, ...$this->identityRules()];
        }

        // Guest users may set a password during profile upgrade (single-call flow).
        // Non-guest users must use the dedicated PUT /user/password endpoint. With a
        // pending email a guest that has a password sends it as its proof instead.
        if ($isGuest && ! ($holdsEmail && $this->userHasPassword())) {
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

        return $this->withApplicationRules($rules, MagicStarter::profileRules($this));
    }

    /**
     * Configure the validator instance.
     */
    public function withValidator(Validator $validator): void
    {
        if (! $this->changesHeldEmail()) {
            return;
        }

        $validator->after(function (Validator $validator): void {
            $this->confirmIdentity($validator, __('magic-starter::auth.password.incorrect'));
        });
    }

    /**
     * The validated input without the proof of identity; the first password of a guest is no proof and stays.
     *
     * @return array<string, mixed>
     */
    public function profileInput(): array
    {
        $validated = $this->validated();

        return $this->changesHeldEmail() && ! $this->isGuestWithoutPassword()
            ? array_diff_key($validated, $this->identityRules())
            : $validated;
    }

    /**
     * Whether the request names an address that has to be proven before the account moves to it.
     */
    private function changesHeldEmail(): bool
    {
        $user = $this->confirmingUser();

        return Features::hasPendingEmailFeatures()
            && $user !== null
            && $this->exists('email')
            && PendingEmail::changes($user, $this->input('email'));
    }
}
