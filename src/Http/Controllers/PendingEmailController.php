<?php

namespace AnilcanCakir\MagicStarter\Http\Controllers;

use AnilcanCakir\MagicStarter\Contracts\ConfirmsPendingEmails;
use AnilcanCakir\MagicStarter\Http\Requests\ConfirmPendingEmailRequest;
use AnilcanCakir\MagicStarter\Http\Resources\UserResource;
use Illuminate\Http\JsonResponse;

/**
 * Takes the code that proves the address an account asked to move to.
 */
class PendingEmailController
{
    /**
     * Move the signed-in account to its pending address.
     *
     * Every refused code gets one answer, and a 422 rather than a 401: the caller is signed in, and a client drops
     * its session on a 401.
     */
    public function confirm(ConfirmPendingEmailRequest $request): UserResource|JsonResponse
    {
        $user = $request->user();

        if (! app(ConfirmsPendingEmails::class)->confirmCode($user, $request->validated('code'))) {
            $message = __('magic-starter::auth.pending_email.invalid_code');

            return response()->json([
                'message' => $message,
                'code' => 'pending_email_code_invalid',
                'errors' => [
                    'code' => [
                        $message,
                    ],
                ],
            ], 422);
        }

        return new UserResource($user->fresh());
    }
}
