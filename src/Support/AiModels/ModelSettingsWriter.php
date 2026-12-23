<?php

namespace AnilcanCakir\MagicStarter\Support\AiModels;

use AnilcanCakir\MagicStarter\Enums\AiModelSettingsChange;
use AnilcanCakir\MagicStarter\Models\AiModelOverride;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The one write behind a save, a restore and a reset: the task's row and the
 * version that records the change, in one transaction.
 *
 * It does not judge the values, which is the actions' part. It refuses only a
 * write made from an older version, because that can be told only under the lock.
 */
final class ModelSettingsWriter
{
    /** Two first saves of one task can deadlock on MySQL's gap locks; the loser runs again. */
    private const ATTEMPTS = 3;

    /**
     * @param  ModelSettings|null  $settings  Null returns the task to its code defaults.
     * @param  int|null  $restoredVersion  The number of the version a restore brought back.
     * @param  int|null  $loadedVersion  The latest version the caller read, 0 for none; null skips the check.
     *
     * @throws ValidationException On `loaded_version`, when the task has changed since that version.
     */
    public function write(
        Authenticatable $actor,
        string $key,
        ?ModelSettings $settings,
        AiModelSettingsChange $change,
        ?int $restoredVersion = null,
        ?int $loadedVersion = null,
    ): AiModelOverride {
        $columns = $settings?->toColumns() ?? [
            'model' => null,
            'fallback' => null,
            'max_tokens' => null,
            'temperature' => null,
        ];

        return DB::transaction(static function () use (
            $actor,
            $key,
            $settings,
            $columns,
            $change,
            $restoredVersion,
            $loadedVersion,
        ): AiModelOverride {
            // 1. The row's lock is held to the commit, so two writes of one task never take the same number.
            $override = AiModelOverride::query()
                ->lockForUpdate()
                ->firstOrCreate(['key' => $key], $columns);

            // 2. A plain read could answer from a snapshot older than the lock under MySQL's repeatable read.
            $latest = (int) $override->versions()->orderByDesc('version')->lockForUpdate()->value('version');

            if ($loadedVersion !== null && $loadedVersion !== $latest) {
                throw ValidationException::withMessages([
                    'loaded_version' => __('magic-starter::admin_ai.models.refusals.changed_since_loaded'),
                ]);
            }

            $override->fill($columns)->save();

            // 3. The version is part of the write: without it the change is rolled back.
            $override->versions()->create([
                ...$columns,
                'version' => $latest + 1,
                'change' => $change,
                'settings_hash' => $settings?->hash(),
                'restored_version' => $restoredVersion,
                'changed_by' => $actor->getAuthIdentifier(),
            ]);

            return $override;
        }, self::ATTEMPTS);
    }
}
