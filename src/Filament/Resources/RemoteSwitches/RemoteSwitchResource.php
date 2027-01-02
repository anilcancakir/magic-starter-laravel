<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\RemoteSwitches;

use AnilcanCakir\MagicStarter\Contracts\UpdatesRemoteSwitches;
use AnilcanCakir\MagicStarter\Enums\ClientPlatform;
use AnilcanCakir\MagicStarter\Enums\RemoteSwitchState;
use AnilcanCakir\MagicStarter\Filament\AdminNavigationGroup;
use AnilcanCakir\MagicStarter\Filament\Resources\MagicStarterResource;
use AnilcanCakir\MagicStarter\Filament\Resources\RemoteSwitches\Pages\CreateRemoteSwitch;
use AnilcanCakir\MagicStarter\Filament\Resources\RemoteSwitches\Pages\EditRemoteSwitch;
use AnilcanCakir\MagicStarter\Filament\Resources\RemoteSwitches\Pages\ListRemoteSwitches;
use AnilcanCakir\MagicStarter\Filament\Resources\RemoteSwitches\RelationManagers\ChangesRelationManager;
use AnilcanCakir\MagicStarter\Filament\Resources\RemoteSwitches\Schemas\RemoteSwitchForm;
use AnilcanCakir\MagicStarter\Filament\Support\ContractAction;
use AnilcanCakir\MagicStarter\Models\RemoteSwitch;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\RemoteSwitchDefinition;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\RemoteSwitchRegistry;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\RemoteSwitchRule;
use BackedEnum;
use Closure;
use Filament\Actions\BulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * The remote switches: staff turn off a capability the host registered in code, and back on.
 *
 * Both pages write through {@see UpdatesRemoteSwitches}, which replaces the whole state of one
 * key; the create page is the way to a switch nobody has turned off yet, which has no row. There
 * is no delete, because turning a switch on is what a delete would mean. A row whose key the host
 * no longer registers is listed as orphaned and never applied.
 */
class RemoteSwitchResource extends MagicStarterResource
{
    /**
     * Shown for a column a row cannot answer.
     */
    public const ABSENT = '-';

    /**
     * The status filter's value for a key the host no longer registers.
     */
    public const ORPHANED = 'orphaned';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPower;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::Operations;

    protected static ?int $navigationSort = 20;

    protected static ?string $slug = 'remote-switches';

    protected static ?string $recordTitleAttribute = 'key';

    protected static function resolveModel(): string
    {
        return RemoteSwitch::class;
    }

    public static function getNavigationLabel(): string
    {
        return (string) __('magic-starter::admin_switches.navigation_label');
    }

    public static function getModelLabel(): string
    {
        return (string) __('magic-starter::admin_switches.model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return (string) __('magic-starter::admin_switches.plural_model_label');
    }

    public static function form(Schema $schema): Schema
    {
        return RemoteSwitchForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('label')
                    ->label(__('magic-starter::admin_switches.columns.label'))
                    ->state(static fn (RemoteSwitch $record): ?string => static::definition($record->key)?->label)
                    ->placeholder(static::ABSENT),
                TextColumn::make('key')
                    ->label(__('magic-starter::admin_switches.columns.key'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('status')
                    ->label(__('magic-starter::admin_switches.columns.status'))
                    ->state(static fn (RemoteSwitch $record): string => static::definition($record->key) === null
                        ? (string) __('magic-starter::admin_switches.states.orphaned')
                        : $record->state->label())
                    ->badge()
                    ->color(static fn (RemoteSwitch $record): string => static::definition($record->key) === null
                        ? 'gray'
                        : $record->state->color()),
                TextColumn::make('platforms')
                    ->label(__('magic-starter::admin_switches.columns.platforms'))
                    ->state(static fn (RemoteSwitch $record): string => static::platforms($record->rule()))
                    ->placeholder(static::ABSENT),
                TextColumn::make('builds')
                    ->label(__('magic-starter::admin_switches.columns.builds'))
                    ->state(static fn (RemoteSwitch $record): ?string => static::builds($record->rule()))
                    ->placeholder(static::ABSENT),
                TextColumn::make('updated_at')
                    ->label(__('magic-starter::admin_switches.columns.updated_at'))
                    ->dateTime()
                    ->sinceTooltip()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('magic-starter::admin_switches.columns.status'))
                    ->options(static fn (): array => [
                        ...collect(RemoteSwitchState::cases())->mapWithKeys(
                            static fn (RemoteSwitchState $state): array => [$state->value => $state->label()],
                        )->all(),
                        static::ORPHANED => (string) __('magic-starter::admin_switches.states.orphaned'),
                    ])
                    ->query(static fn (Builder $query, array $data): Builder => static::whereStatus(
                        $query,
                        $data['value'] ?? null,
                    )),
            ])
            ->toolbarActions([
                static::bulkAction('turnOn', RemoteSwitchState::ON, 'turn_on'),
                static::bulkAction('turnOff', RemoteSwitchState::OFF, 'turn_off'),
            ])
            ->checkIfRecordIsSelectableUsing(
                static fn (RemoteSwitch $record): bool => static::definition($record->key) !== null,
            )
            ->defaultSort('key');
    }

