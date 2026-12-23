<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\RemoteSwitches\Pages;

use AnilcanCakir\MagicStarter\Filament\Concerns\WritesThroughContracts;
use AnilcanCakir\MagicStarter\Filament\Resources\RemoteSwitches\RemoteSwitchResource;
use Filament\Resources\Pages\CreateRecord;

class CreateRemoteSwitch extends CreateRecord
{
    use WritesThroughContracts;

    protected static string $resource = RemoteSwitchResource::class;

    protected static bool $canCreateAnother = false;

    protected function getRedirectUrl(): string
    {
        return RemoteSwitchResource::getUrl('index');
    }
}
