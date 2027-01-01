<?php

namespace AnilcanCakir\MagicStarter\Tests\Support\AiTasks;

use AnilcanCakir\MagicStarter\Contracts\ChecksAiTaskDayLimits;
use AnilcanCakir\MagicStarter\Contracts\ResetsAiTaskSettings;
use AnilcanCakir\MagicStarter\Contracts\ResolvesAiTaskSettings;
use AnilcanCakir\MagicStarter\Contracts\SavesAiTaskSettings;
use AnilcanCakir\MagicStarter\Enums\AiPromptSource;
use AnilcanCakir\MagicStarter\Enums\AiRunStatus;
use AnilcanCakir\MagicStarter\Enums\AiTaskSettingsSource;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Models\AiRun;
use AnilcanCakir\MagicStarter\Models\AiTaskOverride;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskRegistry;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskRunLog;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskSchedule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;

class AiTaskSettingsTest extends AiTaskTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->define();
    }

    public function test_without_an_override_it_answers_the_code_defaults(): void
    {
        $settings = $this->resolve();

        $this->assertSame(5, $settings->limits->maxSteps);
        $this->assertSame('0.10', $settings->limits->maxRunCostUsd);
        $this->assertSame('0 10 * * *', $settings->schedule);
        $this->assertSame(AiTaskSettingsSource::CODE, $settings->source);
    }

    public function test_a_saved_value_answers_on_the_next_call(): void
    {
        $this->resolve();

        $this->save(['max_steps' => '8', 'max_day_cost_usd' => '3.5', 'schedule' => 'off']);
        $settings = $this->resolve();

        $this->assertSame(8, $settings->limits->maxSteps);
        $this->assertSame('3.50000000', $settings->limits->maxDayCostUsd);
        $this->assertSame(1000, $settings->limits->maxTokens);
        $this->assertNull($settings->schedule);
        $this->assertSame(AiTaskSettingsSource::OVERRIDE, $settings->source);
    }

    public function test_a_limit_above_its_cap_is_ignored_and_named(): void
    {
        $this->override(['max_steps' => 11, 'max_tokens' => 2000]);

        $settings = $this->resolve();

        $this->assertSame(5, $settings->limits->maxSteps);
        $this->assertSame(2000, $settings->limits->maxTokens);
        $this->assertSame(['max_steps'], $settings->refused);
    }

    public function test_a_refused_limit_leaves_a_saved_off_in_force(): void
    {
        $this->override(['max_steps' => 11, 'schedule' => 'off']);

        $this->assertNull($this->resolve()->schedule);
    }

    public function test_off_is_stored_and_a_reset_brings_the_code_schedule_back(): void
    {
        $change = $this->save(['schedule' => 'off', 'max_tokens' => 100]);

        $this->assertSame('off', AiTaskOverride::query()->sole()->schedule);
        $this->assertNull($change->old['schedule']);
        $this->assertSame('off', $change->new['schedule']);

        $reset = app(ResetsAiTaskSettings::class)->reset($this->staff(), 'digest', 1);

        $this->assertSame(2, $reset->override->version);
        $this->assertSame(100, $reset->old['max_tokens']);
        $this->assertSame('0 10 * * *', $this->resolve()->schedule);
        $this->assertSame(1000, $this->resolve()->limits->maxTokens);
    }

    public function test_a_save_from_an_older_version_is_refused(): void
    {
        $this->save(['max_steps' => 6]);

        try {
            $this->save(['max_steps' => 7], version: 0);
            $this->fail('A save from an older version was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('loaded_version', $exception->errors());
        }

        $this->assertSame(6, $this->resolve()->limits->maxSteps);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function refusedInput(): array
    {
        return [
            'above the cap' => [['max_steps' => 11], 'max_steps'],
            'cost above the cap' => [['max_run_cost_usd' => '1.00000001'], 'max_run_cost_usd'],
            'zero tokens' => [['max_tokens' => 0], 'max_tokens'],
            'cost as a float' => [['max_day_cost_usd' => 1.5], 'max_day_cost_usd'],
            'every minute' => [['schedule' => '* * * * *'], 'schedule'],
            'every half hour' => [['schedule' => '*/30 * * * *'], 'schedule'],
            'every five hours' => [['schedule' => '0 */5 * * *'], 'schedule'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    #[DataProvider('refusedInput')]
    public function test_the_save_refuses_it_and_writes_nothing(array $input, string $field): void
    {
        try {
            $this->save($input);
            $this->fail('The value was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }

        $this->assertSame(0, AiTaskOverride::query()->count());
    }

    public function test_the_save_refuses_what_the_task_does_not_have(): void
    {
        app(AiTaskRegistry::class)->define(key: 'bare', label: 'Bare', description: 'B');
        $refused = [];

        foreach ([['key' => 'nobody'], ['key' => 'bare', 'max_steps' => 1, 'schedule' => 'off']] as $input) {
            try {
                app(SavesAiTaskSettings::class)->save($this->staff(), ['loaded_version' => 0, ...$input]);
            } catch (ValidationException $exception) {
                $refused[] = array_keys($exception->errors());
            }
        }

        $this->assertSame([['key'], ['max_steps', 'schedule']], $refused);
    }

    public function test_a_task_that_takes_no_schedule_refuses_one_and_accepts_none(): void
    {
        $this->define('manual', schedule: null, schedulable: false);
        $save = fn (?string $schedule) => app(SavesAiTaskSettings::class)->save($this->staff(), [
            'key' => 'manual',
            'loaded_version' => 0,
            'max_steps' => 8,
            'schedule' => $schedule,
        ]);

        foreach (['en' => 'This task takes no schedule.', 'tr' => 'Bu iş zamanlama almıyor.'] as $locale => $message) {
            app()->setLocale($locale);

            try {
                $save('0 6 * * *');
                $this->fail('The schedule was accepted.');
            } catch (ValidationException $exception) {
                $this->assertSame(['schedule' => [$message]], $exception->errors());
            }
        }

        $this->assertSame(0, AiTaskOverride::query()->count());

        $save(null);

        $this->assertSame(8, AiTaskOverride::query()->sole()->max_steps);
    }

    public function test_a_stored_schedule_of_a_task_that_takes_none_is_ignored_without_a_refusal(): void
    {
        $this->define('manual', schedule: null, schedulable: false);
        $this->override(['schedule' => '0 6 * * *'], 'manual');

        $settings = app(ResolvesAiTaskSettings::class)->resolve('manual');

        $this->assertNull($settings->schedule);
        $this->assertSame([], $settings->refused);
        $this->assertSame(AiTaskSettingsSource::CODE, $settings->source);
    }

    public function test_a_stored_schedule_that_does_not_parse_starts_nothing(): void
    {
        $this->override(['schedule' => 'soon']);

        $settings = $this->resolve();

        $this->assertNull($settings->schedule);
        $this->assertSame(['schedule'], $settings->refused);
    }

    public function test_a_day_no_month_has_is_never_due_next(): void
    {
        $this->assertNull(AiTaskSchedule::next('0 0 30 2 *'));
    }

    public function test_a_deleted_override_stops_answering(): void
    {
        $this->override(['max_steps' => 6]);
        $this->resolve();

        AiTaskOverride::query()->sole()->delete();

        $this->assertSame(5, $this->resolve()->limits->maxSteps);
    }

    public function test_without_the_runs_table_there_is_no_history(): void
    {
        Schema::drop('ai_run_attempts');
        Schema::drop('ai_runs');
        $log = app(AiTaskRunLog::class);

        $this->assertNull($log->lastRun(['digest']));
        $this->assertCount(0, $log->recent(['digest'], 5));
    }

    public function test_an_unreachable_database_is_reported_and_leaves_no_history(): void
    {
        Exceptions::fake();
        Schema::shouldReceive('hasTable')->andThrow(new PDOException('Gone.'));

        $this->assertFalse(app(AiTaskRunLog::class)->available());
        Exceptions::assertReported(PDOException::class);
    }

    /**
     * The row is locked before the version is compared: without the lock a stale save would be judged on what
     * it read before the other write committed.
     */
    public function test_a_save_waits_for_the_write_beside_it(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Row locks show only on PostgreSQL; run with DB_CONNECTION=pgsql.');
        }

        $this->override(['max_steps' => 6]);
        config()->set('database.connections.ai_task_rival', config('database.connections.pgsql'));
        $rival = DB::connection('ai_task_rival');
        $rival->beginTransaction();
        $rival->table('ai_task_overrides')->where('key', 'digest')->lockForUpdate()->get();

        DB::statement("set lock_timeout = '300ms'");

        try {
            $this->save(['max_steps' => 7], version: 0);
            $this->fail('The save did not wait for the lock another transaction holds.');
        } catch (QueryException $exception) {
            // 55P03: lock_not_available, the lock timeout and nothing else.
            $this->assertSame('55P03', $exception->getCode());
        } finally {
            DB::statement('set lock_timeout = 0');
            $rival->rollBack();
        }
    }

    public function test_a_missing_table_answers_the_code_defaults(): void
    {
        Schema::drop('ai_task_overrides');

        $this->assertSame('0 10 * * *', $this->resolve()->schedule);
        $this->assertSame(5, $this->resolve()->limits->maxSteps);
    }

    public function test_with_the_feature_off_the_table_is_not_read(): void
    {
        $this->override(['max_steps' => 6]);
        config(['magic-starter.features' => [Features::aiRuns()]]);

        $this->assertSame(5, $this->resolve()->limits->maxSteps);
    }

    public function test_spent_today_counts_previews_and_covered_runs_from_midnight_utc(): void
    {
        $this->define('batch', covers: ['digest']);
        $this->logRun('digest', cost: '0.10000001');
        $this->logRun('digest', cost: '0.20000002', source: AiPromptSource::PREVIEW);
        $this->logRun('batch', cost: '0.00000003', at: now()->startOfDay());
        $this->logRun('digest', cost: '5', at: now()->startOfDay()->subSecond());

        $settings = app(ResolvesAiTaskSettings::class);

        $this->assertSame('0.30000006', $settings->spentToday('batch'));
        $this->assertSame('0.30000003', $settings->spentToday('digest'));
    }

    public function test_the_figures_leave_previews_out_and_count_the_covered_runs(): void
    {
        $this->define('batch', covers: ['digest']);
        $this->logRun('digest', AiRunStatus::FAILED, '0.25', at: now()->subDay());
        $this->logRun('batch', cost: '0.5', at: now()->subDays(2));
        $this->logRun('digest', cost: '9', source: AiPromptSource::PREVIEW);
        $this->logRun('digest', cost: '9', at: now()->subDays(8));
        $log = app(AiTaskRunLog::class);

        $this->assertSame([
            'runs' => 2,
            'failed' => 1,
            'cost' => '0.75000000',
            'cache_input' => 0,
            'cache_read' => 0,
        ], $log->figures(['batch', 'digest']));
        $this->assertSame(AiRunStatus::FAILED, $log->lastRun(['batch', 'digest'])?->status);
    }

    public function test_the_figures_sum_the_cache_tokens_of_the_runs_that_reported_both(): void
    {
        $this->logRun('digest')->update(['input_tokens' => 1000, 'cache_read_tokens' => 400]);
        $this->logRun('digest')->update(['input_tokens' => 500, 'cache_read_tokens' => 0]);
        $this->logRun('digest')->update(['input_tokens' => 9000]);
        $this->logRun('digest')->update(['cache_read_tokens' => 9000]);
        $this->logRun('digest', source: AiPromptSource::PREVIEW)
            ->update(['input_tokens' => 9000, 'cache_read_tokens' => 9000]);

        $figures = app(AiTaskRunLog::class)->figures(['digest']);

        $this->assertSame([4, 1500, 400], [
            $figures['runs'] ?? null,
            $figures['cache_input'] ?? null,
            $figures['cache_read'] ?? null,
        ]);
    }

    public function test_without_the_run_log_nothing_is_spent_or_counted(): void
    {
        config(['magic-starter.features' => [Features::aiTasks()]]);

        $this->assertNull(app(ResolvesAiTaskSettings::class)->spentToday('digest'));
        $this->assertNull(app(AiTaskRunLog::class)->figures(['digest']));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function spentAgainstTheLimit(): array
    {
        return [
            'just under' => ['1.99999999', false],
            'at the limit' => ['2', true],
            'over' => ['2.00000001', true],
        ];
    }

    #[DataProvider('spentAgainstTheLimit')]
    public function test_a_task_is_past_its_day_limit_once_the_spend_reaches_it(string $spent, bool $past): void
    {
        $this->logRun('digest', cost: '1');
        $this->logRun('digest', cost: '9', at: now()->startOfDay()->subSecond());
        $this->logRun('digest', cost: AiRun::usdFromUnits(AiRun::usdUnits($spent) - AiRun::usdUnits('1')));

        $this->assertSame($past, $this->isPastDayLimit());
    }

    public function test_the_day_limit_staff_saved_is_the_one_compared(): void
    {
        $this->logRun('digest', cost: '2.5');
        $this->assertTrue($this->isPastDayLimit());

        $this->save(['max_day_cost_usd' => '3']);

        $this->assertFalse($this->isPastDayLimit());
    }

    public function test_a_day_limit_of_nothing_is_reached_at_once(): void
    {
        $this->save(['max_day_cost_usd' => '0']);

        $this->assertTrue($this->isPastDayLimit());
    }

    public function test_a_task_without_a_day_limit_is_never_past_it(): void
    {
        app(AiTaskRegistry::class)->define(key: 'bare', label: 'Bare', description: 'B');
        $this->logRun('bare', cost: '1000');

        $this->assertFalse($this->isPastDayLimit('bare'));
    }

    public function test_a_spend_that_is_not_recorded_is_never_past_the_day_limit(): void
    {
        $this->logRun('digest', cost: '1000');
        config(['magic-starter.features' => [Features::aiTasks()]]);

        $this->assertFalse($this->isPastDayLimit());

        config(['magic-starter.features' => [Features::aiTasks(), Features::aiRuns()]]);
        $this->assertTrue($this->isPastDayLimit());

        Schema::drop('ai_run_attempts');
        Schema::drop('ai_runs');
        $this->app->forgetInstance(AiTaskRunLog::class);

        $this->assertFalse($this->isPastDayLimit());
    }

    public function test_a_database_that_fails_under_the_day_limit_is_not_hidden(): void
    {
        DB::connection()->beforeExecuting(static function (string $query): void {
            if (str_contains($query, 'from "ai_runs"')) {
                throw new PDOException('connection lost');
            }
        });

        $this->expectException(PDOException::class);

        $this->isPastDayLimit();
    }

    private function isPastDayLimit(string $key = 'digest'): bool
    {
        return app(ChecksAiTaskDayLimits::class)->isPastDayLimit($key);
    }

    private function resolve(): \AnilcanCakir\MagicStarter\Support\AiTasks\ResolvedAiTaskSettings
    {
        return app(ResolvesAiTaskSettings::class)->resolve('digest');
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function save(array $input, ?int $version = null): \AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskSettingsChange
    {
        return app(SavesAiTaskSettings::class)->save($this->staff(), [
            'key' => 'digest',
            'loaded_version' => $version ?? (int) (AiTaskOverride::query()->first()?->version ?? 0),
            ...$input,
        ]);
    }
}
