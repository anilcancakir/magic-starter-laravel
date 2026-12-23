<?php

namespace AnilcanCakir\MagicStarter\Models;

use AnilcanCakir\MagicStarter\Enums\AiPromptOverrideChange;
use AnilcanCakir\MagicStarter\Support\ConditionallyUsesUuids;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The body staff chose for one registered prompt, replacing its code default.
 *
 * Only the body is stored: the boundary block and the required phrases belong to
 * the code registration and are never written here. `default_hash` records which
 * code default the edit started from. Every save and delete forgets
 * {@see self::CACHE_KEY} once the write has committed (at once outside a
 * transaction), so the resolver's cached map of overrides is rebuilt on the next
 * read and a change takes effect without waiting out the TTL. The forget waits
 * for the commit because a reader that rebuilt the map from the rows before it
 * would otherwise cache them again just after the forget; the resolver's TTL
 * bounds the race that remains. A write that bypasses the model (a raw query,
 * `insert`, `upsert`) fires no event and leaves the cache stale until that TTL.
 *
 * @property string|int $id
 * @property string $key
 * @property string $body
 * @property string $default_hash
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, AiPromptOverrideVersion> $versions
 */
class AiPromptOverride extends Model
{
    use ConditionallyUsesUuids;

    /** The cache key under which the resolver holds every override, keyed by prompt key. */
    public const CACHE_KEY = 'magic-starter:ai-prompt-overrides';

    protected $table = 'ai_prompt_overrides';

    /** @var list<string> */
    protected $fillable = [
        'key',
        'body',
        'default_hash',
    ];

    /**
     * The versions keep every body, so the audit trail keeps the key and drops the value.
     *
     * @var list<string>
     */
    protected array $auditExclude = [
        'body',
    ];

    /**
     * The version this instance recorded last, which is how the edit page tells its own save from
     * another one. Never stored.
     */
    public ?AiPromptOverrideVersion $recordedVersion = null;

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
     * Every save and removal under this key, newest first, those of an earlier, deleted override included.
     *
     * The id decides between two rows of one second: both kinds of key grow with time.
     *
     * @return HasMany<AiPromptOverrideVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(AiPromptOverrideVersion::class, 'key', 'key')
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    /**
     * Record the stored body as a version with an unknown author, dated when it was saved, unless the
     * newest version already is that body. It is missing for an override saved before versions were kept.
     *
     * Call it before the body is replaced or deleted, on a row locked in the same transaction, so two
     * writers cannot both record it.
     *
     * @throws RuntimeException When a listener cancelled the version, so the body is not lost with it.
     */
    public function keepUnversionedBody(): void
    {
        $newest = $this->newestVersionLocked();

        if ($newest?->body === $this->body && $newest->default_hash === $this->default_hash) {
            return;
        }

        $this->recordVersion([
            'body' => $this->body,
            'default_hash' => $this->default_hash,
            'created_at' => $this->updated_at,
        ]);
    }

    /**
     * Record that the staff user removed this override, with the body it had. Nothing is recorded until
     * `add_change_to_ai_prompt_override_versions_table` has run.
     *
     * Call it in the transaction of the delete, after it.
     *
     * @throws RuntimeException When a listener cancelled the record, so the delete rolls back with it.
     */
    public function recordRemoval(Authenticatable $actor): void
    {
        if (! AiPromptOverrideVersion::recordsRemovals()) {
            return;
        }

        $this->recordVersion([
            'change' => AiPromptOverrideChange::REMOVED,
            'body' => $this->body,
            'default_hash' => $this->default_hash,
            'saved_by' => $actor->getAuthIdentifier(),
        ]);
    }

    /**
     * Add a version of this key and remember it in {@see self::$recordedVersion}.
     *
     * @param  array<string, mixed>  $attributes  The `body`, its `default_hash`, and `saved_by`, `created_at` or
     *                                            `change`, which is a save when left out.
     *
     * @throws RuntimeException When a listener cancelled the insert, so the surrounding transaction rolls back.
     */
    public function recordVersion(array $attributes): void
    {
        $version = $this->versions()->create($attributes);

        if (! $version->exists) {
            throw new RuntimeException("A listener cancelled the version of the prompt override [{$this->key}].");
        }

        $this->recordedVersion = $version;
    }

    /**
     * The newest version as it is committed now: under MySQL's repeatable read a plain read could
     * answer from a snapshot older than the lock on the override.
     */
    public function newestVersionLocked(): ?AiPromptOverrideVersion
    {
        return $this->versions()->lockForUpdate()->first();
    }
}
