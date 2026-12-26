<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\CreatesAppReleases;
use AnilcanCakir\MagicStarter\Enums\ReleaseItemType;
use AnilcanCakir\MagicStarter\Enums\ReleaseStatus;
use AnilcanCakir\MagicStarter\Models\AppRelease;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Default app release creation action.
 *
 * Also owns the rules and the normalisation {@see UpdateAppRelease} shares.
 */
class CreateAppRelease implements CreatesAppReleases
{
    /**
     * Validate and create an app release.
     *
     * @param  Authenticatable  $user  The staff user creating the release.
     * @param  array<string, mixed>  $input  The release data.
     * @return Model The created release.
     *
     * @throws ValidationException
     */
    public function create(Authenticatable $user, array $input): Model
    {
        return AppRelease::query()->create($this->attributes($input));
    }

    /**
     * Whether a release saved with this status needs a text for every supported locale on every item.
     *
     * True only with `magic-starter.releases.require_all_locales` on and for a status clients read; a
     * draft keeps its gaps. The panel form asks the same question to mark its fields.
     *
     * @param  mixed  $status  The status as it arrived: a string, a {@see ReleaseStatus} or nothing.
     */
    public static function requiresEveryLocale(mixed $status): bool
    {
        return (bool) config('magic-starter.releases.require_all_locales', false)
            && ($status === ReleaseStatus::PUBLISHED || $status === ReleaseStatus::PUBLISHED->value);
    }

    /**
     * Validate the input and shape it into the attributes a release stores.
     *
     * Item types and the status may arrive as strings or as enum instances, because
     * a panel select hands over the instance; `Rule::enum` accepts both, where
     * `string` and `in:` would not.
     *
     * @param  array<string, mixed>  $input  The release data.
     * @param  Model|null  $ignoring  The release being updated, so its own version is not a duplicate.
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function attributes(array $input, ?Model $ignoring = null): array
    {
        // 1. Validate the default locale (required) and every other supported one that was sent, or all of
        //    them where the status asks for it. A null is a locale nobody typed in, which is what the panel
        //    form sends for one, so it counts as not sent.
        $optional = static::requiresEveryLocale($input['status'] ?? null) ? [] : ['sometimes'];
        $defaultLocale = (string) config('magic-starter.defaults.locale');
        $textRules = ['items.*.text.' . $defaultLocale => ['required', 'string', 'max:500']];

        foreach ((array) config('magic-starter.supported_locales') as $locale) {
            $textRules['items.*.text.' . $locale] ??= [...$optional, 'required', 'string', 'max:500'];
        }

        $input = $this->withoutNullTexts($input);

        $validated = Validator::make($input, [
            'version' => [
                'required',
                'string',
                'max:32',
                'regex:/^\d+\.\d+\.\d+$/',
                Rule::unique(AppRelease::class, 'version')->ignore($ignoring?->getKey()),
            ],
            'status' => ['required', Rule::enum(ReleaseStatus::class)],
            'published_at' => ['nullable', 'date', 'before_or_equal:now'],
            // PostgreSQL stores an unsignedInteger as a signed integer.
            'ios_build' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
            'android_build' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.type' => ['required', Rule::enum(ReleaseItemType::class)],
            ...$textRules,
        ])->validate();

        // 2. Store the backed value of each type.
        $items = array_map(fn (array $item): array => [
            'type' => $item['type'] instanceof ReleaseItemType ? $item['type']->value : $item['type'],
            'text' => $item['text'],
        ], array_values($validated['items']));

        // 3. A release published without a date goes live now.
        $status = $validated['status'] instanceof ReleaseStatus
            ? $validated['status']
            : ReleaseStatus::from($validated['status']);
        $publishedAt = Arr::get($validated, 'published_at');

        if ($status === ReleaseStatus::PUBLISHED && blank($publishedAt)) {
            $publishedAt = now();
        }

        return [
            'version' => $validated['version'],
            'status' => $status,
            'published_at' => $publishedAt,
            'ios_build' => Arr::get($validated, 'ios_build'),
            'android_build' => Arr::get($validated, 'android_build'),
            'items' => $items,
        ];
    }

    /**
     * The input without the item texts that are null. Anything of another shape is left for the rules to refuse.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function withoutNullTexts(array $input): array
    {
        if (! is_array($input['items'] ?? null)) {
            return $input;
        }

        $input['items'] = array_map(function (mixed $item): mixed {
            if (is_array($item) && is_array($item['text'] ?? null)) {
                $item['text'] = array_filter($item['text'], fn (mixed $text): bool => $text !== null);
            }

            return $item;
        }, $input['items']);

        return $input;
    }
}
