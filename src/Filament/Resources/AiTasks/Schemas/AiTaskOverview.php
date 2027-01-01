<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\AiTasks\Schemas;

use AnilcanCakir\MagicStarter\Contracts\ResolvesAiTaskSettings;
use AnilcanCakir\MagicStarter\Contracts\ResolvesModelSettings;
use AnilcanCakir\MagicStarter\Filament\Resources\AiModels\AiModelOverrideResource;
use AnilcanCakir\MagicStarter\Filament\Resources\AiPrompts\AiPromptOverrideResource;
use AnilcanCakir\MagicStarter\Filament\Resources\AiRuns\AiRunResource;
use AnilcanCakir\MagicStarter\Filament\Resources\AiTasks\AiTaskResource;
use AnilcanCakir\MagicStarter\Models\AiModelOverride;
use AnilcanCakir\MagicStarter\Models\AiPromptOverride;
use AnilcanCakir\MagicStarter\Models\AiRun;
use AnilcanCakir\MagicStarter\Models\RemoteSwitch;
use AnilcanCakir\MagicStarter\Support\AiModels\ModelSettings;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskDefinition;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskLimits;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskRegistry;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskRunLog;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskSchedule;
use AnilcanCakir\MagicStarter\Support\AiTasks\ResolvedAiTaskSettings;
use Filament\Actions\Action;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;

/**
 * The cards of a task's page. Every text a host registered or a run logged reaches the page escaped.
 */
final class AiTaskOverview
{
    /** How many runs the page lists. */
    public const RECENT_RUNS = 20;

    /**
     * @return list<Section|Grid>
     */
    public static function components(AiTaskDefinition $task): array
    {
        $settings = app(ResolvesAiTaskSettings::class)->resolve($task->key);

        return [
            self::about($task),
            Grid::make(['default' => 1, 'lg' => 2])
                ->columnSpanFull()
                ->schema(array_values(array_filter([
                    self::prompt($task),
                    self::model($task),
                    self::switch($task),
                    self::limits($task, $settings),
                    self::schedule($task, $settings),
                ]))),
            self::runs($task),
        ];
    }

    private static function about(AiTaskDefinition $task): Section
    {
        $faults = app(AiTaskRegistry::class)->faults($task, AiTaskResource::faultPart(...));
        $state = AiTaskResource::state($task);
        $open = app(AiTaskRunLog::class)->openRuns($task->runKeys());

        return Section::make(AiTaskResource::text('sections.about'))
            ->columnSpanFull()
            ->columns(['default' => 1, 'md' => 2])
            ->schema([
                TextEntry::make('description')
                    ->label(AiTaskResource::text('labels.description'))
                    ->state(rescue(static fn (): string => $task->description(), AiTaskResource::ABSENT))
                    ->columnSpanFull(),
                TextEntry::make('state')
                    ->label(AiTaskResource::text('columns.state'))
                    ->state(AiTaskResource::text("states.{$state}"))
                    ->badge()
                    ->color(AiTaskResource::stateColor($state)),
                TextEntry::make('key')
                    ->label(AiTaskResource::text('labels.key'))
                    ->state($task->key)
                    ->copyable(),
                TextEntry::make('open_runs')
                    ->label(AiTaskResource::text('labels.open_runs'))
                    ->state($open)
                    ->visible($open > 0),
                TextEntry::make('covers')
                    ->label(AiTaskResource::text('labels.covers'))
                    ->state(implode(', ', $task->covers))
                    ->visible($task->covers !== []),
                TextEntry::make('fault')
                    ->label(AiTaskResource::text('labels.fault'))
                    ->state($faults === [] ? null : AiTaskResource::faultText($faults))
                    ->color('warning')
                    ->visible($faults !== [])
                    ->columnSpanFull(),
            ]);
    }

