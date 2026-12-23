<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\RemoteSwitches\Pages;

use AnilcanCakir\MagicStarter\Filament\Concerns\WritesThroughContracts;
use AnilcanCakir\MagicStarter\Filament\Resources\RemoteSwitches\RemoteSwitchResource;
use AnilcanCakir\MagicStarter\Models\RemoteSwitch;
use Filament\Resources\Pages\EditRecord;

class EditRemoteSwitch extends EditRecord
{
    use WritesThroughContracts;

    protected static string $resource = RemoteSwitchResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var RemoteSwitch $record */
        $record = $this->getRecord();
        $data['loaded_rule_hash'] = $record->rule()->hash();

        return $data;
    }

    /**
     * Back to the list: the contract answers a fresh model, so this page and its history tab would
     * keep showing the state before the save.
     */
    protected function getRedirectUrl(): string
    {
        return RemoteSwitchResource::getUrl('index');
    }
}
