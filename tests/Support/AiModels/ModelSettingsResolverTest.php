<?php

namespace AnilcanCakir\MagicStarter\Tests\Support\AiModels;

use AnilcanCakir\MagicStarter\Contracts\ResolvesModelSettings;
use AnilcanCakir\MagicStarter\Enums\AiModelSettingsSource;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Models\AiModelOverride;
use AnilcanCakir\MagicStarter\Support\AiModels\ModelRegistry;
use AnilcanCakir\MagicStarter\Support\AiModels\ModelSettings;
use AnilcanCakir\MagicStarter\Support\AiModels\ModelSettingsResolver;
use AnilcanCakir\MagicStarter\Support\AiModels\ResolvedModelSettings;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use RuntimeException;

/**
 * Locks the resolver's promise to the host's AI call path: an override applies
 * whole or not at all, a value it carries that the registration no longer
 * accepts brings the code defaults back, and a database failure answers the
 * code defaults with one warning per process.
 *
 * No `RefreshDatabase`, like PromptResolverTest: the dropped-table case must not
 * run inside a transaction PostgreSQL would poison.
 */
class ModelSettingsResolverTest extends TestCase
{
    private ModelSettings $defaults;

    protected function setUp(): void
    {
        parent::setUp();

        // The unreadable-overrides warning is once per PROCESS.
        (new ReflectionProperty(ModelSettingsResolver::class, 'warnedUnreadable'))->setValue(null, false);

        (require __DIR__ . '/../../../database/migrations/create_ai_model_overrides_table.php')->up();

        config(['magic-starter.features' => [Features::aiModels()]]);

        $this->defaults = new ModelSettings(model: 'junior', fallback: 'quick', maxTokens: 1500, temperature: null);
        $this->app->make(ModelRegistry::class)->define(
            'photo.estimate',
            'Photo estimate',
            ['junior', 'quick', 'senior'],
            $this->defaults,
        );
    }

    public function test_the_contract_resolves_to_the_resolver(): void
    {
        $this->assertInstanceOf(ModelSettingsResolver::class, $this->app->make(ResolvesModelSettings::class));
    }

    public function test_without_an_override_it_answers_the_code_defaults(): void
    {
        $this->assertCodeDefaults($this->resolve());
    }

    public function test_an_override_answers_whole_on_the_next_call(): void
    {
        $this->resolve();

        $this->override(['model' => 'senior', 'fallback' => null, 'max_tokens' => 900, 'temperature' => 0.7]);

        $settings = $this->resolve();
        $this->assertSame('senior', $settings->model);
        $this->assertNull($settings->fallback);
        $this->assertSame(900, $settings->maxTokens);
        $this->assertSame(0.7, $settings->temperature);
        $this->assertSame(AiModelSettingsSource::OVERRIDE, $settings->source);
        $this->assertSame((new ModelSettings('senior', null, 900, 0.7))->hash(), $settings->hash);
    }

    public function test_a_deleted_override_stops_answering_on_the_next_call(): void
    {
        $override = $this->override(['model' => 'senior']);
        $this->assertSame('senior', $this->resolve()->model);

        $override->delete();

        $this->assertCodeDefaults($this->resolve());
    }

    public function test_an_override_equal_to_the_defaults_has_their_hash(): void
    {
        $this->override();

        $settings = $this->resolve();

        $this->assertSame(AiModelSettingsSource::OVERRIDE, $settings->source);
        $this->assertSame($this->defaults->hash(), $settings->hash);
    }

