<?php

namespace AnilcanCakir\MagicStarter\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Validates a device's request for a device code; nobody is signed in on it yet.
 *
 * A refusal is the RFC's `invalid_request` (RFC 6749 section 5.2, which RFC 8628 section 3.2 points at) rather than
 * a field list, and like every answer of the device endpoints it is never cached.
 */
class IssueDeviceCodeRequest extends FormRequest
{
    /**
     * Cloudflare's country header; `XX` is its word for an address it could not place.
     */
    private const COUNTRY_HEADER = 'CF-IPCountry';

    /**
     * Determine if the user is authorized to make this request.
     */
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
            'device_name' => [
                'nullable',
                'string',
                'max:60',
            ],
        ];
    }

    /**
     * The name the device gave itself, or null when it gave none.
     */
    public function reportedName(): ?string
    {
        $name = $this->validated('device_name');

        return is_string($name) && $name !== '' ? $name : null;
    }

    /**
     * The ISO 3166-1 alpha-2 country the edge placed the caller in, or null.
     *
     * Informational only (the approving person reads it): without Cloudflare in front the caller writes the header
     * itself, so it never decides anything.
     */
    public function issueCountry(): ?string
    {
        $country = strtoupper((string) $this->header(self::COUNTRY_HEADER, ''));

        return preg_match('/^[A-Z]{2}$/', $country) === 1 && $country !== 'XX' ? $country : null;
    }

    /**
     * @throws HttpResponseException
     */
    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'error' => 'invalid_request',
        ], 400, [
            'Cache-Control' => 'no-store',
        ]));
    }
}
