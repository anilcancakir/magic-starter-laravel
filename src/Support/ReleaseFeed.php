<?php

namespace AnilcanCakir\MagicStarter\Support;

use AnilcanCakir\MagicStarter\Enums\ReleasePlatform;
use AnilcanCakir\MagicStarter\Http\Resources\AppReleaseResource;
use AnilcanCakir\MagicStarter\Models\AppRelease;
use AnilcanCakir\MagicStarter\Models\ReleaseMinimumBuild;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The cached body of the public releases endpoint.
 *
 * The body is cached under a key that carries a version token, and a release
 * saved or deleted replaces the token rather than deleting the body. A rebuild
 * that read the table before a write and stores its body after the write's
 * observer ran therefore stores it under a token nobody reads any more, so the
 * write cannot be hidden behind the stale body (the race plain cache-aside has).
 * A superseded body expires with the TTL, which is also the backstop for a
 * write that bypasses model events.
 */
final class ReleaseFeed
{
    public const CACHE_KEY = 'magic-starter:releases';

    public const VERSION_KEY = 'magic-starter:releases:version';

    public const TTL_SECONDS = 3600;

    /**
     * The `{data, meta}` body, built once and then served from the cache.
     *
     * `data` is capped by `magic-starter.releases.limit`; `meta.latest_build` is
     * not, because a client compares its own build against every published one.
     *
     * @return array{
     *     data: list<array<string, mixed>>,
     *     meta: array{
     *         latest_build: array{ios: int|null, android: int|null},
     *         minimum_build: array{ios: int|null, android: int|null},
     *     },
     * }
     */
    public static function payload(): array
    {
        // 1. Read the version first, so a write that lands during the rebuild
        //    leaves this body under the version it replaced.
        $key = self::CACHE_KEY . ':' . self::version();

        $body = Cache::remember($key, self::TTL_SECONDS, static fn (): array => [
            'data' => self::releases(),
            'meta' => [
                'latest_build' => self::latestBuilds(),
            ],
        ]);

        // 2. Read the minimum outside the cached body, so a staff or config change applies
        //    on the next request instead of after the TTL.
        $body['meta']['minimum_build'] = self::minimumBuilds();

        return $body;
    }

    /**
     * Retire the cached body: the next read builds a new one from the table.
     *
     * Replaces the version token instead of deleting the body, see the class
     * doc block for why.
     */
    public static function forget(): void
    {
        Cache::forever(self::VERSION_KEY, (string) Str::uuid());
    }

    /**
     * The current version token, minted when the store holds none.
     *
     * A token is random rather than a counter, so a token lost to eviction is
     * never minted again and cannot point back at an old body.
     */
    private static function version(): string
    {
        Cache::add(self::VERSION_KEY, (string) Str::uuid());

        return (string) Cache::get(self::VERSION_KEY);
    }

    /**
     * The newest published releases, as the resource shapes them.
     *
     * @return list<array<string, mixed>>
     */
    private static function releases(): array
    {
        $releases = AppRelease::query()
            ->published()
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->limit((int) config('magic-starter.releases.limit', 50))
            ->get();

        return array_values(AppReleaseResource::collection($releases)->resolve());
    }

    /**
     * The highest build of each platform over every published release, null for a platform none carries.
     *
     * @return array{ios: int|null, android: int|null}
     */
    public static function latestBuilds(): array
    {
        $builds = AppRelease::query()
            ->published()
            ->toBase()
            ->selectRaw('max(ios_build) as ios, max(android_build) as android')
            ->first();

        return [
            'ios' => $builds?->ios === null ? null : (int) $builds->ios,
            'android' => $builds?->android === null ? null : (int) $builds->android,
        ];
    }

    /**
     * The minimum supported build of each platform, null for a platform with none.
     *
     * A row staff stored wins, a null build as "no minimum"; a platform without a row follows
     * `magic-starter.releases.minimum_build`. The server never compares it with a client build.
     *
     * @return array{ios: int|null, android: int|null}
     *
     * @throws InvalidArgumentException when a configured value that applies is not a build number
     * @throws QueryException when the stored minimums exist but cannot be read
     */
    public static function minimumBuilds(): array
    {
        $stored = self::storedMinimumBuilds();
        $minimums = [];

        foreach (ReleasePlatform::cases() as $platform) {
            $key = $platform->value;
            $minimums[$key] = array_key_exists($key, $stored) ? $stored[$key] : self::configuredMinimumBuild($key);
        }

        return $minimums;
    }

    /**
     * The stored minimums keyed by platform, none while the table is not migrated.
     *
     * The read runs in its own transaction, a savepoint when the host already has one open, so
     * a failed read on PostgreSQL does not abort the host's transaction.
     *
     * @return array<string, int|null>
     *
     * @throws QueryException when the table exists but cannot be read
     */
    private static function storedMinimumBuilds(): array
    {
        try {
            return DB::transaction(static fn (): array => ReleaseMinimumBuild::query()
                ->get(['platform', 'build'])
                ->mapWithKeys(static fn (ReleaseMinimumBuild $row): array => [$row->platform->value => $row->build])
                ->all());
        } catch (QueryException $exception) {
            // An application that upgraded and has not migrated yet keeps answering the config values.
            if (Schema::hasTable((new ReleaseMinimumBuild)->getTable())) {
                throw $exception;
            }

            return [];
        }
    }

    /**
     * The configured minimum of one platform.
     *
     * The env value is operator input and arrives as a string, so a string of digits is
     * accepted; the bounds are the ones a release build is stored under.
     *
     * @throws InvalidArgumentException when the configured value is not a build number
     */
    private static function configuredMinimumBuild(string $platform): ?int
    {
        $value = config("magic-starter.releases.minimum_build.{$platform}");

        if ($value === null || $value === '') {
            return null;
        }

        // filter_var checks the range on the digits themselves, so a string past the platform's
        // integer size is rejected instead of saturating to PHP_INT_MAX before the bound check.
        $build = match (true) {
            is_int($value) => $value,
            is_string($value) && ctype_digit($value) => ltrim($value, '0'),
            default => null,
        };
        $build = filter_var($build, FILTER_VALIDATE_INT, [
            'options' => [
                'min_range' => 1,
                'max_range' => 2147483647,
            ],
        ]);

        if ($build === false) {
            throw new InvalidArgumentException(sprintf(
                'magic-starter.releases.minimum_build.%s must be a build number from 1 to 2147483647, got %s.',
                $platform,
                var_export($value, true),
            ));
        }

        return $build;
    }
}
