<?php

namespace AnilcanCakir\MagicStarter\Http\Controllers;

use AnilcanCakir\MagicStarter\Contracts\CompletesPendingSignUps;
use AnilcanCakir\MagicStarter\Http\Controllers\Concerns\AnswersPendingSignUps;
use AnilcanCakir\MagicStarter\Http\Controllers\Concerns\AuthenticatesUsers;
use AnilcanCakir\MagicStarter\Http\Requests\ChangePendingSignUpEmailRequest;
use AnilcanCakir\MagicStarter\Http\Requests\PendingSignUpRequest;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Support\PendingSignUps;
use AnilcanCakir\MagicStarter\Support\SignInStamp;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What a registration that waits for its address can still do: be mailed again, move to another address, and end in a
 * session once the address is proven.
 */
class PendingSignUpController
{
    use AnswersPendingSignUps;
    use AuthenticatesUsers;

    public function __construct(
        protected PendingSignUps $signUps,
    ) {}

    /**
     * Mail the sign-up again. A link sent before stops working.
     */
    public function resend(PendingSignUpRequest $request): JsonResponse
    {
        $handle = (string) $request->validated('handle');
        $signUp = $this->signUps->resend($handle);

        return $signUp === null ? $this->invalidHandle() : $this->pending($signUp, $handle);
    }

    /**
     * Move the sign-up to another address and mail that one.
     */
    public function changeEmail(ChangePendingSignUpEmailRequest $request): JsonResponse
    {
        $handle = (string) $request->validated('handle');
        $signUp = $this->signUps->resend($handle, (string) $request->validated('email'));

        return $signUp === null ? $this->invalidHandle() : $this->pending($signUp, $handle);
    }

    /**
     * Swap the handle for a session, once, after the address was proven by the mailed link.
     *
     * 409 while the address is unproven, 422 for any handle that opens nothing: unknown, spent, expired, or one whose
     * account has had its password changed since.
     */
    public function session(PendingSignUpRequest $request): JsonResponse
    {
        $signUp = $this->signUps->find((string) $request->validated('handle'));

        if ($signUp === null) {
            return $this->invalidHandle();
        }

        if ($signUp->completed_at === null) {
            return response()->json([
                'message' => __('magic-starter::auth.pending_sign_up.unverified'),
                'code' => 'pending_sign_up_unverified',
            ], 409);
        }

        $user = MagicStarter::userModel()::query()->find($signUp->user_id);

        if (! $user instanceof Model
            || ! $user instanceof Authenticatable
            || ! SignInStamp::matches($user, $signUp->stamp)
        ) {
            return $this->invalidHandle();
        }

        // Only one request can take the hash away, so only one gets the session.
        $spent = PendingSignUps::live()
            ->whereKey($signUp->getKey())
            ->where('handle_hash', $signUp->handle_hash)
            ->update(['handle_hash' => null]);

        if ($spent !== 1) {
            return $this->invalidHandle();
        }

        try {
            return $this->opened($user, $request);
        } catch (AuthenticationException) {
            return $this->invalidHandle();
        }
    }

    /**
     * Answer the mailed link: the account is created and signed in, or, on a second opening, only reported.
     */
    public function verify(
        Request $request,
        CompletesPendingSignUps $completions,
        string $id,
        string $hash,
    ): JsonResponse {
        $outcome = $completions->byLink($id, $hash);

        if ($outcome === true) {
            return response()->json([
                'data' => null,
                'message' => __('magic-starter::auth.email.already_verified'),
            ]);
        }

        if ($outcome instanceof Model) {
            try {
                return $this->opened($outcome, $request);
            } catch (AuthenticationException) {
                // Claimed or reset while it was being created: the link has nothing left to open.
            }
        }

        return response()->json([
            'message' => __('magic-starter::auth.pending_sign_up.invalid_link'),
            'code' => 'pending_sign_up_link_invalid',
        ], 422);
    }

    /**
     * @throws AuthenticationException
     */
    private function opened(Model&Authenticatable $user, Request $request): JsonResponse
    {
        $response = $this->signInResponse(
            $user,
            $request,
            (string) __('magic-starter::auth.registration_successful'),
        );
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    private function invalidHandle(): JsonResponse
    {
        $message = __('magic-starter::auth.pending_sign_up.invalid_handle');

        return response()->json([
            'message' => $message,
            'code' => 'pending_sign_up_invalid',
            'errors' => [
                'handle' => [$message],
            ],
        ], 422);
    }
}
