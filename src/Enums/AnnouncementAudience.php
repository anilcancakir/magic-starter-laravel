<?php

namespace AnilcanCakir\MagicStarter\Enums;

/**
 * The audiences an announcement can address without the host's help.
 *
 * `announcements.audience` also stores a key the host lists in
 * `magic-starter.announcements.audiences`; such a key is never a case here, and
 * a built-in one wins over a host key of the same name. The values are stored
 * and read back, so a value never changes once shipped.
 */
enum AnnouncementAudience: string
{
    case EVERYONE = 'everyone';

    /** Callers without a valid token, and guest accounts. */
    case GUESTS = 'guests';

    /** Callers signed in to an account that is not a guest one. */
    case SIGNED_IN = 'signed_in';

    public function includes(bool $signedIn): bool
    {
        return match ($this) {
            self::EVERYONE => true,
            self::GUESTS => ! $signedIn,
            self::SIGNED_IN => $signedIn,
        };
    }

    /**
     * The translated, human-readable name of this audience.
     */
    public function label(): string
    {
        return (string) __('magic-starter::admin_misc.announcements.audiences.' . $this->value);
    }
}
