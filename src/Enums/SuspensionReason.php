<?php

namespace AnilcanCakir\MagicStarter\Enums;

use AnilcanCakir\MagicStarter\Contracts\DescribesSuspension;

/**
 * The reasons an account is suspended for while the app names none of its own in
 * `magic-starter.suspensions.reasons`.
 *
 * The values are stored on the account and sent to the client, so a value never changes once shipped.
 */
enum SuspensionReason: string implements DescribesSuspension
{
    case SPAM = 'spam';

    /** Harassment, threats or hate towards other people. */
    case ABUSE = 'abuse';

    case IMPERSONATION = 'impersonation';

    /** The account looks taken over, so the suspension protects its owner. */
    case SECURITY = 'security';

    case OTHER = 'other';

    public function label(): string
    {
        return (string) __("magic-starter::suspensions.reasons.{$this->value}.label");
    }

    public function message(): string
    {
        return (string) __("magic-starter::suspensions.reasons.{$this->value}.message");
    }
}
