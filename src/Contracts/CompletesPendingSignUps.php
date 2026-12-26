<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use SensitiveParameter;

/**
 * Turns a pending sign-up into an account once its address is proven.
 *
 * The first proof wins: the other sign-ups of the address end, and an account that holds the address already,
 * however it was made, ends them all.
 */
interface CompletesPendingSignUps
{
    /**
     * Complete the sign-up a mailed link names.
     *
     * @return Authenticatable|bool The account just created, true when this link created it before, false when it
     *                              proves nothing.
     */
    public function byLink(string $id, #[SensitiveParameter] string $token): Authenticatable|bool;

    /**
     * Complete the sign-up a reset link names, with the password chosen on the reset page.
     */
    public function byReset(
        string $email,
        #[SensitiveParameter] string $token,
        #[SensitiveParameter] string $password,
    ): bool;

    /**
     * Complete the newest sign-up of an address a one-time code just proved. The account gets no password.
     */
    public function byCode(string $email): void;
}
