<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\AiTasks\Actions;

use AnilcanCakir\MagicStarter\Contracts\ResetsAiTaskSettings;
use AnilcanCakir\MagicStarter\Contracts\ResolvesAiTaskSettings;
use AnilcanCakir\MagicStarter\Contracts\SavesAiTaskSettings;
use AnilcanCakir\MagicStarter\Contracts\StartsAiTasks;
use AnilcanCakir\MagicStarter\Filament\Resources\AiTasks\AiTaskResource;
use AnilcanCakir\MagicStarter\Filament\Resources\AiTasks\Pages\ViewAiTask;
use AnilcanCakir\MagicStarter\Filament\Support\ContractAction;
use AnilcanCakir\MagicStarter\Models\AiRun;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskLimits;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskRunLog;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskSchedule;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskSettingsChange;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskStarter;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * The actions of a task's page: run it now, edit its limits, edit its schedule and reset both.
 */
final class AiTaskActions
{
    /**
     * @return list<Action>
     */
    public static function all(ViewAiTask $page): array
    {
        return [
            self::runNow($page),
            self::editLimits($page),
            self::editSchedule($page),
            self::reset($page),
        ];
    }

    private static function runNow(ViewAiTask $page): Action
    {
        return Action::make('runNow')
            ->label(AiTaskResource::text('actions.run.label'))
            ->icon(Heroicon::OutlinedPlay)
            ->requiresConfirmation()
            ->modalHeading(AiTaskResource::text('actions.run.heading'))
            ->modalDescription(static fn (): string => self::spendingNote($page))
            ->modalSubmitActionLabel(AiTaskResource::text('actions.run.submit'))
            ->disabled(static fn (): bool => app(AiTaskStarter::class)->refusal($page->task()) !== null)
            ->tooltip(static fn (): ?string => app(AiTaskStarter::class)->refusal($page->task())?->message())
            // The task's `run` dispatches work, which must not wait for a transaction of the panel.
            ->databaseTransaction(false)
            ->action(static function (Action $action) use ($page): void {
                $key = $page->key;

                ContractAction::run(
                    $action,
                    static fn () => app(StartsAiTasks::class)->start(self::actor(), $key),
                    'ai_task.started',
                    null,
                    ['key' => $key],
                );

                $page->refreshContent();

                Notification::make()->success()->title(AiTaskResource::text('actions.run.success'))->send();
            });
    }

    /**
     * What the run may still cost today, and whether one is open already.
     */
    private static function spendingNote(ViewAiTask $page): string
    {
        $settings = app(ResolvesAiTaskSettings::class);
        $limit = $settings->resolve($page->key)->limits->maxDayCostUsd;
        $spent = $settings->spentToday($page->key);

        $note = match (true) {
            $limit === null => AiTaskResource::text('actions.run.no_limit'),
            $spent === null => AiTaskResource::text('actions.run.spent_unknown', [
                'limit' => AiTaskResource::money($limit),
            ]),
            default => AiTaskResource::text('actions.run.left', [
                'limit' => AiTaskResource::money($limit),
                'spent' => AiTaskResource::money($spent),
                'left' => AiTaskResource::money(
                    AiRun::usdFromUnits(max(0, AiRun::usdUnits($limit) - AiRun::usdUnits($spent))),
                ),
            ]),
        };

        return app(AiTaskRunLog::class)->openRuns($page->task()->runKeys()) > 0
            ? $note . ' ' . AiTaskResource::text('actions.run.open')
            : $note;
    }

    private static function editLimits(ViewAiTask $page): Action
    {
        $task = $page->task();
        $fields = [Hidden::make('loaded_version')];

        foreach (AiTaskLimits::FIELDS as $field) {
            $cap = $task->caps->get($field);

            if ($cap === null) {
                continue;
            }

            $input = TextInput::make($field)
                ->label(AiTaskResource::text("limits.{$field}"))
                ->placeholder(AiTaskResource::limitText($field, $task->limits->get($field)))
                ->helperText(AiTaskResource::text('limits.hint', [
                    'cap' => AiTaskResource::limitText($field, $cap),
                ]));

            // A cost is typed and kept as text: a number input would hand it over as a float.
            $fields[] = AiTaskLimits::isCost($field)
                ? $input->prefix('$')->inputMode('decimal')
                : $input->integer()->minValue(1)->maxValue((int) $cap);
        }

        return Action::make('editLimits')
            ->label(AiTaskResource::text('actions.limits.label'))
            ->icon(Heroicon::OutlinedScale)
            ->color('gray')
            ->visible(static fn (): bool => count($fields) > 1 && AiTaskResource::canStore())
            ->modalHeading(AiTaskResource::text('actions.limits.label'))
            ->modalDescription(AiTaskResource::text('actions.limits.description'))
            ->modalSubmitActionLabel(AiTaskResource::text('actions.save'))
            ->fillForm(static function () use ($page): array {
                $row = AiTaskResource::override($page->key);
                $data = ['loaded_version' => (int) ($row->version ?? 0)];

                foreach (AiTaskLimits::FIELDS as $field) {
                    $value = $row?->getAttribute($field);
                    // The column's eight places would read as noise in the field.
                    $data[$field] = $value !== null && AiTaskLimits::isCost($field)
                        ? ltrim(AiTaskResource::money((string) $value), '$')
                        : $value;
                }

                return $data;
            })
            ->schema($fields)
            ->action(static fn (Action $action, array $data) => self::save($action, $page, $data));
    }

