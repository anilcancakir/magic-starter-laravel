<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\AiModels\Schemas;

use AnilcanCakir\MagicStarter\Enums\AiModelOverrideStatus;
use AnilcanCakir\MagicStarter\Filament\Resources\AiModels\AiModelOverrideResource;
use AnilcanCakir\MagicStarter\Models\AiModelOverride;
use AnilcanCakir\MagicStarter\Models\AiModelSettingsVersion;
use AnilcanCakir\MagicStarter\Support\AiModels\ModelDefinition;
use AnilcanCakir\MagicStarter\Support\AiModels\ModelRegistry;
use AnilcanCakir\MagicStarter\Support\AiModels\ModelSettings;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Illuminate\Database\Eloquent\Model;

/**
 * The model settings form: pick a registered task, choose from the models it
 * allows, and read which settings the next call uses.
 *
 * The selects and the bounds show a mistake on its field; the contract refuses
 * the same values again as a backstop.
 */
class AiModelOverrideForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('notice')
                    ->label(AiModelOverrideResource::text('labels.notice'))
                    ->state(static fn (AiModelOverride $record): ?string => AiModelOverrideResource::notice($record))
                    ->color('warning')
                    ->visible(static fn (?Model $record): bool => $record instanceof AiModelOverride
                        && AiModelOverrideResource::notice($record) !== null)
                    ->columnSpanFull(),
                // The version the form shows, which the save compares so that it cannot undo a newer change.
                Hidden::make('loaded_version'),
                Select::make('key')
                    ->label(AiModelOverrideResource::text('labels.key'))
                    ->options(static fn (): array => static::unchangedTasks())
                    ->required()
                    ->live()
                    ->afterStateUpdated(static function (?string $state, Set $set): void {
                        foreach (static::stateFor($state) as $field => $value) {
                            $set($field, $value);
                        }
                    })
                    ->visible(static fn (string $operation): bool => $operation === 'create')
                    ->columnSpanFull(),
                Select::make('model')
                    ->label(AiModelOverrideResource::text('labels.model'))
                    ->options(static fn (Get $get, ?Model $record): array => static::allowedModels(
                        static::definitionFor($record, $get('key')),
                    ))
                    ->required()
                    ->live(),
                Select::make('fallback')
                    ->label(AiModelOverrideResource::text('labels.fallback'))
                    ->options(static fn (Get $get, ?Model $record): array => static::allowedModels(
                        static::definitionFor($record, $get('key')),
                        except: $get('model'),
                    ))
                    ->helperText(AiModelOverrideResource::text('hints.fallback')),
                TextInput::make('max_tokens')
                    ->label(AiModelOverrideResource::text('labels.max_tokens'))
                    ->integer()
                    ->required()
                    ->minValue(1)
                    ->maxValue(static fn (): int => ModelRegistry::maxTokensCap())
                    ->helperText(static fn (): string => AiModelOverrideResource::text('hints.max_tokens', [
                        'max' => (string) ModelRegistry::maxTokensCap(),
                    ])),
                TextInput::make('temperature')
                    ->label(AiModelOverrideResource::text('labels.temperature'))
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(static fn (Get $get, ?Model $record): ?float => static::maxTemperature(
                        $record,
                        $get('key'),
                    ))
                    ->step(0.01)
                    ->rule('decimal:0,2')
                    ->helperText(static fn (Get $get, ?Model $record): string => AiModelOverrideResource::text(
                        'hints.temperature',
                        ['max' => (string) static::maxTemperature($record, $get('key'))],
                    ))
                    // A hidden field is not part of the save, so a task without a temperature stores none.
                    ->visible(static fn (Get $get, ?Model $record): bool => static::maxTemperature(
                        $record,
                        $get('key'),
                    ) !== null),
                static::settingsEntry('in_force', static::inForce(...)),
                TextEntry::make('hash')
                    ->label(AiModelOverrideResource::text('labels.hash'))
                    ->state(static fn (?Model $record): ?string => static::inForce($record)?->hash())
                    ->visible(static fn (?Model $record): bool => static::inForce($record) !== null)
                    ->fontFamily(FontFamily::Mono)
                    ->copyable()
                    ->columnSpanFull(),
                static::settingsEntry('code_defaults', static fn (
                    ?Model $record,
                    mixed $chosenKey,
                ): ?ModelSettings => static::definitionFor($record, $chosenKey)?->defaults),
            ]);
    }

    /**
     * What the fields hold once a task is chosen: its code defaults, or nothing without one.
     *
     * @return array<string, mixed>
     */
    public static function stateFor(?string $key): array
    {
        $defaults = $key === null ? null : AiModelOverrideResource::definition($key)?->defaults->toColumns();

        return [
            'model' => $defaults['model'] ?? null,
            'fallback' => $defaults['fallback'] ?? null,
            'max_tokens' => $defaults['max_tokens'] ?? null,
            'temperature' => $defaults['temperature'] ?? null,
            'loaded_version' => $key === null ? null : AiModelSettingsVersion::latestNumber($key),
        ];
    }

    /**
     * Settings on one read-only line, shown once there are any.
     *
     * @param  callable(?Model, mixed): (ModelSettings|null)  $settings  Takes the record and the key chosen on create.
     */
    protected static function settingsEntry(string $name, callable $settings): TextEntry
    {
        return TextEntry::make($name)
            ->label(AiModelOverrideResource::text("labels.{$name}"))
            ->state(static function (Get $get, ?Model $record) use ($settings): ?string {
                $values = $settings($record, $get('key'));

                return $values === null ? null : AiModelOverrideResource::summary($values);
            })
            ->visible(static fn (Get $get, ?Model $record): bool => $settings($record, $get('key')) !== null)
            ->columnSpanFull();
    }

    /**
     * The settings the task's next call uses, or null on create and for a task nobody registers.
     */
    protected static function inForce(?Model $record): ?ModelSettings
    {
        if (! $record instanceof AiModelOverride) {
            return null;
        }

        return AiModelOverrideResource::status($record) === AiModelOverrideStatus::CURRENT
            ? $record->settings()
            : AiModelOverrideResource::definition($record->key)?->defaults;
    }

    /**
     * The registered tasks that have no row yet, by name. A task that was reset keeps its row and is edited there.
     *
     * @return array<string, string>
     */
    public static function unchangedTasks(): array
    {
        $changed = AiModelOverride::query()->pluck('key')->all();

        return collect(app(ModelRegistry::class)->all())
            ->reject(static fn (ModelDefinition $definition, string $key): bool => in_array($key, $changed, true))
            ->map(static fn (ModelDefinition $definition): string => $definition->label)
            ->all();
    }

    /**
     * @return array<string, string>
     */
    protected static function allowedModels(?ModelDefinition $definition, mixed $except = null): array
    {
        $models = array_values(array_filter(
            $definition->allowed ?? [],
            static fn (string $model): bool => $model !== $except,
        ));

        return array_combine($models, $models);
    }

    /**
     * The highest temperature the task takes, null when it takes none. A form without a registered task
     * shows the package's default.
     */
    protected static function maxTemperature(?Model $record, mixed $chosenKey): ?float
    {
        $definition = static::definitionFor($record, $chosenKey);

        return $definition === null ? ModelDefinition::DEFAULT_MAX_TEMPERATURE : $definition->maxTemperature;
    }

    /**
     * The task being edited: the record's own, or on create the one chosen in the select.
     */
    protected static function definitionFor(?Model $record, mixed $chosenKey): ?ModelDefinition
    {
        $key = $record instanceof AiModelOverride ? $record->key : $chosenKey;

        return is_string($key) ? AiModelOverrideResource::definition($key) : null;
    }
}
