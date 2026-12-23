<?php

namespace AnilcanCakir\MagicStarter\Enums;

/**
 * Where the settings a model call uses came from.
 */
enum AiModelSettingsSource: string
{
    /** The defaults the host registered in its own code. */
    case CODE = 'code';

    /** The settings staff saved in the admin panel. */
    case OVERRIDE = 'override';
}
