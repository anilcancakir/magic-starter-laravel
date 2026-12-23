<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\RemoteSwitches;

use AnilcanCakir\MagicStarter\Contracts\UpdatesRemoteSwitches;
use AnilcanCakir\MagicStarter\Enums\ClientPlatform;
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
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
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
            ->defaultSort('key');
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
