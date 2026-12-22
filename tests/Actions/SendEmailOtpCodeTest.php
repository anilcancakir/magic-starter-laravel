<?php

namespace AnilcanCakir\MagicStarter\Tests\Actions;

use AnilcanCakir\MagicStarter\Actions\SendEmailOtpCode;
use AnilcanCakir\MagicStarter\Contracts\SendsEmailOtpCodes;
use AnilcanCakir\MagicStarter\Notifications\EmailOtpNotification;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;

class SendEmailOtpCodeTest extends TestCase
{
    public function test_the_default_sender_mails_the_code_in_the_request_language(): void
    {
        Notification::fake();
        app()->setLocale('tr');

        app(SendsEmailOtpCodes::class)->send('ada@example.com', '123456');

        $this->assertInstanceOf(SendEmailOtpCode::class, app(SendsEmailOtpCodes::class));
        Notification::assertSentOnDemand(
            EmailOtpNotification::class,
            fn (EmailOtpNotification $notification, array $channels, AnonymousNotifiable $notifiable): bool => $channels === ['mail']
                && $notifiable->routes === ['mail' => 'ada@example.com']
                && $notification->locale === 'tr',
        );
    }

    /**
     * The job row and a failed one outlive the code, so they must not show it.
     */
    public function test_the_mail_is_queued_with_an_encrypted_payload(): void
    {
        $notification = new EmailOtpNotification('123456');

        $this->assertInstanceOf(ShouldQueue::class, $notification);
        $this->assertInstanceOf(ShouldBeEncrypted::class, $notification);
    }

    public function test_the_delivered_mail_reads_in_both_languages(): void
    {
        config([
            'app.key' => 'base64:' . base64_encode(str_repeat('k', 32)),
            'mail.default' => 'array',
            'queue.default' => 'sync',
        ]);

        app()->setLocale('en');
        app(SendsEmailOtpCodes::class)->send('ada@example.com', '123456');
        app()->setLocale('tr');
        app(SendsEmailOtpCodes::class)->send('ada@example.com', '654321');

        [$english, $turkish] = Mail::mailer('array')->getSymfonyTransport()->messages()
            ->map(function (SentMessage $sent): Email {
                $message = $sent->getOriginalMessage();
                $this->assertInstanceOf(Email::class, $message);

                return $message;
            })
            ->all();

        $this->assertSame('Your sign-in code', $english->getSubject());
        $this->assertStringContainsString('123456', (string) $english->getHtmlBody());
        $this->assertStringContainsString('expires in 5 minutes', (string) $english->getHtmlBody());
        $this->assertSame('Giriş kodunuz', $turkish->getSubject());
        $this->assertStringContainsString('654321', (string) $turkish->getTextBody());
        $this->assertStringContainsString('5 dakika', (string) $turkish->getTextBody());
    }
}
