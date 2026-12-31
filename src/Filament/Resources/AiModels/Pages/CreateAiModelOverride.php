<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\AiModels\Pages;

use AnilcanCakir\MagicStarter\Filament\Concerns\WritesThroughContracts;
use AnilcanCakir\MagicStarter\Filament\Resources\AiModels\AiModelOverrideResource;
use AnilcanCakir\MagicStarter\Filament\Resources\AiModels\Schemas\AiModelOverrideForm;
use Filament\Resources\Pages\CreateRecord;

class CreateAiModelOverride extends CreateRecord
{
    use WritesThroughContracts;

    protected static string $resource = AiModelOverrideResource::class;

    /**
     * A link from a task's page names the task in the query; its form opens as if it had been chosen.
     */
    public function mount(): void
    {
        parent::mount();

        $key = request()->query('key');

        if (is_string($key) && array_key_exists($key, AiModelOverrideForm::unchangedTasks())) {
            $this->data = [...$this->data ?? [], 'key' => $key, ...AiModelOverrideForm::stateFor($key)];
        }
    }
}
