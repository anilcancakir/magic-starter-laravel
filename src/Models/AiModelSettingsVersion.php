<?php

namespace AnilcanCakir\MagicStarter\Models;

use AnilcanCakir\MagicStarter\Enums\AiModelSettingsChange;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Support\AiModels\ModelSettings;
use AnilcanCakir\MagicStarter\Support\ConditionallyUsesUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One change of an AI task's model settings: what it was set to, by whom and when.
 *
 * Only {@see \AnilcanCakir\MagicStarter\Support\AiModels\ModelSettingsWriter}
 * writes a row, and nothing changes it afterwards. `version` counts from 1
 * within one task. A null `model` is a version that returned the task to its
 * code defaults.
 *
 * @property string|int $id
 * @property string $key
 * @property int $version
 * @property AiModelSettingsChange $change
 * @property string|null $model
 * @property string|null $fallback
 * @property int|null $max_tokens
 * @property float|null $temperature
 * @property string|null $settings_hash
 * @property int|null $restored_version
 * @property string|int|null $changed_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Model|null $changedBy
 */
class AiModelSettingsVersion extends Model
{
    use ConditionallyUsesUuids;

    protected $table = 'ai_model_settings_versions';

    /** @var list<string> */
    protected $fillable = [
        'key',
        'version',
        'change',
        'model',
        'fallback',
        'max_tokens',
        'temperature',
        'settings_hash',
        'restored_version',
        'changed_by',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'change' => AiModelSettingsChange::class,
            'max_tokens' => 'integer',
            'temperature' => 'float',
            'restored_version' => 'integer',
        ];
    }

    /**
     * The number of the task's latest version, or 0 when it has none.
     */
    public static function latestNumber(string $key): int
    {
        return (int) static::query()->where('key', $key)->max('version');
    }

    /**
     * The settings this version put in force, or null when it returned the task to its code defaults.
     */
    public function settings(): ?ModelSettings
    {
        if ($this->model === null) {
            return null;
        }

        return new ModelSettings(
            $this->model,
            $this->fallback,
            (int) $this->max_tokens,
            $this->temperature,
        );
    }

    /**
     * The staff user who made the change, or null once that user was deleted.
     *
     * @return BelongsTo<Model, $this>
     */
    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(MagicStarter::userModel(), 'changed_by');
    }
}
