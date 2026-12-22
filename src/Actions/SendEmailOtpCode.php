<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\SendsEmailOtpCodes;
use AnilcanCakir\MagicStarter\Notifications\EmailOtpNotification;
use AnilcanCakir\MagicStarter\Support\MailLocale;
use Illuminate\Support\Facades\Notification;
use SensitiveParameter;

/**
 * Default OTP mailer: queues the package's own mail in the language of the request.
 */
class SendEmailOtpCode implements SendsEmailOtpCodes
{
    /**
     * Queue the mail carrying the code.
     *
     * @param  string  $email  The address, lower-cased.
     * @param  string  $code  The OTP code to send.
     */
    public function send(string $email, #[SensitiveParameter] string $code): void
    {
        $recipient = Notification::route('mail', $email);

        $recipient->notify((new EmailOtpNotification($code))->locale(MailLocale::for($recipient)));
    }
}
