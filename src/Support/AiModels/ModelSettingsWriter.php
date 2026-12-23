<?php

namespace AnilcanCakir\MagicStarter\Support\AiModels;

use AnilcanCakir\MagicStarter\Enums\AiModelSettingsChange;
use AnilcanCakir\MagicStarter\Models\AiModelOverride;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;

/**
 * The one write behind a save, a restore and a reset: the task's row and the
 * version that records the change, in one transaction.
 *
 * It validates nothing. The actions decide what may be written.
 */
final class ModelSettingsWriter
{
    /** Two first saves of one task can deadlock on MySQL's gap locks; the loser runs again. */
    private const ATTEMPTS = 3;

    /**
     * @param  ModelSettings|null  $settings  Null returns the task to its code defaults.
     * @param  int|null  $restoredVersion  The number of the version a restore brought back.
     */
    public function write(
        Authenticatable $actor,
        string $key,
        ?ModelSettings $settings,
        AiModelSettingsChange $change,
        ?int $restoredVersion = null,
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
        ): AiModelOverride {
            // 1. The row's lock is held to the commit, so two writes of one task never take the same number.
            $override = AiModelOverride::query()
                ->lockForUpdate()
                ->firstOrCreate(['key' => $key], $columns);

            $override->fill($columns)->save();

            // 2. The version is part of the write: without it the change is rolled back.
            $override->versions()->create([
                ...$columns,
                'version' => 1 + (int) $override->versions()->max('version'),
                'change' => $change,
                'settings_hash' => $settings?->hash(),
                'restored_version' => $restoredVersion,
                'changed_by' => $actor->getAuthIdentifier(),
            ]);

            return $override;
        }, self::ATTEMPTS);
    }
}
