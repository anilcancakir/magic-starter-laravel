<?php

namespace AnilcanCakir\MagicStarter\Enums;

/**
 * What a `billing_plan_time` row is, as its `kind` column stores it.
 *
 * The value also prefixes the `plan_product_id` of the entitlement the row
 * writes, so a value never changes once shipped.
 */
enum PlanTimeKind: string
{
    /** The one trial a billable may start without a card or a store. */
    case TRIAL = 'trial';

    /** One month the host application awarded. */
    case EARNED = 'earned';
}
