<?php

namespace AnilcanCakir\MagicStarter\Http\Requests;

use AnilcanCakir\MagicStarter\Http\Requests\Concerns\NormalizesEmailInput;

/**
 * Validates a change of the address a pending sign-up waits for.
 *
 * No `unique` rule: a used address is accepted and gets a notice instead of a link.
 */
class ChangePendingSignUpEmailRequest extends PendingSignUpRequest
{
    use NormalizesEmailInput;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'email' => [
                'required',
                'string',
                'email',
                'max:255',
            ],
        ];
    }
}
