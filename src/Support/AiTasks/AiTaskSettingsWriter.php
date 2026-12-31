<?php

namespace AnilcanCakir\MagicStarter\Support\AiTasks;

use AnilcanCakir\MagicStarter\Models\AiTaskOverride;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The one write behind a save and a reset of a task's limits and schedule.
 *
 * It does not judge the values, which is the actions' part. It refuses only a write made from an older
 * version, because that can be told only under the lock.
 */
final class AiTaskSettingsWriter
{
    /** Two first saves of one task can deadlock on MySQL's gap locks; the loser runs again. */
    private const ATTEMPTS = 3;

    /**
     * @param  array<string, int|string|null>  $values  The columns to change; the others keep what they hold.
     * @param  int  $loadedVersion  The version the caller read, 0 for a task nobody has saved.
     *
     * @throws ValidationException On `loaded_version`, when the task has changed since that version.
     */
    public function write(string $key, array $values, int $loadedVersion): AiTaskSettingsChange
    {
        return DB::transaction(static function () use ($key, $values, $loadedVersion): AiTaskSettingsChange {
            $row = AiTaskOverride::query()
                ->lockForUpdate()
                ->firstOrCreate(['key' => $key], ['version' => 0]);

            if ($loadedVersion !== (int) $row->version) {
                throw ValidationException::withMessages([
                    'loaded_version' => __('magic-starter::admin_ai.tasks.refusals.changed_since_loaded'),
                ]);
            }

            $old = $row->settings();
            $row->fill($values);

            // The scheduler ignores due minutes from before this, so a new schedule never catches up on them.
            if ($row->schedule !== $old['schedule']) {
                $row->schedule_saved_at = now()->getTimestamp();
            }

            $row->version = (int) $row->version + 1;
            $row->save();

            return new AiTaskSettingsChange($row, $old, $row->settings());
        }, self::ATTEMPTS);
    }
}
