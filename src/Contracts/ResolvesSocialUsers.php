<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use AnilcanCakir\MagicStarter\Social\SocialSignInRefused;
use AnilcanCakir\MagicStarter\Social\VerifiedIdentity;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;

/**
 * Decides which user a verified provider identity signs in as.
 *
 * The answer is keyed on the linked `social_accounts` row, never on the email:
 * an implementation must not attach an identity to an existing account because
 * the addresses match, since a provider's email claim is not proof that the
 * person owns the account holding that address. The one exception is an
 * account that never verified its address either: a provider that vouches for
 * the address proves the mailbox as a reset would, so the default action
 * claims that account after dropping everything its pre-registrant could use.
 */
interface ResolvesSocialUsers
{
    /**
     * Resolve the identity to its linked user, or create one for a new identity.
     *
     * @param  Request  $request  the sign-in request, read for locale and timezone of a new user
     * @return Authenticatable the user to issue a token for
     *
     * @throws SocialSignInRefused `social_email_taken` when an unlinked account holds the address,
     *                             `provider_email_missing` when a new identity carries no address,
     *                             `social_link_confirmation_required` (a subclass) when its owner was mailed instead
     * @throws AuthenticationException When the account was claimed or reset while this ran.
     */
    public function resolve(VerifiedIdentity $identity, Request $request): Authenticatable;
}
