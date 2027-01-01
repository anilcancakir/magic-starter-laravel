<?php

namespace AnilcanCakir\MagicStarter\Tests\Support\AiTasks;

use AnilcanCakir\MagicStarter\Console\RunDueAiTasksCommand;
use AnilcanCakir\MagicStarter\Contracts\RecordsAiRuns;
use AnilcanCakir\MagicStarter\Contracts\SavesAiTaskSettings;
use AnilcanCakir\MagicStarter\Contracts\StartsAiTasks;
use AnilcanCakir\MagicStarter\Enums\AiTaskRefusal;
use AnilcanCakir\MagicStarter\Enums\AiTaskTrigger;
use AnilcanCakir\MagicStarter\Enums\RemoteSwitchState;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Models\AiRun;
use AnilcanCakir\MagicStarter\Models\AiTaskOverride;
use AnilcanCakir\MagicStarter\Models\RemoteSwitch;
use AnilcanCakir\MagicStarter\Support\AiRuns\AiRunStart;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskRegistry;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskStart;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskStarter;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\RemoteSwitchRegistry;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use PDOException;
use RuntimeException;

/**
 * The starts of a task, by the package's scheduler command and by hand.
 */
class AiTaskStartTest extends AiTaskTestCase
{
    public function test_the_command_is_scheduled_every_minute_on_one_server_without_reading_a_table(): void
    {
        DB::enableQueryLog();

        $events = $this->entries();

        $this->assertCount(1, $events);
        $this->assertSame('* * * * *', $events[0]->expression);
        $this->assertTrue($events[0]->onOneServer);
        $this->assertTrue($events[0]->withoutOverlapping);
        $this->assertSame(5, $events[0]->expiresAt);
        $this->assertSame([], DB::getQueryLog());
    }

    public function test_the_entry_is_skipped_while_no_task_can_be_due(): void
    {
        $this->assertFalse($this->entryRuns());

        app(AiTaskRegistry::class)->define(key: 'logged', label: 'L', description: 'L', schedule: '0 10 * * *');
        $this->override(['schedule' => '0 10 * * *'], 'logged');
        $this->define('manual', schedule: null, schedulable: false);
        $this->override(['schedule' => '0 10 * * *'], 'manual');
        $this->define(schedule: null);
        $this->override(['schedule' => 'off', 'max_steps' => 6]);
        $this->override(['schedule' => '0 10 * * *'], 'nobody');

        $this->assertFalse($this->entryRuns());
    }

    public function test_the_entry_runs_for_a_code_schedule_and_for_one_staff_saved(): void
    {
        $this->define(schedule: null);
        $this->assertFalse($this->entryRuns());

        $this->override(['schedule' => '0 11 * * *']);
        $this->assertTrue($this->entryRuns());

        AiTaskOverride::query()->delete();
        $this->define('coded', '0 12 * * *');
        $this->assertTrue($this->entryRuns());
    }

    public function test_without_the_overrides_table_the_code_schedules_decide_about_the_entry(): void
    {
        Schema::drop('ai_task_overrides');
        $this->define(schedule: null);
        $this->assertFalse($this->entryRuns());

        $this->define('coded', '0 12 * * *');
        $this->assertTrue($this->entryRuns());
    }

    public function test_a_database_that_fails_lets_the_command_start_to_report_it(): void
    {
        $this->define(schedule: null);
        config([
            'database.connections.dead' => ['driver' => 'sqlite', 'database' => '/nowhere/at/all.sqlite'],
            'database.default' => 'dead',
        ]);

        $this->assertTrue($this->entryRuns());
    }

    public function test_a_read_that_fails_after_the_table_was_found_lets_the_command_start(): void
    {
        $this->define(schedule: null);
        DB::connection()->beforeExecuting(static function (string $query): void {
            if (str_contains($query, 'from "ai_task_overrides"')) {
                throw new PDOException('connection lost');
            }
        });

        $this->assertTrue($this->entryRuns());
    }

