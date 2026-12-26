<?php

namespace AnilcanCakir\MagicStarter\Enums;

/**
 * What asking for a local trial came to.
 */
enum LocalTrialOutcome: string
{
    case STARTED = 'started';

    /** The billable had its one local trial already; nothing changed. */
    case ALREADY_USED = 'already_used';

    /** A subscription, a grant or earned time is running; the trial is not used up. */
    case PLAN_ACTIVE = 'plan_active';
}
