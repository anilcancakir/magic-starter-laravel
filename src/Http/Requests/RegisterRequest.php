<?php

namespace AnilcanCakir\MagicStarter\Http\Requests;

use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Http\Requests\Concerns\MergesApplicationRules;
use AnilcanCakir\MagicStarter\Http\Requests\Concerns\NormalizesEmailInput;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Rules\E164Phone;
use DateTimeZone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Validates incoming registration requests.
 *
 * Identity rules are dynamically built from the identity strategy config
 * (`auth.email` / `auth.phone`). When both identifiers are enabled,
 * the user must provide at least one — email, phone, or both.
 */
class RegisterRequest extends FormRequest
{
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
     * Get the validation rules that apply to the registration request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = [
            'name' => [
                ...Features::registrationRequiresName() ? [] : ['sometimes'],
                'required',
                'string',
                'max:255',
            ],
            'password' => [
                'required',
                'string',
                Password::min(8)->letters()->numbers()->mixedCase(),
                'confirmed',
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
            'timezone' => [
                'nullable',
                'string',
                Rule::in(DateTimeZone::listIdentifiers()),
            ],
            'subscribe_newsletter' => [
                'nullable',
                'boolean',
            ],
        ];

        // The token of the team invitation this registration answers. Only a
        // lookup key: AuthController decides server-side what it proves.
        if (Features::hasTeamFeatures()) {
            $rules['invitation'] = [
                'nullable',
                'string',
                'max:255',
            ];
        }

        $emailEnabled = Features::emailIdentity();
        $phoneEnabled = Features::phoneIdentity();
        $userTable = (new (MagicStarter::userModel()))->getTable();

        if ($emailEnabled && $phoneEnabled) {
            $rules['email'] = [
                'required_without:phone',
                'nullable',
                'string',
                'email',
                'max:255',
                Rule::unique($userTable, 'email'),
            ];
            $rules['phone'] = [
                'required_without:email',
                'nullable',
                'string',
                'max:20',
                new E164Phone,
                Rule::unique($userTable, 'phone'),
            ];
        } elseif ($phoneEnabled) {
            $rules['phone'] = [
                'required',
                'string',
                'max:20',
                new E164Phone,
                Rule::unique($userTable, 'phone'),
            ];
        } else {
            $rules['email'] = [
                'required',
                'string',
                'email',
                'max:255',
                Rule::unique($userTable, 'email'),
            ];
        }

        return $this->withApplicationRules($rules, MagicStarter::registerRules($this));
    }

    /**
     * Get the custom validation messages.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'password.min' => __('magic-starter::auth.password.min'),
        ];
    }
}
