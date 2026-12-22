<?php

namespace AnilcanCakir\MagicStarter\Http\Controllers;

use AnilcanCakir\MagicStarter\Http\Requests\TwoFactorChallengeRequest;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Support\TwoFactorAuthenticationProvider;
use AnilcanCakir\MagicStarter\Support\TwoFactorChallengeToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

class TwoFactorChallengeController extends AuthController
{
    /**
     * Process the two factor challenge.
     */
    public function store(TwoFactorChallengeRequest $request): JsonResponse
    {
        // 1. Refuse a token this app did not make.
        $payload = TwoFactorChallengeToken::read($request->string('two_factor_token')->toString());

        if ($payload === null) {
            throw ValidationException::withMessages([
                'two_factor_token' => [__('magic-starter::auth.two_factor.invalid_token')],
            ]);
        }

        // 2. Check token expiration.
        if (TwoFactorChallengeToken::hasExpired($payload)) {
            throw ValidationException::withMessages([
                'two_factor_token' => [__('magic-starter::auth.two_factor.expired_token')],
            ]);
        }

        // 3. Find the user.
        $userModel = MagicStarter::userModel();
        $user = $userModel::find($payload['user_id']);

        if ($user === null) {
            throw ValidationException::withMessages([
                'two_factor_token' => [__('magic-starter::auth.two_factor.invalid_token')],
            ]);
        }

        // 4. Verify code (recovery or TOTP).
        if ($request->has('recovery_code')) {
            $this->verifyRecoveryCode($request, $user);
        } else {
            $this->verifyTotpCode($request, $user);
        }

        // 5. Issue the token with the lifetime the password sign-in asked for;
        //    a challenge minted before `remember` existed reads as not remembered.
        $token = $this->createAuthToken(
            $user,
            $request,
            remember: (bool) ($payload['remember'] ?? false),
        );

        return $this->authenticatedResponse($user, $request, $token);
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
