<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\StartsAiTasks;
use AnilcanCakir\MagicStarter\Enums\AiTaskRefusal;
use AnilcanCakir\MagicStarter\Enums\AiTaskTrigger;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskRegistry;
use AnilcanCakir\MagicStarter\Support\AiTasks\AiTaskStarter;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * A start by hand: the checks of the starter, and one start of a task per minute.
 */
class StartAiTask implements StartsAiTasks
{
    /** How long after a start by hand the next one is refused. */
    public const COOLDOWN_SECONDS = 60;

    public function __construct(
        private readonly AiTaskRegistry $registry,
        private readonly AiTaskStarter $starter,
    ) {}

    public function start(Authenticatable $actor, string $key): void
    {
        $task = $this->registry->find($key) ?? throw ValidationException::withMessages([
            'key' => __('magic-starter::admin_ai.tasks.refusals.unknown_key'),
        ]);

        $refusal = $this->starter->refusal($task);

        // Claimed only by a start that may happen, so a refused one does not block the next minute.
        if ($refusal === null
            && ! Cache::add("magic-starter:ai-task-manual:{$task->key}", true, self::COOLDOWN_SECONDS)) {
            $refusal = AiTaskRefusal::TOO_SOON;
        }

        $refusal ??= $this->starter->start($task, AiTaskTrigger::STAFF, $actor->getAuthIdentifier());

        if ($refusal !== null) {
            throw ValidationException::withMessages(['key' => $refusal->message()]);
        }
    }
}
