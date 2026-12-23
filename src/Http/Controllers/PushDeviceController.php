<?php

namespace AnilcanCakir\MagicStarter\Http\Controllers;

use AnilcanCakir\MagicStarter\Http\Requests\ReleasePushDeviceRequest;
use AnilcanCakir\MagicStarter\Http\Requests\StorePushDeviceStateRequest;
use AnilcanCakir\MagicStarter\Models\PushDevice;
use AnilcanCakir\MagicStarter\Support\SignInStamp;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Schema;

/**
 * Receives what a client's device knows about its own push delivery state.
 *
 * The permission, the opt-in flag and the subscription id live on the device
 * and nowhere else, and OneSignal accepts a push for an unreachable
 * subscription without complaint, so this report is the only evidence the
 * server has. {@see PushDevice::canReachByPush()} reads it.
 *
 * Both routes carry no user segment and both write under the session's user,
 * which is the authorisation: there is no address in the request for a caller
 * to point at somebody else's device.
 */
class PushDeviceController
{
    /**
     * Record one device's push delivery state for the signed-in user.
     *
     * Upserted per (user, subscription id), because one person may carry
     * several devices and a laptop that cannot be paged must not overwrite the
     * phone that can. A subscription id held by another user is released from
     * them once this row is committed, outside that transaction: a device
     * subscription belongs to one person at a time, and a shared or reissued id
     * must not go on vouching for whoever held it before. Answers 204: the client posts this as a side
     * effect of a lifecycle event and reads nothing back.
     *
     * The row is tied to the access token of the request, and goes with it.
     *
     * @throws AuthenticationException When the session ended while the request ran.
     */
    public function store(StorePushDeviceStateRequest $request): Response
    {
        // A guest is answered and not recorded. Nothing is ever sent to one,
        // and an app that opens a guest in the background on every launch
        // would otherwise leave a row per install that nothing deletes. A 204
        // rather than a refusal, so the client's memo settles instead of
        // retrying and logging on every launch.
        if ((bool) ($request->user()->is_guest ?? false)) {
            return response()->noContent();
        }

        $attributes = $request->validated();
        $subscriptionId = self::blankToNull($attributes['subscription_id']);

        // A claim that lands while this runs deletes the account's devices, and
        // this one must not come back after it.
        SignInStamp::guard($request->user(), function (Model $user) use (
            $request,
            $attributes,
            $subscriptionId,
        ): void {
            $tokenId = $this->lockedTokenId($request);

            PushDevice::query()->updateOrCreate(
                [
                    'user_id' => $user->getKey(),
                    // A blank string and a null are the same fact (no address), and
                    // keying on both would give one device two rows.
                    'subscription_id' => $subscriptionId,
                ],
                [
                    'external_id' => self::blankToNull($attributes['external_id']),
                    'reachability' => $attributes['reachability'],
                    'captured_at' => $attributes['captured_at'],
                    // Freshness is measured on the server's clock; `captured_at` is
                    // the device's claim and a wrong device clock must not decide
                    // how long the row stays trusted.
                    'reported_at' => now(),
                    // An application that has not run the migration yet has no such column.
                    ...(Schema::hasColumn('push_devices', 'personal_access_token_id')
                        ? ['personal_access_token_id' => $tokenId]
                        : []),
                ],
            );
        });

        if ($subscriptionId !== null) {
            $this->releaseFromOthers($request->user(), $subscriptionId);
        }

        return response()->noContent();
    }

    /**
     * Stop the caller's device vouching for them, because the person on it is
     * signing out.
     *
     * A sign-out is an event, not a reading, so it is a verb of its own rather
     * than a report describing a state the SDK has not reached yet. The body
     * names the device and nothing else. `subscription_id` is required: a body
     * without one names no device, and reading it as "release all of mine"
     * would strand the caller's other handsets.
     *
     * Answers 204 whether or not a row of the caller's was there to remove. A
     * sign-out is retried after a dropped answer, and a client treats a
     * non-2xx as a failed release and keeps its memo of the report, which the
     * next person signing in on the device would then be deduped against.
     * Another user's subscription id answers the same 204 and removes nothing,
     * so the answer confirms nothing about rows the caller does not own.
     */
    public function release(ReleasePushDeviceRequest $request): Response
    {
        $validated = $request->validated();

        PushDevice::release($request->user(), $validated['subscription_id']);

        return response()->noContent();
    }

    /**
     * The key of the access token the request came with, held until the row is
     * written; null for a session that has none, such as Sanctum's cookie one.
     *
     * A session ended since the guard let the request in has deleted its
     * devices already, and this one must not come back after it.
     *
     * @throws AuthenticationException When the token is gone.
     */
    private function lockedTokenId(Request $request): string|int|null
    {
        $user = $request->user();
        $token = method_exists($user, 'currentAccessToken') ? $user->currentAccessToken() : null;

        if (! $token instanceof Model || ! $token->exists) {
            return null;
        }

        if ($token->newQuery()->whereKey($token->getKey())->sharedLock()->first() === null) {
            throw new AuthenticationException;
        }

        return $token->getKey();
    }

    /**
     * Remove the rows other users hold for the subscription the caller reported.
     *
     * A subscription id names one physical device, and OneSignal delivers to
     * whoever currently holds it. A row of another user's under the same id is
     * a stale claim left by that device moving to this caller, so it can no
     * longer vouch for anybody: removing it can only take away a claim a
     * crafted id has no right to, which fails safe.
     *
     * Call it with no transaction open. Those rows belong to accounts the
     * caller holds no lock on, so each is deleted by its key in a statement of
     * its own, which never holds one row while it waits for another. Two users
     * reporting one device at the same moment may remove each other's row, and
     * the next report writes it again.
     */
    private function releaseFromOthers(Model $user, string $subscriptionId): void
    {
        PushDevice::query()
            ->where('subscription_id', $subscriptionId)
            ->where('user_id', '!=', $user->getKey())
            ->pluck('id')
            ->each(static fn (string|int $id) => PushDevice::query()->whereKey($id)->delete());
    }

    /**
     * An empty string is the same absence a null is, and is stored as one.
     */
    private static function blankToNull(?string $value): ?string
    {
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
