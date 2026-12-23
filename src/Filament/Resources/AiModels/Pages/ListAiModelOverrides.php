<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\AiModels\Pages;

use AnilcanCakir\MagicStarter\Filament\Resources\AiModels\AiModelOverrideResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListAiModelOverrides extends ListRecords
{
    protected static string $resource = AiModelOverrideResource::class;

    /**
     * A link to the create page rather than Filament's create action, which would build the
     * model itself and skip the contract.
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')
                ->label(AiModelOverrideResource::text('actions.create'))
                ->icon(Heroicon::OutlinedPlus)
                ->url(static fn (): string => AiModelOverrideResource::getUrl('create')),
        ];
    }
}
