<?php

namespace AnilcanCakir\MagicStarter\Enums;

/**
 * The platform a client names in the `X-Client-Platform` header.
 *
 * The values are the header's wire format and are stored in switch rules, so a
 * value never changes once shipped.
 */
enum ClientPlatform: string
{
    case IOS = 'ios';

    case ANDROID = 'android';

    case WEB = 'web';

    /**
     * The platform's name for staff.
     */
    public function label(): string
    {
        return (string) __("magic-starter::admin_switches.platforms.{$this->value}");
    }
}
