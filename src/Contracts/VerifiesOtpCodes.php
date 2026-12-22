<?php

namespace AnilcanCakir\MagicStarter\Contracts;

/**
 * Contract for verifying OTP codes, whichever channel sent them.
 */
interface VerifiesOtpCodes
{
    /**
     * Verify an OTP code for a recipient.
     *
     * An implementation must let a code pass once and bound the wrong guesses.
     *
     * @param  string  $recipient  A phone number in E.164 format or a lower-cased email address.
     * @param  string  $code  The OTP code to verify.
     * @return bool True if verification succeeds, false otherwise.
     */
    public function verify(string $recipient, string $code): bool;
}
