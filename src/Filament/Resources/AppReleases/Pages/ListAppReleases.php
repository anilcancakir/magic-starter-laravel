<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\AppReleases\Pages;

use AnilcanCakir\MagicStarter\Filament\Actions\MinimumBuildsAction;
use AnilcanCakir\MagicStarter\Filament\Resources\AppReleases\AppReleaseResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListAppReleases extends ListRecords
{
    protected static string $resource = AppReleaseResource::class;

    /**
     * A link to the create page rather than Filament's create action, which would build the
     * model itself and skip the contract.
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')
                ->label(__('magic-starter::admin_misc.releases.actions.create'))
                ->icon(Heroicon::OutlinedPlus)
                ->url(static fn (): string => AppReleaseResource::getUrl('create')),
            MinimumBuildsAction::make(),
        ];
    }
}
