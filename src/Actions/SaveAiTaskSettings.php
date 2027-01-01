<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\SavesAiTaskSettings;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskDefinition;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskLimits;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskRegistry;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskSchedule;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskSettingsChange;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskSettingsWriter;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;

/**
 * Judges every submitted value against the registration and writes them in one go.
 */
class SaveAiTaskSettings implements SavesAiTaskSettings
{
    public function __construct(
        private readonly AiTaskRegistry $registry,
        private readonly AiTaskSettingsWriter $writer,
    ) {}

    public function save(Authenticatable $actor, array $input): AiTaskSettingsChange
    {
        $key = (string) ($input['key'] ?? '');
        $task = $this->registry->find($key)
            ?? throw ValidationException::withMessages(['key' => $this->message('unknown_key')]);

        $values = [];
        $errors = [];

        foreach (AiTaskLimits::FIELDS as $field) {
            if (! array_key_exists($field, $input)) {
                continue;
            }

            $value = $input[$field];
            $values[$field] = $value === null || $value === '' ? null : $value;

            if ($values[$field] === null) {
                continue;
            }

            $error = $this->limitError($task, $field, $values[$field]);

            if ($error !== null) {
                $errors[$field] = $error;
            }
        }

        if (array_key_exists('schedule', $input)) {
            $schedule = $input['schedule'];
            $values['schedule'] = $schedule === null || $schedule === '' ? null : $schedule;

            if ($values['schedule'] !== null && $task->run === null) {
                $errors['schedule'] = $this->message('no_run');
            } elseif ($values['schedule'] !== null && ! $task->schedulable) {
                $errors['schedule'] = $this->message('not_schedulable');
            } elseif ($values['schedule'] !== null
                && ! (is_string($schedule) && AiTaskSchedule::isSaveable($schedule))) {
                $errors['schedule'] = $this->message('schedule');
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $this->writer->write($task->key, $values, (int) ($input['loaded_version'] ?? 0));
    }

    private function limitError(AiTaskDefinition $task, string $field, mixed $value): ?string
    {
        $cap = $task->caps->get($field);

        if ($cap === null) {
            return $this->message('no_limit');
        }

        if (! AiTaskLimits::isValid($field, $value)) {
            return $this->message(AiTaskLimits::isCost($field) ? 'cost' : 'count');
        }

        return AiTaskLimits::exceeds($field, $value, $cap)
            ? $this->message('above_cap', ['cap' => (string) $cap])
            : null;
    }

    /**
     * @param  array<string, string>  $replace
     */
    private function message(string $key, array $replace = []): string
    {
        return (string) __("magic-starter::admin_ai.tasks.refusals.{$key}", $replace);
    }
}
