<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use AnilcanCakir\MagicStarter\Social\SocialSignInRefused;
use AnilcanCakir\MagicStarter\Support\Suspensions\Suspension;
use SensitiveParameter;

/**
 * Joins a provider identity to an account once the mailbox owner confirms the mailed link.
 */
interface ConfirmsSocialLinks
{
    /**
     * Join the identity the link names, once.
     *
     * @return Suspension|bool The suspension that refused it, true when it was joined, false when the link opens
     *                         nothing: unknown, used, replaced, expired, or the account changed since.
     *
     * @throws SocialSignInRefused `social_account_taken` when the identity or the account's place for the provider
     *                             was taken in the meantime.
     */
    public function confirm(string $id, #[SensitiveParameter] string $token): Suspension|bool;
}
