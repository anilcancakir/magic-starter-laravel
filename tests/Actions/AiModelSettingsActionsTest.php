<?php

namespace AnilcanCakir\MagicStarter\Tests\Actions;

use AnilcanCakir\MagicStarter\Actions\ResetAiModelSettings;
use AnilcanCakir\MagicStarter\Actions\RestoreAiModelSettings;
use AnilcanCakir\MagicStarter\Actions\SaveAiModelSettings;
use AnilcanCakir\MagicStarter\Contracts\ResetsAiModelSettings;
use AnilcanCakir\MagicStarter\Contracts\ResolvesModelSettings;
use AnilcanCakir\MagicStarter\Contracts\RestoresAiModelSettings;
use AnilcanCakir\MagicStarter\Contracts\SavesAiModelSettings;
use AnilcanCakir\MagicStarter\Enums\AiModelSettingsChange;
use AnilcanCakir\MagicStarter\Enums\AiModelSettingsSource;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Models\AiModelOverride;
use AnilcanCakir\MagicStarter\Models\AiModelSettingsVersion;
use AnilcanCakir\MagicStarter\Support\AiModels\ModelRegistry;
use AnilcanCakir\MagicStarter\Support\AiModels\ModelSettings;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteUser;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * Locks the three writes of the model settings: what a save refuses and on
 * which field, that a restore and a reset are versions of their own, and that
 * the setting and its version are written together or not at all.
 */
