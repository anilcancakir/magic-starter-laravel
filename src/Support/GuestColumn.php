<?php

namespace AnilcanCakir\MagicStarter\Support;

use AnilcanCakir\MagicStarter\MagicStarter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * Whether the users table can tell a guest apart, for a query that counts or filters by `is_guest`.
 *
 * Neither the `HasGuestSupport` trait nor the guest-auth feature answers that: the installer's user model
 * always carries the trait while the column is migrated only with the feature, and an application that turned
 * the feature off, or creates guests itself, still holds them. A single user is asked with `isGuest()` instead,
 * which reads a missing column as no guest.
 */
final class GuestColumn
{
    /** How long an answer is kept, for a schema changed outside a migration or behind another cache store. */
    public const TTL_SECONDS = 300;

    private const CACHE_KEY = 'magic-starter:guest-column';

    /**
     * Whether the user model's table has the column, from a cached look at the schema.
     */
    public static function exists(): bool
    {
        $user = self::user();

        return (bool) Cache::remember(
            self::cacheKey($user),
            self::TTL_SECONDS,
            static fn (): bool => $user->getConnection()->getSchemaBuilder()->hasColumn($user->getTable(), 'is_guest'),
        );
    }

    /**
     * Drop the answer: a migration may have added or removed the column.
     *
     * A failure is reported and not thrown. A reset can have dropped the table a database cache store lives in,
     * and the migration itself has already finished; the answer then expires on its own.
     */
    public static function forget(): void
    {
        rescue(static fn (): bool => Cache::forget(self::cacheKey(self::user())));
    }

    private static function user(): Model
    {
        return new (MagicStarter::userModel());
    }

    /**
     * One key per table a query would really read: a connection can be pointed at another database, or at
     * another PostgreSQL schema, under the same name.
     */
    private static function cacheKey(Model $user): string
    {
        $connection = $user->getConnection();

        return implode(':', [
            self::CACHE_KEY,
            $connection->getName(),
            $connection->getDatabaseName(),
            implode(',', (array) ($connection->getConfig('search_path') ?? $connection->getConfig('schema'))),
            $user->getTable(),
        ]);
    }
}