    private static function prompt(AiTaskDefinition $task): ?Section
    {
        $key = AiTaskResource::promptKeyShown($task);

        if ($key === null) {
            return null;
        }

        $override = AiTaskResource::promptOverride($task);

        return self::part('prompt', 'ai_prompts', AiPromptOverride::class, $key)->schema([
            TextEntry::make('prompt_status')
                ->label(AiTaskResource::text('labels.in_force'))
                ->state($override === null
                    ? AiTaskResource::text('code_default')
                    : AiPromptOverrideResource::status($override)->label())
                ->badge()
                ->color($override === null ? 'gray' : AiPromptOverrideResource::status($override)->color()),
        ]);
    }

    private static function model(AiTaskDefinition $task): ?Section
    {
        $key = AiTaskResource::modelKeyShown($task);

        if ($key === null) {
            return null;
        }

        $resolved = app(ResolvesModelSettings::class)->resolve($key);

        return self::part('model', 'ai_models', AiModelOverride::class, $key)->schema([
            TextEntry::make('model_settings')
                ->label(AiTaskResource::text('labels.in_force'))
                ->state(AiModelOverrideResource::summary(new ModelSettings(
                    $resolved->model,
                    $resolved->fallback,
                    $resolved->maxTokens,
                    $resolved->temperature,
                ))),
            TextEntry::make('model_source')
                ->label(AiTaskResource::text('labels.source'))
                ->state(AiTaskResource::text("sources.{$resolved->source->value}")),
        ]);
    }

    private static function switch(AiTaskDefinition $task): ?Section
    {
        $key = AiTaskResource::switchKeyShown($task);

        if ($key === null) {
            return null;
        }

        $state = AiTaskResource::state($task) === 'off' ? 'off' : 'on';

        return self::part('switch', 'remote_switches', RemoteSwitch::class, $key)->schema([
            TextEntry::make('switch_state')
                ->label(AiTaskResource::text('columns.state'))
                ->state(AiTaskResource::text("states.{$state}"))
                ->badge()
                ->color(AiTaskResource::stateColor($state)),
        ]);
    }

    /**
     * A card with a link to the part's own workbench, while the plugin mounts it.
     *
     * @param  class-string  $model
     */
    private static function part(string $name, string $resource, string $model, string $key): Section
    {
        $url = AiTaskResource::workbenchUrl($resource, $model, $key);

        return Section::make(AiTaskResource::text("sections.{$name}"))
            ->description($key)
            ->headerActions($url === null ? [] : [
                Action::make("open_{$name}")
                    ->label(AiTaskResource::text('actions.open'))
                    ->link()
                    ->url($url),
            ]);
    }

    private static function limits(AiTaskDefinition $task, ResolvedAiTaskSettings $settings): Section
    {
        $stored = AiTaskResource::override($task->key);
        $entries = [];

        foreach (AiTaskLimits::FIELDS as $field) {
            $value = $stored?->getAttribute($field);
            $note = match (true) {
                in_array($field, $settings->refused, true) => AiTaskResource::text('limits.not_applied', [
                    'value' => AiTaskResource::limitText($field, $value),
                ]),
                $value !== null => AiTaskResource::text('limits.changed', [
                    'default' => AiTaskResource::limitText($field, $task->limits->get($field)),
                ]),
                default => null,
            };

            $entries[] = TextEntry::make($field)
                ->label(AiTaskResource::text("limits.{$field}"))
                ->state(AiTaskResource::limitText($field, $settings->limits->get($field)))
                ->helperText($note);
        }

        $spent = app(ResolvesAiTaskSettings::class)->spentToday($task->key);

        $entries[] = TextEntry::make('spent_today')
            ->label(AiTaskResource::text('labels.spent_today'))
            ->state($spent === null ? AiTaskResource::ABSENT : AiTaskResource::money($spent));

        return Section::make(AiTaskResource::text('sections.limits'))
            ->columns(2)
            ->schema($entries);
    }

