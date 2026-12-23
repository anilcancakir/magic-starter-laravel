<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\AiModels\RelationManagers;

use AnilcanCakir\MagicStarter\Contracts\RestoresAiModelSettings;
use AnilcanCakir\MagicStarter\Filament\Resources\AiModels\AiModelOverrideResource;
use AnilcanCakir\MagicStarter\Filament\Support\ContractAction;
use AnilcanCakir\MagicStarter\Models\AiModelOverride;
use AnilcanCakir\MagicStarter\Models\AiModelSettingsVersion;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The history of one task's model settings, newest first, and the way back to
 * any earlier version through {@see RestoresAiModelSettings}.
 */
class VersionsRelationManager extends RelationManager
{
    protected static string $relationship = 'versions';

    protected static bool $shouldSkipAuthorization = true;

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return AiModelOverrideResource::text('history');
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with('changedBy'))
            ->columns([
                TextColumn::make('version')
                    ->label(AiModelOverrideResource::text('labels.version')),
                TextColumn::make('change')
                    ->label(AiModelOverrideResource::text('labels.change'))
                    ->state(static fn (AiModelSettingsVersion $record): string => AiModelOverrideResource::text(
                        "changes.{$record->change->value}",
                        ['version' => (string) $record->restored_version],
                    )),
                TextColumn::make('model')
                    ->label(AiModelOverrideResource::text('labels.model'))
                    ->placeholder(AiModelOverrideResource::ABSENT),
                TextColumn::make('fallback')
                    ->label(AiModelOverrideResource::text('labels.fallback'))
                    ->placeholder(AiModelOverrideResource::ABSENT),
                TextColumn::make('max_tokens')
                    ->label(AiModelOverrideResource::text('labels.max_tokens'))
                    ->placeholder(AiModelOverrideResource::ABSENT),
                TextColumn::make('temperature')
                    ->label(AiModelOverrideResource::text('labels.temperature'))
                    ->placeholder(AiModelOverrideResource::ABSENT),
                TextColumn::make('settings_hash')
                    ->label(AiModelOverrideResource::text('labels.hash'))
                    ->fontFamily(FontFamily::Mono)
                    ->limit(12)
                    ->copyable()
                    ->searchable()
                    ->placeholder(AiModelOverrideResource::ABSENT),
                TextColumn::make('changedBy.email')
                    ->label(AiModelOverrideResource::text('labels.changed_by'))
                    ->placeholder(AiModelOverrideResource::ABSENT),
                TextColumn::make('created_at')
                    ->label(AiModelOverrideResource::text('labels.changed_at'))
                    ->dateTime()
                    ->sinceTooltip(),
            ])
            ->defaultSort('version', 'desc')
            ->recordActions([
                $this->restoreAction(),
            ]);
    }

    /**
     * Hidden on the newest version, which is the task's present state.
     */
    protected function restoreAction(): Action
    {
        return Action::make('restore')
            ->label(AiModelOverrideResource::text('actions.restore.label'))
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->visible(fn (AiModelSettingsVersion $record): bool => $record->version < $this->latestVersion())
            ->requiresConfirmation()
            ->modalHeading(static fn (AiModelSettingsVersion $record): string => AiModelOverrideResource::text(
                'actions.restore.heading',
                ['version' => (string) $record->version],
            ))
            ->modalDescription(static function (AiModelSettingsVersion $record): string {
                $settings = $record->settings();

                return $settings === null
                    ? AiModelOverrideResource::text('actions.reset.description')
                    : AiModelOverrideResource::summary($settings);
            })
            ->successNotificationTitle(AiModelOverrideResource::text('actions.restore.success'))
            ->successRedirectUrl(fn (): string => AiModelOverrideResource::getUrl('edit', [
                'record' => $this->getOwnerRecord(),
            ]))
            ->action(function (Action $action, AiModelSettingsVersion $record): void {
                $actor = Filament::auth()->user() ?? throw new AuthenticationException;

                ContractAction::run(
                    $action,
                    static fn (): AiModelOverride => app(RestoresAiModelSettings::class)->restore($actor, $record),
                    'ai_model.restored',
                    $this->getOwnerRecord(),
                    ['version' => $record->version],
                );
            });
    }

    /**
     * Read once per table render: the owner record keeps the aggregate it loaded.
     */
    private function latestVersion(): int
    {
        $owner = $this->getOwnerRecord();

        if (! array_key_exists('versions_max_version', $owner->getAttributes())) {
            $owner->loadMax('versions', 'version');
        }

        return (int) $owner->getAttribute('versions_max_version');
    }
}
