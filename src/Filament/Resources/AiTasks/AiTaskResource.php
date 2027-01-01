<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\AiTasks;

use AnilcanCakir\MagicStarter\Contracts\ResolvesAiTaskSettings;
use AnilcanCakir\MagicStarter\Contracts\ResolvesModelSettings;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Filament\AdminNavigationGroup;
use AnilcanCakir\MagicStarter\Filament\MagicStarterPlugin;
use AnilcanCakir\MagicStarter\Filament\Resources\AiRuns\AiRunResource;
use AnilcanCakir\MagicStarter\Filament\Resources\AiTasks\Pages\ListAiTasks;
use AnilcanCakir\MagicStarter\Filament\Resources\AiTasks\Pages\ViewAiTask;
use AnilcanCakir\MagicStarter\Filament\Resources\MagicStarterResource;
use AnilcanCakir\MagicStarter\Models\AiModelOverride;
use AnilcanCakir\MagicStarter\Models\AiPromptOverride;
use AnilcanCakir\MagicStarter\Models\AiRun;
use AnilcanCakir\MagicStarter\Models\AiTaskOverride;
use AnilcanCakir\MagicStarter\Models\RemoteSwitch;
use AnilcanCakir\MagicStarter\Support\AiModels\ModelRegistry;
use AnilcanCakir\MagicStarter\Support\AiPrompts\PromptRegistry;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskDefinition;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskLimits;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskRegistry;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskRunLog;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskSchedule;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\RemoteSwitches;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\RemoteSwitchRegistry;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use UnitEnum;

/**
 * One row and one page for each AI task the host registered: what it is, its parts, its limits, its schedule
 * and its runs.
 *
 * The list reads {@see AiTaskRegistry}, not a table, and a page is addressed by the task's key, because an
 * untouched task has no row. Reading never creates one. A part is shown only while its feature is on, and a
 * link only where the plugin mounts its resource.
 */
class AiTaskResource extends MagicStarterResource
{
    /**
     * Shown for a value a task does not have.
     */
    public const ABSENT = '-';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCpuChip;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::Ai;

    protected static ?int $navigationSort = 5;

    protected static ?string $slug = 'ai-tasks';

    protected static function resolveModel(): string
    {
        return AiTaskOverride::class;
    }

    public static function getNavigationLabel(): string
    {
        return static::text('navigation_label');
    }

    public static function getModelLabel(): string
    {
        return static::text('model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return static::text('plural_model_label');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->records(static fn (): array => static::rows())
            // Filament's defaults take a model, and these records are arrays.
            ->recordAction(null)
            ->recordUrl(static fn (array $record): string => static::getUrl('view', ['key' => $record['key']]))
            ->paginated(false)
            ->columns([
                TextColumn::make('label')
                    ->label(static::text('columns.label'))
                    ->description(static fn (array $record): ?string => $record['fault']),
                TextColumn::make('state')
                    ->label(static::text('columns.state'))
                    ->badge()
                    ->formatStateUsing(static fn (string $state): string => static::text("states.{$state}"))
                    ->color(static fn (string $state): string => static::stateColor($state)),
                TextColumn::make('model')
                    ->label(static::text('columns.model'))
                    ->placeholder(static::ABSENT),
                TextColumn::make('changed')
                    ->label(static::text('columns.changed'))
                    ->badge()
                    ->color('warning')
                    ->placeholder(static::ABSENT),
                TextColumn::make('next_start')
                    ->label(static::text('columns.next_start'))
                    ->dateTime()
                    ->placeholder(static::ABSENT),
                TextColumn::make('last_status')
                    ->label(static::text('columns.last_run'))
                    ->badge()
                    ->color(static fn (array $record): string => $record['last_color'])
                    ->description(static fn (array $record): ?string => $record['last_at'])
                    ->placeholder(static::ABSENT),
                TextColumn::make('runs')
                    ->label(static::text('columns.runs', ['days' => (string) AiTaskRunLog::FIGURE_DAYS]))
                    ->numeric()
                    ->placeholder(static::ABSENT),
                TextColumn::make('failed_share')
                    ->label(static::text('columns.failed', ['days' => (string) AiTaskRunLog::FIGURE_DAYS]))
                    ->placeholder(static::ABSENT),
                TextColumn::make('cost')
                    ->label(static::text('columns.cost', ['days' => (string) AiTaskRunLog::FIGURE_DAYS]))
                    ->placeholder(static::ABSENT),
                TextColumn::make('cache_share')
                    ->label(static::text('columns.cache', ['days' => (string) AiTaskRunLog::FIGURE_DAYS]))
                    ->placeholder(static::ABSENT),
            ])
            ->emptyStateHeading(static::text('empty'));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAiTasks::route('/'),
            'view' => ViewAiTask::route('/{key}'),
        ];
    }