    private static function schedule(AiTaskDefinition $task, ResolvedAiTaskSettings $settings): ?Section
    {
        if ($task->run === null || ! $task->schedulable) {
            return null;
        }

        $stored = AiTaskResource::override($task->key)?->schedule;
        $next = AiTaskResource::nextStart($task, $settings->schedule, AiTaskResource::state($task));

        return Section::make(AiTaskResource::text('sections.schedule'))
            ->description(AiTaskSchedule::timezone())
            ->columns(2)
            ->schema([
                TextEntry::make('schedule')
                    ->label(AiTaskResource::text('labels.schedule'))
                    ->state($stored === AiTaskSchedule::OFF
                        ? AiTaskResource::text('schedule.off')
                        : AiTaskResource::describeSchedule($settings->schedule))
                    ->helperText($stored === null ? null : AiTaskResource::text('schedule.changed', [
                        'default' => AiTaskResource::describeSchedule($task->schedule),
                    ])),
                TextEntry::make('next_start')
                    ->label(AiTaskResource::text('columns.next_start'))
                    ->state($next)
                    // In the zone the card names: the panel's own would contradict the hour beside it.
                    ->dateTime()
                    ->timezone(AiTaskSchedule::timezone())
                    ->placeholder(AiTaskResource::ABSENT),
            ]);
    }

    private static function runs(AiTaskDefinition $task): Section
    {
        $log = app(AiTaskRunLog::class);
        $runs = $log->recent($task->runKeys(), self::RECENT_RUNS)
            ->map(static fn (AiRun $run): array => [
                'started_at' => $run->started_at,
                'feature' => $run->feature,
                'source' => AiRunResource::sourceLabel($run->source),
                'status' => $run->status,
                'model' => $run->model,
                'cost_usd' => $run->cost_usd === null ? null : AiRunResource::usd($run->cost_usd, 6),
                'url' => AiTaskResource::urlOf('ai_runs', 'view', ['record' => $run->getKey()]),
            ])
            ->all();

        $columns = ['started_at', 'feature', 'source', 'status', 'model', 'cost_usd'];
        $cacheShare = AiTaskResource::cacheShare($log->figures($task->runKeys()));

        return Section::make(AiTaskResource::text('sections.runs'))
            ->columnSpanFull()
            ->visible($log->available())
            ->headerActions(self::runListActions($task))
            ->schema([
                TextEntry::make('no_runs')
                    ->hiddenLabel()
                    ->state(AiTaskResource::text('no_runs'))
                    ->visible($runs === []),
                TextEntry::make('cache_share')
                    ->label(AiTaskResource::text('columns.cache', ['days' => (string) AiTaskRunLog::FIGURE_DAYS]))
                    ->state($cacheShare)
                    ->visible($cacheShare !== null),
                RepeatableEntry::make('recent_runs')
                    ->hiddenLabel()
                    ->visible($runs !== [])
                    ->state($runs)
                    ->table(array_map(
                        static fn (string $column): TableColumn => TableColumn::make(
                            (string) __("magic-starter::admin_ai.columns.{$column}"),
                        ),
                        $columns,
                    ))
                    ->schema([
                        TextEntry::make('started_at')
                            ->dateTime()
                            ->url(static fn (TextEntry $component): ?string => $component->getContainer()
                                ->getConstantState()['url'] ?? null)
                            ->color('primary'),
                        TextEntry::make('feature'),
                        TextEntry::make('source'),
                        TextEntry::make('status')
                            ->badge()
                            ->formatStateUsing(static fn ($state): string => AiRunResource::statusLabel($state))
                            ->color(static fn ($state): string => AiRunResource::statusColor($state)),
                        TextEntry::make('model')->placeholder(AiTaskResource::ABSENT),
                        TextEntry::make('cost_usd')->placeholder(AiTaskResource::ABSENT),
                    ]),
            ]);
    }

    /**
     * A link to the run list filtered by each name whose runs are the task's: the list filters by one.
     *
     * @return list<Action>
     */
    private static function runListActions(AiTaskDefinition $task): array
    {
        $actions = [];

        foreach ($task->runKeys() as $index => $feature) {
            $url = AiTaskResource::urlOf('ai_runs', 'index', ['filters' => ['feature' => ['value' => $feature]]]);

            if ($url === null) {
                break;
            }

            $actions[] = Action::make("all_runs_{$index}")
                ->label(count($task->runKeys()) === 1
                    ? AiTaskResource::text('actions.all_runs')
                    : AiTaskResource::text('actions.all_runs_of', ['feature' => $feature]))
                ->link()
                ->url($url);
        }

        return $actions;
    }
}
