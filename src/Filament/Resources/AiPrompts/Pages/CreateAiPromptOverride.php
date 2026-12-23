<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\AiPrompts\Pages;

use AnilcanCakir\MagicStarter\Filament\Concerns\WritesThroughContracts;
use AnilcanCakir\MagicStarter\Filament\Resources\AiPrompts\AiPromptOverrideResource;
use AnilcanCakir\MagicStarter\Filament\Resources\AiPrompts\Concerns\PreviewsPromptBody;
use Filament\Resources\Pages\CreateRecord;

class CreateAiPromptOverride extends CreateRecord
{
    use PreviewsPromptBody;
    use WritesThroughContracts;

    protected static string $resource = AiPromptOverrideResource::class;

    protected function getHeaderActions(): array
    {
        return $this->previewActions();
    }
}
