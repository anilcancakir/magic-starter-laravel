<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\CreatesAnnouncements;
use AnilcanCakir\MagicStarter\Enums\AnnouncementPlatform;
use AnilcanCakir\MagicStarter\Enums\AnnouncementSeverity;
use AnilcanCakir\MagicStarter\Models\Announcement;
use AnilcanCakir\MagicStarter\Support\AnnouncementAudiences;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Default announcement creation action.
 *
 * Also owns the rules and the normalisation {@see UpdateAnnouncement} shares.
 */
class CreateAnnouncement implements CreatesAnnouncements
{
    /**
     * Validate and create an announcement.
     *
     * @param  Authenticatable  $user  The staff user creating the announcement.
     * @param  array<string, mixed>  $input  The announcement data.
     * @return Model The created announcement.
     *
     * @throws ValidationException Also when a model event of the app stopped the write.
     */
    public function create(Authenticatable $user, array $input): Model
    {
        $actor = Announcement::actorKey($user);
        $attributes = [
            ...$this->attributes($input),
            'created_by' => $actor,
            'updated_by' => $actor,
        ];

        return DB::transaction(static function () use ($user, $attributes): Announcement {
            $announcement = Announcement::query()->create($attributes);

            if (! $announcement->exists) {
                throw ValidationException::withMessages([
                    'announcement' => __('magic-starter::admin_misc.announcements.stopped'),
                ]);
            }

            $announcement->recordChange($user, null);

            return $announcement;
        });
    }

    /**
     * Validate the input and shape it into the attributes an announcement stores.
     *
     * The severity and the platforms may arrive as strings or as enum instances,
     * because a panel select hands over the instance.
     *
     * @param  array<string, mixed>  $input  The announcement data.
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function attributes(array $input): array
    {
        // 1. The default locale is required, the other supported ones are optional, any other is refused.
        $defaultLocale = (string) config('magic-starter.defaults.locale');
        $locales = Announcement::locales();
        $textRules = [];

        foreach ($locales as $locale) {
            $presence = $locale === $defaultLocale ? 'required' : 'nullable';
            $textRules['title.' . $locale] = [$presence, 'string', 'max:' . Announcement::TITLE_MAX_LENGTH];
            $textRules['body.' . $locale] = [$presence, 'string', 'max:' . Announcement::BODY_MAX_LENGTH];
        }

        $validated = Validator::make($input, [
            'title' => ['required', 'array:' . implode(',', $locales)],
            'body' => ['required', 'array:' . implode(',', $locales)],
            ...$textRules,
            'severity' => ['required', Rule::enum(AnnouncementSeverity::class)],
            'audience' => ['required', 'string', 'max:64', Rule::in(array_keys(AnnouncementAudiences::options()))],
            'platforms' => ['nullable', 'array', 'max:' . count(AnnouncementPlatform::cases())],
            'platforms.*' => ['required', Rule::enum(AnnouncementPlatform::class)],
            'dismissible' => ['required', 'boolean'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
        ])->validate();

        // 2. Drop the locales left blank, and store an empty platform list as no filter.
        return [
            'title' => array_filter($validated['title'], filled(...)),
            'body' => array_filter($validated['body'], filled(...)),
            'severity' => $validated['severity'],
            'audience' => $validated['audience'],
            'platforms' => $this->platforms($validated['platforms'] ?? []) ?: null,
            'dismissible' => (bool) $validated['dismissible'],
            'starts_at' => $validated['starts_at'],
            'ends_at' => $validated['ends_at'],
        ];
    }

    /**
     * @param  array<int, AnnouncementPlatform|string>  $platforms
     * @return list<string>
     */
    protected function platforms(array $platforms): array
    {
        return array_values(array_unique(array_map(
            static fn (AnnouncementPlatform|string $platform): string => $platform instanceof AnnouncementPlatform
                ? $platform->value
                : $platform,
            $platforms,
        )));
    }
}
