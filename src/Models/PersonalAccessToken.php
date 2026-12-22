<?php

namespace AnilcanCakir\MagicStarter\Models;

use AnilcanCakir\MagicStarter\Database\Factories\PersonalAccessTokenFactory;
use AnilcanCakir\MagicStarter\Support\ConditionallyUsesUuids;
use AnilcanCakir\MagicStarter\Support\ConfiguredMinutes;
use AnilcanCakir\MagicStarter\Support\MigrationHelper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken as SanctumPersonalAccessToken;

/**
 * @property string $id
 * @property string $tokenable_type
 * @property string $tokenable_id
 * @property string $name
 * @property string $token
 * @property array|null $abilities
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property Carbon|null $last_used_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class PersonalAccessToken extends SanctumPersonalAccessToken
{
    use ConditionallyUsesUuids;
    use HasFactory;
    use MassPrunable;

    /**
     * Find the live token a plain-text bearer names, or null.
     *
     * Sanctum looks the `<id>|<secret>` prefix up by primary key as it arrives.
     * A prefix the key column cannot hold reached PostgreSQL as an invalid
     * literal and the query threw (SQLSTATE 22P02 for a non-uuid under uuid
     * keys, 22003 for digits past bigint under integer keys), so a malformed
     * bearer answered 500 instead of 401. Such a prefix names no token.
     *
     * An idle token (see {@see self::isIdle()}) names none either, so every
     * reader refuses it. Not through `Sanctum::authenticateAccessTokensUsing()`,
     * which holds a single callback and is the host's to set.
     *
     * @param  string  $token
     */
    public static function findToken($token): ?static
    {
        if (str_contains($token, '|') && ! self::isStorableKey(Str::before($token, '|'))) {
            return null;
        }

        $found = parent::findToken($token);

        return $found?->isIdle() ? null : $found;
    }

    /**
     * How long a token may go unused, in minutes, or null while no limit applies.
     *
     * A host's token model overrides this to set its own limit.
     *
     * No limit applies without `last_used_at`: with `sanctum.last_used_at` off
     * Sanctum's guard never writes it, so every token would read as unused since
     * its creation and people in daily use would be signed out. The default is
     * the guard's own; a Sanctum without that switch always writes the column.
     */
    public static function idleMinutes(): ?int
    {
        return config('sanctum.last_used_at', true)
            ? ConfiguredMinutes::for('token_idle_minutes')
            : null;
    }

    /**
     * Whether the token went unused for longer than `token_idle_minutes`.
     *
     * A token that was never used counts from its creation. Exactly the limit
     * is not idle yet.
     */
    public function isIdle(): bool
    {
        $cutoff = static::idleCutoff();

        return $cutoff !== null && (bool) ($this->last_used_at ?? $this->created_at)?->lt($cutoff);
    }

    /**
     * The tokens {@see self::isIdle()} is true for; none while no limit applies.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeIdle(Builder $query): Builder
    {
        $cutoff = static::idleCutoff();

        if ($cutoff === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $query) use ($cutoff): void {
            $query->where('last_used_at', '<', $cutoff)
                ->orWhere(function (Builder $query) use ($cutoff): void {
                    $query->whereNull('last_used_at')
                        ->where('created_at', '<', $cutoff);
                });
        });
    }

    /**
     * The idle tokens. `sanctum:prune-expired` reads the fixed expiries alone and leaves them.
     *
     * No native return type, as in Laravel's trait: a host's token model may
     * already declare `prunable()` without one, and PHP would refuse to load it.
     *
     * @return Builder<static>
     */
    public function prunable()
    {
        return static::query()->idle();
    }

    /**
     * The instant a token must have been used since, or null while no limit applies.
     *
     * In whole seconds, the precision of the columns it is compared with, so
     * the row and the query agree on the boundary.
     */
    protected static function idleCutoff(): ?Carbon
    {
        $minutes = static::idleMinutes();

        return $minutes === null ? null : now()->subMinutes($minutes)->startOfSecond();
    }

    /**
     * Whether the key column can hold `$id` at all: a uuid under uuid keys, a
     * non-negative integer within PHP's (and bigint's) range otherwise.
     */
    private static function isStorableKey(string $id): bool
    {
        if (MigrationHelper::usesUuids()) {
            return Str::isUuid($id);
        }

        return filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) !== false;
    }

    /**
     * Create a new factory instance for the model.
     */
    protected static function newFactory(): PersonalAccessTokenFactory
    {
        return PersonalAccessTokenFactory::new();
    }
}