    public function test_a_task_that_takes_no_schedule_is_started_by_hand_and_never_by_a_stored_one(): void
    {
        $this->define(schedule: null, schedulable: false);
        $this->override(['schedule' => '0 10 * * *']);

        $this->tick();
        $this->assertSame([], $this->starts);

        app(StartsAiTasks::class)->start($this->staff(), 'digest');
        $this->assertCount(1, $this->starts);
    }

    public function test_a_due_task_is_started_once_by_two_schedulers(): void
    {
        $this->define();

        $this->tick();
        $this->tick();

        $this->assertCount(1, $this->starts);
        $this->assertSame(AiTaskTrigger::SCHEDULE, $this->starts[0]->trigger);
        $this->assertNull($this->starts[0]->startedBy);
        $this->assertSame(now()->getTimestamp(), AiTaskOverride::query()->sole()->last_due_at);
    }

    public function test_a_cleared_cache_does_not_start_it_again(): void
    {
        $this->define();
        $this->tick();
        Cache::flush();
        Carbon::setTestNow('2026-03-10 10:05:00');

        $this->tick();

        $this->assertCount(1, $this->starts);
    }

    public function test_a_missed_minute_is_caught_up_within_ten_minutes_and_not_after(): void
    {
        $this->define();
        $this->define('early', '50 9 * * *');
        Carbon::setTestNow('2026-03-10 10:09:30');

        $this->tick();

        $this->assertSame(['digest'], array_map(static fn (AiTaskStart $start): string => $start->key, $this->starts));
    }

    public function test_a_saved_schedule_is_followed_from_the_next_minute(): void
    {
        $this->define(schedule: null);
        $this->tick();
        Carbon::setTestNow('2026-03-10 10:59:00');

        app(SavesAiTaskSettings::class)->save($this->staff(), [
            'key' => 'digest',
            'loaded_version' => 0,
            'schedule' => '0 11 * * *',
        ]);
        Carbon::setTestNow('2026-03-10 11:00:00');
        $this->tick();

        $this->assertCount(1, $this->starts);
    }

    public function test_a_due_minute_from_before_the_save_is_not_caught_up(): void
    {
        $this->define(schedule: null);
        Carbon::setTestNow('2026-03-10 10:05:00');
        app(SavesAiTaskSettings::class)->save($this->staff(), [
            'key' => 'digest',
            'loaded_version' => 0,
            'schedule' => '0 10 * * *',
        ]);

        $this->tick();

        $this->assertSame([], $this->starts);
    }

    public function test_the_due_minute_is_read_in_the_schedule_timezone(): void
    {
        config(['app.schedule_timezone' => 'Europe/Istanbul']);
        $this->define(schedule: '0 13 * * *');

        $this->tick();

        $this->assertCount(1, $this->starts);
    }

    public function test_a_switched_off_task_is_started_neither_by_schedule_nor_by_hand(): void
    {
        app(RemoteSwitchRegistry::class)->define('digest', 'Digest', failClosed: false);
        $this->define(switch: 'digest');
        RemoteSwitch::query()->create(['key' => 'digest', 'state' => RemoteSwitchState::OFF]);

        $this->tick();

        $this->assertRefused('digest');
        $this->assertSame([], $this->starts);
        $this->assertSame(0, AiTaskOverride::query()->count());
    }

    public function test_a_start_the_switch_refuses_calls_nothing_and_says_why(): void
    {
        app(RemoteSwitchRegistry::class)->define('digests', 'Digests', failClosed: false);
        RemoteSwitch::query()->create(['key' => 'digests', 'state' => RemoteSwitchState::OFF]);
        $this->define(switch: 'digests');

        $refusal = app(AiTaskStarter::class)->start(
            app(AiTaskRegistry::class)->get('digest'),
            AiTaskTrigger::STAFF,
        );

        $this->assertSame(AiTaskRefusal::SWITCHED_OFF, $refusal);
        $this->assertSame([], $this->starts);
    }

