<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\Announcements\Pages;

use AnilcanCakir\MagicStarter\Contracts\DeletesAnnouncements;
use AnilcanCakir\MagicStarter\Filament\Concerns\WritesThroughContracts;
use AnilcanCakir\MagicStarter\Filament\Resources\Announcements\AnnouncementResource;
use AnilcanCakir\MagicStarter\Filament\Resources\Announcements\RelationManagers\ChangesRelationManager;
use AnilcanCakir\MagicStarter\Filament\Support\ContractAction;
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;

class EditAnnouncement extends EditRecord
{
    use WritesThroughContracts;

    protected static string $resource = AnnouncementResource::class;

    protected function afterSave(): void
    {
        $this->dispatch(ChangesRelationManager::ANNOUNCEMENT_SAVED);
    }

    /**
     * A plain action rather than Filament's delete action: that one calls
     * `$record->delete()` and would skip the contract.
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('delete')
                ->label(__('magic-starter::admin_misc.announcements.actions.delete.label'))
                ->icon(Heroicon::OutlinedTrash)
                ->color('danger')
                ->requiresConfirmation()
                ->modalHeading(__('magic-starter::admin_misc.announcements.actions.delete.heading'))
                ->modalDescription(__('magic-starter::admin_misc.announcements.actions.delete.description'))
                ->successNotificationTitle(__('magic-starter::admin_misc.announcements.actions.delete.success'))
                ->successRedirectUrl(fn (): string => AnnouncementResource::getUrl('index'))
                ->action(function (Action $action): void {
                    $announcement = $this->getRecord();
                    $actor = $this->panelActor();

                    ContractAction::run(
                        $action,
                        static fn () => app(DeletesAnnouncements::class)->delete($actor, $announcement),
                        'announcement.deleted',
                        $announcement,
                    );
                }),
        ];
    }
}
