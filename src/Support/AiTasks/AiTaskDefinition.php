<?php

namespace AnilcanCakir\MagicStarter\Support\AiTasks;

use Closure;

/**
 * One AI task a host registered at boot. The keys of its parts are what it was defined with; what they
 * resolve to is answered by {@see AiTaskRegistry}, because the other registries fill in any order.
 */
final readonly class AiTaskDefinition
{
    /**
     * @param  Closure|string  $description  One sentence; a closure is called on every read, so it may translate.
     * @param  Closure(AiTaskStart): void|null  $run  Queues the work and returns.
     * @param  list<string>  $covers  Other tasks whose runs one run of this task spans.
     * @param  bool  $schedulable  Whether the package may start it by itself; false leaves only Run now.
     */
    public function __construct(
        public string $key,
        public string $label,
        private Closure|string $description,
        public ?string $prompt,
        public ?string $model,
        public ?string $switch,
        public AiTaskLimits $limits,
        public AiTaskLimits $caps,
        public ?string $schedule,
        public ?Closure $run,
        public array $covers,
        public bool $schedulable = true,
    ) {}

    public function description(): string
    {
        return $this->description instanceof Closure ? (string) ($this->description)() : $this->description;
    }

    /**
     * The `feature` names whose runs are this task's: its own key and the covered ones.
     *
     * @return list<string>
     */
    public function runKeys(): array
    {
        return array_values(array_unique([$this->key, ...$this->covers]));
    }
}
