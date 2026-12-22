<?php

namespace AnilcanCakir\MagicStarter\Http\Requests;

/**
 * Validates a request to verify an OTP code for the recipient it was sent to.
 */
class VerifyOtpRequest extends SendOtpRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * `name` is only read when the code creates an account.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'code' => [
                'required',
                'string',
                'size:6',
            ],
            'name' => [
                'nullable',
                'string',
                'max:255',
            ],
        ];
    }
}
