<?php

namespace AnilcanCakir\MagicStarter\Http\Controllers;

use AnilcanCakir\MagicStarter\Contracts\VerifiesOtpCodes;
use AnilcanCakir\MagicStarter\Http\Requests\ConfirmIdentityRequest;
use AnilcanCakir\MagicStarter\Social\StepUpConfirmations;
use AnilcanCakir\MagicStarter\Support\IdentityCodeRecipient;
use AnilcanCakir\MagicStarter\Support\KnownOtpSenders;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/**
 * Turns a one-time code into the confirmation token the sensitive endpoints take.
 */
class ConfirmIdentityController
{
    /**
     * Mint a confirmation for a password-less account that proves its own address.
     *
     * The address comes from the account, never from the request, so a code sent
     * anywhere else confirms nothing. A wrong code answers 422 and not 401: the
     * caller is signed in, and a client drops its session on a 401.
     *
     * @throws ValidationException When the code is wrong, or the account cannot confirm with one.
     */
    public function store(ConfirmIdentityRequest $request): JsonResponse
    {
        $user = $request->user();
        $recipient = IdentityCodeRecipient::for($user);

        if ($recipient === null) {
            throw ValidationException::withMessages([
                'code' => __('magic-starter::social.step_up_required'),
            ]);
        }

        if (! app(VerifiesOtpCodes::class)->verify($recipient->address, $request->validated('code'))) {
            throw ValidationException::withMessages([
                'code' => __('magic-starter::auth.otp.invalid'),
            ]);
        }

        KnownOtpSenders::remember($recipient->channel, $recipient->address, (string) $request->ip());

        return response()->json([
            'data' => [
                'confirmation_token' => app(StepUpConfirmations::class)->mint($user),
            ],
        ]);
    }
}
