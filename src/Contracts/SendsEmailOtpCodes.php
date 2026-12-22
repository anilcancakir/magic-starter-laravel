<?php

namespace AnilcanCakir\MagicStarter\Contracts;

/**
 * Contract for mailing OTP codes.
 *
 * Separate from {@see SendsOtpCodes}, which an application binds to its SMS provider.
 */
interface SendsEmailOtpCodes
{
    /**
     * Send an OTP code to an email address.
     *
     * Called for every requested address, whether or not an account holds it.
     *
     * @param  string  $email  The address, lower-cased.
     * @param  string  $code  The OTP code to send.
     */
    public function send(string $email, string $code): void;
}
