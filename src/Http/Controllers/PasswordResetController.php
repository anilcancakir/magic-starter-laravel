<?php

namespace AnilcanCakir\MagicStarter\Http\Controllers;

use AnilcanCakir\MagicStarter\Http\Requests\CheckResetTokenRequest;
use AnilcanCakir\MagicStarter\Http\Requests\ForgotPasswordRequest;
use AnilcanCakir\MagicStarter\Http\Requests\ResetPasswordRequest;
use AnilcanCakir\MagicStarter\Social\UnconfirmedLinks;
use AnilcanCakir\MagicStarter\Support\ResetTokenCheck;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

/**
 * Handles password reset link delivery, the check of its token and password reset.
 */
class PasswordResetController
{
    /**
     * Send a password reset link to the given user.
     *
     * Always returns 200 OK regardless of whether the email exists,
     * to prevent user enumeration attacks.
     */
    public function sendResetLinkEmail(ForgotPasswordRequest $request): JsonResponse
    {
        Password::sendResetLink($request->validated());

        // Always return 200 with a generic message to prevent email enumeration.
        return response()->json([
            'data' => null,
            'message' => __('magic-starter::auth.password.reset_link_sent'),
        ]);
    }

    /**
     * Tell whether a reset token is still good, without consuming it.
     *
     * An unknown address answers exactly as a wrong, expired or used token
     * does, to prevent user enumeration attacks.
     */
    public function check(CheckResetTokenRequest $request, ResetTokenCheck $check): JsonResponse|Response
    {
        return $check->passes($request->validated())
            ? response()->noContent()
            : response()->json(['data' => null, 'message' => __(Password::INVALID_TOKEN)], 422);
    }

    /**
     * Reset the user's password.
     *
     * A completed reset proves control of the mailbox, so it also severs the
     * provider links that mailbox's owner never confirmed.
     */
    public function reset(ResetPasswordRequest $request, UnconfirmedLinks $unconfirmedLinks): JsonResponse
    {
        $status = Password::reset(
            $request->validated(),
            function (mixed $user, string $password) use ($unconfirmedLinks): void {
                $user->forceFill([
                    'password' => Hash::make($password),
                ])->setRememberToken(Str::random(60));

                $user->save();

                event(new PasswordReset($user));

                if ($user instanceof Authenticatable) {
                    $unconfirmedLinks->sever($user);
                }
            },
        );

        return $status === Password::PASSWORD_RESET
            ? response()->json(['data' => null, 'message' => __($status)])
            : response()->json(['data' => null, 'message' => __($status)], 422);
    }
}
