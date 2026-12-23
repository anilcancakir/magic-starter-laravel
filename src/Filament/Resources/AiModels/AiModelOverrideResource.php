<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\AiModels;

use AnilcanCakir\MagicStarter\Contracts\SavesAiModelSettings;
use AnilcanCakir\MagicStarter\Enums\AiModelOverrideStatus;
use AnilcanCakir\MagicStarter\Enums\AiModelSettingsRefusal;
use AnilcanCakir\MagicStarter\Filament\AdminNavigationGroup;
use AnilcanCakir\MagicStarter\Filament\Resources\AiModels\Pages\CreateAiModelOverride;
use AnilcanCakir\MagicStarter\Filament\Resources\AiModels\Pages\EditAiModelOverride;
use AnilcanCakir\MagicStarter\Filament\Resources\AiModels\Pages\ListAiModelOverrides;
use AnilcanCakir\MagicStarter\Filament\Resources\AiModels\RelationManagers\VersionsRelationManager;
use AnilcanCakir\MagicStarter\Filament\Resources\AiModels\Schemas\AiModelOverrideForm;
use AnilcanCakir\MagicStarter\Filament\Resources\MagicStarterResource;
use AnilcanCakir\MagicStarter\Filament\Support\ContractAction;
use AnilcanCakir\MagicStarter\Models\AiModelOverride;
use AnilcanCakir\MagicStarter\Support\AiModels\ModelDefinition;
use AnilcanCakir\MagicStarter\Support\AiModels\ModelRegistry;
use AnilcanCakir\MagicStarter\Support\AiModels\ModelSettings;
use BackedEnum;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * The model settings workbench: staff choose the model, the fallback and the
 * limits of an AI task the host registered in code.
 *
 * Writes leave through {@see SavesAiModelSettings}, the edit page's reset and
 * the history's restore through contracts of their own. A row is judged against
 * the registration as the registry answers it right now, with the check the
 * resolver applies, so the badge says what the next call does.
 */
class AiModelOverrideResource extends MagicStarterResource
{
    /**
     * Shown for a column a row cannot answer (the name of a task nobody registers any more).
     */
    public const ABSENT = '-';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::Ai;

    protected static ?int $navigationSort = 30;

    protected static ?string $slug = 'ai-models';

    protected static ?string $recordTitleAttribute = 'key';

    protected static function resolveModel(): string
    {
        return AiModelOverride::class;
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

    public static function form(Schema $schema): Schema
    {
        return AiModelOverrideForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('key')
                    ->label(static::text('labels.key'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('label')
                    ->label(static::text('labels.label'))
                    ->state(static fn (AiModelOverride $record): ?string => static::definition($record->key)?->label)
                    ->placeholder(static::ABSENT),
                TextColumn::make('status')
                    ->label(static::text('labels.status'))
                    ->state(static fn (AiModelOverride $record): AiModelOverrideStatus => static::status($record))
                    ->badge()
                    ->formatStateUsing(static fn (AiModelOverrideStatus $state): string => $state->label())
                    ->color(static fn (AiModelOverrideStatus $state): string => $state->color()),
                TextColumn::make('model')
                    ->label(static::text('labels.model'))
                    ->placeholder(static::ABSENT),
                TextColumn::make('fallback')
                    ->label(static::text('labels.fallback'))
                    ->placeholder(static::ABSENT),
                TextColumn::make('updated_at')
                    ->label(static::text('labels.updated_at'))
                    ->dateTime()
                    ->sinceTooltip()
                    ->sortable(),
            ])
            ->defaultSort('key');
    }

    public static function getRelations(): array
    {
        return [
            VersionsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAiModelOverrides::route('/'),
            'create' => CreateAiModelOverride::route('/create'),
            'edit' => EditAiModelOverride::route('/{record}/edit'),
        ];
    }

    /**
     * The registered task under a key, or null once the host stopped registering it.
     */
    public static function definition(string $key): ?ModelDefinition
    {
        return app(ModelRegistry::class)->find($key);
    }

    public static function status(AiModelOverride $override): AiModelOverrideStatus
    {
        $definition = static::definition($override->key);
        $settings = $override->settings();

        return match (true) {
            $definition === null => AiModelOverrideStatus::ORPHANED,
            $settings === null => AiModelOverrideStatus::DEFAULTS,
            $definition->refusals($settings) === [] => AiModelOverrideStatus::CURRENT,
            default => AiModelOverrideStatus::NOT_APPLIED,
        };
    }

    /**
     * What staff have to know before they read the stored values, or null when those are the ones in force.
     */
    public static function notice(AiModelOverride $override): ?string
    {
        $status = static::status($override);

        if ($status === AiModelOverrideStatus::CURRENT) {
            return null;
        }

        return static::text("notices.{$status->value}", [
            'reasons' => static::reasons($override),
        ]);
    }

    /**
     * The four values on one line.
     */
    public static function summary(ModelSettings $settings): string
    {
        return static::text('summary', [
            'model' => $settings->model,
            'fallback' => $settings->fallback ?? static::text('none'),
            'max_tokens' => (string) $settings->maxTokens,
            'temperature' => (string) ($settings->temperature ?? static::text('none')),
        ]);
    }

    /**
     * @param  array<string, string>  $replace
     */
    public static function text(string $key, array $replace = []): string
    {
        return (string) __("magic-starter::admin_ai.models.{$key}", $replace);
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
        /** @var AiModelOverride $record */
        return static::saveThroughContract([...$data, 'key' => $record->key], $actor, $record);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    protected static function saveThroughContract(array $input, Authenticatable $actor, ?Model $subject): Model
    {
        return ContractAction::run(
            null,
            static fn (): AiModelOverride => app(SavesAiModelSettings::class)->save($actor, $input),
            'ai_model.saved',
            $subject,
        );
    }

    /**
     * Why the registration does not accept the stored values, empty for a row that is reset or orphaned.
     */
    protected static function reasons(AiModelOverride $override): string
    {
        $definition = static::definition($override->key);
        $settings = $override->settings();

        if ($definition === null || $settings === null) {
            return '';
        }

        return implode(' ', array_map(
            static fn (AiModelSettingsRefusal $refusal): string => $refusal->message($definition),
            $definition->refusals($settings),
        ));
    }
}
