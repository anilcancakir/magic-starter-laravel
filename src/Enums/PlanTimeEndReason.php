<?php

namespace AnilcanCakir\MagicStarter\Enums;

/**
 * How a `billing_plan_time` row ended, as its `end_reason` column stores it.
 *
 * The values are stored and read back, so a value never changes once shipped.
 */
enum PlanTimeEndReason: string
{
    /** The whole time ran. */
    case RAN = 'ran';

    /** A trial a paid subscription or a manual grant replaced. */
    case SUPERSEDED = 'superseded';

    /** An operator took it back. */
    case REVOKED = 'revoked';
}
