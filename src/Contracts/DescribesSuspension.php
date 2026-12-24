<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use BackedEnum;

/**
 * Contract for the backed enum that holds the reasons an account is suspended for, named in
 * `magic-starter.suspensions.reasons`.
 *
 * The case's value is stored on the account and sent to the client as `reason`, so a value never
 * changes once shipped. An account whose stored reason left the enum stays suspended and is given a
 * general sentence.
 */
interface DescribesSuspension extends BackedEnum
{
    /**
     * The reason as staff read it in the admin panel, in the current locale.
     */
    public function label(): string;

    /**
     * The sentence the suspended person is given, in the current locale.
     */
    public function message(): string;
}
