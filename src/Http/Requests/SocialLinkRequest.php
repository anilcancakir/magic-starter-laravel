<?php

namespace AnilcanCakir\MagicStarter\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates a request that names its social link confirmation by the handle.
 */
class SocialLinkRequest extends FormRequest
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
