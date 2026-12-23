<?php

namespace AnilcanCakir\MagicStarter\Http\Controllers;

use AnilcanCakir\MagicStarter\Contracts\RevokesApiTokens;
use AnilcanCakir\MagicStarter\Contracts\SchedulesUserDeletion;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Http\Controllers\Concerns\AuthenticatesUsers;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Social\AppleNotificationVerifier;
use AnilcanCakir\MagicStarter\Social\InvalidIdentityException;
use AnilcanCakir\MagicStarter\Support\IdentityCodeRecipient;
use AnilcanCakir\MagicStarter\Traits\HasSocialAccounts;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Keeps a Sign in with Apple link in step with the account at Apple, from the
 * server-to-server notifications Apple posts when a user stops using Sign in
 * with Apple for the app, deletes their Apple Account, or toggles mail
 * forwarding for a private relay address.
 *
 * The request carries no credential of its own: the JWS signature is the
 * authentication, so nothing in the body is read before
 * {@see AppleNotificationVerifier} has accepted it. An unverifiable payload
 * answers 400; every verified one answers 200, an unknown subject or an event
 * type this package does not act on included, because Apple retries anything
 * else and no retry can make those actionable.
 *
 * A revoked consent keeps the link with `revoked_at` set, so the next sign-in
 * with the same subject reactivates it. A deleted Apple Account schedules an
 * orphan deletion only when Apple was the user's last way in; the deletion is
 * scheduled, never performed here.
 */
class AppleNotificationController
{
    use AuthenticatesUsers;

    /**
     * Apply one Apple notification.
     *
     * @throws Throwable When applying a verified event fails; the claim is
     *                   released first so Apple's retry is processed.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $verifier = app(AppleNotificationVerifier::class);
        $payload = $request->input('payload');

        // 1. Verify before reading anything: the signature is the only credential.
        try {
            $notification = $verifier->verify(is_string($payload) ? $payload : '');
        } catch (InvalidIdentityException) {
            return $this->socialRefusal(InvalidIdentityException::ERROR_CODE, 400);
        }

        // 2. A delivery already applied is acknowledged, not applied twice.
        if (! $verifier->claim($notification['jti'])) {
            return response()->json(status: 200);
        }

        // 3. Apply atomically, releasing the claim on failure so the retry is not a no-op.
        try {
            $this->apply(
                $notification['type'],
                $notification['subject'],
                $notification['email'],
            );
        } catch (Throwable $exception) {
            $verifier->release($notification['jti']);

            throw $exception;
        }

        return response()->json(status: 200);
    }

    /**
     * Apply a verified event to the Apple link it names, if this deployment holds one.
     *
     * One transaction, which locks the user before the link as a claim, a
     * connect and a disconnect do. A mailbox owner may have claimed the account
     * and removed the link since it was found; the notification is then about
     * the registrant and must not sign the owner out or schedule their deletion.
     */
    protected function apply(?string $type, ?string $subject, ?string $email): void
    {
        if ($subject === null) {
            return;
        }

        $links = MagicStarter::socialAccountModel()::query()
            ->where('provider', 'apple')
            ->where('provider_user_id', $subject);

        // Read outside the transaction, to know whose row to lock before the link's.
        $userId = $links->clone()->value('user_id');

        if ($userId === null) {
            return;
        }

        DB::transaction(function () use ($links, $userId, $type, $email): void {
            $user = MagicStarter::userModel()::query()->whereKey($userId)->lockForUpdate()->first();
            $account = $links->where('user_id', $userId)->lockForUpdate()->first();

            if ($account === null) {
                return;
            }

            $account->setRelation('user', $user);

            match ($type) {
                'consent-revoked' => $this->revoke($account),
                'account-deleted' => $this->forget($account),
                'email-enabled', 'email-disabled' => $email === null
                    ? null
                    : $account->forceFill(['email_at_link' => $email])->save(),
                default => null,
            };
        });
    }

    /**
     * Stop the link signing anybody in, and sign the user out everywhere.
     */
    protected function revoke(Model $account): void
    {
        $this->markRevoked($account);
        $this->signOut($account);
    }

    /**
     * Revoke the link, then schedule an orphan deletion when it was the user's last way in.
     *
     * Scheduling locks the account, which already revokes every token, so the
     * user is signed out here only when nothing is scheduled.
     */
    protected function forget(Model $account): void
    {
        $this->markRevoked($account);

        $user = $account->getAttribute('user');

        if ($user instanceof Authenticatable && $this->wasLastWayIn($user, $account)) {
            app(SchedulesUserDeletion::class)->schedule($user, orphan: true);

            return;
        }

        $this->signOut($account);
    }

    /**
     * Mark the link revoked and drop the refresh token Apple has already invalidated.
     */
    protected function markRevoked(Model $account): void
    {
        $account->forceFill([
            'revoked_at' => $account->getAttribute('revoked_at') ?? now(),
            'refresh_token' => null,
        ])->save();
    }

    /**
     * Sign the link's user out of every device.
     */
    protected function signOut(Model $account): void
    {
        $user = $account->getAttribute('user');

        if ($user instanceof Authenticatable) {
            app(RevokesApiTokens::class)->revoke($user);
        }
    }

    /**
     * Whether the user has no password, no code by email or phone and no other active provider link.
     *
     * A user model without {@see HasSocialAccounts}
     * cannot say whether it has a password, so it is treated as having one: a
     * wrong answer here would schedule a deletion nobody asked for.
     */
    protected function wasLastWayIn(Authenticatable $user, Model $account): bool
    {
        if (! method_exists($user, 'hasPassword')
            || $user->hasPassword()
            || $this->signsInByMailedCode($user)
            || IdentityCodeRecipient::reachablePhone($user) !== null
        ) {
            return false;
        }

        return ! MagicStarter::socialAccountModel()::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->whereKeyNot($account->getKey())
            ->whereNull('revoked_at')
            ->exists();
    }

    /**
     * Whether a mailed code still opens the account: the address is proven, and the mail arrives.
     *
     * A guest is signed in by no mailed code, and Apple's relay stops forwarding with the Apple account it belonged to.
     */
    private function signsInByMailedCode(Authenticatable $user): bool
    {
        return Features::hasEmailOtpFeatures()
            && ! ($user->is_guest ?? false)
            && ($user->email ?? '') !== ''
            && ($user->email_verified_at ?? null) !== null
            && ! Str::endsWith(Str::lower($user->email), '@privaterelay.appleid.com');
    }
}
