<?php

namespace AnilcanCakir\MagicStarter\Enums;

/**
 * What staff set a remote switch to, as `remote_switches.state` and its history store it.
 *
 * The values are stored and read back, so a value never changes once shipped.
 */
enum RemoteSwitchState: string
{
    /** The capability works for everyone; the same as a switch no one has touched. */
    case ON = 'on';

    /** Off for every caller, whatever its headers say. */
    case OFF = 'off';

    /** Off only for callers that name a chosen platform and, with a range, a build inside it. */
    case OFF_FOR_PLATFORMS = 'off_for_platforms';

    /**
     * The state in the staff user's language.
     */
    public function label(): string
    {
        return (string) __("magic-starter::admin_switches.states.{$this->value}");
    }

    /**
     * Badge colour: a switch that is off for anyone stands out.
     */
    public function color(): string
    {
        return match ($this) {
            self::ON => 'success',
            self::OFF => 'danger',
            self::OFF_FOR_PLATFORMS => 'warning',
        };
    }
}
