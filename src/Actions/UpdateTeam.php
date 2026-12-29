<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\UpdatesTeams;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Support\Photos;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Default team update action with optional photo upload.
 */
class UpdateTeam implements UpdatesTeams
{
    /**
     * Validate and update the given team.
     *
     * @param  Authenticatable  $user  The user performing the update.
     * @param  Model  $team  The team to update.
     * @param  array<string, mixed>  $input  The update data.
     *
     * @throws ValidationException
     */
    public function update(Authenticatable $user, Model $team, array $input): void
    {
        $validated = Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'photo' => ['nullable', 'file', 'image', 'max:1024'],
        ])->validate();

        $photo = Arr::get($validated, 'photo');
        $disk = MagicStarter::teamPhotoDisk();

        // 1. Store the photo first, so a refused one changes nothing.
        $path = $photo === null ? null : Photos::store(
            $photo,
            (string) config('magic-starter.team_photo_path', 'team-photos'),
            $disk,
        );

        $team->update([
            'name' => $validated['name'],
        ]);

        // 2. Swap it for the one before it.
        if ($path !== null) {
            if (! empty($team->profile_photo_path)) {
                Storage::disk($disk)->delete((string) $team->profile_photo_path);
            }

            $team->forceFill([
                'profile_photo_path' => $path,
            ])->save();
        }
    }
}
