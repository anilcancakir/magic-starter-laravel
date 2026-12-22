<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use AnilcanCakir\MagicStarter\Actions\Exceptions\OtpSignInRefused;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Decides which user a verified one-time code signs in as.
 *
 * Called only after {@see VerifiesOtpCodes} accepted the code, so the caller has
 * proved it holds the recipient. That says nothing about who set up the account
 * found there: an implementation must not leave an earlier registrant of an
 * unverified email a way into the account it signs the mailbox owner in to.
 */
interface ResolvesOtpUsers
{
    /**
     * Resolve the recipient to its user, or create one when registration is on.
     *
     * @param  'email'|'phone'  $field  The user column the recipient is looked up in.
     * @param  string  $recipient  A phone number in E.164 format or a lower-cased email address.
     * @param  string|null  $name  The name for a new account; an existing one keeps its own.
     * @param  Request  $request  Read for the locale and timezone of a new user.
     * @return Model|null The user to sign in, or null when nobody holds the recipient and registration is off.
     *
     * @throws OtpSignInRefused When the account holding the address cannot be handed over by a code.
     */
    public function resolve(string $field, string $recipient, ?string $name, Request $request): ?Model;
}
