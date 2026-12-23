<?php

namespace AnilcanCakir\MagicStarter\Models;

use AnilcanCakir\MagicStarter\Enums\RemoteSwitchState;
use AnilcanCakir\MagicStarter\Support\ConditionallyUsesUuids;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\RemoteSwitches;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\RemoteSwitchRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * What staff set one registered switch to. A switch nobody touched has no row and is on.
 *
 * Every save and delete forgets {@see self::CACHE_KEY} once the write has committed, so
 * {@see RemoteSwitches} reads the new state on the next request. The forget waits for the commit
 * because a reader would otherwise cache the old rows again just after it. A write that bypasses
 * the model fires no event and is served stale until the cache expires; one that bypasses
 * `UpdatesRemoteSwitches` leaves no {@see RemoteSwitchChange} either.
 *
 * @property string|int $id
 * @property string $key
 * @property RemoteSwitchState $state
 * @property list<string>|null $platforms
 * @property int|null $min_build
 * @property int|null $max_build
 * @property array<string, string>|null $reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class RemoteSwitch extends Model
{
    use ConditionallyUsesUuids;

    /** The cache key under which every stored rule is held, keyed by switch. */
    public const CACHE_KEY = 'magic-starter:remote-switches';

    protected $table = 'remote_switches';

    /** @var list<string> */
    protected $fillable = [
        'key',
        'state',
        'platforms',
        'min_build',
        'max_build',
        'reason',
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
            'state' => RemoteSwitchState::class,
            'platforms' => 'array',
            'min_build' => 'integer',
            'max_build' => 'integer',
            'reason' => 'array',
        ];
    }

    /**
     * Matched on the switch's key, which is what the history stores.
     *
     * @return HasMany<RemoteSwitchChange, $this>
     */
    public function changes(): HasMany
    {
        return $this->hasMany(RemoteSwitchChange::class, 'key', 'key');
    }

    public function rule(): RemoteSwitchRule
    {
        return RemoteSwitchRule::fromArray([
            'state' => $this->state->value,
            'platforms' => $this->platforms,
            'min_build' => $this->min_build,
            'max_build' => $this->max_build,
            'reason' => $this->reason,
        ]);
    }
}
