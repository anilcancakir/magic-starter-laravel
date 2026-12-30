<?php

namespace AnilcanCakir\MagicStarter\Enums;

/**
 * What started an AI task.
 */
enum AiTaskTrigger: string
{
    case SCHEDULE = 'schedule';
    case STAFF = 'staff';
}
