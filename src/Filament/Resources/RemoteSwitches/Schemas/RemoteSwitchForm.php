<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\RemoteSwitches\Schemas;

use AnilcanCakir\MagicStarter\Actions\UpdateRemoteSwitch;
use AnilcanCakir\MagicStarter\Enums\ClientPlatform;
use AnilcanCakir\MagicStarter\Enums\RemoteSwitchState;
use AnilcanCakir\MagicStarter\Filament\Resources\RemoteSwitches\RemoteSwitchResource;
use AnilcanCakir\MagicStarter\Models\RemoteSwitch;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\ClientContext;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\RemoteSwitchDefinition;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\RemoteSwitchRegistry;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\RemoteSwitchRule;
use Closure;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;

/**
 * The switch form: which switch, its state, and only the fields that state uses.
 *
 * A hidden field is not dehydrated, so moving a platform rule to every client sends no platforms
 * and no builds, which the contract would refuse. The form of an orphaned row is disabled.
 * `loaded_rule_hash` tells the contract which rule the editor opened on; a new form opens on the
 * rule of a switch that is on.
 */
class RemoteSwitchForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->disabled(static fn (?Model $record): bool => $record instanceof RemoteSwitch
                && RemoteSwitchResource::definition($record->key) === null)
            ->components([
                Select::make('key')
                    ->label(__('magic-starter::admin_switches.fields.key'))
                    ->options(static fn (): array => static::switchesThatAreOn())
                    // A link from a task's page names the switch in the query.
                    ->default(static function (): ?string {
                        $key = request()->query('key');

                        return is_string($key) && array_key_exists($key, static::switchesThatAreOn()) ? $key : null;
                    })
                    ->required()
                    ->visibleOn('create')
                    ->columnSpanFull(),
                Select::make('state')
                    ->label(__('magic-starter::admin_switches.fields.state'))
                    ->options(static fn (string $operation): array => static::states($operation))
                    ->default(RemoteSwitchState::OFF->value)
                    ->required()
                    ->selectablePlaceholder(false)
                    ->live()
                    ->columnSpanFull(),
                CheckboxList::make('platforms')
                    ->label(__('magic-starter::admin_switches.fields.platforms'))
                    ->options(collect(ClientPlatform::cases())
                        ->mapWithKeys(static fn (ClientPlatform $case): array => [$case->value => $case->label()])
                        ->all())
                    ->helperText(__('magic-starter::admin_switches.fields.platforms_help'))
                    ->required()
                    ->visible(static::stateIs(RemoteSwitchState::OFF_FOR_PLATFORMS))
                    ->columnSpanFull(),
                static::buildInput('min_build'),
                static::buildInput('max_build')
                    ->gte(static fn (Get $get): ?string => filled($get('min_build')) ? 'min_build' : null),
                ...static::reasonInputs(),
                Hidden::make('loaded_rule_hash')
                    ->default(static fn (): string => RemoteSwitchRule::fromArray([
                        'state' => RemoteSwitchState::ON->value,
                    ])->hash()),
            ]);
    }

    /**
     * The registered switches staff can turn off, labelled for the select. One that was turned back
     * on is offered again.
     *
     * @return array<string, string>
     */
    protected static function switchesThatAreOn(): array
    {
        $off = RemoteSwitch::query()->where('state', '!=', RemoteSwitchState::ON)->pluck('key')->all();

        return collect(app(RemoteSwitchRegistry::class)->all())
            ->reject(static fn (RemoteSwitchDefinition $definition): bool => in_array($definition->key, $off, true))
            ->map(static fn (RemoteSwitchDefinition $definition): string => $definition->label)
            ->all();
    }

    /**
     * @return array<string, string>
     */
    protected static function states(string $operation): array
    {
        return collect(RemoteSwitchState::cases())
            ->reject(static fn (RemoteSwitchState $state): bool => $operation === 'create'
                && $state === RemoteSwitchState::ON)
            ->mapWithKeys(static fn (RemoteSwitchState $state): array => [$state->value => $state->label()])
            ->all();
    }

    protected static function buildInput(string $name): TextInput
    {
        return TextInput::make($name)
            ->label(__('magic-starter::admin_switches.fields.' . $name))
            ->helperText(__('magic-starter::admin_switches.fields.builds_help'))
            ->integer()
            ->minValue(1)
            ->maxValue(ClientContext::MAX_BUILD)
            ->visible(static::stateIs(RemoteSwitchState::OFF_FOR_PLATFORMS));
    }

    /**
     * One optional text per supported locale, for a switch that is off.
     *
     * @return list<Textarea>
     */
    protected static function reasonInputs(): array
    {
        return collect((array) config('magic-starter.supported_locales'))
            ->map(static fn (string $locale): Textarea => Textarea::make('reason.' . $locale)
                ->label(__('magic-starter::admin_switches.fields.reason', [
                    'locale' => mb_strtoupper($locale),
                ]))
                ->maxLength(UpdateRemoteSwitch::MAX_REASON_LENGTH)
                ->rows(3)
                ->hidden(static::stateIs(RemoteSwitchState::ON)))
            ->values()
            ->all();
    }

    /**
     * Whether the chosen state is the given one. The select holds a string, or the enum the record was filled with.
     */
    protected static function stateIs(RemoteSwitchState $state): Closure
    {
        return static function (Get $get) use ($state): bool {
            $chosen = $get('state');

            return $chosen === $state || $chosen === $state->value;
        };
    }
}
