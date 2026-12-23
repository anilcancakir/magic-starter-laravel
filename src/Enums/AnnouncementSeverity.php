<?php

namespace AnilcanCakir\MagicStarter\Enums;

/**
 * How strongly a client should present an announcement, as `announcements.severity` stores it.
 */
enum AnnouncementSeverity: string
{
    case INFO = 'info';
    case WARNING = 'warning';

    /**
     * The translated, human-readable name of this severity.
     */
    public function label(): string
    {
        return (string) __('magic-starter::admin_misc.announcements.severities.' . $this->value);
    }
}
