<?php

namespace AnilcanCakir\MagicStarter\Events;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;

/**
 * A social sign-in created this account, and this request is signing its owner in.
 *
 * The seam for what an app asks on its sign-up page and sends with a social
 * sign-in, such as a referral code: read it from `$request`. Those fields come
 * from an unauthenticated client; the package neither validates nor stores
 * them, so validate them here. A password sign-up does not fire this: its
 * fields reach `CreatesUsers`.
 *
 * It fires at most once per created account, with the request that ends in the
 * sign-in: the token request in the native flow, the code exchange in the
 * browser flow. A code that is never redeemed, or a request that fails after
 * creating the account, fires nothing, and no later sign-in fires it either. A
 * linked account, a claimed unverified account, the loser of two racing first
 * sign-ins, a connect and a confirm fire nothing.
 *
 * DISPATCHED SYNCHRONOUSLY, after the account is committed and before the
 * sign-in response is built. A QUEUED LISTENER IS NOT SUPPORTED, because the
 * request cannot be serialised: queue a job with the values you read. What a
 * listener throws is reported through `report()` and never propagated, since
 * the account exists and the ID token or one-time code is spent; listeners
 * registered after it do not run. An exception Laravel does not report, such
 * as a `ValidationException`, an `HttpException` or a `ModelNotFoundException`,
 * leaves no trace: check input with `Validator::fails()` rather than letting
 * one escape. A reported `QueryException` carries the values it bound.
 *
 * WHAT AN OVERRIDE HAS TO KEEP. A replacement for `CreatesUsersFromProvider`
 * needs nothing, a fresh copy of the model included, as long as it only ever
 * answers with an account it created: one that loses a race has to throw, not
 * answer with the winner's account. A replacement for `ResolvesSocialUsers`
 * has to delegate to `Actions\ResolveSocialUser` (by extending or wrapping it),
 * pass it the same `Request` instance and answer with the user it returned;
 * one that creates accounts on its own path fires nothing.
 */
class UserRegisteredFromProvider
{
    /**
     * @param  Authenticatable  $user  The new account. The sign-in response is built from this instance.
     * @param  string  $provider  The provider that signed it up, such as `google`.
     * @param  Request  $request  The request that signs the person in, with whatever fields the app sent in it.
     */
    public function __construct(
        public readonly Authenticatable $user,
        public readonly string $provider,
        public readonly Request $request,
    ) {}
}
