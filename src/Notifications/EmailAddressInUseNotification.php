<?php

namespace AnilcanCakir\MagicStarter\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the owner of an address that somebody asked to move another account to it, and that nothing changed.
 *
 * It takes the place of {@see PendingEmailNotification} and is queued and encrypted alike, so the request that sends
 * one cannot be told from the request that sends the other. It carries no code.
 */
final class EmailAddressInUseNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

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
            ->subject((string) __('magic-starter::mail.email_in_use.subject'))
            ->line((string) __('magic-starter::mail.email_in_use.intro'))
            ->line((string) __('magic-starter::mail.email_in_use.sign_in'))
            ->line((string) __('magic-starter::mail.email_in_use.discard'));
    }
}
