<?php

namespace AnilcanCakir\MagicStarter\Tests\Http\Controllers;

use AnilcanCakir\MagicStarter\Contracts\ResolvesAnnouncementAudience;
use AnilcanCakir\MagicStarter\Enums\AnnouncementAudience;
use AnilcanCakir\MagicStarter\Enums\AnnouncementPlatform;
use AnilcanCakir\MagicStarter\Enums\AnnouncementSeverity;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Http\Resources\AnnouncementResource;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\MagicStarterServiceProvider;
use AnilcanCakir\MagicStarter\Models\Announcement;
use AnilcanCakir\MagicStarter\Support\AnnouncementAudiences;
use AnilcanCakir\MagicStarter\Support\AnnouncementFeed;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteUser;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\SanctumServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use RuntimeException;

/**
 * The public announcement feed: what is live now for the caller, decided from
 * the bearer token and never from a parameter other than the platform.
 *
 * The package routes are booted for real, so the throttle and the feature gate
 * apply exactly as they do in an app.
 */
class AnnouncementControllerTest extends TestCase
{
    private const URL = '/api/v1/announcements';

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

    protected function setUp(): void
    {
        parent::setUp();

        MagicStarter::useUserModel(AnnouncementTestUser::class);

        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name')->nullable();
            $table->boolean('is_guest')->default(false);
            $table->timestamps();
        });

        foreach (['create_personal_access_tokens_table.php', 'create_announcements_table.php'] as $file) {
            (require __DIR__ . '/../../../database/migrations/' . $file)->up();
        }

        config([
            'magic-starter.supported_locales' => ['en', 'tr'],
            'magic-starter.defaults.locale' => 'en',
        ]);

        (new ReflectionProperty(AnnouncementAudiences::class, 'loggedFailure'))->setValue(null, false);

        $this->travelTo(Carbon::parse('2027-01-10 05:00:00', 'UTC'));
        $this->bootRoutesWithFeatures([Features::announcements()]);
    }

    protected function tearDown(): void
    {
        MagicStarter::reset();

        parent::tearDown();
    }

    public function test_index_returns_the_exact_shape_and_is_never_cached(): void
    {
        $announcement = $this->announce([
            'severity' => AnnouncementSeverity::WARNING,
            'title' => ['en' => 'Maintenance'],
            'body' => ['en' => 'Back at six. <b>Sorry</b>'],
            'dismissible' => false,
            'ends_at' => Carbon::parse('2027-01-10 06:00:00', 'UTC'),
        ]);

        $response = $this->getJson(self::URL)
            ->assertOk()
            ->assertExactJson([
                'data' => [
                    [
                        'id' => (string) $announcement->getKey(),
                        'severity' => 'warning',
                        'title' => 'Maintenance',
                        'body' => 'Back at six. <b>Sorry</b>',
                        'dismissible' => false,
                        'ends_at' => '2027-01-10T06:00:00Z',
                    ],
                ],
            ]);

        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_a_notice_is_live_from_its_start_until_just_before_its_end(): void
    {
        $this->announce([
            'starts_at' => Carbon::parse('2027-02-01 10:00:00', 'UTC'),
            'ends_at' => Carbon::parse('2027-02-01 11:00:00', 'UTC'),
        ]);

        $expectations = [
            '2027-02-01 09:59:59' => 0,
            '2027-02-01 10:00:00' => 1,
            '2027-02-01 10:59:59' => 1,
            '2027-02-01 11:00:00' => 0,
        ];

        foreach ($expectations as $moment => $count) {
            $this->travelTo(Carbon::parse($moment, 'UTC'));

            $this->assertCount($count, $this->getJson(self::URL)->assertOk()->json('data'), $moment);
        }
    }

    public function test_the_window_is_read_as_utc_whatever_timezone_the_application_runs_in(): void
    {
        $previous = date_default_timezone_get();
        config(['app.timezone' => 'Europe/Istanbul']);
        date_default_timezone_set('Europe/Istanbul');

        try {
            $this->travelTo(Carbon::parse('2027-02-01 10:30:00', 'UTC')->setTimezone('Europe/Istanbul'));
            $this->announce([
                'starts_at' => Carbon::parse('2027-02-01 10:00:00', 'UTC'),
                'ends_at' => Carbon::parse('2027-02-01 11:00:00', 'UTC'),
            ]);

            $this->getJson(self::URL)
                ->assertOk()
                ->assertJsonPath('data.0.ends_at', '2027-02-01T11:00:00Z');
        } finally {
            date_default_timezone_set($previous);
        }
    }

    public function test_index_is_newest_first(): void
    {
        $this->announce(['title' => ['en' => 'Older'], 'starts_at' => now()->subHours(2)]);
        $this->announce(['title' => ['en' => 'Newer'], 'starts_at' => now()->subHour()]);

        $this->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.0.title', 'Newer')
            ->assertJsonPath('data.1.title', 'Older');
    }

    public function test_a_withdrawn_notice_is_not_answered(): void
    {
        $this->announce()->delete();

        $this->assertSame([], $this->titles());
    }

    public function test_a_guest_never_sees_a_signed_in_notice(): void
    {
        $this->announceForEachAudience();

        $this->assertSame(['everyone', 'guests'], $this->titles());
    }

    public function test_a_valid_token_makes_the_caller_signed_in(): void
    {
        $this->announceForEachAudience();

        $this->assertSame(['everyone', 'signed_in'], $this->titlesFor($this->user()));
    }

    /**
     * The package keeps a guest account out of everything meant for an account
     * (the handoff, the device approval, the panel), so it reads as a guest here.
     */
    public function test_a_guest_account_reads_as_a_guest(): void
    {
        $this->announceForEachAudience();

        $this->assertSame(['everyone', 'guests'], $this->titlesFor($this->user(['is_guest' => true])));
    }

    /**
     * @return array<string, array{Closure(self): string}>
     */
    public static function deadTokens(): array
    {
        return [
            'not a token' => [static fn (): string => 'not-a-token'],
            'malformed key' => [static fn (): string => '42|nonsense'],
            'unknown token' => [static fn (): string => Str::uuid() . '|' . Str::random(40)],
            'expired token' => [static fn (self $test): string => $test->user()->createToken(
                'phone',
                ['*'],
                now()->subMinute(),
            )->plainTextToken],
            'token without the required ability' => [static function (self $test): string {
                config(['magic-starter.required_ability' => 'app']);

                return $test->user()->createToken('widget', ['widget'])->plainTextToken;
            }],
        ];
    }

    /**
     * @param  Closure(self): string  $token
     */
    #[DataProvider('deadTokens')]
    public function test_a_token_that_signs_nobody_in_answers_as_a_guest(Closure $token): void
    {
        $this->announceForEachAudience();

        $this->withToken($token($this));

        $this->assertSame(['everyone', 'guests'], $this->titles());
    }

    /**
     * Sanctum asks the session guard before it reads the header, so with a session on the
     * route the caller is whoever that session signed in, as on the `auth:sanctum` routes.
     */
    public function test_a_first_party_session_is_signed_in_whatever_token_comes_with_it(): void
    {
        $this->announceForEachAudience();
        $this->actingAs($this->user(), 'web');

        $this->assertSame(['everyone', 'signed_in'], $this->titles());

        $this->withToken('not-a-token');
        $this->assertSame(['everyone', 'signed_in'], $this->titles());
    }

    public function test_the_audience_cannot_be_asked_for(): void
    {
        $this->announceForEachAudience();

        $this->assertSame(['everyone', 'guests'], $this->titles('?audience=signed_in&user_id=1'));
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function platformQueries(): array
    {
        return [
            'ios' => ['?platform=ios', ['all', 'ios', 'mobile']],
            'android' => ['?platform=android', ['all', 'mobile']],
            'web' => ['?platform=web', ['all']],
            'absent' => ['', ['all']],
            'empty' => ['?platform=', ['all']],
            'unknown' => ['?platform=toaster', ['all']],
            'a list' => ['?platform[]=ios', ['all']],
        ];
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('platformQueries')]
    public function test_the_platform_filter(string $query, array $expected): void
    {
        $this->announce(['title' => ['en' => 'all'], 'platforms' => null]);
        $this->announce(['title' => ['en' => 'ios'], 'platforms' => [AnnouncementPlatform::IOS->value]]);
        $this->announce(['title' => ['en' => 'mobile'], 'platforms' => [
            AnnouncementPlatform::IOS->value,
            AnnouncementPlatform::ANDROID->value,
        ]]);

        $this->assertSame($expected, $this->titles($query));
    }

    /**
     * @return array<string, array{string, array<string, string|null>, string}>
     */
    public static function localisedTexts(): array
    {
        return [
            'its own locale' => ['tr', ['en' => 'Maintenance', 'tr' => 'Bakim'], 'Bakim'],
            'a missing locale' => ['tr', ['en' => 'Maintenance'], 'Maintenance'],
            'a null locale' => ['tr', ['en' => 'Maintenance', 'tr' => null], 'Maintenance'],
            'an empty locale' => ['tr', ['en' => 'Maintenance', 'tr' => ''], 'Maintenance'],
            'a locale no longer supported' => ['de', ['en' => 'Maintenance', 'de' => 'Wartung'], 'Maintenance'],
        ];
    }

    /**
     * @param  array<string, string|null>  $text
     */
    #[DataProvider('localisedTexts')]
    public function test_the_text_follows_the_request_locale_with_the_releases_fallback(
        string $locale,
        array $text,
        string $expected,
    ): void {
        $this->announce(['title' => $text, 'body' => $text]);
        app()->setLocale($locale);

        $this->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.0.title', $expected)
            ->assertJsonPath('data.0.body', $expected);
    }

    public function test_a_host_audience_is_decided_by_its_resolver(): void
    {
        config(['magic-starter.announcements.audiences' => ['paid' => 'Paid members']]);
        $paying = $this->user();
        $free = $this->user();
        $this->bindResolver(static fn (?Authenticatable $user, string $audience): bool => $audience === 'paid'
            && $user?->getAuthIdentifier() === $paying->getAuthIdentifier());
        $this->announce(['title' => ['en' => 'paid'], 'audience' => 'paid']);

        $this->assertSame([], $this->titles());
        $this->assertSame(['paid'], $this->titlesFor($paying));
        $this->assertSame([], $this->titlesFor($free));
    }

    public function test_the_resolver_is_asked_once_per_audience_and_never_for_a_built_in_one(): void
    {
        config(['magic-starter.announcements.audiences' => ['paid' => 'Paid members']]);
        $asked = [];
        $this->bindResolver(static function (?Authenticatable $user, string $audience) use (&$asked): bool {
            $asked[] = $audience;

            return true;
        });
        $this->announceForEachAudience();
        $this->announce(['audience' => 'paid']);
        $this->announce(['audience' => 'paid']);

        $this->assertCount(4, $this->titles());
        $this->assertSame(['paid'], $asked);
    }

    public function test_audiences_that_only_look_like_the_same_number_are_decided_apart(): void
    {
        config(['magic-starter.announcements.audiences' => ['01' => 'Padded', '1' => 'Plain']]);
        $this->bindResolver(static fn (?Authenticatable $user, string $audience): bool => $audience === '01');
        $this->announce(['title' => ['en' => 'padded'], 'audience' => '01']);
        $this->announce(['title' => ['en' => 'plain'], 'audience' => '1']);

        $this->assertSame(['padded'], $this->titles());
    }

    public function test_a_host_audience_is_hidden_without_a_resolver_or_once_it_is_no_longer_listed(): void
    {
        config(['magic-starter.announcements.audiences' => ['paid' => 'Paid members']]);
        $this->announce(['audience' => 'paid']);

        $this->assertSame([], $this->titles());

        $this->bindResolver(static fn (): bool => true);
        $this->assertCount(1, $this->titles());

        config(['magic-starter.announcements.audiences' => []]);
        $this->assertSame([], $this->titles());
    }

    public function test_a_throwing_resolver_hides_its_notice_and_logs_once_per_process(): void
    {
        config(['magic-starter.announcements.audiences' => ['paid' => 'Paid members']]);
        $this->bindResolver(static fn (): bool => throw new RuntimeException('No such column.'));
        $this->announce(['title' => ['en' => 'everyone']]);
        $this->announce(['title' => ['en' => 'paid'], 'audience' => 'paid']);
        Log::spy();

        $this->assertSame(['everyone'], $this->titles());
        $this->assertSame(['everyone'], $this->titles());

        Log::shouldHaveReceived('error')->once();
    }

    /**
     * A query exception's own message repeats the SQL with its bound values.
     */
    public function test_a_failing_resolver_query_is_logged_without_its_bound_values(): void
    {
        $context = $this->loggedFailureOf(
            static fn (): bool => DB::table('members')->where('email', 'ada@example.com')->exists(),
        );

        $this->assertSame(QueryException::class, $context['exception']);
        // SQLite and PostgreSQL word the missing table differently, and both name it.
        $this->assertStringContainsString('members', $context['message']);
        $this->assertStringNotContainsString('ada@example.com', (string) json_encode($context));
    }

    public function test_a_failing_resolver_is_logged_without_a_message_of_the_hosts_own(): void
    {
        $context = $this->loggedFailureOf(
            static fn (): bool => throw new RuntimeException('ada@example.com is unknown.'),
        );

        $this->assertSame(RuntimeException::class, $context['exception']);
        $this->assertStringNotContainsString('ada@example.com', (string) json_encode($context));
    }

    /**
     * @param  Closure(): bool  $failure
     * @return array<string, mixed>
     */
    private function loggedFailureOf(Closure $failure): array
    {
        config(['magic-starter.announcements.audiences' => ['paid' => 'Paid members']]);
        $this->bindResolver($failure);
        $this->announce(['audience' => 'paid']);

        $logged = [];
        Log::shouldReceive('error')->once()->andReturnUsing(
            static function (string $message, array $context) use (&$logged): void {
                $logged = $context;
            },
        );

        $this->assertSame([], $this->titles());

        return $logged;
    }

    public function test_index_is_throttled_by_its_own_limiter(): void
    {
        for ($attempt = 1; $attempt <= 60; $attempt++) {
            $this->getJson(self::URL)->assertOk();
        }

        $this->getJson(self::URL)->assertStatus(429);
        $this->getJson('/api/v1/settings')->assertOk();
    }

    public function test_the_route_is_missing_with_the_feature_off(): void
    {
        $this->bootRoutesWithFeatures([]);

        $this->getJson(self::URL)->assertNotFound();
    }

    /**
     * An app that serves the notices from an endpoint of its own reads them in-process and gets the same answer.
     */
    public function test_the_live_notices_are_available_in_process_as_the_endpoint_answers_them(): void
    {
        $user = $this->user();
        $this->announce(['title' => ['en' => 'Members'], 'audience' => AnnouncementAudience::SIGNED_IN->value]);
        $this->announce(['title' => ['en' => 'Visitors'], 'audience' => AnnouncementAudience::GUESTS->value]);
        $this->announce(['title' => ['en' => 'iPhones'], 'platforms' => [AnnouncementPlatform::IOS->value]]);
        $this->announce(['title' => ['en' => 'Over'], 'ends_at' => now()]);

        $this->assertSame(['Visitors'], $this->liveTitles(null));
        $this->assertSame(['Members'], $this->liveTitles($user));
        $this->assertSame(['Members', 'iPhones'], $this->liveTitles($user, AnnouncementPlatform::IOS));

        $this->withToken($user->createToken('phone')->plainTextToken);
        $inProcess = AnnouncementResource::collection(AnnouncementFeed::liveFor($user, AnnouncementPlatform::IOS));

        $this->getJson(self::URL . '?platform=ios')
            ->assertOk()
            ->assertExactJson(['data' => $inProcess->resolve()]);
    }

    /**
     * @return list<string>
     */
    private function liveTitles(?AnnouncementTestUser $user, ?AnnouncementPlatform $platform = null): array
    {
        return AnnouncementFeed::liveFor($user, $platform)
            ->map(static fn (Announcement $announcement): string => $announcement->titleIn('en'))
            ->sort()
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function user(array $attributes = []): AnnouncementTestUser
    {
        return AnnouncementTestUser::query()->create($attributes);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function announce(array $attributes = []): Announcement
    {
        return Announcement::factory()->create($attributes);
    }

    /** One live notice per built-in audience, titled with its key. */
    private function announceForEachAudience(): void
    {
        foreach (AnnouncementAudience::cases() as $audience) {
            $this->announce(['title' => ['en' => $audience->value], 'audience' => $audience->value]);
        }
    }

    /**
     * The titles the caller reads, sorted: the notices of one test start together.
     *
     * @return list<string>
     */
    private function titles(string $query = ''): array
    {
        $titles = array_column($this->getJson(self::URL . $query)->assertOk()->json('data'), 'title');
        sort($titles);

        return $titles;
    }

    /**
     * @return list<string>
     */
    private function titlesFor(AnnouncementTestUser $user): array
    {
        // The guard keeps the user of the previous request for as long as the test's application lives.
        Auth::forgetGuards();
        $this->withToken($user->createToken('phone')->plainTextToken);

        return $this->titles();
    }

    /**
     * @param  Closure(?Authenticatable, string): bool  $answer
     */
    private function bindResolver(Closure $answer): void
    {
        $this->app->instance(ResolvesAnnouncementAudience::class, new class($answer) implements ResolvesAnnouncementAudience
        {
            public function __construct(private readonly Closure $answer) {}

            public function includes(?Authenticatable $user, string $audience): bool
            {
                return ($this->answer)($user, $audience);
            }
        });
    }

    /**
     * @param  list<string>  $features
     */
    private function bootRoutesWithFeatures(array $features): void
    {
        config([
            'magic-starter.features' => $features,
            'magic-starter.route_prefix' => 'api/v1',
        ]);

        $this->app['router']->setRoutes(new RouteCollection);

        (new MagicStarterServiceProvider($this->app))->boot();
    }
}

class AnnouncementTestUser extends ConcreteUser
{
    use HasApiTokens;
}
