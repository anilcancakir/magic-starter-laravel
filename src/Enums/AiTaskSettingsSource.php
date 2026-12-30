<?php

namespace AnilcanCakir\MagicStarter\Enums;

/**
 * Where an AI task's limits and schedule came from: OVERRIDE once any value of staff applies.
 */
enum AiTaskSettingsSource: string
{
    case CODE = 'code';
    case OVERRIDE = 'override';
}
