<?php

namespace AnilcanCakir\MagicStarter\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates a request that names its pending sign-up by the handle.
 */
class PendingSignUpRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'handle' => [
                'required',
                'string',
                'max:255',
            ],
        ];
    }
}
