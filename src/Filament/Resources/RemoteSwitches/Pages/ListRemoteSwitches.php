<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\RemoteSwitches\Pages;

use AnilcanCakir\MagicStarter\Filament\Resources\RemoteSwitches\RemoteSwitchResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListRemoteSwitches extends ListRecords
{
    protected static string $resource = RemoteSwitchResource::class;

    /**
     * A link to the create page rather than Filament's create action, which would build the
     * model itself and skip the contract.
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')
                ->label(__('magic-starter::admin_switches.actions.create'))
                ->icon(Heroicon::OutlinedPower)
                ->url(static fn (): string => RemoteSwitchResource::getUrl('create')),
        ];
    }
}
