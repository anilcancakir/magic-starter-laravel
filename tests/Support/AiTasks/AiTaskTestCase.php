<?php

namespace AnilcanCakir\MagicStarter\Tests\Support\AiTasks;

use AnilcanCakir\MagicStarter\Console\RunDueAiTasksCommand;
use AnilcanCakir\MagicStarter\Enums\AiPromptSource;
use AnilcanCakir\MagicStarter\Enums\AiRunStatus;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Models\AiRun;
use AnilcanCakir\MagicStarter\Models\AiTaskOverride;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskLimits;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskRegistry;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskSettingsResolver;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskStart;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteUser;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Closure;
use Illuminate\Support\Carbon;
use ReflectionProperty;

/**
 * Base of the AI task tests: the feature on, the tables there, the clock still and one task that records
 * what it was started with.
 */
abstract class AiTaskTestCase extends TestCase
{
    /** @var list<AiTaskStart> */
    protected array $starts = [];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('magic-starter.features', [
            Features::aiTasks(),
            Features::aiRuns(),
            Features::remoteSwitches(),
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        (new ReflectionProperty(AiTaskSettingsResolver::class, 'warnedUnreadable'))->setValue(null, false);

        foreach ([
            'create_users_table',
            'create_ai_runs_table',
            'create_ai_run_attempts_table',
            'add_settings_hash_to_ai_runs_table',
            'add_started_by_to_ai_runs_table',
            'create_ai_task_overrides_table',
            'create_remote_switches_table',
        ] as $migration) {
            (require __DIR__ . "/../../../database/migrations/{$migration}.php")->up();
        }

        Carbon::setTestNow('2026-03-10 10:00:00');
    }

    /**
     * A task with every limit, due daily at 10:00, whose `run` records its start.
     *
     * @param  list<string>  $covers
     */
    protected function define(
        string $key = 'digest',
        ?string $schedule = '0 10 * * *',
        ?string $switch = null,
        ?Closure $run = null,
        array $covers = [],
        bool $schedulable = true,
    ): void {
        app(AiTaskRegistry::class)->define(
            key: $key,
            label: ucfirst($key),
            description: "Writes the {$key}.",
            switch: $switch,
            limits: new AiTaskLimits(maxSteps: 5, maxTokens: 1000, maxRunCostUsd: '0.10', maxDayCostUsd: '2'),
            caps: new AiTaskLimits(maxSteps: 10, maxTokens: 4000, maxRunCostUsd: '1', maxDayCostUsd: '10'),
            schedule: $schedule,
            run: $run ?? function (AiTaskStart $start): void {
                $this->starts[] = $start;
            },
            covers: $covers,
            schedulable: $schedulable,
        );
    }

    protected function staff(): ConcreteUser
    {
        return ConcreteUser::query()->firstOrCreate(
            ['email' => 'staff@example.com'],
            ['name' => 'Staff', 'password' => 'secret-password'],
        );
    }

    protected function tick(): void
    {
        $this->artisan(RunDueAiTasksCommand::NAME)->assertExitCode(0);
    }

    /**
     * @param  array<string, mixed>  $columns
     */
    protected function override(array $columns, string $key = 'digest'): AiTaskOverride
    {
        return AiTaskOverride::query()->create(['key' => $key, 'version' => 1, ...$columns]);
    }

    protected function logRun(
        string $feature,
        AiRunStatus $status = AiRunStatus::SUCCEEDED,
        ?string $cost = null,
        AiPromptSource $source = AiPromptSource::CODE,
        ?Carbon $at = null,
    ): AiRun {
        return AiRun::query()->create([
            'feature' => $feature,
            'status' => $status,
            'source' => $source,
            'cost_usd' => $cost,
            'started_at' => $at ?? now(),
        ]);
    }
}
