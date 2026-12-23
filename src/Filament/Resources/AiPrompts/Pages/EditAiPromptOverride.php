<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\AiPrompts\Pages;

use AnilcanCakir\MagicStarter\Contracts\DeletesAiPromptOverrides;
use AnilcanCakir\MagicStarter\Filament\Concerns\WritesThroughContracts;
use AnilcanCakir\MagicStarter\Filament\Resources\AiPrompts\AiPromptOverrideResource;
use AnilcanCakir\MagicStarter\Filament\Resources\AiPrompts\Concerns\PreviewsPromptBody;
use AnilcanCakir\MagicStarter\Filament\Resources\AiPrompts\RelationManagers\VersionsRelationManager;
use AnilcanCakir\MagicStarter\Filament\Support\ContractAction;
use AnilcanCakir\MagicStarter\Models\AiPromptOverride;
use AnilcanCakir\MagicStarter\Models\AiPromptOverrideVersion;
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EditAiPromptOverride extends EditRecord
{
    use PreviewsPromptBody;
    use WritesThroughContracts {
        handleRecordUpdate as private writeThroughContract;
    }

    protected static string $resource = AiPromptOverrideResource::class;

    /**
     * The editor opens on the code default and the version that are the newest now, which is what the
     * contract compares the save against: a default or a body that changes while the page is open is
     * refused, not overwritten. A key the host no longer registers has no default to load.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $key = (string) $data['key'];
        $newest = AiPromptOverrideVersion::newestFor($key);

        // The body is read after the version: a save in between is then refused as newer than the form,
        // where the other order would pair the old body with the new version and undo that save.
        return [
            ...$data,
            ...$this->getRecord()->refresh()->attributesToArray(),
            'loaded_default_hash' => AiPromptOverrideResource::definition($key)?->defaultHash(),
            'loaded_version' => $newest?->getKey(),
        ];
    }

    /**
     * After its own save the editor stands on the version it left. A newest version with another body
     * is somebody else's, which this editor has not seen.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var AiPromptOverride $saved */
        $saved = $this->writeThroughContract($record, $data);
        $newest = AiPromptOverrideVersion::newestFor($saved->key);

        if ($newest?->body === $saved->body) {
            $this->data['loaded_version'] = $newest->getKey();
        }

        return $saved;
    }

    /**
     * The contract answers a fresh model, so the page's own record still carries the old default hash
     * and the review tick would stay on screen for a row that is current now. Reread the row, and
     * clear the tick so it is not already ticked if the row goes stale again.
     */
    protected function afterSave(): void
    {
        $this->getRecord()->refresh();

        $this->data['reviewed'] = false;

        $this->dispatch(VersionsRelationManager::OVERRIDE_SAVED);
    }

    /**
     * Plain actions rather than Filament's delete action: that one calls `$record->delete()`
     * and would skip the contract.
     */
    protected function getHeaderActions(): array
    {
        return [
            ...$this->previewActions(),
            Action::make('download')
                ->label(__('magic-starter::admin_ai.prompts.actions.download'))
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->action(fn (): StreamedResponse => $this->downloadBody()),
            Action::make('promoted')
                ->label(__('magic-starter::admin_ai.prompts.actions.promoted.label'))
                ->icon(Heroicon::OutlinedArchiveBoxXMark)
                ->color('danger')
                ->requiresConfirmation()
                ->modalHeading(__('magic-starter::admin_ai.prompts.actions.promoted.heading'))
                ->modalDescription(__('magic-starter::admin_ai.prompts.actions.promoted.description'))
                ->successNotificationTitle(__('magic-starter::admin_ai.prompts.actions.promoted.success'))
                ->successRedirectUrl(fn (): string => AiPromptOverrideResource::getUrl('index'))
                ->action(function (Action $action): void {
                    /** @var AiPromptOverride $override */
                    $override = $this->getRecord();
                    $actor = $this->panelActor();

                    ContractAction::run(
                        $action,
                        static fn () => app(DeletesAiPromptOverrides::class)->delete($actor, $override),
                        'ai_prompt.deleted',
                        $override,
                    );
                }),
        ];
    }

    /**
     * The stored body as `<key>.txt`, so it can be pasted into the code default. The key is
     * slugged with dots kept: a `/` or `\` in it would make the disposition header throw.
     */
    private function downloadBody(): StreamedResponse
    {
        /** @var AiPromptOverride $override */
        $override = $this->getRecord();

        return response()->streamDownload(
            static function () use ($override): void {
                echo $override->body;
            },
            Str::slug($override->key, '.') . '.txt',
            ['Content-Type' => 'text/plain'],
        );
    }
}
