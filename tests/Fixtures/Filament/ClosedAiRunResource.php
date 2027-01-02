<?php

namespace AnilcanCakir\MagicStarter\Tests\Fixtures\Filament;

use AnilcanCakir\MagicStarter\Filament\Resources\AiRuns\AiRunResource;

/**
 * A host's run log that some staff may not open at all.
 */
class ClosedAiRunResource extends AiRunResource
{
    public static function canViewAny(): bool
    {
        return false;
    }
}
