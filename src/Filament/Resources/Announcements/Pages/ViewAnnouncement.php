<?php

namespace AnilcanCakir\MagicStarter\Filament\Resources\Announcements\Pages;

use AnilcanCakir\MagicStarter\Filament\Resources\Announcements\AnnouncementResource;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\SoftDeletingScope;

/**
 * Reads one notice, a withdrawn one included: this page is where its trace stays visible.
 */
class ViewAnnouncement extends ViewRecord
{
    protected static string $resource = AnnouncementResource::class;

    protected function resolveRecord(int|string $key): Model
    {
        return AnnouncementResource::resolveRecordRouteBinding(
            $key,
            static fn (Builder $query): Builder => $query->withoutGlobalScope(SoftDeletingScope::class),
        ) ?? throw (new ModelNotFoundException)->setModel(AnnouncementResource::getModel(), [$key]);
    }
}
