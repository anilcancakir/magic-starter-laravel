<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\AiModels\Pages;

use AnilcanCakir\MagicStarter\Contracts\ResetsAiModelSettings;
use AnilcanCakir\MagicStarter\Filament\Concerns\WritesThroughContracts;
use AnilcanCakir\MagicStarter\Filament\Resources\AiModels\AiModelOverrideResource;
use AnilcanCakir\MagicStarter\Filament\Support\ContractAction;
use AnilcanCakir\MagicStarter\Models\AiModelOverride;
use AnilcanCakir\MagicStarter\Models\AiModelSettingsVersion;
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;

class EditAiModelOverride extends EditRecord
{
    use WritesThroughContracts;

    protected static string $resource = AiModelOverrideResource::class;

    /**
     * A task on its code defaults holds no values, so the form opens on the defaults it runs on.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var AiModelOverride $record */
        $record = $this->getRecord();

        // The version is read before the values: a save that lands between the two then makes this form stale,
        // where the other order would let it undo that save.
        $loadedVersion = AiModelSettingsVersion::latestNumber($record->key);
        $settings = $record->refresh()->settings()
            ?? AiModelOverrideResource::definition($record->key)?->defaults;

        return [
            ...$data,
            ...$settings?->toColumns() ?? [],
            'loaded_version' => $loadedVersion,
        ];
    }

    /**
     * Every write returns to this page, freshly loaded: the notice, the settings in force and the
     * history all change with it.
     */
    protected function getRedirectUrl(): string
    {
        return AiModelOverrideResource::getUrl('edit', ['record' => $this->getRecord()]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('reset')
                ->label(AiModelOverrideResource::text('actions.reset.label'))
                ->icon(Heroicon::OutlinedArrowUturnLeft)
                ->color('danger')
                ->visible(static fn (AiModelOverride $record): bool => $record->settings() !== null)
                ->requiresConfirmation()
                ->modalHeading(AiModelOverrideResource::text('actions.reset.heading'))
                ->modalDescription(AiModelOverrideResource::text('actions.reset.description'))
                ->successNotificationTitle(AiModelOverrideResource::text('actions.reset.success'))
                ->successRedirectUrl(fn (): string => $this->getRedirectUrl())
                ->action(function (Action $action, AiModelOverride $record): void {
                    $actor = $this->panelActor();

                    ContractAction::run(
                        $action,
                        static fn (): AiModelOverride => app(ResetsAiModelSettings::class)->reset($actor, $record),
                        'ai_model.reset',
                        $record,
                    );
                }),
        ];
    }
}
