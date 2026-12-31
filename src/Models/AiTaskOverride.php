<?php

namespace AnilcanCakir\MagicStarter\Models;

use AnilcanCakir\MagicStarter\Support\ConditionallyUsesUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * What staff changed for one registered AI task: its limits and when it runs by itself. A null column is one
 * they left alone, and a `schedule` of `off` one they turned off.
 *
 * Every save and delete forgets {@see self::CACHE_KEY} once the write has committed, as
 * {@see AiModelOverride} does. The scheduler writes `last_due_at` through the query builder, which fires no
 * event and leaves the cached map alone, because that map does not hold it.
 *
 * @property string|int $id
 * @property string $key
 * @property int $version
 * @property int|null $max_steps
 * @property int|null $max_tokens
 * @property string|null $max_run_cost_usd
 * @property string|null $max_day_cost_usd
 * @property string|null $schedule
 * @property int|null $schedule_saved_at
 * @property int|null $last_due_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AiTaskOverride extends Model
{
    use ConditionallyUsesUuids;

    /** The cache key under which the resolver holds every override, keyed by task. */
    public const CACHE_KEY = 'magic-starter:ai-task-overrides';

    /** The columns staff set, which is also what a reset empties. */
    public const SETTINGS = ['max_steps', 'max_tokens', 'max_run_cost_usd', 'max_day_cost_usd', 'schedule'];

    protected $table = 'ai_task_overrides';

    /** @var list<string> */
    protected $fillable = [
        'key',
        'version',
        'max_steps',
        'max_tokens',
        'max_run_cost_usd',
        'max_day_cost_usd',
        'schedule',
        'schedule_saved_at',
        'last_due_at',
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
            'version' => 'integer',
            'max_steps' => 'integer',
            'max_tokens' => 'integer',
            'max_run_cost_usd' => 'decimal:8',
            'max_day_cost_usd' => 'decimal:8',
            'schedule_saved_at' => 'integer',
            'last_due_at' => 'integer',
        ];
    }

    /**
     * The values staff set, keyed by column.
     *
     * @return array<string, int|string|null>
     */
    public function settings(): array
    {
        $settings = [];

        foreach (self::SETTINGS as $column) {
            $settings[$column] = $this->getAttribute($column);
        }

        return $settings;
    }
}
