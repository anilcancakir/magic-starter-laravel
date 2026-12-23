<?php

namespace AnilcanCakir\MagicStarter\Http\Requests;

/**
 * What a customer has typed so far, and the language to suggest in.
 */
class SearchSupportArticlesRequest extends BrowseSupportArticlesRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'search' => [
                'required',
                'string',
                'min:3',
                'max:200',
            ],
            ...parent::rules(),
        ];
    }
}
