<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\ResetsAiTaskSettings;
use AnilcanCakir\MagicStarter\Models\AiTaskOverride;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskRegistry;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskSettingsChange;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskSettingsWriter;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;

class ResetAiTaskSettings implements ResetsAiTaskSettings
{
    public function __construct(
        private readonly AiTaskRegistry $registry,
        private readonly AiTaskSettingsWriter $writer,
    ) {}

    public function reset(Authenticatable $actor, string $key, int $loadedVersion): AiTaskSettingsChange
    {
        $task = $this->registry->find($key) ?? throw ValidationException::withMessages([
            'key' => __('magic-starter::admin_ai.tasks.refusals.unknown_key'),
        ]);

        return $this->writer->write($task->key, array_fill_keys(AiTaskOverride::SETTINGS, null), $loadedVersion);
    }
}
