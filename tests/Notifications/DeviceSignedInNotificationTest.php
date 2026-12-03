<?php

namespace AnilcanCakir\MagicStarter\Tests\Notifications;

use AnilcanCakir\MagicStarter\Notifications\DeviceSignedInNotification;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteUser;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Locks the notice a device-code sign-in sends the account: in app, live, by mail and (with OneSignal) by push; it
 * names the device, the token to revoke and the country the code was asked from, and a device label cannot turn
 * the mail into a link.
 */
final class DeviceSignedInNotificationTest extends TestCase
{
    public function test_it_is_queued_and_goes_in_app_live_and_by_mail(): void
    {
        config(['magic-starter.features' => ['notifications']]);
        $notification = $this->notification();

        $this->assertInstanceOf(ShouldQueue::class, $notification);
        $this->assertSame([
            'database',
            'broadcast',
            'mail',
        ], $notification->via($this->recipient()));
    }

    /**
     * Without the notifications feature the host may have no `notifications` table, so only the mail goes.
     */
    public function test_without_the_notifications_feature_it_goes_by_mail_only(): void
    {
        config(['magic-starter.features' => []]);

        $this->assertSame([
            'mail',
        ], $this->notification()->via($this->recipient()));
    }

    public function test_it_also_goes_by_push_when_onesignal_is_on(): void
    {
        config(['magic-starter.features' => ['notifications', 'onesignal']]);

        $this->assertSame([
            'database',
            'onesignal',
            'broadcast',
            'mail',
        ], $this->notification()->via($this->recipient()));
    }

    public function test_push_and_mail_go_without_the_notifications_feature(): void
    {
        config(['magic-starter.features' => ['onesignal']]);

        $this->assertSame([
            'onesignal',
            'mail',
        ], $this->notification()->via($this->recipient()));
    }

    public function test_the_row_carries_the_device_the_token_and_the_issue_country(): void
    {
        $data = $this->notification()->toArray($this->recipient());

        $this->assertSame('New sign-in on a device', $data['title']);
        $this->assertSame('Apple TV (tvOS) signed in to your account.', $data['body']);
        $this->assertSame('Apple TV (tvOS)', $data['device']);
        $this->assertSame('9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6d', $data['token_id']);
        $this->assertSame('TR', $data['issue_country']);
        $this->assertSame('sessions/9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6d', $data['revoke_path']);
    }

    public function test_the_live_frame_is_the_row_under_the_bell_event(): void
    {
        $notification = $this->notification();
        $frame = $notification->toBroadcast($this->recipient());

        $this->assertSame('notification.created', $notification->broadcastAs());
        $this->assertSame('DeviceSignedInNotification', $notification->broadcastType());
        $this->assertSame($notification->toArray($this->recipient()), $frame->data['data']);
        $this->assertNull($frame->data['read_at']);
    }

    public function test_the_push_carries_generic_text_and_the_token(): void
    {
        $push = $this->notification()->toOneSignal($this->recipient());

        $this->assertSame('New sign-in on a device', $push->getHeadings()->getEn());
        $this->assertSame('Apple TV (tvOS) signed in to your account.', $push->getContents()->getEn());
        $this->assertSame('9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6d', $push->getData()->token_id);
    }

    public function test_the_mail_names_the_device_and_the_country(): void
    {
        $mail = $this->notification()->toMail($this->recipient());

        $this->assertSame('A new device signed in to your account', $mail->subject);
        $this->assertSame([
            'Apple TV \(tvOS\) signed in to your account with a code you approved.',
            'The code was asked for from this country: TR.',
            'If this was not you, sign that device out under Sessions in the app.',
        ], $mail->introLines);
    }

    public function test_the_mail_leaves_the_country_out_when_it_is_unknown(): void
    {
        $mail = (new DeviceSignedInNotification('Apple TV', 'token-1', null))->toMail($this->recipient());

        $this->assertSame([
            'Apple TV signed in to your account with a code you approved.',
            'If this was not you, sign that device out under Sessions in the app.',
        ], $mail->introLines);
    }

    public function test_a_device_label_cannot_become_a_link_in_the_mail(): void
    {
        $mail = (new DeviceSignedInNotification('[Verify](https://evil.test)', 'token-1', null))
            ->toMail($this->recipient());

        $html = (string) $mail->render();

        $this->assertStringNotContainsString('href="https://evil.test"', $html);
        $this->assertStringContainsString('[Verify](https://evil.test)', $html);
    }

    public function test_every_line_is_turkish_for_a_turkish_recipient(): void
    {
        app()->setLocale('tr');

        $notification = $this->notification();
        $data = $notification->toArray($this->recipient());
        $mail = $notification->toMail($this->recipient());

        $this->assertSame('Yeni bir cihazda oturum açıldı', $data['title']);
        $this->assertSame('Apple TV (tvOS) hesabınızda oturum açtı.', $data['body']);
        $this->assertSame('Hesabınızda yeni bir cihazda oturum açıldı', $mail->subject);
        $this->assertSame([
            'Apple TV \(tvOS\), onayladığınız bir kodla hesabınızda oturum açtı.',
            'Kod şu ülkeden istendi: TR.',
            'Bu siz değilseniz, uygulamadaki Oturumlar bölümünden o cihazın oturumunu kapatın.',
        ], $mail->introLines);
    }

    private function notification(): DeviceSignedInNotification
    {
        return new DeviceSignedInNotification(
            device: 'Apple TV (tvOS)',
            tokenId: '9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6d',
            issueCountry: 'TR',
        );
    }

    private function recipient(): ConcreteUser
    {
        return new ConcreteUser([
            'email' => 'jane@example.com',
        ]);
    }
}
