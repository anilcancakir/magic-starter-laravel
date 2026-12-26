<?php

namespace AnilcanCakir\MagicStarter\Http\Controllers;

use AnilcanCakir\MagicStarter\Actions\CacheOtpVerifier;
use AnilcanCakir\MagicStarter\Actions\Exceptions\OtpSignInRefused;
use AnilcanCakir\MagicStarter\Contracts\CompletesPendingSignUps;
use AnilcanCakir\MagicStarter\Contracts\ResolvesOtpUsers;
use AnilcanCakir\MagicStarter\Contracts\SendsEmailOtpCodes;
use AnilcanCakir\MagicStarter\Contracts\SendsOtpCodes;
use AnilcanCakir\MagicStarter\Contracts\VerifiesOtpCodes;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Http\Controllers\Concerns\AuthenticatesUsers;
use AnilcanCakir\MagicStarter\Http\Requests\SendOtpRequest;
use AnilcanCakir\MagicStarter\Http\Requests\VerifyOtpRequest;
use AnilcanCakir\MagicStarter\Support\KnownOtpSenders;
use AnilcanCakir\MagicStarter\Support\OtpDayLimit;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * Handle OTP send and verify operations.
 */
class OtpController
{
    use AuthenticatesUsers;

    /**
     * Send an OTP code to the provided phone number or email address.
     *
     * The answer never tells whether an account holds the recipient.
     *
     * @param  SendOtpRequest  $request  The validated OTP send request.
     * @return JsonResponse 200 with a message and `expires_in`, the seconds the code works.
     */
    public function send(SendOtpRequest $request): JsonResponse
    {
        $recipient = $request->recipient();
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        // Left by the route's limiter; absent where an application removed the throttle.
        $dayLimit = $request->attributes->get(OtpDayLimit::class);
        $dayLimit?->spend();

        Cache::put(CacheOtpVerifier::sendKey($recipient), Str::random(40), CacheOtpVerifier::TTL_SECONDS);
        Cache::put(CacheOtpVerifier::key($recipient), $code, CacheOtpVerifier::TTL_SECONDS);

        try {
            if ($request->recipientField() === 'email') {
                app(SendsEmailOtpCodes::class)->send($recipient, $code);
            } else {
                app(SendsOtpCodes::class)->send($recipient, $code);
            }
        } catch (Throwable $failure) {
            $dayLimit?->refund();

            throw $failure;
        }

        return response()->json([
            'message' => __('magic-starter::auth.otp.sent'),
            'expires_in' => CacheOtpVerifier::TTL_SECONDS,
        ]);
    }

    /**
     * Verify the provided OTP code and sign its recipient in.
     *
     * An account with a confirmed second factor gets the two-factor challenge
     * instead of a token, as on a password sign-in.
     *
     * @param  VerifyOtpRequest  $request  The validated OTP verify request.
     * @return JsonResponse 200 with user and token or a two-factor challenge, 401 on an invalid OTP, 404 if nobody
     *                      holds the recipient, 409 if the account holding it cannot be handed over by a code.
     */
    public function verify(VerifyOtpRequest $request): JsonResponse
    {
        $recipient = $request->recipient();

        if (! app(VerifiesOtpCodes::class)->verify($recipient, $request->validated('code'))) {
            return $this->invalidCode();
        }

        KnownOtpSenders::remember($request->recipientField(), $recipient, (string) $request->ip());

        // A code proves the mailbox, which is all a waiting sign-up was waiting for.
        if (Features::hasPendingSignUpFeatures() && $request->recipientField() === 'email') {
            app(CompletesPendingSignUps::class)->byCode($recipient);
        }

        try {
            $user = app(ResolvesOtpUsers::class)->resolve(
                $request->recipientField(),
                $recipient,
                $request->validated('name'),
                $request,
            );
        } catch (OtpSignInRefused $refusal) {
            return response()->json([
                'message' => $refusal->getMessage(),
                'code' => $refusal->code(),
            ], 409);
        }

        if ($user === null) {
            return response()->json([
                'message' => __('magic-starter::auth.otp.user_not_found'),
            ], 404);
        }

        // A claim or a reset since the user was resolved may have taken the
        // recipient off the account, so the code no longer names it.
        try {
            return $this->signInResponse($user, $request);
        } catch (AuthenticationException) {
            return $this->invalidCode();
        }
    }

    private function invalidCode(): JsonResponse
    {
        return response()->json([
            'message' => __('magic-starter::auth.otp.invalid'),
        ], 401);
    }
}
