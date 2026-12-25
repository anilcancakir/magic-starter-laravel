<?php

namespace AnilcanCakir\MagicStarter\Tests\Support;

use AnilcanCakir\MagicStarter\Actions\OpenSupportConversation;
use AnilcanCakir\MagicStarter\Actions\ReplyToSupportConversation;
use AnilcanCakir\MagicStarter\Enums\SupportConversationSource;
use AnilcanCakir\MagicStarter\Events\SupportConversationNeedsStaff;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarterServiceProvider;
use AnilcanCakir\MagicStarter\Models\SupportConversation;
use AnilcanCakir\MagicStarter\Notifications\SupportReplyNotification;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteUser;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\SanctumServiceProvider;

/**
 * `support.public.enabled` off closes the door with no sign-in: its three routes are never registered and nothing
 * mailed to a visitor links to them, while the signed-in desk stays.
 */
class SupportPublicDoorTest extends TestCase
{
    /**
     * @param  \Illuminate\Foundation\Application  $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            SanctumServiceProvider::class,
            MagicStarterServiceProvider::class,
        ];
    }

    /**
     * @param  \Illuminate\Foundation\Application  $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('magic-starter.features', [
            Features::support(),
        ]);
        $app['config']->set('auth.providers.users.model', ConcreteUser::class);
        $app['config']->set('magic-starter.support.public.enabled', false);
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'create_users_table.php',
            'create_support_conversations_table.php',
            'create_support_messages_table.php',
            'add_ai_columns_to_support_tables.php',
        ] as $file) {
            $this->artisan('migrate', [
                '--path' => __DIR__ . '/../../database/migrations/' . $file,
                '--realpath' => true,
            ]);
        }

        config()->set('magic-starter.support.public.thread_url', 'https://app.test/support/thread/{token}');
        config()->set('magic-starter.support.mail.ticket_created', true);

        Notification::fake();
        Event::fake([
            SupportConversationNeedsStaff::class,
        ]);
    }

    public function test_the_three_routes_are_not_registered(): void
    {
        $this->postJson('/support/public/conversations', [
            'email' => 'visitor@example.com',
            'name' => 'Visitor',
            'body' => 'Hello',
        ])->assertNotFound();
        $this->getJson('/support/public/thread/abc')->assertNotFound();
        $this->postJson('/support/public/thread/abc', [
            'body' => 'Hello',
        ])->assertNotFound();

        $uris = collect(Route::getRoutes()->getRoutes())->map->uri();
        $public = $uris->filter(static fn (string $uri): bool => str_contains($uri, 'support/public'));

        $this->assertSame([], $public->all());
        $this->assertContains('support/conversations', $uris->all());
    }

    public function test_a_visitor_opening_is_confirmed_by_no_mail(): void
    {
        $conversation = app(OpenSupportConversation::class)->openPublic([
            'email' => 'visitor@example.com',
            'name' => 'Visitor',
            'body' => 'Hello',
        ]);

        Notification::assertNothingSent();
        $this->assertNull($conversation->refresh()->thread_token_hash);
    }

    public function test_a_staff_reply_reaches_a_visitor_by_a_mail_with_no_link(): void
    {
        $staff = ConcreteUser::query()->create([
            'name' => 'Staff',
            'email' => 'staff@example.com',
            'password' => 'secret',
        ]);
        $conversation = SupportConversation::create([
            'email' => 'visitor@example.com',
            'name' => 'Visitor',
            'subject' => 'Billing question',
            'source' => SupportConversationSource::PUBLIC_FORM,
            'waiting_since' => now(),
        ]);

        // A missing template no longer matters: there is no link to fill in.
        config()->set('magic-starter.support.public.thread_url', null);

        (new ReplyToSupportConversation)->reply($staff, $conversation, 'Here is the answer.', false);

        Notification::assertSentOnDemand(
            SupportReplyNotification::class,
            function (SupportReplyNotification $notification, array $channels, AnonymousNotifiable $notifiable): bool {
                $mail = $notification->toMail($notifiable);
                $html = (string) $mail->render();

                return $channels === ['mail']
                    && $notifiable->routes === ['mail' => 'visitor@example.com']
                    && $mail->actionUrl === null
                    && in_array('Here is the answer.', $mail->introLines, true)
                    && $mail->outroLines === []
                    && ! str_contains($html, 'support/thread')
                    && ! str_contains($html, 'support/public');
            },
        );
        $this->assertNull($conversation->refresh()->thread_token_hash);
    }
}