    /**
     * @param  array<string, mixed>  $columns
     */
    #[DataProvider('unusableOverrides')]
    public function test_an_override_the_registration_does_not_accept_is_ignored_whole(array $columns): void
    {
        $this->override(['max_tokens' => 900, ...$columns]);

        $this->assertCodeDefaults($this->resolve());
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function unusableOverrides(): array
    {
        return [
            'model left allowed' => [['model' => 'retired']],
            'fallback left allowed' => [['fallback' => 'retired']],
            'fallback equal to the model' => [['model' => 'quick', 'fallback' => 'quick']],
            'max tokens over a lowered cap' => [['max_tokens' => 40000]],
        ];
    }

    #[DataProvider('loweredTemperatures')]
    public function test_a_stored_temperature_the_task_no_longer_takes_is_ignored_whole_with_one_log_line(
        ?float $maxTemperature,
        string $refusal,
    ): void {
        $this->app->instance(ModelRegistry::class, $registry = new ModelRegistry);
        $registry->define('photo.estimate', 'Photo estimate', ['junior', 'quick'], $this->defaults, $maxTemperature);
        $this->override(['max_tokens' => 900, 'temperature' => 1.5]);
        Log::spy();

        $this->assertCodeDefaults($this->resolve());
        $this->assertCodeDefaults($this->resolve());

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(static fn (string $message, array $context): bool => $context === [
                'reason' => 'ai_model_override_ignored',
                'key' => 'photo.estimate',
                'refusals' => [$refusal],
            ]);
    }

    /**
     * @return array<string, array{float|null, string}>
     */
    public static function loweredTemperatures(): array
    {
        return [
            'above a lowered highest' => [1.0, 'temperature_out_of_range'],
            'a task that takes none now' => [null, 'temperature_not_accepted'],
        ];
    }

    public function test_ignored_settings_are_silent_while_the_cache_cannot_count_their_warning(): void
    {
        $this->override(['model' => 'retired']);
        Exceptions::fake();
        Log::spy();
        Cache::extend('no-markers', fn (): Repository => new Repository(new class extends ArrayStore
        {
            public function add(string $key, mixed $value, int $seconds): never
            {
                throw new RuntimeException('No room.');
            }
        }));
        config([
            'cache.default' => 'no-markers',
            'cache.stores.no-markers' => ['driver' => 'no-markers'],
        ]);

        $this->assertCodeDefaults($this->resolve());

        Log::shouldNotHaveReceived('warning');
        Exceptions::assertNothingReported();
    }

    public function test_an_override_saved_again_and_refused_again_is_a_new_log_line(): void
    {
        Log::spy();
        $override = $this->override(['model' => 'retired']);
        $this->resolve();

        $override->update(['max_tokens' => 900]);
        $this->resolve();

        Log::shouldHaveReceived('warning')->twice();
    }

    public function test_a_row_that_was_reset_answers_the_code_defaults(): void
    {
        $this->override(['model' => null, 'fallback' => null, 'max_tokens' => null]);

        $this->assertCodeDefaults($this->resolve());
    }

    public function test_with_the_feature_off_a_stored_override_is_not_read(): void
    {
        $this->override(['model' => 'senior']);
        config(['magic-starter.features' => []]);
        DB::enableQueryLog();

        $this->assertCodeDefaults($this->resolve());
        $this->assertSame([], DB::getQueryLog());
    }

    public function test_the_feature_off_needs_no_table(): void
    {
        config(['magic-starter.features' => []]);
        Schema::drop('ai_model_overrides');
        Log::spy();

        $this->assertCodeDefaults($this->resolve());
        Log::shouldNotHaveReceived('warning');
    }

    public function test_every_override_is_read_in_one_query_through_the_shared_cache(): void
    {
        $this->override(['model' => 'senior']);
        DB::enableQueryLog();

        $this->resolve();
        $this->resolve();

        $this->assertCount(1, DB::getQueryLog());
        $this->assertSame(['photo.estimate'], array_keys(Cache::get(AiModelOverride::CACHE_KEY)));
    }

    public function test_a_missing_table_answers_the_code_defaults_and_warns_once(): void
    {
        Schema::drop('ai_model_overrides');
        Log::spy();

        $this->assertCodeDefaults($this->resolve());
        $this->assertCodeDefaults($this->resolve());

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(static fn (string $message, array $context): bool => $context['reason']
                === 'ai_model_overrides_unreadable' && $context['key'] === 'photo.estimate');
    }

    /**
     * On PostgreSQL a failed read would abort the host's open transaction, so the read has its own savepoint.
     */
    public function test_a_failed_read_inside_a_host_transaction_leaves_that_transaction_usable(): void
    {
        Schema::drop('ai_model_overrides');
        Log::spy();
        $savepoints = 0;
        $this->app['events']->listen(TransactionBeginning::class, function () use (&$savepoints): void {
            $savepoints++;
        });

        DB::transaction(function () use (&$savepoints): void {
            $before = $savepoints;

            $this->assertCodeDefaults($this->resolve());
            $this->assertSame($before + 1, $savepoints);
            $this->assertSame(1, DB::transactionLevel());
            $this->assertSame(1, DB::selectOne('select 1 as one')->one);
        });
    }

    public function test_a_stale_cached_map_is_rebuilt_once_the_ttl_has_passed(): void
    {
        $this->resolve();

        // A write that fires no model event leaves the cached map stale, as a lost race would.
        DB::table('ai_model_overrides')->insert([
            'id' => (string) Str::uuid(),
            'key' => 'photo.estimate',
            'model' => 'senior',
            'max_tokens' => 900,
        ]);
        $this->assertCodeDefaults($this->resolve());

        Carbon::setTestNow(Carbon::now()->addSeconds(ModelSettingsResolver::CACHE_TTL_SECONDS + 1));

        try {
            $this->assertSame('senior', $this->resolve()->model);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_a_failure_that_is_not_a_database_one_propagates(): void
    {
        Cache::shouldReceive('remember')->andThrow(new RuntimeException('Cache store down.'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cache store down.');

        $this->resolve();
    }

    public function test_an_unregistered_key_throws_even_when_an_override_is_stored(): void
    {
        $this->override(['key' => 'retired.task']);

        $this->expectException(InvalidArgumentException::class);

        $this->app->make(ResolvesModelSettings::class)->resolve('retired.task');
    }

    private function resolve(): ResolvedModelSettings
    {
        return $this->app->make(ResolvesModelSettings::class)->resolve('photo.estimate');
    }

    private function assertCodeDefaults(ResolvedModelSettings $settings): void
    {
        $this->assertSame('junior', $settings->model);
        $this->assertSame('quick', $settings->fallback);
        $this->assertSame(1500, $settings->maxTokens);
        $this->assertNull($settings->temperature);
        $this->assertSame(AiModelSettingsSource::CODE, $settings->source);
        $this->assertSame($this->defaults->hash(), $settings->hash);
    }

    /**
     * @param  array<string, mixed>  $columns
     */
    private function override(array $columns = []): AiModelOverride
    {
        return AiModelOverride::query()->create([
            'key' => 'photo.estimate',
            'model' => 'junior',
            'fallback' => 'quick',
            'max_tokens' => 1500,
            'temperature' => null,
            ...$columns,
        ]);
    }
}
