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
    /** How long an answer is kept, so also how long a migration that adds or drops the column goes unnoticed. */
    public const TTL_SECONDS = 300;

    private const CACHE_KEY = 'magic-starter:guest-column';

    /**
     * Whether the user model's table has the column, from a cached look at the schema.
     */
    public static function exists(): bool
    {
        /** @var Model $user */
        $user = new (MagicStarter::userModel());
        $connection = $user->getConnection();

        return (bool) Cache::remember(
            implode(':', [self::CACHE_KEY, $connection->getName(), $user->getTable()]),
            self::TTL_SECONDS,
            static fn (): bool => $connection->getSchemaBuilder()->hasColumn($user->getTable(), 'is_guest'),
        );
    }
}
