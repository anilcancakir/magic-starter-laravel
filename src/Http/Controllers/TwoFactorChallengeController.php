<?php

namespace AnilcanCakir\MagicStarter\Http\Controllers;

use AnilcanCakir\MagicStarter\Http\Requests\TwoFactorChallengeRequest;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Support\SignInStamp;
use AnilcanCakir\MagicStarter\Support\TwoFactorAuthenticationProvider;
use AnilcanCakir\MagicStarter\Support\TwoFactorChallengeToken;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

class TwoFactorChallengeController extends AuthController
{
    /**
     * Process the two factor challenge.
     */
    public function store(TwoFactorChallengeRequest $request): JsonResponse
    {
        // 1. Decrypt token and handle tampered token payload.
        $payload = TwoFactorChallengeToken::read((string) $request->input('two_factor_token', ''));

        if ($payload === null) {
            throw ValidationException::withMessages([
                'two_factor_token' => [__('magic-starter::auth.two_factor.invalid_token')],
            ]);
        }

        // 2. Check token expiration.
        if (TwoFactorChallengeToken::hasExpired($payload)) {
            $this->refuseExpired();
        }

        // 3. Find the user.
        $userModel = MagicStarter::userModel();
        $user = $userModel::find($payload['user_id']);

        if ($user === null) {
            throw ValidationException::withMessages([
                'two_factor_token' => [__('magic-starter::auth.two_factor.invalid_token')],
            ]);
        }

        // 4. Refuse a challenge the account has outlived, such as one issued before
        //    its mailbox owner claimed it.
        if (! SignInStamp::matches($user, $payload['stamp'])) {
            $this->refuseExpired();
        }

        // 5. Verify code (recovery or TOTP).
        if ($request->has('recovery_code')) {
            $this->verifyRecoveryCode($request, $user);
        } else {
            $this->verifyTotpCode($request, $user);
        }

        // 6. Issue the token with the lifetime the first step asked for, marked
        //    when that step was a handoff.
        try {
            $token = SignInStamp::guard($user, fn (): string => $this->createAuthToken(
                $user,
                $request,
                remember: (bool) ($payload['remember'] ?? false),
                abilities: $this->signInAbilities((bool) ($payload['handoff'] ?? false)),
            ));
        } catch (AuthenticationException) {
            $this->refuseExpired();
        }

        return $this->authenticatedResponse($user, $request, $token);
    }

    /**
     * @throws ValidationException
     */
    private function refuseExpired(): never
    {
        throw ValidationException::withMessages([
            'two_factor_token' => [__('magic-starter::auth.two_factor.expired_token')],
        ]);
    }

    /**
     * Verify the recovery code.
     */
    protected function verifyRecoveryCode(TwoFactorChallengeRequest $request, mixed $user): void
    {
        if (! $user->redeemRecoveryCode((string) $request->input('recovery_code'))) {
            throw ValidationException::withMessages([
                'recovery_code' => [__('magic-starter::auth.two_factor.invalid_recovery_code')],
            ]);
        }
    }

    /**
     * Verify the TOTP code.
     */
    protected function verifyTotpCode(TwoFactorChallengeRequest $request, mixed $user): void
    {
        $code = (string) $request->input('code');

        $isValid = app(TwoFactorAuthenticationProvider::class)->verifyOnce(
            $user->twoFactorSecret() ?? '',
            $code,
        );

        if (! $isValid) {
            throw ValidationException::withMessages([
                'code' => [__('magic-starter::auth.two_factor.invalid_challenge_code')],
            ]);
        }
    }
}
