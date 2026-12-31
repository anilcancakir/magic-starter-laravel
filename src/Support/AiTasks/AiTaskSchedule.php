<?php

namespace AnilcanCakir\MagicStarter\Support\AiTasks;

use Carbon\CarbonImmutable;
use Cron\CronExpression;
use RuntimeException;

/**
 * The schedules staff can choose and the reading of a task's cron expression, in the application's schedule
 * timezone.
 */
final class AiTaskSchedule
{
    /** The stored value of a schedule staff turned off. */
    public const OFF = 'off';

    /** Every how many hours staff may choose; each divides a day. */
    public const HOURS = [1, 2, 3, 4, 6, 8, 12];

    public static function daily(int $hour): string
    {
        return "0 {$hour} * * *";
    }

    public static function everyHours(int $hours): string
    {
        return $hours === 1 ? '0 * * * *' : "0 */{$hours} * * *";
    }

    /**
     * The choice an expression is, or null when the panel's form cannot express it.
     *
     * @return array{mode: 'daily', hour: int}|array{mode: 'hours', every: int}|null
     */
    public static function choice(string $cron): ?array
    {
        for ($hour = 0; $hour < 24; $hour++) {
            if ($cron === self::daily($hour)) {
                return ['mode' => 'daily', 'hour' => $hour];
            }
        }

        foreach (self::HOURS as $hours) {
            if ($cron === self::everyHours($hours)) {
                return ['mode' => 'hours', 'every' => $hours];
            }
        }

        return null;
    }

    /**
     * Whether staff may store the value: off, or one of the form's choices, so never more often than hourly.
     */
    public static function isSaveable(string $value): bool
    {
        return $value === self::OFF || self::choice($value) !== null;
    }

    public static function timezone(): string
    {
        return (string) (config('app.schedule_timezone') ?? config('app.timezone'));
    }

    /**
     * The next time the expression is due, or null for one that never is.
     */
    public static function next(string $cron): ?CarbonImmutable
    {
        try {
            $next = (new CronExpression($cron))->getNextRunDate(CarbonImmutable::now(), 0, false, self::timezone());
        } catch (RuntimeException) {
            // An expression for a day no month has, such as 30 February, parses and is never due.
            return null;
        }

        return CarbonImmutable::instance($next);
    }

    /**
     * The newest minute the expression was due within the last `$minutes`, as a Unix timestamp, or null.
     */
    public static function latestDue(string $cron, int $minutes): ?int
    {
        $expression = new CronExpression($cron);
        $now = CarbonImmutable::now()->startOfMinute();

        for ($back = 0; $back <= $minutes; $back++) {
            $minute = $now->subMinutes($back);

            if ($expression->isDue($minute, self::timezone())) {
                return $minute->getTimestamp();
            }
        }

        return null;
    }
}