    /**
     * A row for each registered task, keyed by it. A task that cannot be read is listed with its fault and
     * reported, so one bad registration does not take the list away.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function rows(): array
    {
        $rows = [];

        foreach (app(AiTaskRegistry::class)->all() as $key => $task) {
            $rows[(string) $key] = rescue(
                static fn (): array => static::row($task),
                static fn (): array => static::unreadableRow($task),
            );
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    protected static function row(AiTaskDefinition $task): array
    {
        $registry = app(AiTaskRegistry::class);
        $faults = $registry->faults($task, static::faultPart(...));

        if ($faults !== []) {
            report(new InvalidArgumentException(
                "The AI task [{$task->key}] names what nobody registered: "
                    . implode(', ', $registry->faults($task)) . '.',
            ));
        }

        $settings = app(ResolvesAiTaskSettings::class)->resolve($task->key);
        $state = static::state($task);
        $log = app(AiTaskRunLog::class);
        $last = $log->lastRun($task->runKeys());
        $figures = $log->figures($task->runKeys());

        return [
            'key' => $task->key,
            'label' => $task->label,
            'fault' => $faults === [] ? null : static::faultText($faults),
            'state' => $state,
            'model' => static::modelInForce($task),
            'changed' => static::changedParts($task),
            'next_start' => static::nextStart($task, $settings->schedule, $state),
            'last_status' => $last === null ? null : AiRunResource::statusLabel($last->status),
            'last_color' => $last === null ? 'gray' : AiRunResource::statusColor($last->status),
            'last_at' => $last === null ? null : static::since($last),
            'runs' => $figures['runs'] ?? null,
            'failed_share' => static::share($figures),
            'cost' => $figures === null ? null : AiRunResource::usd($figures['cost'], 4),
            'cache_share' => static::cacheShare($figures),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected static function unreadableRow(AiTaskDefinition $task): array
    {
        return [
            'key' => $task->key,
            'label' => $task->label,
            'fault' => static::text('unreadable'),
            'state' => 'faulty',
            'model' => null,
            'changed' => [],
            'next_start' => null,
            'last_status' => null,
            'last_color' => 'gray',
            'last_at' => null,
            'runs' => null,
            'failed_share' => null,
            'cost' => null,
            'cache_share' => null,
        ];
    }

    /**
     * `on`, `off` by its remote switch, or `faulty`.
     */
    public static function state(AiTaskDefinition $task): string
    {
        $registry = app(AiTaskRegistry::class);

        if ($registry->faults($task) !== []) {
            return 'faulty';
        }

        return $task->switch === null || app(RemoteSwitches::class)->isOn($task->switch, null) ? 'on' : 'off';
    }

    public static function stateColor(string $state): string
    {
        return match ($state) {
            'on' => 'success',
            'off' => 'danger',
            default => 'warning',
        };
    }

    /**
     * One missing part in the panel's language.
     */
    public static function faultPart(string $part, string $key): string
    {
        return static::text("fault_parts.{$part}", ['key' => $key]);
    }

    /**
     * @param  list<string>  $faults
     */
    public static function faultText(array $faults): string
    {
        return static::text('fault', ['parts' => implode(', ', $faults)]);
    }

    /**
     * The model the task's next call uses, or null when it has none or ai-models is off.
     */
    public static function modelInForce(AiTaskDefinition $task): ?string
    {
        $key = app(AiTaskRegistry::class)->modelKey($task);

        if ($key === null || ! Features::hasAiModelFeatures() || app(ModelRegistry::class)->find($key) === null) {
            return null;
        }

        return app(ResolvesModelSettings::class)->resolve($key)->model;
    }

    /**
     * The parts staff have changed, by name.
     *
     * @return list<string>
     */
    public static function changedParts(AiTaskDefinition $task): array
    {
        $changed = [];

        if (static::promptOverride($task) !== null) {
            $changed[] = static::text('parts.prompt');
        }

        if (static::modelOverride($task)?->model !== null) {
            $changed[] = static::text('parts.model');
        }

        $stored = static::override($task->key)?->settings() ?? [];

        if (array_filter(AiTaskLimits::FIELDS, static fn (string $field): bool => ($stored[$field] ?? null) !== null)) {
            $changed[] = static::text('parts.limits');
        }

        if ($task->schedulable && ($stored['schedule'] ?? null) !== null) {
            $changed[] = static::text('parts.schedule');
        }

        return $changed;
    }

    /**
     * Whether limits and schedules can be stored: false for an application that has not migrated, whose pages
     * show the code defaults and offer no editor.
     */
    public static function canStore(): bool
    {
        return Schema::hasTable('ai_task_overrides');
    }

    /**
     * The task's row, or null when it has none or the table is missing.
     */
    public static function override(string $key): ?AiTaskOverride
    {
        return static::canStore() ? AiTaskOverride::query()->where('key', $key)->first() : null;
    }

    public static function promptOverride(AiTaskDefinition $task): ?AiPromptOverride
    {
        $key = app(AiTaskRegistry::class)->promptKey($task);

        if ($key === null || ! Features::hasAiPromptFeatures() || ! self::hasTableOf(new AiPromptOverride)) {
            return null;
        }

        return AiPromptOverride::query()->where('key', $key)->first();
    }

