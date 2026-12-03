<?php

namespace AnilcanCakir\MagicStarter\Notifications;

use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Http\Resources\NotificationResource;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Lang;
use onesignal\client\model\LanguageStringMap;
use onesignal\client\model\Notification as OneSignalNotification;

/**
 * Tells an account that a device signed in to it through a device-code approval, so a sign-in the person did not
 * mean to make is seen and revoked.
 *
 * Sent on every device-code mint, in app (database, and live by broadcast) when the notifications feature is on, by
 * push when OneSignal is on, and always by mail; a mail to an account without an address is skipped by the mail
 * channel. The row carries the token id and
 * `revoke_path`, the `sessions/{token}` path the client sends its `DELETE` to; the mail cannot revoke by itself, so
 * it points the person at the sessions list instead.
 *
 * The device label is partly the device's own (`reported_name`), so the mail escapes it: unescaped, a label like
 * `[Verify](https://...)` would render as a link in a mail the account trusts.
 */
class DeviceSignedInNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  string  $device  The label the token was named with, as the session list shows it.
     * @param  string|int  $tokenId  The minted personal access token's key.
     * @param  string|null  $issueCountry  ISO 3166-1 alpha-2 of the address that asked for the code, when known.
     */
    public function __construct(
        public readonly string $device,
        public readonly string|int $tokenId,
        public readonly ?string $issueCountry,
    ) {}

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(mixed $notifiable): array
    {
        // The in-app row needs the notifications feature (its table); the broadcast is the live delivery of that
        // row, so it follows it. The mail always goes.
        $inApp = Features::hasNotificationFeatures();

        return array_values(array_filter([
            $inApp ? 'database' : null,
            Features::hasOnesignalFeatures() ? 'onesignal' : null,
            $inApp ? 'broadcast' : null,
            'mail',
        ]));
    }

    /**
     * The short name magic_notifications' bell listens for; a client matches a frame by exact string.
     */
    public function broadcastAs(): string
    {
        return 'notification.created';
    }

    /**
     * The frame's `type`, as `GET /notifications` answers it ({@see NotificationResource}).
     */
    public function broadcastType(): string
    {
        return class_basename(static::class);
    }

    /**
     * The frame, in the shape `GET /notifications` lists a row ({@see NotificationResource}).
     */
    public function toBroadcast(mixed $notifiable): BroadcastMessage
    {
        return new BroadcastMessage([
            'data' => $this->toArray($notifiable),
            'created_at' => now()->toIso8601String(),
            'read_at' => null,
        ]);
    }

    /**
     * The in-app row, in the `title` and `body` shape the client lists.
     *
     * @return array<string, mixed>
     */
    public function toArray(mixed $notifiable): array
    {
        return [
            'title' => $this->title(),
            'body' => $this->summary(),
            'device' => $this->device,
            'token_id' => $this->tokenId,
            'issue_country' => $this->issueCountry,
            'revoke_path' => 'sessions/' . $this->tokenId,
        ];
    }

    /**
     * The push: the same title and body, and the token to revoke.
     *
     * @return OneSignalNotification<string, mixed>
     */
    public function toOneSignal(mixed $notifiable): OneSignalNotification
    {
        $payload = new OneSignalNotification;

        $payload->setHeadings(new LanguageStringMap(['en' => $this->title()]));
        $payload->setContents(new LanguageStringMap(['en' => $this->summary()]));
        $payload->setData((object) [
            'token_id' => $this->tokenId,
            'revoke_path' => 'sessions/' . $this->tokenId,
        ]);

        return $payload;
    }

    /**
     * The mail: which device, from which country, and where to sign it out.
     */
    public function toMail(mixed $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject(Lang::get('magic-starter::notifications.device_signed_in.mail_subject'))
            ->line(Lang::get('magic-starter::notifications.device_signed_in.mail_intro', [
                'device' => $this->escapeMarkdown($this->device),
            ]));

        if ($this->issueCountry !== null) {
            $mail->line(Lang::get('magic-starter::notifications.device_signed_in.mail_country', [
                'country' => $this->escapeMarkdown($this->issueCountry),
            ]));
        }

        return $mail->line(Lang::get('magic-starter::notifications.device_signed_in.mail_footer'));
    }

    private function title(): string
    {
        return Lang::get('magic-starter::notifications.device_signed_in.title');
    }

    private function summary(): string
    {
        return Lang::get('magic-starter::notifications.device_signed_in.body', [
            'device' => $this->device,
        ]);
    }

    /**
     * Backslash-escape the punctuation Markdown reads as syntax. `<` and `>` are left alone: the mail template's
     * HTML escape already turns them into entities, so they cannot open an autolink.
     */
    private function escapeMarkdown(string $text): string
    {
        return (string) preg_replace('/([\\\\`*_{}\[\]()#+\-.!|~])/', '\\\\$1', $text);
    }
}
