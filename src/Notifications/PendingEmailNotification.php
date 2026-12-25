<?php

namespace AnilcanCakir\MagicStarter\Notifications;

use AnilcanCakir\MagicStarter\Support\PendingEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use SensitiveParameter;

/**
 * Mails the code or the link that proves the address an account asked to move to; exactly one of the two is given.
 *
 * Queued and encrypted as {@see EmailOtpNotification} is, for the same reasons.
 */
final class PendingEmailNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(
        #[SensitiveParameter]
        public ?string $code = null,
        #[SensitiveParameter]
        public ?string $link = null,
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
        $mail = (new MailMessage)
            ->subject((string) __('magic-starter::mail.pending_email.subject'));

        if ($this->link !== null) {
            return $mail
                ->line((string) __('magic-starter::mail.pending_email.link'))
                ->action((string) __('magic-starter::mail.pending_email.action'), $this->link)
                ->line((string) __('magic-starter::mail.pending_email.link_expires', [
                    'minutes' => intdiv(PendingEmail::LINK_SECONDS, 60),
                ]))
                ->line((string) __('magic-starter::mail.pending_email.discard'));
        }

        return $mail
            ->line((string) __('magic-starter::mail.pending_email.code', [
                'code' => $this->code,
            ]))
            ->line((string) __('magic-starter::mail.pending_email.code_expires', [
                'minutes' => intdiv(PendingEmail::CODE_SECONDS, 60),
            ]))
            ->line((string) __('magic-starter::mail.pending_email.discard'));
    }
}