    public static function modelOverride(AiTaskDefinition $task): ?AiModelOverride
    {
        $key = app(AiTaskRegistry::class)->modelKey($task);

        if ($key === null || ! Features::hasAiModelFeatures() || ! self::hasTableOf(new AiModelOverride)) {
            return null;
        }

        return AiModelOverride::query()->where('key', $key)->first();
    }

    /**
     * Whether a part that is switched on has been migrated: until then it has no override.
     */
    private static function hasTableOf(Model $model): bool
    {
        return Schema::hasTable($model->getTable());
    }

    /**
     * When the schedule starts the task next: never while it is off, faulty, without a `run` or a schedule.
     */
    public static function nextStart(AiTaskDefinition $task, ?string $schedule, string $state): ?CarbonImmutable
    {
        return $state !== 'on' || $task->run === null || $schedule === null ? null : AiTaskSchedule::next($schedule);
    }

    /**
     * A schedule in words, or its cron expression when the form cannot express it.
     */
    public static function describeSchedule(?string $schedule): string
    {
        if ($schedule === null) {
            return static::text('schedule.none');
        }

        $choice = AiTaskSchedule::choice($schedule);

        return match ($choice['mode'] ?? null) {
            'daily' => static::text('schedule.daily_at', ['hour' => static::hourLabel($choice['hour'])]),
            'hours' => trans_choice('magic-starter::admin_ai.tasks.schedule.every_hours', $choice['every'], [
                'hours' => $choice['every'],
            ]),
            default => $schedule,
        };
    }

    public static function hourLabel(int $hour): string
    {
        return sprintf('%02d:00', $hour);
    }

    /**
     * The URL of another resource's page, or null while the plugin does not mount it.
     *
     * @param  array<string, mixed>  $parameters
     */
    public static function urlOf(string $resource, string $page, array $parameters = []): ?string
    {
        $class = MagicStarterPlugin::get()->resourceFor($resource);

        return $class === null ? null : $class::getUrl($page, $parameters);
    }

    /**
     * The workbench of a part: the row's page once it has one, else the create page with the key chosen.
     */
    public static function workbenchUrl(string $resource, string $model, string $key): ?string
    {
        /** @var class-string<AiPromptOverride|AiModelOverride|RemoteSwitch> $model */
        $row = rescue(static fn () => $model::query()->where('key', $key)->first(), null);

        return $row === null
            ? static::urlOf($resource, 'create', ['key' => $key])
            : static::urlOf($resource, 'edit', ['record' => $row]);
    }

    public static function promptKeyShown(AiTaskDefinition $task): ?string
    {
        $key = app(AiTaskRegistry::class)->promptKey($task);

        return Features::hasAiPromptFeatures() && $key !== null && app(PromptRegistry::class)->find($key) !== null
            ? $key
            : null;
    }

    public static function modelKeyShown(AiTaskDefinition $task): ?string
    {
        $key = app(AiTaskRegistry::class)->modelKey($task);

        return Features::hasAiModelFeatures() && $key !== null && app(ModelRegistry::class)->find($key) !== null
            ? $key
            : null;
    }

    public static function switchKeyShown(AiTaskDefinition $task): ?string
    {
        return Features::hasRemoteSwitchFeatures()
            && $task->switch !== null
            && app(RemoteSwitchRegistry::class)->find($task->switch) !== null
                ? $task->switch
                : null;
    }

    /**
     * A limit as staff read it; money keeps its digits and never goes through a float.
     */
    public static function limitText(string $field, int|string|null $value): string
    {
        if ($value === null) {
            return static::text('limits.none');
        }

        return AiTaskLimits::isCost($field) ? static::money((string) $value) : (string) $value;
    }

    /**
     * A decimal string as dollars with at least two places and no further trailing zeros.
     */
    public static function money(string $usd): string
    {
        [$dollars, $fraction] = explode('.', AiRun::usdFromUnits(AiRun::usdUnits($usd)));

        return '$' . $dollars . '.' . str_pad(rtrim($fraction, '0'), 2, '0');
    }

    /**
     * @param  array{runs: int, failed: int, cost: string}|null  $figures
     */
    protected static function share(?array $figures): ?string
    {
        return $figures === null ? null : self::percentage($figures['failed'], $figures['runs']);
    }

    /**
     * How much of the input the provider read from its cache, or null when no run reported both figures.
     *
     * @param  array{cache_input: int, cache_read: int}|null  $figures
     */
    public static function cacheShare(?array $figures): ?string
    {
        return $figures === null ? null : self::percentage($figures['cache_read'], $figures['cache_input']);
    }

    /**
     * A percentage such as `33.3%` or `50%`, or null when there is nothing to divide by.
     */
    private static function percentage(int $part, int $whole): ?string
    {
        return $whole === 0 ? null : rtrim(rtrim(number_format($part / $whole * 100, 1), '0'), '.') . '%';
    }

    protected static function since(AiRun $run): ?string
    {
        return $run->started_at?->diffForHumans();
    }

    /**
     * @param  array<string, string>  $replace
     */
    public static function text(string $key, array $replace = []): string
    {
        return (string) __("magic-starter::admin_ai.tasks.{$key}", $replace);
    }
}
