<?php

namespace AnilcanCakir\MagicStarter\Events;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * The owner of a mailbox has taken over an account whose address was never verified.
 *
 * Somebody registered the account on an address they never proved, and the
 * person signing in now proved it, by an emailed code or through a provider.
 * The package removes every way in the first registrant had and keeps the rest
 * of the row. It knows nothing about the tables an application built on top of
 * it, so a consumer that must not hand the first registrant's data to the
 * claimant listens here and deletes or moves its own rows for `$user`.
 *
 * DISPATCHED SYNCHRONOUSLY, from inside the claim's database transaction, and a
 * QUEUED LISTENER IS NOT SUPPORTED: it would run after the claimant is signed
 * in, and its failure could no longer roll the claim back. A listener that
 * throws leaves the account exactly as it was, so keep it synchronous and let
 * it throw.
 *
 * It fires once per claim, before `Verified`, and never for a sign-in that
 * claims nothing: a verified account, one guarded by a second factor, a
 * refused claim or a new account.
 */
class UnverifiedAccountClaimed
{
    /**
     * @param  Authenticatable  $user  The account, its row locked and its address, the claimant's own, not yet marked
     *                                 verified. The first registrant's password, tokens and other ways in are gone.
     * @param  string  $via  What proved the address: `otp` for an emailed code, else the provider's name (`google`).
     */
    public function __construct(
        public readonly Authenticatable $user,
        public readonly string $via,
    ) {}
}
