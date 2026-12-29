<?php

namespace AnilcanCakir\MagicStarter\Http\Controllers;

use AnilcanCakir\MagicStarter\Contracts\ConfirmsSocialLinks;
use AnilcanCakir\MagicStarter\Http\Controllers\Concerns\AnswersSocialLinks;
use AnilcanCakir\MagicStarter\Http\Controllers\Concerns\AuthenticatesUsers;
use AnilcanCakir\MagicStarter\Http\Middleware\EnforceSuspension;
use AnilcanCakir\MagicStarter\Http\Requests\SocialLinkRequest;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Social\SocialSignInRefused;
use AnilcanCakir\MagicStarter\Support\MailLocale;
use AnilcanCakir\MagicStarter\Support\SocialLinkConfirmations;
use AnilcanCakir\MagicStarter\Support\Suspensions\Suspension;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\App;

/**
 * What a sign-in that waits for its mailbox owner can still do: be mailed again, and end in a session once the link
 * was confirmed. Beside them, the two doors of the mailed link.
 *
 * The routes join no middleware group, so `id` and `hash` arrive as strings and the signature with the token is the
 * whole credential of the link.
 */
class SocialLinkController
{
    use AnswersSocialLinks;
    use AuthenticatesUsers;

    public function __construct(
        protected SocialLinkConfirmations $confirmations,
    ) {}

    /**
     * Mail the link again. A link sent before stops working. 429 until the wait has passed.
     */
    public function resend(SocialLinkRequest $request): JsonResponse
    {
        $handle = (string) $request->validated('handle');
        $confirmation = $this->confirmations->find($handle);

        if ($confirmation === null) {
            return $this->invalidHandle();
        }

        try {
            $mailed = $this->confirmations->resend($confirmation);
        } catch (AuthenticationException) {
            $mailed = null;
        }

        if ($mailed === null) {
            return $this->invalidHandle();
        }

        if (! $mailed) {
            $seconds = $this->confirmations->retryAfter($confirmation);

            return response()->json([
                'message' => __('magic-starter::social.social_link_resend_too_soon'),
                'code' => 'social_link_resend_too_soon',
                'data' => [
                    'retry_after' => $seconds,
                ],
            ], 429, [
                'Retry-After' => $seconds,
            ]);
        }

        return $this->socialLinkWaiting($confirmation->refresh(), $handle, [
            'message' => (string) __('magic-starter::social.social_link_sent'),
        ], 202);
    }

    /**
     * Swap the handle for a session, once, after the mailed link was confirmed.
     *
     * 409 while it was not, 422 for any handle that opens nothing: unknown, spent, expired, or one whose account or
     * link has changed since. The account's second factor is asked as at every sign-in.
     */
    public function session(SocialLinkRequest $request): JsonResponse
    {
        $confirmation = $this->confirmations->find((string) $request->validated('handle'));

        if ($confirmation === null) {
            return $this->invalidHandle();
        }

        $user = MagicStarter::userModel()::query()->find($confirmation->user_id);

        if (! $user instanceof Model
            || ! $user instanceof Authenticatable
            || ! SocialLinkConfirmations::stands($confirmation, $user)
        ) {
            return $this->invalidHandle();
        }

        if ($confirmation->confirmed_at === null) {
            return response()->json([
                'message' => __('magic-starter::social.social_link_unconfirmed'),
                'code' => 'social_link_unconfirmed',
            ], 409);
        }

        if (! $this->stillLinked($confirmation->user_id, $confirmation->provider, $confirmation->provider_user_id)) {
            return $this->invalidHandle();
        }

        $refusal = EnforceSuspension::refusalFor($user);

        if ($refusal !== null) {
            return $refusal;
        }

        // Only one request can take the hash away, so only one gets the session.
        $spent = SocialLinkConfirmations::live()
            ->whereKey($confirmation->getKey())
            ->where('handle_hash', $confirmation->handle_hash)
            ->update([
                'handle_hash' => null,
            ]);

        if ($spent !== 1) {
            return $this->invalidHandle();
        }

        try {
            $response = $this->signInResponse($user, $request);
        } catch (AuthenticationException) {
            return $this->invalidHandle();
        }

        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /**
     * Ask to confirm. Changes nothing, because mail scanners open links.
     */
    public function show(Request $request, string $id, string $hash): Response
    {
        if (! $this->speakToOwner($id, $hash)) {
            return $this->page('invalid', status: 422);
        }

        // The same signed url: the signature covers the path and the query, not the method.
        return $this->page('confirm', action: $request->getRequestUri());
    }

    /**
     * Join the identity, once. Answers JSON to a client's page and a page to a browser that posted the API's own.
     */
    public function confirm(
        Request $request,
        ConfirmsSocialLinks $links,
        string $id,
        string $hash,
    ): JsonResponse|Response {
        // Read before the link is spent: a browser's page is written in the owner's language, as the mail was.
        if (! $request->expectsJson()) {
            $this->speakToOwner($id, $hash);
        }

        try {
            $outcome = $links->confirm($id, $hash);
        } catch (SocialSignInRefused $refusal) {
            return $request->expectsJson()
                ? $this->socialRefusal($refusal->code(), 409)
                : $this->page('taken', status: 409);
        }

        if ($outcome instanceof Suspension) {
            return $request->expectsJson()
                ? response()->json(['code' => 'account_suspended', ...$outcome->toArray()], 403)
                : $this->page('suspended', status: 403);
        }

        if (! $outcome) {
            return $request->expectsJson()
                ? $this->socialRefusal('social_link_invalid', 422)
                : $this->page('invalid', status: 422);
        }

        return $request->expectsJson()
            ? response()->json([
                'data' => null,
                'message' => __('magic-starter::social.social_link_confirmed'),
            ])
            : $this->page('done');
    }

    /**
     * Take the language of the account a live link names; false when the link names none.
     */
    private function speakToOwner(string $id, string $hash): bool
    {
        $confirmation = $this->confirmations->waiting($id, $hash);
        $user = $confirmation === null
            ? null
            : MagicStarter::userModel()::query()->find($confirmation->user_id);

        if ($user === null) {
            return false;
        }

        App::setLocale(MailLocale::for($user));

        return true;
    }

    /**
     * Whether the joined identity is still on the account: a disconnect since then ends the handle.
     */
    private function stillLinked(string|int $userId, string $provider, string $providerUserId): bool
    {
        return MagicStarter::socialAccountModel()::query()
            ->where('user_id', $userId)
            ->where('provider', $provider)
            ->where('provider_user_id', $providerUserId)
            ->exists();
    }

    private function invalidHandle(): JsonResponse
    {
        $message = __('magic-starter::social.social_link_handle_invalid');

        return response()->json([
            'message' => $message,
            'code' => 'social_link_handle_invalid',
            'errors' => [
                'handle' => [$message],
            ],
        ], 422);
    }

    /**
     * @param  'confirm'|'done'|'invalid'|'taken'|'suspended'  $state
     * @param  string|null  $action  The signed url to post to, only in `confirm`.
     */
    private function page(string $state, ?string $action = null, int $status = 200): Response
    {
        return response()
            ->view('magic-starter::social-link.confirm', [
                'state' => $state,
                'action' => $action,
            ], $status)
            ->header('Referrer-Policy', 'no-referrer')
            ->header('Cache-Control', 'no-store');
    }
}
