<?php

namespace AnilcanCakir\MagicStarter\Http\Controllers\Concerns;

use AnilcanCakir\MagicStarter\Models\PendingSignUp;
use Illuminate\Http\JsonResponse;

/**
 * The one answer to a registration, a resend and a change of address, whoever holds the address.
 */
trait AnswersPendingSignUps
{
    private function pending(PendingSignUp $signUp, string $handle): JsonResponse
    {
        return response()->json([
            'data' => [
                'handle' => $handle,
                'email' => $signUp->email,
                'expires_at' => $signUp->expires_at->toJSON(),
            ],
            'message' => __('magic-starter::auth.pending_sign_up.sent'),
        ], 202);
    }
}
