<?php

namespace AnilcanCakir\MagicStarter\Support;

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
     */
    public static function log(string $marker, int $seconds, string $message, array $context): void
    {
        // The cache only keeps the warning rare: without it the warning repeats, and the caller goes on.
        try {
            $isDue = Cache::add('magic-starter:warned:' . hash('sha256', $marker), true, $seconds);
        } catch (Throwable $exception) {
            report($exception);
            $isDue = true;
        }

        if ($isDue) {
            Log::warning($message, $context);
        }
    }
}