    /**
     * Narrow the list to one status, as the status column shows it: a row whose key the host no
     * longer registers is orphaned only, whatever state it stored.
     *
     * @param  Builder<RemoteSwitch>  $query
     * @return Builder<RemoteSwitch>
     */
    protected static function whereStatus(Builder $query, mixed $status): Builder
    {
        $registered = array_map(strval(...), array_keys(app(RemoteSwitchRegistry::class)->all()));

        if ($status === static::ORPHANED) {
            return $query->whereNotIn('key', $registered);
        }

        $state = is_string($status) ? RemoteSwitchState::tryFrom($status) : null;

        return $state === null ? $query : $query->where('state', $state)->whereIn('key', $registered);
    }

    /**
     * A toolbar action that sets every selected, registered switch to one state through the contract.
     *
     * All of them change or none does: one the contract refuses, such as a switch somebody changed
     * while the confirmation was open, rolls back the others and is named to the operator.
     *
     * @param  string  $lang  The key under `admin_switches.bulk` that holds its texts.
     */
    protected static function bulkAction(string $name, RemoteSwitchState $target, string $lang): BulkAction
    {
        $text = static fn (string $key, array $replace = []): string => (string) __(
            "magic-starter::admin_switches.bulk.{$lang}.{$key}",
            $replace,
        );

        return BulkAction::make($name)
            ->label($text('label'))
            ->icon($target === RemoteSwitchState::ON ? Heroicon::OutlinedPlay : Heroicon::OutlinedPower)
            ->color($target->color())
            ->requiresConfirmation()
            ->modalHeading($text('heading'))
            ->modalDescription(static function (Collection $records) use ($target, $text): string {
                $changing = static::changing($records, $target);

                return $changing->isEmpty() ? $text('unchanged_body') : $text('description', [
                    'switches' => $changing
                        ->map(static fn (RemoteSwitch $record): ?string => static::definition($record->key)?->label)
                        ->implode(', '),
                ]);
            })
            ->modalSubmitActionLabel($text('submit'))
            ->schema([
                Hidden::make('loaded_rule_hashes'),
            ])
            ->fillForm(static fn (Collection $records): array => [
                'loaded_rule_hashes' => static::changing($records, $target)->mapWithKeys(
                    static fn (RemoteSwitch $record): array => [$record->key => $record->rule()->hash()],
                )->all(),
            ])
            ->databaseTransaction()
            ->action(static function (array $data) use ($target, $text, $lang): void {
                $actor = Filament::auth()->user() ?? throw new AuthenticationException;

                // 1. The switches the confirmation named. The selection is filtered again on submit, so
                //    one that left the filtered status meanwhile would be missing from it without a word.
                $hashes = $data['loaded_rule_hashes'] ?? [];
                $changing = static::changing(
                    RemoteSwitch::query()->whereIn('key', array_map(strval(...), array_keys($hashes)))
                        ->orderBy('key')
                        ->get(),
                    $target,
                );

                // 2. Every change goes through the contract, so each writes its own history row and is
                //    refused when the rule is no longer the one the confirmation opened on.
                $changing->each(static fn (RemoteSwitch $record): Model => static::saveThroughContract(
                    [
                        'key' => $record->key,
                        'state' => $target,
                        'loaded_rule_hash' => $hashes[$record->key],
                    ],
                    $actor,
                    $record,
                    static fn (string $reason): string => (string) __('magic-starter::admin_switches.bulk.refused', [
                        'switch' => static::definition($record->key)?->label,
                        'reason' => $reason,
                    ]),
                ));

                // 3. Say how many changed, or that nothing had to.
                $notification = $changing->isEmpty()
                    ? Notification::make()->warning()->title($text('unchanged'))->body($text('unchanged_body'))
                    : Notification::make()->success()->title(
                        trans_choice(
                            "magic-starter::admin_switches.bulk.{$lang}.done",
                            $changing->count(),
                            ['count' => $changing->count()],
                        ),
                    );

                $notification->send();
            })
            ->deselectRecordsAfterCompletion();
    }

