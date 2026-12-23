<?php

namespace AnilcanCakir\MagicStarter\Enums;

/**
 * What made a version of a task's model settings, as `ai_model_settings_versions.change` stores it.
 *
 * The values are stored and read back, so a value never changes once shipped.
 */
enum AiModelSettingsChange: string
{
    /** Staff saved settings. */
    case SAVED = 'saved';

    /** Staff brought an earlier version back; `restored_version` names it. */
    case RESTORED = 'restored';

    /** Staff returned the task to its code defaults, so the version holds no settings. */
    case RESET = 'reset';
}
