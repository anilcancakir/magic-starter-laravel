<?php

namespace AnilcanCakir\MagicStarter\Support;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A warning about a state that lasts: logged once an interval by all processes together, where one
 * per occurrence would write a line for every request.
 *
 * The shared cache remembers it, because a static is forgotten after each request under PHP-FPM.
 */
final class RareWarning
{
    /**
     * @param  string  $marker  What the warning is about; an equal one is held back for the interval.
     * @param  array<string, mixed>  $context
     * @param  bool  $evenUncounted  Whether to log when the marker is not stored: the cache cannot, or it would
     *                               join the caller's transaction. Only for a caller that limits itself, or a
     *                               cache that is down writes a line per occurrence.
     */
    public static function log(
        string $marker,
        int $seconds,
        string $message,
        array $context,
        bool $evenUncounted = false,
    ): void {
        // Not reported: the failure would repeat on every request, which is what this class prevents.
        try {
            $isDue = self::isInsideTransaction()
                ? $evenUncounted
                : Cache::add('magic-starter:warned:' . hash('sha256', $marker), true, $seconds);
        } catch (Throwable) {
            $isDue = $evenUncounted;
        }

        if ($isDue) {
            Log::warning($message, $context);
        }
    }

    /**
     * Whether a marker would join a transaction the caller has open on the cache's own connection. A failed
     * write would abort that transaction on PostgreSQL, or roll it back whole after a deadlock on MySQL.
     */
    private static function isInsideTransaction(): bool
    {
        $store = Cache::store()->getStore();

        return $store instanceof DatabaseStore && $store->getConnection()->transactionLevel() > 0;
    }
}