    /**
     * The selected switches a bulk action changes: an orphaned row is never applied, and one already
     * in the target state would only lose its reason to the contract's replace-everything save.
     *
     * @param  Collection<int, RemoteSwitch>  $records
     * @return Collection<int, RemoteSwitch>
     */
    protected static function changing(Collection $records, RemoteSwitchState $target): Collection
    {
        return $records->filter(
            static fn (RemoteSwitch $record): bool => static::definition($record->key) !== null
                && $record->state !== $target,
        );
    }

    public static function getRelations(): array
    {
        return [
            ChangesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRemoteSwitches::route('/'),
            'create' => CreateRemoteSwitch::route('/create'),
            'edit' => EditRemoteSwitch::route('/{record}/edit'),
        ];
    }

    /**
     * The registered switch under a key, or null once the host stopped registering it.
     */
    public static function definition(string $key): ?RemoteSwitchDefinition
    {
        return app(RemoteSwitchRegistry::class)->find($key);
    }

    /**
     * A rule on one line: its state, then the platforms and builds it is limited to.
     */
    public static function describe(RemoteSwitchRule $rule): string
    {
        $limits = implode(', ', array_filter([
            static::platforms($rule),
            static::builds($rule),
        ]));

        return $rule->state->label() . ($limits === '' ? '' : ': ' . $limits);
    }

    protected static function platforms(RemoteSwitchRule $rule): string
    {
        return implode(', ', array_map(
            static fn (ClientPlatform $platform): string => $platform->label(),
            $rule->platforms,
        ));
    }

    protected static function builds(RemoteSwitchRule $rule): ?string
    {
        $range = match (true) {
            $rule->minBuild !== null && $rule->maxBuild !== null => 'between',
            $rule->minBuild !== null => 'from',
            $rule->maxBuild !== null => 'until',
            default => null,
        };

        return $range === null ? null : (string) __('magic-starter::admin_switches.builds.' . $range, [
            'min' => $rule->minBuild,
            'max' => $rule->maxBuild,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function createRecordUsing(array $data, Authenticatable $actor): Model
    {
        return static::saveThroughContract($data, $actor, null);
    }

    /**
     * The edit form has no key field, so the key is the record's own and never form state.
     *
     * @param  array<string, mixed>  $data
     */
    public static function updateRecordUsing(Model $record, array $data, Authenticatable $actor): Model
    {
        /** @var RemoteSwitch $record */
        return static::saveThroughContract([...$data, 'key' => $record->key], $actor, $record);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  (Closure(string): string)|null  $refusal  Words a refusal for the operator; null shows the contract's own.
     */
    protected static function saveThroughContract(
        array $input,
        Authenticatable $actor,
        ?Model $subject,
        ?Closure $refusal = null,
    ): Model {
        /** @var RemoteSwitch $switch */
        $switch = ContractAction::run(
            null,
            static function () use ($actor, $input, $refusal): RemoteSwitch {
                try {
                    return app(UpdatesRemoteSwitches::class)->update($actor, $input);
                } catch (ValidationException $exception) {
                    throw $refusal === null ? $exception : ValidationException::withMessages([
                        'state' => $refusal($exception->validator->errors()->first()),
                    ]);
                }
            },
            'remote_switch.updated',
            $subject,
        );

        return $switch;
    }
}
