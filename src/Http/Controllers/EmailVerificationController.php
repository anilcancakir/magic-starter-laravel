<?php

namespace AnilcanCakir\MagicStarter\Http\Controllers;

use AnilcanCakir\MagicStarter\Contracts\ConfirmsPendingEmails;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Http\Controllers\Concerns\FindsRecords;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Social\UnconfirmedLinks;
use Illuminate\Auth\Events\Verified;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Handles email verification link delivery and email address verification.
 *
 * The `sendVerificationNotification` endpoint requires authentication (auth:sanctum)
 * and is rate-limited. The `verify` endpoint is public but protected by a signed URL.
 */
class EmailVerificationController
{
    use FindsRecords;

    /**
     * Send an email verification notification to the authenticated user.
     *
     * @param  Request  $request  The incoming HTTP request.
     */
    public function sendVerificationNotification(Request $request): JsonResponse
    {
        // 1. Skip if already verified — no point re-sending.
        if ($request->user()->hasVerifiedEmail()) {
            return response()->json(['message' => __('magic-starter::auth.verification.already_verified')], 200);
        }

        // 2. Guard against users with no email address.
        if (empty($request->user()->email)) {
            return response()->json(['message' => __('magic-starter::auth.verification.no_email')], 400);
        }

        // 3. Send the signed verification URL via email.
        $request->user()->sendEmailVerificationNotification();

        return response()->json(['message' => __('magic-starter::auth.verification.link_sent')], 202);
    }

    /**
     * Mark the authenticated user's email address as verified.
     *
     * The route is protected by a signed URL — no auth:sanctum required.
     * The hash parameter is validated against the user's current email address
     * to prevent link re-use after an email change. A completed verification
     * proves control of the mailbox, so it also severs the provider links that
     * mailbox's owner never confirmed.
     *
     * With the `pending-email` feature the link that moves an account to a new
     * address ends here too. It is asked about first, because a guest reads as
     * verified and would never get past the check below.
     *
     * @param  Request  $request  The incoming HTTP request.
     * @param  string  $id  The user's primary key.
     * @param  string  $hash  The SHA-1 hash of the user's email address, or the token of a pending email link.
     */
    public function verify(
        Request $request,
        string $id,
        string $hash,
        UnconfirmedLinks $unconfirmedLinks,
    ): JsonResponse {
        if (Features::hasPendingEmailFeatures() && app(ConfirmsPendingEmails::class)->confirmLink($id, $hash)) {
            return response()->json(['message' => __('magic-starter::auth.verification.verified')], 200);
        }

        $verified = null;

        // The user model's trait fires `Verified` while it marks the address, and
        // a listener may send a mail or queue a job, so the event waits for the commit.
        $refusal = Event::defer(
            function () use ($id, $hash, &$verified): ?JsonResponse {
                return DB::transaction(function () use ($id, $hash, &$verified): ?JsonResponse {
                    // 1. Resolve the user by ID, 404 if not found. The lock keeps the address
                    //    the link is checked against until it is marked. The link is its own
                    //    proof, so it is not held to a sign-in as a request with a session is.
                    $user = $this->findOrNotFound(MagicStarter::userModel()::query()->lockForUpdate(), $id);

                    // 2. Validate the hash to ensure the link matches the current email. A pending
                    //    email link also reaches models that verify no address of their own.
                    if (! method_exists($user, 'getEmailForVerification')
                        || ! hash_equals(sha1($user->getEmailForVerification()), $hash)
                    ) {
                        return response()->json([
                            'message' => __('magic-starter::auth.verification.invalid_link'),
                        ], 403);
                    }

                    // 3. Skip if already verified, an idempotent response.
                    if ($user->hasVerifiedEmail()) {
                        return response()->json([
                            'message' => __('magic-starter::auth.verification.already_verified'),
                        ], 200);
                    }

                    // 4. Mark as verified.
                    $verified = $user->markEmailAsVerified() ? $user : null;

                    return null;
                });
            },
            [Verified::class],
        );

        if ($refusal !== null) {
            return $refusal;
        }

        // 5. Only a verification that took severs the links the owner never confirmed.
        if ($verified instanceof Authenticatable) {
            $unconfirmedLinks->sever($verified);
        }

        return response()->json(['message' => __('magic-starter::auth.verification.verified')], 200);
    }
}
