<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\Announcements\Pages;

use AnilcanCakir\MagicStarter\Filament\Resources\Announcements\AnnouncementResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListAnnouncements extends ListRecords
{
    protected static string $resource = AnnouncementResource::class;

    /**
     * A link to the create page rather than Filament's create action, which would build the
     * model itself and skip the contract.
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')
                ->label(__('magic-starter::admin_misc.announcements.actions.create'))
                ->icon(Heroicon::OutlinedPlus)
                ->url(static fn (): string => AnnouncementResource::getUrl('create')),
        ];
    }
}