    private static function editSchedule(ViewAiTask $page): Action
    {
        return Action::make('editSchedule')
            ->label(AiTaskResource::text('actions.schedule.label'))
            ->icon(Heroicon::OutlinedClock)
            ->color('gray')
            ->visible(static fn (): bool => $page->task()->run !== null
                && $page->task()->schedulable
                && AiTaskResource::canStore())
            ->modalHeading(AiTaskResource::text('actions.schedule.label'))
            ->modalDescription(static fn (): string => AiTaskResource::text('actions.schedule.description', [
                'timezone' => AiTaskSchedule::timezone(),
            ]))
            ->modalSubmitActionLabel(AiTaskResource::text('actions.save'))
            ->fillForm(static function () use ($page): array {
                $row = AiTaskResource::override($page->key);
                $stored = $row?->schedule;
                $choice = $stored === null ? null : AiTaskSchedule::choice($stored);

                return [
                    'loaded_version' => (int) ($row->version ?? 0),
                    'mode' => $stored === AiTaskSchedule::OFF ? 'off' : ($choice['mode'] ?? 'default'),
                    'hour' => $choice['hour'] ?? 0,
                    'every' => $choice['every'] ?? 12,
                ];
            })
            ->schema(static fn (): array => [
                Hidden::make('loaded_version'),
                Select::make('mode')
                    ->label(AiTaskResource::text('schedule.mode'))
                    ->options([
                        'default' => AiTaskResource::text('schedule.default', [
                            'schedule' => AiTaskResource::describeSchedule($page->task()->schedule),
                        ]),
                        'off' => AiTaskResource::text('schedule.off'),
                        'daily' => AiTaskResource::text('schedule.daily'),
                        'hours' => AiTaskResource::text('schedule.hours'),
                    ])
                    ->required()
                    ->selectablePlaceholder(false)
                    ->live(),
                Select::make('hour')
                    ->label(AiTaskResource::text('schedule.hour'))
                    ->options(array_combine(range(0, 23), array_map(AiTaskResource::hourLabel(...), range(0, 23))))
                    ->required()
                    ->selectablePlaceholder(false)
                    ->visible(static fn ($get): bool => $get('mode') === 'daily'),
                Select::make('every')
                    ->label(AiTaskResource::text('schedule.every'))
                    ->options(array_combine(AiTaskSchedule::HOURS, array_map(strval(...), AiTaskSchedule::HOURS)))
                    ->required()
                    ->selectablePlaceholder(false)
                    ->visible(static fn ($get): bool => $get('mode') === 'hours'),
            ])
            ->action(static fn (Action $action, array $data) => self::save($action, $page, [
                'loaded_version' => $data['loaded_version'],
                'schedule' => match ($data['mode']) {
                    'off' => AiTaskSchedule::OFF,
                    'daily' => AiTaskSchedule::daily((int) $data['hour']),
                    'hours' => AiTaskSchedule::everyHours((int) $data['every']),
                    default => null,
                },
            ]));
    }

    private static function reset(ViewAiTask $page): Action
    {
        return Action::make('reset')
            ->label(AiTaskResource::text('actions.reset.label'))
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('gray')
            ->visible(static fn (): bool => array_filter(
                AiTaskResource::override($page->key)?->settings() ?? [],
                static fn (mixed $value): bool => $value !== null,
            ) !== [])
            ->requiresConfirmation()
            ->modalHeading(AiTaskResource::text('actions.reset.heading'))
            ->modalDescription(AiTaskResource::text('actions.reset.description'))
            ->fillForm(static fn (): array => [
                'loaded_version' => (int) (AiTaskResource::override($page->key)->version ?? 0),
            ])
            ->schema([Hidden::make('loaded_version')])
            ->action(static function (Action $action, array $data) use ($page): void {
                $key = $page->key;

                ContractAction::run(
                    $action,
                    static fn (): AiTaskSettingsChange => app(ResetsAiTaskSettings::class)
                        ->reset(self::actor(), $key, (int) $data['loaded_version']),
                    'ai_task.reset',
                    null,
                    static fn (AiTaskSettingsChange $change): array => self::auditContext($key, $change),
                );

                $page->refreshContent();

                Notification::make()->success()->title(AiTaskResource::text('actions.reset.success'))->send();
            });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function save(Action $action, ViewAiTask $page, array $data): void
    {
        $key = $page->key;

        ContractAction::run(
            $action,
            static fn (): AiTaskSettingsChange => app(SavesAiTaskSettings::class)
                ->save(self::actor(), ['key' => $key, ...$data]),
            'ai_task.saved',
            null,
            static fn (AiTaskSettingsChange $change): array => self::auditContext($key, $change),
        );

        $page->refreshContent();

        Notification::make()->success()->title(AiTaskResource::text('actions.saved'))->send();
    }

    /**
     * @return array<string, mixed>
     */
    private static function auditContext(string $key, AiTaskSettingsChange $change): array
    {
        return [
            'key' => $key,
            'old' => $change->old,
            'new' => $change->new,
        ];
    }

    private static function actor(): Authenticatable
    {
        return Filament::auth()->user() ?? throw new AuthenticationException;
    }
}
