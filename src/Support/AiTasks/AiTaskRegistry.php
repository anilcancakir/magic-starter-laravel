<?php

namespace AnilcanCakir\MagicStarter\Support\AiTasks;

use AnilcanCakir\MagicStarter\Support\AiModels\ModelRegistry;
use AnilcanCakir\MagicStarter\Support\AiPrompts\PromptRegistry;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\RemoteSwitchRegistry;
use Closure;
use Cron\CronExpression;
use InvalidArgumentException;

/**
 * Every AI task the host registered, keyed by the host's own task name.
 *
 * Bound as a singleton and filled once at boot. A registration mistake of the task itself throws from
 * {@see self::define()}. A prompt, model, switch or covered task it names is looked up when it is read,
 * because the registries fill in any order: {@see self::faults()} names what is missing.
 */
final class AiTaskRegistry
{
    /** The width of the `key` column; a longer key could never be stored. */
    private const MAX_KEY_LENGTH = 100;

    /** @var array<string, AiTaskDefinition> */
    private array $definitions = [];

    public function __construct(
        private readonly PromptRegistry $prompts,
        private readonly ModelRegistry $models,
        private readonly RemoteSwitchRegistry $switches,
    ) {}

    /**
     * @param  string  $key  The task's name, which is the `feature` its runs are logged under.
     * @param  Closure|string  $description  One sentence of what the task does.
     * @param  string|null  $prompt  The key of its prompt; null takes the task's own key when a prompt has it.
     * @param  string|null  $model  The key of its model settings; null as for the prompt.
     * @param  string|null  $switch  The key of the remote switch that turns it off.
     * @param  AiTaskLimits  $limits  The code defaults.
     * @param  AiTaskLimits  $caps  The most staff may set; set for exactly the limits that have a default.
     * @param  string|null  $schedule  A cron expression in the application's schedule timezone, or null for none.
     * @param  Closure(AiTaskStart): void|null  $run  Starts the task: it queues the work and returns quickly.
     * @param  list<string>  $covers  Other task keys whose runs one run of this task spans.
     * @param  bool  $schedulable  False for a task the package never starts by itself: staff get no schedule editor
     *                             and a stored schedule is ignored, while Run now stays.
     *
     * @throws InvalidArgumentException When the key is blank, too long, carries a slash or is taken (letter case
     *                                  aside), a limit is not usable or above its cap, or the schedule does not
     *                                  parse or is given to a task that is not schedulable.
     */
    public function define(
        string $key,
        string $label,
        Closure|string $description,
        ?string $prompt = null,
        ?string $model = null,
        ?string $switch = null,
        AiTaskLimits $limits = new AiTaskLimits,
        AiTaskLimits $caps = new AiTaskLimits,
        ?string $schedule = null,
        ?Closure $run = null,
        array $covers = [],
        bool $schedulable = true,
    ): void {
        // The key is a segment of the task's page in the admin panel.
        if (trim($key) === '' || mb_strlen($key) > self::MAX_KEY_LENGTH || str_contains($key, '/')) {
            throw new InvalidArgumentException(
                "The AI task key [{$key}] must be 1 to " . self::MAX_KEY_LENGTH . ' characters without a slash.',
            );
        }

        // MySQL compares the `key` column without case, so two such tasks would share one row.
        foreach (array_keys($this->definitions) as $taken) {
            if (mb_strtolower((string) $taken) === mb_strtolower($key)) {
                throw new InvalidArgumentException("The AI task [{$key}] is already defined as [{$taken}].");
            }
        }

        foreach (AiTaskLimits::FIELDS as $field) {
            $this->checkLimit($key, $field, $limits->get($field), $caps->get($field));
        }

        if ($schedule !== null && ! $schedulable) {
            throw new InvalidArgumentException("The AI task [{$key}] has a schedule and is not schedulable.");
        }

        if ($schedule !== null && ! CronExpression::isValidExpression($schedule)) {
            throw new InvalidArgumentException("The schedule [{$schedule}] of the AI task [{$key}] does not parse.");
        }

        $this->definitions[$key] = new AiTaskDefinition(
            $key,
            $label,
            $description,
            $prompt,
            $model,
            $switch,
            $limits,
            $caps,
            $schedule,
            $run,
            $covers,
            $schedulable,
        );
    }

    /**
     * @throws InvalidArgumentException When no task is defined under the key.
     */
    public function get(string $key): AiTaskDefinition
    {
        return $this->find($key)
            ?? throw new InvalidArgumentException("No AI task is defined as [{$key}].");
    }

    /**
     * The task defined under the key, or null when the host registers none.
     */
    public function find(string $key): ?AiTaskDefinition
    {
        return $this->definitions[$key] ?? null;
    }

    /**
     * @return array<string, AiTaskDefinition> In definition order.
     */
    public function all(): array
    {
        return $this->definitions;
    }

    /**
     * The task a run's `feature` belongs to: the one of that name, else the first that covers it.
     */
    public function taskOf(string $feature): ?AiTaskDefinition
    {
        return $this->find($feature)
            ?? array_values(array_filter(
                $this->definitions,
                static fn (AiTaskDefinition $task): bool => in_array($feature, $task->covers, true),
            ))[0] ?? null;
    }

    /**
     * The key of the task's prompt, or null when it has none.
     */
    public function promptKey(AiTaskDefinition $task): ?string
    {
        return $task->prompt ?? ($this->prompts->find($task->key) === null ? null : $task->key);
    }

    /**
     * The key of the task's model settings, or null when it has none.
     */
    public function modelKey(AiTaskDefinition $task): ?string
    {
        return $task->model ?? ($this->models->find($task->key) === null ? null : $task->key);
    }

    /**
     * What the task names that nobody registered, as `prompt [key]`; empty for a sound task.
     *
     * @param  (Closure(string, string): string)|null  $name  How to word a part (`prompt`, `model`, `switch`
     *                                                        or `task`) and its key; the panel translates.
     * @return list<string>
     */
    public function faults(AiTaskDefinition $task, ?Closure $name = null): array
    {
        $name ??= static fn (string $part, string $key): string => "{$part} [{$key}]";
        $faults = [];

        if ($task->prompt !== null && $this->prompts->find($task->prompt) === null) {
            $faults[] = $name('prompt', $task->prompt);
        }

        if ($task->model !== null && $this->models->find($task->model) === null) {
            $faults[] = $name('model', $task->model);
        }

        if ($task->switch !== null && $this->switches->find($task->switch) === null) {
            $faults[] = $name('switch', $task->switch);
        }

        foreach ($task->covers as $covered) {
            if ($this->find($covered) === null) {
                $faults[] = $name('task', $covered);
            }
        }

        return $faults;
    }

    private function checkLimit(string $key, string $field, int|string|null $default, int|string|null $cap): void
    {
        if ($default === null && $cap === null) {
            return;
        }

        if ($default === null || $cap === null) {
            throw new InvalidArgumentException(
                "The limit [{$field}] of the AI task [{$key}] needs both a default and a cap, or neither.",
            );
        }

        if (! AiTaskLimits::isValid($field, $default) || ! AiTaskLimits::isValid($field, $cap)) {
            throw new InvalidArgumentException("The limit [{$field}] of the AI task [{$key}] is not usable.");
        }

        if (AiTaskLimits::exceeds($field, $default, $cap)) {
            throw new InvalidArgumentException("The limit [{$field}] of the AI task [{$key}] is above its cap.");
        }
    }
}
