<?php

namespace AnilcanCakir\MagicStarter\Tests\Notifications\Channels;

use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Models\PushDevice;
use AnilcanCakir\MagicStarter\Notifications\Channels\OneSignalChannel;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteTeam;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteUser;
use AnilcanCakir\MagicStarter\Tests\Fixtures\TraitlessUser;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use onesignal\client\api\DefaultApi;
use onesignal\client\model\Filter;
use onesignal\client\model\Notification as OneSignalNotification;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * A push to a user goes to the devices the user has registered, and to nothing
 * else.
 */
final class OneSignalRegisteredDevicesTest extends TestCase
{
    /**
     * Every payload handed to OneSignal, in order.
     *
     * @var list<OneSignalNotification>
     */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'magic-starter.onesignal.app_id' => 'test-app-id',
            'magic-starter.onesignal.target_channel' => 'push',
        ]);

        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->timestamps();
        });

        $this->createDevicesTable();
    }

    public function test_it_sends_to_the_registered_subscriptions_and_never_to_the_alias(): void
    {
        $user = $this->createUser();
        $phone = $this->register($user);
        $laptop = $this->register($user);
        $this->register($this->createUser());

        $this->send($user);

        $this->assertCount(1, $this->sent);
        $this->assertEqualsCanonicalizing([$phone, $laptop], $this->sent[0]->getIncludeSubscriptionIds());
        $this->assertNull($this->sent[0]->getIncludeAliases());
        $this->assertSame('test-app-id', $this->sent[0]->getAppId());
    }

    public function test_a_user_without_a_registered_device_gets_no_call(): void
    {
        $this->expectNoReport();

        $this->assertNull($this->send($this->createUser()));

        $this->assertSame([], $this->sent);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function unreachableRows(): array
    {
        return [
            'push switched off' => [['reachability' => 'off']],
            'permission blocked' => [['reachability' => 'blocked']],
            'push unavailable' => [['reachability' => 'unavailable']],
            'no subscription' => [['subscription_id' => null]],
            'subscribed as nobody' => [['external_id' => null]],
            'subscribed as somebody else' => [['external_id' => 'user_somebody-else']],
            // OneSignal answers 400 to the whole request for one malformed id.
            'an id OneSignal cannot read' => [['subscription_id' => 'not-a-uuid']],
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    #[DataProvider('unreachableRows')]
    public function test_a_device_that_cannot_be_reached_is_left_out(array $attributes): void
    {
        $user = $this->createUser();
        $this->register($user, $attributes);

        $this->assertFalse(PushDevice::canReachByPush($user));
        $this->send($user);
        $this->assertSame([], $this->sent);

        $phone = $this->register($user);
        $this->send($user);
        $this->assertSame([$phone], $this->sent[0]->getIncludeSubscriptionIds());
    }

    /**
     * The freshness window decides whom an escalation counts on, not who is sent to.
     */
    public function test_a_device_not_heard_from_for_a_day_is_still_sent_to(): void
    {
        $user = $this->createUser();
        $phone = $this->register($user, ['reported_at' => now()->subDays(10)]);

        $this->send($user);

        $this->assertFalse(PushDevice::canReachByPush($user));
        $this->assertSame([$phone], $this->sent[0]->getIncludeSubscriptionIds());
    }

    /**
     * Nothing ends a row that names no session, so its age does.
     *
     * @return array<string, array{mixed, int}>
     */
    public static function untiedLimits(): array
    {
        return [
            'the default' => [30, 30],
            'a config published before the key' => [null, 30],
            'a limit of the application' => [7, 7],
            'a value that is no limit' => [0, 30],
        ];
    }

    #[DataProvider('untiedLimits')]
    public function test_a_row_without_a_token_counts_until_its_age_limit(mixed $configured, int $days): void
    {
        config(['magic-starter.onesignal.untied_device_days' => $configured]);
        $this->freezeSecond();
        $user = $this->createUser();
        $kept = $this->register($user, ['reported_at' => now()->subDays($days)]);
        $this->register($user, ['reported_at' => now()->subDays($days)->subSecond()]);

        $this->assertSame([$kept], PushDevice::subscriptionIdsFor($user));
    }

    /**
     * @return array<string, array{array<string, list<string>>}>
     */
    public static function routesWithoutAnExternalId(): array
    {
        return [
            'no alias' => [[]],
            'another label' => [['account' => ['a-1']]],
        ];
    }

    /**
     * @param  array<string, list<string>>  $route
     */
    #[DataProvider('routesWithoutAnExternalId')]
    public function test_a_user_without_an_external_id_has_no_devices(array $route): void
    {
        MagicStarter::useUserModel(StubRoutedUser::class);
        StubRoutedUser::$route = $route;
        $user = StubRoutedUser::query()->create(['name' => 'Ada']);
        $this->register($user, ['external_id' => null]);

        $this->assertSame([], PushDevice::subscriptionIdsFor($user));
        $this->assertNull($this->send($user));
        $this->assertSame([], $this->sent);
    }

    public function test_an_application_where_no_device_registers_is_told_once_an_hour(): void
    {
        config(['magic-starter.features' => [Features::notifications(), Features::onesignal()]]);
        $log = Log::spy();
        $user = $this->createUser();

        $this->send($user);
        $this->send($user);
        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['reason'] === 'push_devices_empty',
        );

        $this->travel(61)->minutes();
        $this->send($user);
        $log->shouldHaveReceived('warning')->twice();
    }

    /**
     * The cache only keeps the warning rare, so losing it must not fail the notification.
     */
    public function test_a_failing_cache_store_is_reported_and_the_warning_still_logged(): void
    {
        $failure = new RuntimeException('no such table: cache');
        Cache::shouldReceive('add')->once()->andThrow($failure);
        $handler = $this->createMock(ExceptionHandler::class);
        $handler->expects($this->once())->method('report')->with($failure);
        $this->app->instance(ExceptionHandler::class, $handler);
        $log = Log::spy();

        $this->assertNull($this->send($this->createUser()));

        $log->shouldHaveReceived('warning')->once();
    }

    public function test_a_report_route_that_is_off_is_warned_about(): void
    {
        config(['magic-starter.features' => [Features::onesignal()]]);
        $log = Log::spy();

        $this->send($this->createUser());

        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['reason'] === 'push_report_route_off',
        );
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function reportRoutes(): array
    {
        return [
            'on the package route' => [[Features::notifications(), Features::onesignal()]],
            'on a route of the application' => [[Features::onesignal()]],
        ];
    }

    /**
     * @param  list<string>  $features
     */
    #[DataProvider('reportRoutes')]
    public function test_a_user_without_a_device_is_no_warning_while_others_register(array $features): void
    {
        config(['magic-starter.features' => $features]);
        $this->register($this->createUser());
        $log = Log::spy();

        $this->send($this->createUser());

        $log->shouldNotHaveReceived('warning');
    }

    public function test_one_call_names_at_most_the_documented_number_of_devices_newest_first(): void
    {
        $user = $this->createUser();
        $now = now();
        $rows = [];

        for ($index = 0; $index <= PushDevice::MAX_SUBSCRIPTIONS_PER_SEND; $index++) {
            $rows[] = [
                'id' => (string) Str::uuid(),
                'user_id' => $user->getKey(),
                'external_id' => 'user_' . $user->getKey(),
                'subscription_id' => (string) Str::uuid(),
                'reachability' => PushDevice::REACHABLE,
                'captured_at' => $now,
                'reported_at' => $index === 0 ? $now->copy()->subDay() : $now,
            ];
        }

        foreach (array_chunk($rows, 1000) as $chunk) {
            PushDevice::query()->insert($chunk);
        }

        $this->send($user);

        $this->assertCount(1, $this->sent);
        $ids = $this->sent[0]->getIncludeSubscriptionIds();
        $this->assertCount(20000, $ids);
        $this->assertNotContains($rows[0]['subscription_id'], $ids);
    }

    public function test_a_user_model_without_the_trait_is_sent_to_through_its_devices_too(): void
    {
        config(['magic-starter.onesignal.external_id_prefix' => 'operator-']);
        MagicStarter::useUserModel(TraitlessUser::class);
        $user = TraitlessUser::query()->create(['name' => 'Ada']);
        $phone = $this->register($user, ['external_id' => 'operator-' . $user->getKey()]);

        $this->send($user);

        $this->assertSame([$phone], $this->sent[0]->getIncludeSubscriptionIds());
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function ownTargets(): array
    {
        return [
            'aliases' => ['include_aliases', ['account' => ['a-1']]],
            'subscription ids' => ['include_subscription_ids', ['1dd608f2-c6a1-11e3-851d-000c2940e62c']],
            'segments' => ['included_segments', ['Active Users']],
            'filters' => ['filters', [new Filter(['field' => 'tag', 'key' => 'level', 'relation' => '=', 'value' => '1'])]],
            'email tokens' => ['include_email_tokens', ['ada@example.com']],
            'phone numbers' => ['include_phone_numbers', ['+15551234567']],
            'iOS tokens' => ['include_ios_tokens', ['token']],
            'Windows channel URIs' => ['include_wp_wns_uris', ['uri']],
            'Amazon registration ids' => ['include_amazon_reg_ids', ['token']],
            'Chrome app registration ids' => ['include_chrome_reg_ids', ['token']],
            'Chrome web registration ids' => ['include_chrome_web_reg_ids', ['token']],
            'Android registration ids' => ['include_android_reg_ids', ['token']],
        ];
    }

    #[DataProvider('ownTargets')]
    public function test_a_target_the_notification_names_is_sent_as_it_is(string $field, mixed $value): void
    {
        $user = $this->createUser();
        $this->register($user);
        $payload = new OneSignalNotification([$field => $value]);

        $this->send($user, $payload);

        $expected = array_fill_keys(array_column(self::ownTargets(), 0), null);
        $expected[$field] = $value;
        $actual = [];
        foreach (array_keys($expected) as $key) {
            $actual[$key] = $this->sent[0][$key];
        }
        $this->assertSame($expected, $actual);
        $this->assertNull($this->sent[0]->getTargetChannel());
    }

    /**
     * A broadcast to a segment names no recipient, so the notifiable needs no address.
     */
    public function test_an_on_demand_notifiable_can_carry_a_segment(): void
    {
        $this->send(new AnonymousNotifiable, new OneSignalNotification(['included_segments' => ['Active Users']]));

        $this->assertSame(['Active Users'], $this->sent[0]->getIncludedSegments());
    }

    public function test_the_idempotency_key_and_the_other_options_reach_onesignal_unchanged(): void
    {
        $user = $this->createUser();
        $this->register($user);
        $key = (string) Str::uuid();

        $this->send($user, new OneSignalNotification([
            'idempotency_key' => $key,
            'is_ios' => true,
            'collapse_id' => 'order-1',
        ]));

        $this->assertSame($key, $this->sent[0]->getIdempotencyKey());
        $this->assertTrue($this->sent[0]->getIsIos());
        $this->assertSame('order-1', $this->sent[0]->getCollapseId());
    }

    /**
     * A device row is a push subscription, so an SMS stays on the alias.
     */
    public function test_an_sms_goes_to_the_alias_and_not_to_the_push_devices(): void
    {
        $user = $this->createUser();
        $this->register($user);

        $this->send($user, new OneSignalNotification(['target_channel' => 'sms']));

        $this->assertNull($this->sent[0]->getIncludeSubscriptionIds());
        $this->assertSame(['external_id' => ['user_' . $user->getKey()]], $this->sent[0]->getIncludeAliases());
        $this->assertSame('sms', $this->sent[0]->getTargetChannel());
    }

    public function test_a_configured_channel_other_than_push_goes_to_the_alias(): void
    {
        config(['magic-starter.onesignal.target_channel' => 'email']);
        $user = $this->createUser();

        $this->send($user);

        $this->assertSame(['external_id' => ['user_' . $user->getKey()]], $this->sent[0]->getIncludeAliases());
        $this->assertSame('email', $this->sent[0]->getTargetChannel());
    }

    /**
     * Its key says nothing about a user, and under integer keys it is another account's.
     */
    public function test_a_recipient_that_is_no_user_and_names_no_route_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must implement routeNotificationForOneSignal()');

        $this->send((new ConcreteTeam)->forceFill(['id' => 777]));
    }

    public function test_a_missing_devices_table_is_warned_about_and_nothing_is_sent(): void
    {
        Schema::drop('push_devices');
        $log = Log::spy();

        $this->assertNull($this->send($this->createUser()));

        $this->assertSame([], $this->sent);
        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['reason'] === 'push_devices_table_missing',
        );
    }

    private function send(mixed $notifiable, ?OneSignalNotification $payload = null): mixed
    {
        $client = $this->createMock(DefaultApi::class);
        $client->method('createNotification')->willReturnCallback(function (OneSignalNotification $payload): null {
            $this->sent[] = $payload;

            return null;
        });

        return (new OneSignalChannel($client))->send($notifiable, new class($payload) extends Notification
        {
            public function __construct(private ?OneSignalNotification $payload) {}

            public function toOneSignal(mixed $notifiable): OneSignalNotification
            {
                return $this->payload ?? new OneSignalNotification;
            }
        });
    }

    /**
     * Register a reachable device for the user and return its subscription id.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function register(Model $user, array $attributes = []): ?string
    {
        return PushDevice::query()->create([
            'user_id' => $user->getKey(),
            'external_id' => 'user_' . $user->getKey(),
            'subscription_id' => (string) Str::uuid(),
            'reachability' => PushDevice::REACHABLE,
            'captured_at' => now(),
            'reported_at' => now(),
            ...$attributes,
        ])->subscription_id;
    }

    private function createUser(): ConcreteUser
    {
        return ConcreteUser::query()->create(['name' => 'Ada']);
    }

    private function createDevicesTable(): void
    {
        $this->artisan('migrate', [
            '--path' => __DIR__ . '/../../../database/migrations/create_push_devices_table.php',
            '--realpath' => true,
        ]);
    }

    private function expectNoReport(): void
    {
        $handler = $this->createMock(ExceptionHandler::class);
        $handler->expects($this->never())->method('report');
        $this->app->instance(ExceptionHandler::class, $handler);
    }
}

/**
 * A user whose model decides its OneSignal aliases itself.
 */
class StubRoutedUser extends ConcreteUser
{
    /**
     * @var array<string, list<string>>
     */
    public static array $route = [];

    /**
     * @return array<string, list<string>>
     */
    public function routeNotificationForOneSignal(): array
    {
        return self::$route;
    }
}
