<?php

namespace AnilcanCakir\MagicStarter\Tests\Filament;

use AnilcanCakir\MagicStarter\Console\RunDueAiTasksCommand;
use AnilcanCakir\MagicStarter\Features;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;

/**
 * An application that upgrades and leaves ai-tasks off gets no route, no command and no schedule entry.
 */
class AiTasksOffTest extends FilamentTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('magic-starter.features', [Features::aiRuns(), Features::aiPrompts()]);
    }

    public function test_the_feature_off_registers_no_route_command_or_schedule(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(static fn ($route): bool => str_contains($route->uri(), 'ai-tasks'));
        $scheduled = collect($this->app->make(Schedule::class)->events())
            ->filter(static fn (ScheduledEvent $event): bool => str_contains(
                (string) $event->command,
                RunDueAiTasksCommand::NAME,
            ));

        $this->assertCount(0, $routes);
        $this->assertCount(0, $scheduled);
        $this->assertArrayNotHasKey(RunDueAiTasksCommand::NAME, Artisan::all());
    }
}
