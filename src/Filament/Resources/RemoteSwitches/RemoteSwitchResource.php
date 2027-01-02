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
use Filament\Actions\BulkAction;
use Filament\Facades\Filament;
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
        $registered = array_keys(app(RemoteSwitchRegistry::class)->all());

        if ($status === static::ORPHANED) {
            return $query->whereNotIn('key', $registered);
        }

        $state = RemoteSwitchState::tryFrom((string) $status);

        return $state === null ? $query : $query->where('state', $state)->whereIn('key', $registered);
    }

    /**
     * A toolbar action that sets every selected, registered switch to one state through the contract.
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
            ->modalDescription(static fn (Collection $records): string => $text('description', [
                'switches' => $records
                    ->map(static fn (RemoteSwitch $record): string => static::definition($record->key) === null
                        ? $record->key
                        : static::definition($record->key)->label)
                    ->implode(', '),
            ]))
            ->modalSubmitActionLabel($text('submit'))
            ->action(static function (Collection $records) use ($target, $text, $lang): void {
                $actor = Filament::auth()->user() ?? throw new AuthenticationException;

                // 1. An orphaned row is never applied, and one already in the target state would only
                //    lose its reason to the contract's replace-everything save.
                $changing = $records->filter(
                    static fn (RemoteSwitch $record): bool => static::definition($record->key) !== null
                        && $record->state !== $target,
                );

                // 2. Every change goes through the contract, so each writes its own history row.
                $changing->each(static fn (RemoteSwitch $record): Model => static::updateRecordUsing(
                    $record,
                    ['state' => $target],
                    $actor,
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
     */
    protected static function saveThroughContract(array $input, Authenticatable $actor, ?Model $subject): Model
    {
        /** @var RemoteSwitch $switch */
        $switch = ContractAction::run(
            null,
            static fn (): RemoteSwitch => app(UpdatesRemoteSwitches::class)->update($actor, $input),
            'remote_switch.updated',
            $subject,
        );

        return $switch;
    }
}
