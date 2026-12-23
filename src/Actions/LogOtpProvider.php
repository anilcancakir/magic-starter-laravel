<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\SendsOtpCodes;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * OTP provider implementation that logs the code to the system logger.
 */
class LogOtpProvider implements SendsOtpCodes
{
    /**
     * Write the code to the log, with all but the last two digits of the number masked.
     *
     * @param  string  $phone  The phone number in E.164 format.
     * @param  string  $code  The OTP code to send.
     */
    public function send(string $phone, string $code): void
    {
        Log::info('OTP for ' . Str::mask($phone, '*', 0, -2) . ": {$code}");
    }
}
