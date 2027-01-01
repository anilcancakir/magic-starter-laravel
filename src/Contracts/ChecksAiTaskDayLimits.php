<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use InvalidArgumentException;

/**
 * Whether a registered AI task has used up its day, asked by the application before a call: the package
 * enforces no limit by itself.
 *
 * A contract of its own, so that a {@see ResolvesAiTaskSettings} of the host's keeps working without it. The
 * package's answer reads its own resolver: a host that binds another one binds this beside it.
 */
interface ChecksAiTaskDayLimits
{
    /**
     * True once what the task's runs cost since midnight UTC has reached its `maxDayCostUsd`, as
     * {@see ResolvesAiTaskSettings::spentToday()} counts it. False without such a limit, and false while the
     * spend is not recorded (the ai-runs feature off, or its table missing), so the limit holds only with the
     * run log. A run counts once it has finished: what an open one will cost is not in it.
     *
     * A database failure while the spend is summed propagates, as it does from `spentToday()`. One that already
     * stops the first check for the table is reported and counts as a missing table, so the answer is false.
     *
     * @throws InvalidArgumentException When no task is defined under the key.
     */
    public function isPastDayLimit(string $key): bool;
}
