<?php

namespace AnilcanCakir\MagicStarter\Tests\Http;

use AnilcanCakir\MagicStarter\Enums\RemoteSwitchState;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Models\RemoteSwitch;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\RemoteSwitchRegistry;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/**
 * The switch as a caller meets it: the 503 on a guarded route and the list in `GET settings`.
 */
class RemoteSwitchTest extends TestCase
{
    /**
     * The alias is registered while the provider boots, so the feature is on before that.
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('magic-starter.features', [Features::remoteSwitches()]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate', [
            '--path' => __DIR__ . '/../../database/migrations/create_remote_switches_table.php',
            '--realpath' => true,
        ]);

        $registry = $this->app->make(RemoteSwitchRegistry::class);
        $registry->define(key: 'photo_upload', label: 'Photo upload', failClosed: true);
        $registry->define(key: 'comments', label: 'Comments', failClosed: false);

        Route::post('/photos', static fn () => response()->json(['stored' => true]))
            ->middleware('remote-switch:photo_upload');
        Route::post('/comments', static fn () => response()->json(['stored' => true]))
            ->middleware('remote-switch:comments');
    }

    public function test_an_on_switch_lets_the_request_through(): void
    {
        $this->postJson('/photos')->assertOk()->assertExactJson(['stored' => true]);
    }

    public function test_an_off_switch_refuses_with_the_documented_body_and_no_retry_after(): void
    {
        $this->store(['state' => RemoteSwitchState::OFF, 'reason' => ['en' => 'Back soon.', 'tr' => 'Bakımda.']]);
        $this->app->setLocale('tr');

        $this->postJson('/photos')
            ->assertStatus(503)
            ->assertExactJson([
                'code' => 'feature_switched_off',
                'switch' => 'photo_upload',
                'message' => 'Bakımda.',
            ])
            ->assertHeaderMissing('Retry-After');
    }

    public function test_an_off_switch_without_a_reason_sends_a_null_message(): void
    {
        $this->store(['state' => RemoteSwitchState::OFF]);

        $this->postJson('/photos')->assertStatus(503)->assertExactJson([
            'code' => 'feature_switched_off',
            'switch' => 'photo_upload',
            'message' => null,
        ]);
    }

    public function test_a_route_with_several_keys_names_the_first_one_that_is_off(): void
    {
        Route::post('/both', static fn () => response()->json(['stored' => true]))
            ->middleware('remote-switch:photo_upload,comments');

        $this->postJson('/both')->assertOk();

        $this->store(['key' => 'comments', 'state' => RemoteSwitchState::OFF]);
        $this->postJson('/both')->assertStatus(503)->assertJsonPath('switch', 'comments');

        $this->store(['state' => RemoteSwitchState::OFF]);
        $this->postJson('/both')->assertStatus(503)->assertJsonPath('switch', 'photo_upload');
    }

    public function test_the_middleware_without_a_key_fails_instead_of_passing(): void
    {
        Route::post('/unnamed', static fn () => response()->json(['stored' => true]))->middleware('remote-switch');

        $this->postJson('/unnamed')->assertStatus(500);
    }

    public function test_a_forged_platform_does_not_escape_the_all_clients_rule(): void
    {
        $this->store(['state' => RemoteSwitchState::OFF]);

        foreach (['ios', 'android', 'web', 'windows', ''] as $platform) {
            $this->postJson('/photos', [], $this->client($platform, '2147483647'))->assertStatus(503);
        }
    }

    public function test_a_platform_and_build_rule_is_honoured(): void
    {
        $this->store([
            'state' => RemoteSwitchState::OFF_FOR_PLATFORMS,
            'platforms' => ['ios'],
            'min_build' => 10,
            'max_build' => 20,
        ]);

        $this->postJson('/photos', [], $this->client('ios', '9'))->assertOk();
        $this->postJson('/photos', [], $this->client('ios', '10'))->assertStatus(503);
        $this->postJson('/photos', [], $this->client('ios', '20'))->assertStatus(503);
        $this->postJson('/photos', [], $this->client('ios', '21'))->assertOk();
        $this->postJson('/photos', [], $this->client('android', '15'))->assertOk();
        $this->postJson('/photos')->assertOk();
    }

    public function test_a_malformed_header_counts_as_absent(): void
    {
        $this->store([
            'state' => RemoteSwitchState::OFF_FOR_PLATFORMS,
            'platforms' => ['ios'],
            'min_build' => 1,
        ]);

        $this->postJson('/photos', [], $this->client('ios', '15'))->assertStatus(503);
        $this->postJson('/photos', [], $this->client('ios', '15abc'))->assertOk();
        $this->postJson('/photos', [], $this->client('IOS', '15'))->assertOk();
    }

    public function test_a_missing_table_answers_the_registered_default(): void
    {
        Schema::drop('remote_switches');

        $this->postJson('/photos')->assertStatus(503);
        $this->postJson('/comments')->assertOk();
    }

    public function test_settings_lists_only_the_switches_off_for_the_caller(): void
    {
        $this->store([
            'state' => RemoteSwitchState::OFF_FOR_PLATFORMS,
            'platforms' => ['ios'],
            'reason' => ['en' => 'Back soon.'],
        ]);
        $this->store(['key' => 'comments', 'state' => RemoteSwitchState::OFF]);

        $this->getJson('/settings', $this->client('ios', '5'))->assertOk()->assertJsonPath('switches', [
            ['key' => 'photo_upload', 'message' => 'Back soon.'],
            ['key' => 'comments', 'message' => null],
        ]);
        $this->getJson('/settings', $this->client('android', '5'))->assertOk()->assertJsonPath('switches', [
            ['key' => 'comments', 'message' => null],
        ]);
    }

    public function test_settings_sends_an_empty_list_while_everything_is_on(): void
    {
        $this->assertSame([], $this->getJson('/settings')->assertOk()->json('switches'));
    }

    public function test_settings_is_never_shared_between_callers_by_a_cache(): void
    {
        $response = $this->getJson('/settings')->assertOk();

        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $this->assertSame(
            ['X-Client-Platform', 'X-Client-Build', 'Accept-Language'],
            $response->baseResponse->getVary(),
        );
    }

    /**
     * @return array<string, string>
     */
    private function client(string $platform, string $build): array
    {
        return [
            'X-Client-Platform' => $platform,
            'X-Client-Build' => $build,
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function store(array $attributes): RemoteSwitch
    {
        return RemoteSwitch::query()->create(['key' => 'photo_upload', ...$attributes]);
    }
}
