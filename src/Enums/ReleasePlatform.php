<?php

namespace AnilcanCakir\MagicStarter\Enums;

/**
 * A store platform an app ships releases to.
 */
enum ReleasePlatform: string
{
    case IOS = 'ios';

    case ANDROID = 'android';

    /**
     * The platform's brand name, which no locale translates.
     */
    public function label(): string
    {
        return match ($this) {
            self::IOS => 'iOS',
            self::ANDROID => 'Android',
        };
    }
}
