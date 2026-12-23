<?php

namespace AnilcanCakir\MagicStarter\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The language to read the knowledge base in, one rule for every article route.
 *
 * `locale` is optional; one outside `magic-starter.supported_locales` is a 422.
 */
class BrowseSupportArticlesRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'locale' => [
                'nullable',
                'string',
                Rule::in((array) config('magic-starter.supported_locales', ['en'])),
            ],
        ];
    }

    /**
     * The locale asked for, or the default one.
     */
    public function articleLocale(): string
    {
        return (string) ($this->validated('locale') ?? config('magic-starter.defaults.locale'));
    }
}
