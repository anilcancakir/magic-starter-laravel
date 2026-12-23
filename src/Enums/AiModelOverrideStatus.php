<?php

namespace AnilcanCakir\MagicStarter\Enums;

/**
 * How the stored settings of an AI task stand against its registration right now.
 *
 * Derived on every read, never stored; the panel's badge keys and translations
 * follow the values.
 */
enum AiModelOverrideStatus: string
{
    /** The registration accepts every value: the resolver applies it. */
    case CURRENT = 'current';

    /** Staff returned the task to its code defaults, and the row stays for its history. */
    case DEFAULTS = 'defaults';

    /** The registration no longer accepts a value of it, so the code defaults answer. */
    case NOT_APPLIED = 'not_applied';

    /** The host no longer registers the task, so nothing can apply it. */
    case ORPHANED = 'orphaned';

    /**
     * The status in the staff user's language, for a badge.
     */
    public function label(): string
    {
        return (string) __("magic-starter::admin_ai.models.statuses.{$this->value}");
    }

    /**
     * Badge colour: what the resolver applies is green, what needs a person is amber.
     */
    public function color(): string
    {
        return match ($this) {
            self::CURRENT => 'success',
            self::NOT_APPLIED => 'warning',
            self::DEFAULTS, self::ORPHANED => 'gray',
        };
    }
}
