<?php

namespace AnilcanCakir\MagicStarter\Http\Requests;

use AnilcanCakir\MagicStarter\Http\Requests\Concerns\ConfirmsIdentity;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Confirms the caller's identity before their account is scheduled for deletion,
 * and reads the optional `immediately` flag that queues the purge at once.
 *
 * With `account_deletion.allow_immediate` off, a request asking for that is
 * refused before any proof is looked at; a guest is exempt.
 */
class DeleteAccountRequest extends FormRequest
{
    use ConfirmsIdentity;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the account deletion request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...$this->identityRules(),
            'immediately' => [
                'sometimes',
                'boolean',
                ...($this->asksForRefusedImmediacy() ? ['declined'] : []),
            ],
        ];
    }

    /**
     * The sentence for a refused `immediately`.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'immediately.declined' => (string) __('magic-starter::social.immediate_deletion_not_allowed'),
        ];
    }

    /**
     * Configure the validator instance.
     */
    public function withValidator(Validator $validator): void
    {
        // Checking the proof of a request that is refused anyway would answer
        // differently for a right and a wrong one, and could spend it.
        if ($this->asksForRefusedImmediacy()) {
            return;
        }

        $validator->after(function (Validator $validator): void {
            $this->confirmIdentity($validator, __('magic-starter::auth.password.incorrect'));
        });
    }

    /**
     * Whether the request asks for a deletion at once that the host does not offer.
     */
    private function asksForRefusedImmediacy(): bool
    {
        // The literal default is needed: a config file published before the key
        // existed replaces the whole `account_deletion` array.
        return $this->boolean('immediately')
            && ! config('magic-starter.account_deletion.allow_immediate', true)
            && ! $this->isGuestWithoutPassword();
    }
}
