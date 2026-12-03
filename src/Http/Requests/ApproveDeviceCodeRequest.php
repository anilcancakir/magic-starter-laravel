<?php

namespace AnilcanCakir\MagicStarter\Http\Requests;

use AnilcanCakir\MagicStarter\Http\Requests\Concerns\ConfirmsIdentity;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validates a signed-in person's approval of a device code.
 *
 * The approval signs a device into the account, so the caller is judged as a sign-in would be: {@see mayDecide()}
 * first (403, answered by the controller), then, for an account with confirmed two-factor, a step-up proof through
 * {@see ConfirmsIdentity}. A missing proof answers 423 `step_up_required`, so the client knows to ask for one; a wrong
 * one answers 422 as {@see ConfirmPasswordRequest} does.
 *
 * Validation runs before the controller, so for a caller that may not decide the request judges nothing: no rule and
 * no step-up, and the controller's gate answers 403 rather than this request a 422 or a 423.
 */
class ApproveDeviceCodeRequest extends FormRequest
{
    use ConfirmsIdentity;

    /**
     * The person read the code off the device and typed it.
     */
    public const ENTRY_TYPED = 'typed';

    /**
     * The person followed the device's link or QR code; the code was never read.
     */
    public const ENTRY_LINK = 'link';

    /**
     * Whether the caller may look up, approve or deny a device code: a full account on a token that can do everything,
     * not older than `device_code.max_token_age`. A restricted token, a device's own `['app']` one above all, must not
     * sign another device in.
     *
     * `method_exists` rather than plain calls: HasGuestSupport and HasApiTokens are traits the consumer applies to its
     * own user model.
     */
    public static function mayDecide(?Authenticatable $user): bool
    {
        if ($user === null || ! method_exists($user, 'tokenCan') || ! $user->tokenCan('*')) {
            return false;
        }

        $isGuest = method_exists($user, 'isGuest')
            ? $user->isGuest()
            : (bool) ($user->is_guest ?? false);

        return ! $isGuest && self::tokenIsYoungEnough($user);
    }

    /**
     * A 403 in the device endpoints' `{error}` shape.
     */
    public static function forbidden(): HttpResponseException
    {
        return new HttpResponseException(response()->json([
            'error' => 'forbidden',
        ], 403));
    }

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
        if (! self::mayDecide($this->user())) {
            return [];
        }

        $rules = [
            'entry' => [
                'required',
                'string',
                Rule::in([
                    self::ENTRY_TYPED,
                    self::ENTRY_LINK,
                ]),
            ],
        ];

        return $this->requiresStepUp() ? [
            ...$rules,
            ...$this->identityRules(),
        ] : $rules;
    }

    /**
     * Configure the validator instance.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (! self::mayDecide($this->user()) || ! $this->requiresStepUp()) {
                return;
            }

            // 1. No proof at all: ask for one rather than report a field.
            if (! $this->anyFilled(array_keys($this->identityRules()))) {
                throw new HttpResponseException(response()->json([
                    'error' => 'step_up_required',
                ], 423));
            }

            // 2. A proof was sent; judge it exactly as a password confirmation does.
            $this->confirmIdentity($validator, __('magic-starter::auth.password.confirmation_mismatch'));
        });
    }

    /**
     * Whether the person typed the code rather than followed a link to it.
     */
    public function typed(): bool
    {
        return $this->validated('entry') === self::ENTRY_TYPED;
    }

    /**
     * Whether the account has confirmed two-factor, and so has to step up to approve.
     */
    private function requiresStepUp(): bool
    {
        $user = $this->user();

        return $user !== null
            && method_exists($user, 'hasEnabledTwoFactorAuthentication')
            && $user->hasEnabledTwoFactorAuthentication();
    }

    /**
     * Determine whether the calling token is within `device_code.max_token_age`.
     *
     * A token whose age cannot be read (a transient one) fails when a limit is set, since freshness is then unproven.
     */
    private static function tokenIsYoungEnough(Authenticatable $user): bool
    {
        $maxAge = config('magic-starter.device_code.max_token_age');

        if ($maxAge === null) {
            return true;
        }

        $createdAt = method_exists($user, 'currentAccessToken')
            ? data_get($user->currentAccessToken(), 'created_at')
            : null;

        return $createdAt !== null && Carbon::parse($createdAt)->addSeconds((int) $maxAge)->isFuture();
    }
}
