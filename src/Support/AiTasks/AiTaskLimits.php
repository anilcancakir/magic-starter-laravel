<?php

namespace AnilcanCakir\MagicStarter\Support\AiTasks;

use AnilcanCakir\MagicStarter\Contracts\ChecksAiTaskDayLimits;
use AnilcanCakir\MagicStarter\Models\AiRun;

/**
 * The most one AI task may use: steps and tokens of a run, and the cost of a run and of a day in US dollars.
 * A null is no limit: the task has none and staff cannot set one.
 *
 * Money is a decimal string with at most eight places, never a float. The package enforces none of these;
 * the application reads them before a call, and asks {@see ChecksAiTaskDayLimits::isPastDayLimit()} about the day.
 */
final readonly class AiTaskLimits
{
    /** The columns and input fields of the four limits. */
    public const FIELDS = ['max_steps', 'max_tokens', 'max_run_cost_usd', 'max_day_cost_usd'];

    /** What the integer columns hold on every database. */
    private const MAX_COUNT = 2147483647;

    public function __construct(
        public ?int $maxSteps = null,
        public ?int $maxTokens = null,
        public ?string $maxRunCostUsd = null,
        public ?string $maxDayCostUsd = null,
    ) {}

    /**
     * The limit stored under one of {@see self::FIELDS}.
     */
    public function get(string $field): int|string|null
    {
        return match ($field) {
            'max_steps' => $this->maxSteps,
            'max_tokens' => $this->maxTokens,
            'max_run_cost_usd' => $this->maxRunCostUsd,
            default => $this->maxDayCostUsd,
        };
    }

    /**
     * @param  array<string, int|string|null>  $values  Keyed by {@see self::FIELDS}.
     */
    public static function fromArray(array $values): self
    {
        return new self(
            maxSteps: isset($values['max_steps']) ? (int) $values['max_steps'] : null,
            maxTokens: isset($values['max_tokens']) ? (int) $values['max_tokens'] : null,
            maxRunCostUsd: isset($values['max_run_cost_usd']) ? (string) $values['max_run_cost_usd'] : null,
            maxDayCostUsd: isset($values['max_day_cost_usd']) ? (string) $values['max_day_cost_usd'] : null,
        );
    }

    public static function isCost(string $field): bool
    {
        return $field === 'max_run_cost_usd' || $field === 'max_day_cost_usd';
    }

    /**
     * Whether a value can be a limit of that field: a whole number from 1, or for a cost a decimal from 0.
     */
    public static function isValid(string $field, mixed $value): bool
    {
        if (! is_int($value) && ! is_string($value)) {
            return false;
        }

        if (self::isCost($field)) {
            return preg_match('/\A\d{1,10}(\.\d{1,8})?\z/', (string) $value) === 1;
        }

        return preg_match('/\A\d{1,10}\z/', (string) $value) === 1
            && (int) $value >= 1
            && (int) $value <= self::MAX_COUNT;
    }

    /**
     * Whether a valid value is above a cap of the same field.
     */
    public static function exceeds(string $field, int|string $value, int|string $cap): bool
    {
        return self::isCost($field)
            ? AiRun::usdUnits((string) $value) > AiRun::usdUnits((string) $cap)
            : (int) $value > (int) $cap;
    }
}
