<?php

namespace AnilcanCakir\MagicStarter\Contracts;

/**
 * What a {@see RecordsAiRuns} implementation adds when it can take an open run back.
 *
 * A contract of its own, so that a recorder of the host's keeps working without it. The package
 * discards the run of a prompt preview the host refused; under a recorder that lacks this contract it
 * closes that run as failed instead.
 */
interface DiscardsAiRuns
{
    /**
     * Remove a run whose call was never made. A null key is a no-op, and a failure never throws, on the
     * terms of {@see RecordsAiRuns}.
     *
     * @param  int|string|null  $run  The key `start()` answered.
     */
    public function discard(int|string|null $run): void;
}
