<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\Announcements\Pages;

use AnilcanCakir\MagicStarter\Filament\Concerns\WritesThroughContracts;
use AnilcanCakir\MagicStarter\Filament\Resources\Announcements\AnnouncementResource;
use Filament\Resources\Pages\CreateRecord;

class CreateAnnouncement extends CreateRecord
{
    use WritesThroughContracts;

    protected static string $resource = AnnouncementResource::class;
}
