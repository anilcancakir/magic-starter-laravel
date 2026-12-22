<?php

namespace AnilcanCakir\MagicStarter\Events;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * The owner of a mailbox has taken over an account whose address was never verified.
 *
 * Somebody registered the account on an address they never proved, and the
 * person signing in now proved it, by an emailed code or through a provider.
 * Often both are one person who never opened the verification mail, and the
 * package cannot tell. It has removed the password, the remember token (and
 * with it every sign-in still under way), the phone while phone codes are on,
 * approved device codes, the provider links the mailbox owner never confirmed,
 * every token and the push devices. It keeps the rest of the row and knows
 * nothing about an application's own tables, so a consumer that must not hand
 * their rows to a stranger listens here and sets them aside.
 *
 * DISPATCHED SYNCHRONOUSLY, from inside the claim's database transaction, and a
 * QUEUED LISTENER IS NOT SUPPORTED: it would run after the claimant is signed
 * in, and its failure could no longer roll the claim back. A listener that
 * throws rolls the claim back, its own database writes on that connection
 * included, so keep it synchronous and let it throw. A file or a network call
 * does not roll back and belongs in `DB::afterCommit()`.
 *
 * It fires once per claim, before `Verified`, and never for a sign-in that
 * claims nothing (a verified account, one guarded by a second factor, a new
 * account) or for a password reset. A social sign-in links its provider after
 * the event and can still be refused there, which rolls the claim back too.
 */
class UnverifiedAccountClaimed
{
    /**
     * @param  Authenticatable  $user  The account, its row locked and its address, the claimant's own, not yet marked
     *                                 verified. Change and save this instance: the sign-in may answer from it.
     * @param  string  $via  What proved the address: `otp` for an emailed code, else the provider's name (`google`).
     */
    public function __construct(
        public readonly Authenticatable $user,
        public readonly string $via,
    ) {}
}
