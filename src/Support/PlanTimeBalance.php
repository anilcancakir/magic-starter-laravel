<?php

namespace AnilcanCakir\MagicStarter\Support;

/**
 * A billable's earned months, counted now.
 */
final readonly class PlanTimeBalance
{
    /**
     * @param  int  $waiting  months not started, one a subscription interrupted included
     * @param  int  $running  0 or 1
     * @param  int  $ran  months that ran to their end
     */
    public function __construct(
        public int $waiting,
        public int $running,
        public int $ran,
    ) {}
}
