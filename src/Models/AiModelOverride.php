<?php

namespace AnilcanCakir\MagicStarter\Models;

use AnilcanCakir\MagicStarter\Support\AiModels\ModelSettings;
use AnilcanCakir\MagicStarter\Support\ConditionallyUsesUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The settings staff chose for one registered AI task, replacing its code
 * defaults. A null `model` is a task that was reset: the defaults answer, and
 * the row stays so its versions keep a page.
 *
 * Every save and delete forgets {@see self::CACHE_KEY} once the write has
 * committed, because a reader that rebuilt the map from the rows before the
 * commit would otherwise cache them again just after the forget. A write that
 * bypasses the model fires no event and is read once the resolver's TTL passes.
 *
 * @property string|int $id
 * @property string $key
 * @property string|null $model
 * @property string|null $fallback
 * @property int|null $max_tokens
 * @property float|null $temperature
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AiModelOverride extends Model
{
    use ConditionallyUsesUuids;

    /** The cache key under which the resolver holds every override, keyed by task. */
    public const CACHE_KEY = 'magic-starter:ai-model-overrides';

    protected $table = 'ai_model_overrides';

    /** @var list<string> */
    protected $fillable = [
        'key',
        'model',
        'fallback',
        'max_tokens',
        'temperature',
    ];

    protected static function booted(): void
    {
        static::saved(static function (): void {
            DB::afterCommit(static fn () => Cache::forget(self::CACHE_KEY));
        });

        static::deleted(static function (): void {
            DB::afterCommit(static fn () => Cache::forget(self::CACHE_KEY));
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'max_tokens' => 'integer',
            'temperature' => 'float',
        ];
    }

    /**
     * The settings the row holds, or null once the task was reset.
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
     * Every change of the task's settings, joined by the task's key.
     *
     * @return HasMany<AiModelSettingsVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(AiModelSettingsVersion::class, 'key', 'key');
    }
}