    public function test_a_tick_with_no_task_registered_does_nothing(): void
    {
        $this->tick();

        $this->assertSame(0, AiTaskOverride::query()->count());
    }

    public function test_a_task_without_run_cannot_be_started(): void
    {
        app(AiTaskRegistry::class)->define('digest', 'Digest', 'Writes it.');

        $this->assertRefused('digest');
    }

    public function test_a_start_by_hand_names_the_staff_member_and_is_refused_again_for_a_minute(): void
    {
        $this->define();
        $staff = $this->staff();

        app(StartsAiTasks::class)->start($staff, 'digest');
        $this->assertRefused('digest');

        $this->assertCount(1, $this->starts);
        $this->assertSame(AiTaskTrigger::STAFF, $this->starts[0]->trigger);
        $this->assertSame($staff->getKey(), $this->starts[0]->startedBy);
    }

    public function test_the_run_log_keeps_who_started_the_work(): void
    {
        $recorder = app(RecordsAiRuns::class);

        $recorder->start(new AiRunStart(feature: 'digest', startedBy: 7));

        $this->assertSame('7', AiRun::query()->sole()->started_by);
    }

    public function test_without_the_starter_column_the_run_is_still_recorded(): void
    {
        (require __DIR__ . '/../../../database/migrations/add_started_by_to_ai_runs_table.php')->down();

        app(RecordsAiRuns::class)->start(new AiRunStart(feature: 'digest', startedBy: 7));

        $this->assertSame(1, AiRun::query()->count());
    }

    public function test_one_throwing_or_badly_defined_task_does_not_stop_the_others(): void
    {
        Exceptions::fake();
        $this->define('throws', run: static function (): never {
            throw new RuntimeException('boom');
        });
        app(AiTaskRegistry::class)->define(
            key: 'broken',
            label: 'Broken',
            description: 'Broken.',
            switch: 'nobody',
            schedule: '0 10 * * *',
            run: static fn (): bool => true,
        );
        $this->define();

        $this->tick();

        $this->assertCount(1, $this->starts);
        Exceptions::assertReportedCount(2);
    }

    public function test_a_database_that_cannot_be_read_starts_nothing(): void
    {
        Exceptions::fake();
        $this->define();
        DB::connection()->beforeExecuting(static function (string $query): void {
            if (str_contains($query, 'from "ai_task_overrides"')) {
                throw new PDOException('connection lost');
            }
        });

        $this->artisan(RunDueAiTasksCommand::NAME)->assertExitCode(1);

        $this->assertSame([], $this->starts);
        Exceptions::assertReported(PDOException::class);
    }

    public function test_a_missing_table_runs_the_code_schedule_once(): void
    {
        Schema::drop('ai_task_overrides');
        $this->define();

        $this->tick();
        $this->tick();

        $this->assertCount(1, $this->starts);
    }

    public function test_the_command_does_nothing_with_the_feature_off(): void
    {
        $this->define();
        config(['magic-starter.features' => [Features::aiRuns()]]);

        $this->tick();

        $this->assertSame([], $this->starts);
    }

    /**
     * @return Collection<int, ScheduledEvent>
     */
    private function entries(): Collection
    {
        return collect($this->app->make(Schedule::class)->events())
            ->filter(static fn (ScheduledEvent $event): bool => str_contains(
                (string) $event->command,
                RunDueAiTasksCommand::NAME,
            ))
            ->values();
    }

    /**
     * Whether `schedule:run` would start the command now.
     */
    private function entryRuns(): bool
    {
        return $this->entries()->sole()->filtersPass($this->app);
    }

    private function assertRefused(string $key): void
    {
        try {
            app(StartsAiTasks::class)->start($this->staff(), $key);
            $this->fail('The task was started.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('key', $exception->errors());
        }
    }
}