class AiModelSettingsActionsTest extends TestCase
{
    private ConcreteUser $staff;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'create_users_table.php',
            'create_ai_model_overrides_table.php',
            'create_ai_model_settings_versions_table.php',
        ] as $migration) {
            (require __DIR__ . '/../../database/migrations/' . $migration)->up();
        }

        config(['magic-starter.features' => [Features::aiModels()]]);

        $this->registerTask(['junior', 'quick', 'senior']);

        $this->staff = ConcreteUser::query()->create([
            'name' => 'Staff',
            'email' => 'staff@example.com',
            'password' => 'secret',
        ]);
    }

    public function test_the_contracts_resolve_to_the_default_actions(): void
    {
        $this->assertInstanceOf(SaveAiModelSettings::class, app(SavesAiModelSettings::class));
        $this->assertInstanceOf(RestoreAiModelSettings::class, app(RestoresAiModelSettings::class));
        $this->assertInstanceOf(ResetAiModelSettings::class, app(ResetsAiModelSettings::class));
    }

    public function test_a_save_is_resolved_on_the_next_call_and_keeps_a_version_with_who_and_when(): void
    {
        $this->assertSame('junior', $this->resolvedModel());

        $override = $this->save(['model' => 'senior', 'fallback' => 'quick', 'temperature' => '0.7']);

        $this->assertSame('photo.estimate', $override->key);
        $this->assertSame('senior', $this->resolvedModel());

        $version = AiModelSettingsVersion::query()->sole();
        $this->assertSame('photo.estimate', $version->key);
        $this->assertSame(1, $version->version);
        $this->assertSame(AiModelSettingsChange::SAVED, $version->change);
        $this->assertSame('senior', $version->model);
        $this->assertSame('quick', $version->fallback);
        $this->assertSame(900, $version->max_tokens);
        $this->assertSame(0.7, $version->temperature);
        $this->assertSame((new ModelSettings('senior', 'quick', 900, 0.7))->hash(), $version->settings_hash);
        $this->assertTrue($this->staff->is($version->changedBy));
        $this->assertNotNull($version->created_at);
    }

    public function test_every_save_writes_a_numbered_version_onto_one_row(): void
    {
        $this->save();
        $this->save(['model' => 'senior']);
        $this->save(['model' => 'senior']);

        $this->assertSame(1, AiModelOverride::query()->count());
        $this->assertSame(
            [1, 2, 3],
            AiModelSettingsVersion::query()->orderBy('version')->pluck('version')->all(),
        );
    }

    public function test_versions_are_numbered_per_task(): void
    {
        app(ModelRegistry::class)->define('chat', 'Chat', ['quick'], new ModelSettings('quick', null, 800));

        $this->save();
        $this->save(['key' => 'chat', 'model' => 'quick', 'fallback' => null]);

        $this->assertSame([1, 1], AiModelSettingsVersion::query()->pluck('version')->all());
    }

    public function test_a_blank_fallback_and_temperature_are_stored_as_none(): void
    {
        $override = $this->save(['fallback' => '', 'temperature' => ''])->fresh();

        $this->assertNull($override->fallback);
        $this->assertNull($override->temperature);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    #[DataProvider('refusedInputs')]
    public function test_a_save_is_refused_on_the_field_and_writes_nothing(array $input, string $field): void
    {
        $this->assertRefused($field, fn () => $this->save($input));

        $this->assertSame(0, AiModelOverride::query()->count());
        $this->assertSame(0, AiModelSettingsVersion::query()->count());
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function refusedInputs(): array
    {
        return [
            'an unregistered key' => [['key' => 'missing.task'], 'key'],
            'a key that is not text' => [['key' => ['photo.estimate']], 'key'],
            'a model outside allowed' => [['model' => 'typo'], 'model'],
            'no model' => [['model' => null], 'model'],
            'a model that is not text' => [['model' => ['junior']], 'model'],
            'a fallback outside allowed' => [['fallback' => 'typo'], 'fallback'],
            'a fallback equal to the model' => [['model' => 'quick', 'fallback' => 'quick'], 'fallback'],
            'no max tokens' => [['max_tokens' => null], 'max_tokens'],
            'zero max tokens' => [['max_tokens' => 0], 'max_tokens'],
            'max tokens over the cap' => [['max_tokens' => 32769], 'max_tokens'],
            'fractional max tokens' => [['max_tokens' => '1.5'], 'max_tokens'],
            'a temperature below 0' => [['temperature' => -0.01], 'temperature'],
            'a temperature above 2' => [['temperature' => 2.01], 'temperature'],
            'a temperature with three decimals' => [['temperature' => 0.125], 'temperature'],
            'a temperature that is not a number' => [['temperature' => 'warm'], 'temperature'],
            'a loaded version that is not a number' => [['loaded_version' => 'latest'], 'loaded_version'],
            'a loaded version below 0' => [['loaded_version' => -1], 'loaded_version'],
            'a loaded version sent as nothing' => [['loaded_version' => null], 'loaded_version'],
        ];
    }

    public function test_a_save_from_an_older_version_is_refused_and_writes_nothing(): void
    {
        $this->save(['loaded_version' => 0]);
        $this->save(['model' => 'quick', 'fallback' => null, 'loaded_version' => 1]);

        foreach ([0, 1, 3] as $loaded) {
            $this->assertRefused('loaded_version', fn () => $this->save([
                'temperature' => 0.4,
                'loaded_version' => $loaded,
            ]));
        }

        $this->assertSame('quick', $this->resolvedModel());
        $this->assertSame(2, AiModelSettingsVersion::query()->count());
    }

    /**
     * A task without a row is refused as well, and the row the check created is rolled back.
     */
    public function test_a_save_from_a_version_that_does_not_exist_leaves_no_row(): void
    {
        $this->assertRefused('loaded_version', fn () => $this->save(['loaded_version' => 1]));

        $this->assertSame(0, AiModelOverride::query()->count());
    }

    public function test_a_restore_and_a_reset_make_a_loaded_version_stale_too(): void
    {
        $this->save();
        app(ResetsAiModelSettings::class)->reset($this->staff, AiModelOverride::query()->sole());
        $this->assertRefused('loaded_version', fn () => $this->save(['loaded_version' => 1]));

        app(RestoresAiModelSettings::class)->restore($this->staff, $this->version(1));
        $this->assertRefused('loaded_version', fn () => $this->save(['loaded_version' => 2]));

        $this->save(['loaded_version' => 3]);
        $this->assertSame(4, AiModelSettingsVersion::query()->count());
    }

    public function test_a_save_without_a_loaded_version_overwrites_the_latest_settings(): void
    {
        $this->save(['model' => 'senior']);
        $this->save(['model' => 'quick', 'fallback' => null]);

        $this->assertSame('quick', $this->resolvedModel());
    }

    /**
     * Two first saves both find no row. The one that inserts second must fall back to the winner's row and take
     * the next number, and one that carries the version it opened on must be refused.
     */
    public function test_a_first_save_that_loses_the_race_takes_the_next_version_or_is_refused(): void
    {
        $rival = $this->rivalConnection();

        try {
            $lost = false;
            AiModelOverride::creating(static function () use ($rival, &$lost): void {
                if (! $lost) {
                    $lost = true;
                    self::insertFirstSave($rival);
                }
            });

            $this->assertRefused('loaded_version', fn () => $this->save(['loaded_version' => 0]));
            $this->assertTrue($lost);
            $this->assertSame('senior', AiModelOverride::query()->sole()->model);

            AiModelSettingsVersion::query()->delete();
            AiModelOverride::query()->delete();
            $lost = false;

            $this->save();
        } finally {
            AiModelOverride::flushEventListeners();
            $rival->disconnect();
        }

        $this->assertSame('junior', AiModelOverride::query()->sole()->model);
        $this->assertSame([1, 2], AiModelSettingsVersion::query()->orderBy('version')->pluck('version')->all());
    }

    public function test_a_first_save_waits_for_another_that_has_not_committed(): void
    {
        $rival = $this->rivalConnection();
        $rival->beginTransaction();
        self::insertFirstSave($rival);

        try {
            $this->assertSaveWaitsForALock();
            $rival->commit();
        } finally {
            $rival->disconnect();
        }

        $this->save();

        $this->assertSame(1, AiModelOverride::query()->count());
        $this->assertSame([1, 2], AiModelSettingsVersion::query()->orderBy('version')->pluck('version')->all());
    }

    /**
     * Under MySQL's repeatable read a plain read of the latest version can answer from an older snapshot; a
     * locking read cannot.
     */
    public function test_a_save_locks_the_latest_version_it_numbers_from(): void
    {
        $rival = $this->rivalConnection();
        $this->save();
        $rival->beginTransaction();
        $rival->select('select id from ai_model_settings_versions for update');

        try {
            $this->assertSaveWaitsForALock();
        } finally {
            $rival->rollBack();
            $rival->disconnect();
        }

        $this->assertSame(1, AiModelSettingsVersion::query()->count());
    }

    public function test_the_edges_of_the_bounds_are_saved(): void
    {
        config(['magic-starter.ai_models.max_tokens_cap' => 2000]);

        $this->save(['max_tokens' => 1, 'temperature' => 0]);
        $this->save(['max_tokens' => 2000, 'temperature' => 2]);

        $this->assertSame(2, AiModelSettingsVersion::query()->count());
        $this->assertRefused('max_tokens', fn () => $this->save(['max_tokens' => 2001]));
    }

    public function test_a_save_and_a_restore_respect_the_tasks_highest_temperature(): void
    {
        $this->save(['temperature' => 1.5]);

        $this->registerTask(['junior', 'quick'], maxTemperature: 1.0);
        $this->assertRefused('temperature', fn () => $this->save(['temperature' => 1.01]), 'from 0 to 1 ');
        $this->assertRefused('temperature', fn () => app(RestoresAiModelSettings::class)->restore(
            $this->staff,
            $this->version(1),
        ), 'from 0 to 1 ');
        $this->save(['temperature' => 1]);

        $this->registerTask(['junior', 'quick'], maxTemperature: null);
        $this->assertRefused('temperature', fn () => $this->save(['temperature' => 0]), 'takes no temperature');
        $this->assertRefused('temperature', fn () => app(RestoresAiModelSettings::class)->restore(
            $this->staff,
            $this->version(2),
        ), 'takes no temperature');
        $this->assertNull($this->save(['temperature' => ''])->fresh()?->temperature);

        $this->assertSame(3, AiModelSettingsVersion::query()->count());
    }

    public function test_a_restore_brings_the_chosen_version_back_and_records_a_new_one(): void
    {
        $this->save(['model' => 'senior', 'max_tokens' => 700]);
        $this->save(['model' => 'quick', 'fallback' => null]);

        app(RestoresAiModelSettings::class)->restore($this->staff, $this->version(1));

        $this->assertSame('senior', $this->resolvedModel());

        $restored = $this->version(3);
        $this->assertSame(AiModelSettingsChange::RESTORED, $restored->change);
        $this->assertSame(1, $restored->restored_version);
        $this->assertSame(700, $restored->max_tokens);
        $this->assertSame($this->version(1)->settings_hash, $restored->settings_hash);
        $this->assertTrue($this->staff->is($restored->changedBy));
    }

    public function test_a_version_whose_model_left_allowed_is_not_restored(): void
    {
        $this->save(['model' => 'senior']);
        $this->save(['model' => 'quick', 'fallback' => null]);
        $this->registerTask(['junior', 'quick']);

        $this->assertRefused('model', fn () => app(RestoresAiModelSettings::class)->restore(
            $this->staff,
            $this->version(1),
        ));

        $this->assertSame('quick', $this->resolvedModel());
        $this->assertSame(2, AiModelSettingsVersion::query()->count());
    }

    public function test_a_version_of_an_unregistered_task_is_not_restored(): void
    {
        $this->save();
        $this->app->instance(ModelRegistry::class, new ModelRegistry);

        $this->assertRefused('key', fn () => app(RestoresAiModelSettings::class)->restore(
            $this->staff,
            $this->version(1),
        ));
    }

    public function test_a_reset_returns_to_the_code_defaults_and_records_a_version(): void
    {
        $override = $this->save(['model' => 'senior']);

        app(ResetsAiModelSettings::class)->reset($this->staff, $override);

        $settings = app(ResolvesModelSettings::class)->resolve('photo.estimate');
        $this->assertSame('junior', $settings->model);
        $this->assertSame(AiModelSettingsSource::CODE, $settings->source);
        $this->assertNull($override->fresh()->settings());

        $version = $this->version(2);
        $this->assertSame(AiModelSettingsChange::RESET, $version->change);
        $this->assertNull($version->settings());
        $this->assertNull($version->settings_hash);
        $this->assertTrue($this->staff->is($version->changedBy));
    }

    public function test_a_version_from_before_a_reset_can_be_restored(): void
    {
        $override = $this->save(['model' => 'senior']);
        app(ResetsAiModelSettings::class)->reset($this->staff, $override);

        app(RestoresAiModelSettings::class)->restore($this->staff, $this->version(1));

        $this->assertSame('senior', $this->resolvedModel());
    }

    public function test_restoring_a_reset_returns_to_the_code_defaults(): void
    {
        $override = $this->save(['model' => 'senior']);
        app(ResetsAiModelSettings::class)->reset($this->staff, $override);
        $this->save(['model' => 'quick', 'fallback' => null]);

        app(RestoresAiModelSettings::class)->restore($this->staff, $this->version(2));

        $this->assertSame('junior', $this->resolvedModel());
        $this->assertSame(AiModelSettingsChange::RESTORED, $this->version(4)->change);
        $this->assertSame(2, $this->version(4)->restored_version);
    }

    public function test_a_version_that_cannot_be_written_rolls_the_setting_back(): void
    {
        $this->save(['model' => 'senior']);
        AiModelSettingsVersion::creating(static fn () => throw new RuntimeException('No version.'));

        try {
            $this->save(['model' => 'quick', 'fallback' => null]);
            $this->fail('The version write should have failed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('No version.', $exception->getMessage());
        } finally {
            AiModelSettingsVersion::flushEventListeners();
        }

        $this->assertSame('senior', AiModelOverride::query()->sole()->model);
        $this->assertSame('senior', $this->resolvedModel());
    }

    /**
     * A forget at save time would let a reader cache the rows from before the commit just after it.
     */
    public function test_a_save_inside_a_transaction_forgets_the_cached_map_only_after_the_commit(): void
    {
        DB::transaction(function (): void {
            $this->save();
            Cache::put(AiModelOverride::CACHE_KEY, ['sentinel'], 3600);

            $this->assertTrue(Cache::has(AiModelOverride::CACHE_KEY));
        });

        $this->assertFalse(Cache::has(AiModelOverride::CACHE_KEY));
    }

    public function test_the_tables_roll_back(): void
    {
        foreach (['ai_model_settings_versions', 'ai_model_overrides'] as $table) {
            $migration = require __DIR__ . "/../../database/migrations/create_{$table}_table.php";
            $migration->up();
            $this->assertTrue(DB::getSchemaBuilder()->hasTable($table));

            $migration->down();
            $this->assertFalse(DB::getSchemaBuilder()->hasTable($table));
        }
    }

    /**
     * @param  list<string>  $allowed
     */
    private function registerTask(array $allowed, ?float $maxTemperature = 2.0): void
    {
        $registry = new ModelRegistry;
        $registry->define(
            'photo.estimate',
            'Photo estimate',
            $allowed,
            new ModelSettings('junior', 'quick', 1500),
            $maxTemperature,
        );

        $this->app->instance(ModelRegistry::class, $registry);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function save(array $input = []): AiModelOverride
    {
        return app(SavesAiModelSettings::class)->save($this->staff, [
            'key' => 'photo.estimate',
            'model' => 'junior',
            'fallback' => 'quick',
            'max_tokens' => 900,
            'temperature' => null,
            ...$input,
        ]);
    }

    /**
     * A second connection to the test database, for a write that runs beside the one under test.
     */
    private function rivalConnection(): Connection
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Row locks show only on PostgreSQL; run with DB_CONNECTION=pgsql.');
        }

        config()->set('database.connections.ai_model_rival', config('database.connections.pgsql'));

        return DB::connection('ai_model_rival');
    }

    /**
     * What another process's first save leaves: the row and its version 1.
     */
    private static function insertFirstSave(Connection $connection): void
    {
        $columns = ['key' => 'photo.estimate', 'model' => 'senior', 'max_tokens' => 700];

        $connection->table('ai_model_overrides')->insert([...$columns, 'id' => (string) Str::uuid()]);
        $connection->table('ai_model_settings_versions')->insert([
            ...$columns,
            'id' => (string) Str::uuid(),
            'version' => 1,
            'change' => 'saved',
        ]);
    }

    private function assertSaveWaitsForALock(): void
    {
        DB::statement("set lock_timeout = '300ms'");

        try {
            $this->save();
            $this->fail('The save did not wait for the lock another transaction holds.');
        } catch (QueryException $exception) {
            // 55P03: lock_not_available, the lock timeout and nothing else.
            $this->assertSame('55P03', $exception->getCode());
        } finally {
            DB::statement('set lock_timeout = 0');
        }
    }

    private function version(int $version): AiModelSettingsVersion
    {
        return AiModelSettingsVersion::query()->where('version', $version)->sole();
    }

    private function resolvedModel(): string
    {
        return app(ResolvesModelSettings::class)->resolve('photo.estimate')->model;
    }

    private function assertRefused(string $field, callable $write, string $message = ''): void
    {
        try {
            $write();
        } catch (ValidationException $exception) {
            $this->assertSame([$field], array_keys($exception->errors()));
            $this->assertStringNotContainsString('magic-starter::', $exception->errors()[$field][0]);
            $this->assertStringContainsString($message, $exception->errors()[$field][0]);

            return;
        }

        $this->fail('Expected the write to be refused with a ValidationException.');
    }
}
