<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\AiPrompts\Pages;

use AnilcanCakir\MagicStarter\Filament\Concerns\WritesThroughContracts;
use AnilcanCakir\MagicStarter\Filament\Resources\AiPrompts\AiPromptOverrideResource;
use AnilcanCakir\MagicStarter\Filament\Resources\AiPrompts\Concerns\PreviewsPromptBody;
use AnilcanCakir\MagicStarter\Filament\Resources\AiPrompts\Schemas\AiPromptOverrideForm;
use Filament\Resources\Pages\CreateRecord;

class CreateAiPromptOverride extends CreateRecord
{
    use PreviewsPromptBody;
    use WritesThroughContracts;

    protected static string $resource = AiPromptOverrideResource::class;

    /**
     * A link from a task's page names the prompt in the query; its form opens as if it had been chosen.
     */
    public function mount(): void
    {
        parent::mount();

        $key = request()->query('key');

        if (is_string($key) && array_key_exists($key, AiPromptOverrideForm::unoverriddenOptions())) {
            $this->data = [...$this->data ?? [], 'key' => $key, ...AiPromptOverrideForm::stateFor($key)];
        }
    }

    protected function getHeaderActions(): array
    {
        return $this->previewActions();
    }
}
