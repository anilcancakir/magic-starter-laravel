<?php

namespace AnilcanCakir\MagicStarter\Http\Controllers;

use AnilcanCakir\MagicStarter\Http\Controllers\Concerns\FindsRecords;
use AnilcanCakir\MagicStarter\Http\Requests\UpdateTeamPhotoRequest;
use AnilcanCakir\MagicStarter\Http\Resources\TeamResource;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Support\Photos;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Handles team profile photo upload and deletion.
 */
class TeamPhotoController
{
    use FindsRecords;

    /**
     * Update the specified team's profile photo.
     */
    public function update(UpdateTeamPhotoRequest $request, string $team): TeamResource
    {
        $teamModel = $this->findTeam($team);
        Gate::forUser($request->user())->authorize('update', $teamModel);

        $disk = MagicStarter::teamPhotoDisk();
        $filesystem = app('filesystem')->disk($disk);

        // Stored first, so a refused photo leaves the one before it.
        $path = Photos::store(
            $request->file('photo'),
            (string) config('magic-starter.team_photo_path', 'team-photos'),
            $disk,
        );

        if (! empty($teamModel->profile_photo_path)) {
            $filesystem->delete((string) $teamModel->profile_photo_path);
        }

        $teamModel->forceFill([
            'profile_photo_path' => $path,
        ])->save();

        return new TeamResource($teamModel->fresh());
    }

    /**
     * Delete the specified team's profile photo.
     */
    public function delete(Request $request, string $team): TeamResource
    {
        $teamModel = $this->findTeam($team);
        Gate::forUser($request->user())->authorize('update', $teamModel);

        $filesystem = app('filesystem')->disk(MagicStarter::teamPhotoDisk());

        if (! empty($teamModel->profile_photo_path)) {
            $filesystem->delete((string) $teamModel->profile_photo_path);

            $teamModel->forceFill([
                'profile_photo_path' => null,
            ])->save();
        }

        return new TeamResource($teamModel->fresh());
    }

    /**
     * Find a team by its ID.
     */
    private function findTeam(string $id): mixed
    {
        $modelClass = MagicStarter::teamModel();

        return $this->findOrNotFound($modelClass::query(), $id);
    }
}
