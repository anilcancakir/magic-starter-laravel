<?php

namespace AnilcanCakir\MagicStarter\Actions\Exceptions;

use RuntimeException;

/**
 * A right code for an address whose account must not be handed over by a code.
 *
 * The message is the translated sentence a client shows, `CODE` the stable
 * machine code it switches on.
 */
class OtpSignInRefused extends RuntimeException
{
    public const CODE = 'email_unconfirmed';

    public function __construct()
    {
        parent::__construct((string) __('magic-starter::auth.otp.' . self::CODE));
    }
}
