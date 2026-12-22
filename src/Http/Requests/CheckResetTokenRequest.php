<?php

namespace AnilcanCakir\MagicStarter\Http\Requests;

use AnilcanCakir\MagicStarter\Http\Requests\Concerns\NormalizesEmailInput;
use Illuminate\Foundation\Http\FormRequest;

class CheckResetTokenRequest extends FormRequest
{
    use NormalizesEmailInput;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the reset token check.
     *
     * `token` has to be a string: only an address with a live token reaches the
     * hash check, and an array would fail there and nowhere else.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
        ];
    }
}
