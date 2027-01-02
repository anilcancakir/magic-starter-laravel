<?php

namespace AnilcanCakir\MagicStarter\Filament\Infolists;

use Filament\Infolists\Components\ViewEntry;

/**
 * The pictures of an AI run as thumbnails grouped by side.
 *
 * Its state is a map of side (`input`, `output`) to a list of pictures, each with `url`, `label` and `size`.
 */
class AiRunPicturesEntry extends ViewEntry
{
    protected string $view = 'magic-starter::filament.ai-run-pictures';
}
