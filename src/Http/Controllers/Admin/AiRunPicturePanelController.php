<?php

namespace AnilcanCakir\MagicStarter\Http\Controllers\Admin;

use AnilcanCakir\MagicStarter\Filament\MagicStarterPlugin;
use AnilcanCakir\MagicStarter\Models\AiRun;
use Filament\Facades\Filament;
use Filament\Models\Contracts\FilamentUser;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The pictures of an AI run, read by staff from the admin panel.
 *
 * Mounted by the plugin as an authenticated panel route, so the panel session is the read credential; the gate
 * is asked again here so a panel configured without Filament's own `Authenticate` middleware still refuses.
 * The package's resources skip policies, so the run is found through the mounted resource's own query and
 * `canAccess` and `canView`, which is where a host narrows who sees which run. There is no public and no signed url.
 */
class AiRunPicturePanelController
{
    /**
     * Stream one picture of a run to a staff user who may view it; 403 for anyone else, 404 once it is gone.
     */
    public function show(string $run, string $picture): StreamedResponse
    {
        $user = Filament::auth()->user();
        $panel = Filament::getCurrentOrDefaultPanel();

        abort_unless($user instanceof FilamentUser && $panel !== null && $user->canAccessPanel($panel), 403);

        $resource = MagicStarterPlugin::get()->resourceFor('ai_runs');

        abort_if($resource === null, 404);

        $record = $resource::resolveRecordRouteBinding($run);

        abort_unless($record instanceof AiRun, 404);
        abort_unless($resource::canAccess() && $resource::canView($record), 403);

        $entry = collect($record->storedPictures())->firstWhere('id', $picture);

        abort_if($entry === null, 404);

        try {
            $disk = Storage::disk($entry['disk']);
        } catch (InvalidArgumentException $exception) {
            // A disk taken out of the configuration: to staff the picture is gone, the operator hears why.
            report($exception);

            abort(404);
        }

        abort_unless($disk->exists($entry['path']), 404);

        return $disk->response($entry['path'], null, [
            'Content-Type' => $entry['mime'],
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
