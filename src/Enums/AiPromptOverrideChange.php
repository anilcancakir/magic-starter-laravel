<?php

namespace AnilcanCakir\MagicStarter\Enums;

/**
 * What made a version of a prompt override, as `ai_prompt_override_versions.change` stores it.
 *
 * The values are stored and read back, so a value never changes once shipped.
 */
enum AiPromptOverrideChange: string
{
    /** Staff saved the body; a restore is a save too. */
    case SAVED = 'saved';

    /** Staff removed the override, so the prompt answers its code default. The row holds the body it had. */
    case REMOVED = 'removed';
}
