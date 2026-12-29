<?php

namespace AnilcanCakir\MagicStarter\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * The mail asking the owner of an account to confirm a provider sign-in that used its address.
 */
final class SocialLinkConfirmationNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    /**
     * The names the providers spell themselves with; any other key is headlined.
     */
    private const PROVIDER_NAMES = [
        'github' => 'GitHub',
    ];

    /**
     * @param  string  $provider  The provider key, such as `google`.
     * @param  int  $minutes  How long the link in the mail works.
     */
    public function __construct(
        #[SensitiveParameter]
        public string $link,
        public string $provider,
        public int $minutes,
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
        $provider = [
            'provider' => self::PROVIDER_NAMES[$this->provider] ?? Str::headline($this->provider),
        ];

        return (new MailMessage)
            ->subject((string) __('magic-starter::mail.social_link.subject', $provider))
            ->line((string) __('magic-starter::mail.social_link.intro', $provider))
            ->action((string) __('magic-starter::mail.social_link.action', $provider), $this->link)
            ->line((string) __('magic-starter::mail.social_link.expires', [
                'minutes' => $this->minutes,
            ]))
            ->line((string) __('magic-starter::mail.social_link.discard'));
    }
}
