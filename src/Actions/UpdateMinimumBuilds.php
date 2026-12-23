<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\UpdatesMinimumBuilds;
use AnilcanCakir\MagicStarter\Enums\ReleasePlatform;
use AnilcanCakir\MagicStarter\Models\ReleaseMinimumBuild;
use AnilcanCakir\MagicStarter\Models\ReleaseMinimumBuildChange;
use AnilcanCakir\MagicStarter\Support\ReleaseFeed;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Default minimum build update action.
 *
 * A new minimum above the latest published build of its platform is refused, because every
 * installed app would be told to update to a build no store has; a platform with no published
 * build therefore accepts no minimum. Only a changed value is held to that bound, so one that
 * fell above it (a release withdrawn since) does not block a change to the other platform.
 */
class UpdateMinimumBuilds implements UpdatesMinimumBuilds
{
    /**
     * Validate and store the minimum builds, recording each change.
     *
     * @param  Authenticatable  $user  The staff user setting the minimums.
     * @param  array<string, mixed>  $input  `ios` and `android`, see the contract.
     *
     * @throws ValidationException
     */
    public function update(Authenticatable $user, array $input): void
    {
        // 1. A platform left out keeps its value; the bounds are the ones a release build is stored under.
        $rules = [];

        foreach (ReleasePlatform::cases() as $platform) {
            $rules[$platform->value] = ['sometimes', 'nullable', 'integer', 'min:1', 'max:2147483647'];
        }

        $validated = Validator::make($input, $rules)->validate();

        // 2. One save at a time, so each records the value it really replaced; a cache lock holds
        //    even while the table has no row to lock.
        Cache::lock('magic-starter.minimum-builds.lock', 10)->block(10, fn () => DB::transaction(
            function () use ($user, $validated): void {
                // 3. A host transaction commits after the cache lock is gone; the row locks last until then.
                ReleaseMinimumBuild::query()->lockForUpdate()->get();

                // 4. Refuse the whole input before anything is written.
                $current = ReleaseFeed::minimumBuilds();
                $changes = $this->changes($validated, $current);
                $this->refuseAboveLatest($changes);

                // 5. The value and its history are written together.
                foreach ($changes as $key => $build) {
                    ReleaseMinimumBuild::query()->updateOrCreate(
                        ['platform' => $key],
                        [
                            'build' => $build,
                            'updated_by' => $user->getAuthIdentifier(),
                        ],
                    );

                    ReleaseMinimumBuildChange::query()->create([
                        'platform' => $key,
                        'old' => $current[$key],
                        'new' => $build,
                        'changed_by' => $user->getAuthIdentifier(),
                    ]);
                }
            },
        ));
    }

    /**
     * The submitted minimums that differ from the ones clients read now.
     *
     * @param  array<string, mixed>  $validated
     * @param  array{ios: int|null, android: int|null}  $current
     * @return array<string, int|null>
     */
    private function changes(array $validated, array $current): array
    {
        $changes = [];

        foreach ($validated as $key => $value) {
            $build = blank($value) ? null : (int) $value;

            if ($build !== $current[$key]) {
                $changes[$key] = $build;
            }
        }

        return $changes;
    }

    /**
     * @param  array<string, int|null>  $changes
     *
     * @throws ValidationException
     */
    private function refuseAboveLatest(array $changes): void
    {
        $latest = ReleaseFeed::latestBuilds();
        $errors = [];

        foreach ($changes as $key => $build) {
            if ($build === null || ($latest[$key] !== null && $build <= $latest[$key])) {
                continue;
            }

            $errors[$key] = Lang::get(
                'magic-starter::admin_misc.releases.minimum_builds.refusals.'
                    . ($latest[$key] === null ? 'no_published_build' : 'above_latest'),
                [
                    'platform' => ReleasePlatform::from($key)->label(),
                    'latest' => (string) $latest[$key],
                ],
            );
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
