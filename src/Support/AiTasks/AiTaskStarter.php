<?php

namespace AnilcanCakir\MagicStarter\Support\AiTasks;

use AnilcanCakir\MagicStarter\Enums\AiTaskRefusal;
use AnilcanCakir\MagicStarter\Enums\AiTaskTrigger;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\RemoteSwitches;

/**
 * The one way a task is started, by the schedule and by hand: it asks on the server whether the task may
 * start, then calls its `run`.
 *
 * Open runs are never a reason to refuse: previews and other people's runs log under the same name, and
 * nothing is logged between the dispatch and the first call. Overlap is the queued job's own concern.
 */
class AiTaskStarter
{
    public function __construct(
        private readonly AiTaskRegistry $registry,
        private readonly RemoteSwitches $switches,
    ) {}

    /**
     * Why the task cannot start, or null when it can. A switch is judged by its all-clients rule, because a
     * start has no client.
     */
    public function refusal(AiTaskDefinition $task): ?AiTaskRefusal
    {
        return match (true) {
            $this->registry->faults($task) !== [] => AiTaskRefusal::FAULTY,
            $task->run === null => AiTaskRefusal::NO_RUN,
            $task->switch !== null && ! $this->switches->isOn($task->switch, null) => AiTaskRefusal::SWITCHED_OFF,
            default => null,
        };
    }

    /**
     * Call the task's `run`, unless {@see self::refusal()} answers one.
     */
    public function start(
        AiTaskDefinition $task,
        AiTaskTrigger $trigger,
        int|string|null $startedBy = null,
    ): ?AiTaskRefusal {
        $refusal = $this->refusal($task);

        if ($refusal !== null || $task->run === null) {
            return $refusal;
        }

        ($task->run)(new AiTaskStart($task->key, $trigger, $startedBy));

        return null;
    }
}
