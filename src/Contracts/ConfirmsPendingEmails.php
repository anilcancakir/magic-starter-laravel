<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use SensitiveParameter;

/**
 * Moves an account to the address it asked for, once the code or the link mailed there comes back.
 *
 * Only a change {@see UpdatesUserProfiles} started and nothing replaced since can be confirmed. Every refusal is the
 * same false, whatever its cause, an address another account holds included, so the caller has nothing to give away.
 */
interface ConfirmsPendingEmails
{
    /**
     * Confirm by the mailed code. A refused code counts as a guess at the pending change.
     *
     * `$user` is not refreshed; read the account again for its new address.
     *
     * @throws AuthenticationException When the account was claimed or reset since `$user` was loaded.
     */
    public function confirmCode(Authenticatable $user, #[SensitiveParameter] string $code): bool;

    /**
     * Confirm by the token of the mailed link, which needs no session. A link that already moved the account answers
     * true again until it expires.
     *
     * @param  string  $id  The user's primary key as the link carries it, in any shape.
     */
    public function confirmLink(string $id, #[SensitiveParameter] string $token): bool;
}
