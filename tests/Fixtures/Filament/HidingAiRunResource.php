<?php

namespace AnilcanCakir\MagicStarter\Tests\Fixtures\Filament;

use AnilcanCakir\MagicStarter\Filament\Resources\AiRuns\AiRunResource;
use Illuminate\Database\Eloquent\Model;

/**
 * A host's run log that lets nobody open a run.
 */
class HidingAiRunResource extends AiRunResource
{
    public static function canView(Model $record): bool
    {
        return false;
    }
}
