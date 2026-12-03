<?php

namespace AnilcanCakir\MagicStarter\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Reads the device code of a device's poll.
 *
 * It carries no validation rules on purpose: a code that is missing, not a string or too long is one more code that
 * does not exist, and is refused with the same `expired_token` as an unknown one rather than a field error that tells
 * a prober which shape was wrong.
 */
class PollDeviceCodeRequest extends FormRequest
{
    /**
     * The longest code the poll will look up; real codes are 43 characters.
     */
    private const MAX_CODE_LENGTH = 255;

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
        return [];
    }

    /**
     * The submitted device code, or null when it cannot be one at all.
     */
    public function deviceCode(): ?string
    {
        $code = $this->input('device_code');

        if (! is_string($code) || $code === '' || strlen($code) > self::MAX_CODE_LENGTH) {
            return null;
        }

        return $code;
    }
}
