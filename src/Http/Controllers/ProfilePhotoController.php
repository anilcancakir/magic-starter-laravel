<?php

namespace AnilcanCakir\MagicStarter\Http\Controllers;

use AnilcanCakir\MagicStarter\Http\Requests\UpdateProfilePhotoRequest;
use AnilcanCakir\MagicStarter\Http\Resources\UserResource;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Support\Photos;
use Illuminate\Http\Request;

/**
 * Handles profile photo upload and deletion.
 */
class ProfilePhotoController
{
    /**
     * Update the authenticated user's profile photo.
     */
    public function update(UpdateProfilePhotoRequest $request): UserResource
    {
        $user = $request->user();
        $disk = MagicStarter::profilePhotoDisk();
        $filesystem = app('filesystem')->disk($disk);

        // Stored first, so a refused photo leaves the one before it.
        $path = Photos::store(
            $request->file('photo'),
            (string) config('magic-starter.profile_photo_path', 'profile-photos'),
            $disk,
        );

        if (! empty($user->profile_photo_path)) {
            $filesystem->delete((string) $user->profile_photo_path);
        }

        $user->forceFill([
            'profile_photo_path' => $path,
        ])->save();

        return new UserResource($user->fresh());
    }

    /**
     * Delete the authenticated user's profile photo.
     */
    public function delete(Request $request): UserResource
    {
        $user = $request->user();
        $filesystem = app('filesystem')->disk(MagicStarter::profilePhotoDisk());

        if (! empty($user->profile_photo_path)) {
            $filesystem->delete((string) $user->profile_photo_path);

            $user->forceFill([
                'profile_photo_path' => null,
            ])->save();
        }

        return new UserResource($user->fresh());
    }
}
