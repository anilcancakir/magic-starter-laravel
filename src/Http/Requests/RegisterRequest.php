<?php

namespace AnilcanCakir\MagicStarter\Http\Requests;

use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Http\Requests\Concerns\MergesApplicationRules;
use AnilcanCakir\MagicStarter\Http\Requests\Concerns\NormalizesEmailInput;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Rules\E164Phone;
use DateTimeZone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Rules\Unique;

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

        // A registration that waits takes a used address too: the answer is the same,
        // and the mailbox is told instead. A proving invitation creates the account
        // at once, so there the address still has to be free.
        if (Features::hasPendingSignUpFeatures() && isset($rules['email']) && $this->provingInvitation() === null) {
            $rules['email'] = array_values(array_filter(
                $rules['email'],
                fn (mixed $rule): bool => ! $rule instanceof Unique,
            ));
        }

        return $this->withApplicationRules($rules, MagicStarter::registerRules($this));
    }

    /**
     * The invitation this registration answers, when it is one the registering address may use: its token reached
     * that mailbox, so the address needs no other proof.
     *
     * Null without the teams feature, where only the phone signs in, for an unknown or expired token, and for an invitation sent to another address
     * (compared ignoring case).
     */
    public function provingInvitation(): ?Model
    {
        $token = $this->input('invitation');
        $email = $this->input('email');

        // Where the phone alone signs in, an email has no rule and is not read.
        if (! Features::hasTeamFeatures()
            || (Features::phoneIdentity() && ! Features::emailIdentity())
            || ! is_string($token)
            || ! is_string($email)
        ) {
            return null;
        }

        $invitation = MagicStarter::teamInvitationModel()::query()->where('token', $token)->first();

        if ($invitation === null
            || ! method_exists($invitation, 'isExpired')
            || $invitation->isExpired()
            || mb_strtolower((string) $invitation->getAttribute('email')) !== mb_strtolower($email)
        ) {
            return null;
        }

        return $invitation;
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
