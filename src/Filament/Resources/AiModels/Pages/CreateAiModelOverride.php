<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\AiModels\Pages;

use AnilcanCakir\MagicStarter\Filament\Concerns\WritesThroughContracts;
use AnilcanCakir\MagicStarter\Filament\Resources\AiModels\AiModelOverrideResource;
use Filament\Resources\Pages\CreateRecord;

class CreateAiModelOverride extends CreateRecord
{
    use WritesThroughContracts;

    protected static string $resource = AiModelOverrideResource::class;
}
