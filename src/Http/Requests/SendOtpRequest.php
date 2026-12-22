<?php

namespace AnilcanCakir\MagicStarter\Http\Requests;

use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Http\Requests\Concerns\NormalizesEmailInput;
use AnilcanCakir\MagicStarter\Rules\E164Phone;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates a request to send an OTP code.
 *
 * It names exactly one recipient, a `phone` or an `email`, on a channel whose
 * feature is on.
 */
class SendOtpRequest extends FormRequest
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
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $phone = [
            'string',
            new E164Phone,
        ];

        // An email beside the phone stays ignored here, as before the email channel existed.
        if (! Features::hasEmailOtpFeatures()) {
            return [
                'phone' => [
                    'required',
                    ...$phone,
                ],
            ];
        }

        $email = [
            'string',
            'email',
            'max:255',
        ];

        if (! Features::hasPhoneOtpFeatures()) {
            return [
                'phone' => [
                    'prohibited',
                ],
                'email' => [
                    'required',
                    ...$email,
                ],
            ];
        }

        return [
            'phone' => [
                'required_without:email',
                'prohibits:email',
                'nullable',
                ...$phone,
            ],
            'email' => [
                'required_without:phone',
                'prohibits:phone',
                'nullable',
                ...$email,
            ],
        ];
    }

    /**
     * The user column the validated recipient belongs to.
     *
     * @return 'email'|'phone'
     */
    public function recipientField(): string
    {
        return $this->validated('email') !== null ? 'email' : 'phone';
    }

    /**
     * The validated phone number, or the email address in lower case.
     */
    public function recipient(): string
    {
        return (string) $this->validated($this->recipientField());
    }
}
