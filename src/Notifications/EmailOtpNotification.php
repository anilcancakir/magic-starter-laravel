<?php

namespace AnilcanCakir\MagicStarter\Notifications;

use AnilcanCakir\MagicStarter\Actions\CacheOtpVerifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use SensitiveParameter;

/**
 * Mails a one-time sign-in code to an address that may or may not hold an account.
 *
 * Queued, so the send endpoint takes the same time for every address and a mail
 * transport failure stays out of its answer. The payload is encrypted because a
 * jobs or failed_jobs row would otherwise show the code.
 */
final class EmailOtpNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(
        #[SensitiveParameter]
        public string $code,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(mixed $notifiable): array
    {
        return [
            'mail',
        ];
    }

    public function toMail(mixed $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject((string) __('magic-starter::mail.otp.subject'))
            ->line((string) __('magic-starter::mail.otp.code', [
                'code' => $this->code,
            ]))
            ->line((string) __('magic-starter::mail.otp.expires', [
                'minutes' => intdiv(CacheOtpVerifier::TTL_SECONDS, 60),
            ]))
            ->line((string) __('magic-starter::mail.otp.discard'));
    }
}
