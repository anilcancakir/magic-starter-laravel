<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use AnilcanCakir\MagicStarter\Support\PendingEmail;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Contract for updating user profile information.
 *
 * With `Features::pendingEmail()` on, an `email` other than the user's own is not saved: the default action keeps the
 * current address and mails the new one a code or a link, which {@see ConfirmsPendingEmails} takes. An action of the
 * host's own has to do the same, or the address changes without that proof. A save by staff in the admin panel is the
 * exception: {@see PendingEmail::isRequired()} is false there, and the address is saved at once.
 */
interface UpdatesUserProfiles
{
    /**
     * Validate and update the given user's profile information.
     *
     * It does not check who is asking. `PUT user/profile` asks for the password, or another proof, before it passes a
     * new address on; a caller of its own has to do so itself. The proof is not part of the input.
     *
     * @param  Authenticatable  $user  The user to update.
     * @param  array<string, mixed>  $input  The validated profile data.
     */
    public function update(Authenticatable $user, array $input): void;
}
