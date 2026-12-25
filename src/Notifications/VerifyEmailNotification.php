<?php

namespace AnilcanCakir\MagicStarter\Notifications;

use AnilcanCakir\MagicStarter\Support\VerificationUrl;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

class VerifyEmailNotification extends Notification
{
    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $verificationUrl = $this->resolveVerificationUrl($notifiable);

        return (new MailMessage)
            ->subject((string) __('magic-starter::mail.verify.subject'))
            ->line((string) __('magic-starter::mail.verify.intro'))
            ->action((string) __('magic-starter::mail.verify.action'), $verificationUrl);
    }

    /**
     * Build the verification link, bound to the address by its hash; see {@see VerificationUrl::to()}.
     */
    protected function resolveVerificationUrl(object $notifiable): string
    {
        return VerificationUrl::to(
            $notifiable->getKey(),
            sha1($notifiable->getEmailForVerification()),
            Carbon::now()->addMinutes(60),
        );
    }
}
