<?php

namespace AnilcanCakir\MagicStarter\Enums;

/**
 * A client platform an announcement can be limited to, as `announcements.platforms`
 * stores it and as the `platform` query of `GET announcements` names it.
 */
enum AnnouncementPlatform: string
{
    case IOS = 'ios';
    case ANDROID = 'android';
    case WEB = 'web';

    /**
     * The translated, human-readable name of this platform.
     */
    public function label(): string
    {
        return (string) __('magic-starter::admin_misc.announcements.platforms.' . $this->value);
    }
}
