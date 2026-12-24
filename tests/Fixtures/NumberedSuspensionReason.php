<?php

namespace AnilcanCakir\MagicStarter\Tests\Fixtures;

use AnilcanCakir\MagicStarter\Contracts\DescribesSuspension;

/**
 * An app's own reasons, keyed by integers.
 */
enum NumberedSuspensionReason: int implements DescribesSuspension
{
    case HOUSE_RULES = 7;

    public function label(): string
    {
        return 'House rules';
    }

    public function message(): string
    {
        return 'You broke the rules of the kitchen.';
    }
}
