<?php

namespace AnilcanCakir\MagicStarter\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use SensitiveParameter;

/**
 * The mail of a sign-up that waits for its address: the link that proves it, the reset link asked for it, or, with
 * neither, the notice that the address already has an account.
 *
 * One class for all three, queued and encrypted, so the request that sends one cannot be told from the request that
 * sends another.
 */
final class PendingSignUpNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    /**
     * @param  int  $minutes  How long the link in the mail works.
     */
    public function __construct(
        #[SensitiveParameter]
        public ?string $link = null,
        #[SensitiveParameter]
        public ?string $reset = null,
        public int $minutes = 0,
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
        $key = match (true) {
            $this->link !== null => 'pending_sign_up',
            $this->reset !== null => 'pending_sign_up_reset',
            default => 'sign_up_address_in_use',
        };
        $mail = (new MailMessage)
            ->subject((string) __("magic-starter::mail.{$key}.subject"))
            ->line((string) __("magic-starter::mail.{$key}.intro"));
        $url = $this->link ?? $this->reset;

        if ($url !== null) {
            $mail->action((string) __("magic-starter::mail.{$key}.action"), $url)
                ->line((string) __("magic-starter::mail.{$key}.expires", [
                    'minutes' => $this->minutes,
                ]));
        }

        return $mail->line((string) __("magic-starter::mail.{$key}.discard"));
    }
}
