<?php

namespace AnilcanCakir\MagicStarter\Support;

use AnilcanCakir\MagicStarter\Enums\AnnouncementPlatform;
use AnilcanCakir\MagicStarter\Models\Announcement;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;

/**
 * The announcements live now for one caller: what `GET announcements` answers, and
 * the way in for an app that serves them from an endpoint of its own.
 *
 * Read from the table on every request, unlike {@see ReleaseFeed}: the answer
 * depends on the caller and the clock, and only the few rows whose window is
 * open are read.
 */
final class AnnouncementFeed
{
    /**
     * Newest first. Without a user, as a guest; without a platform, only the notices meant for every platform.
     *
     * @return Collection<int, Announcement>
     */
    public static function liveFor(?Authenticatable $user, ?AnnouncementPlatform $platform = null): Collection
    {
        // 1. Everything live whose platforms admit the caller.
        $live = Announcement::query()
            ->live()
            ->orderByDesc('starts_at')
            ->orderByDesc('id')
            ->get()
            ->filter(static fn (Announcement $announcement): bool => $announcement->isFor($platform));

        // 2. Each audience is decided once, however many notices share it: a host resolver may query.
        $included = [];

        foreach ($live->pluck('audience')->uniqueStrict() as $audience) {
            $included[$audience] = AnnouncementAudiences::includes($audience, $user);
        }

        return $live
            ->filter(static fn (Announcement $announcement): bool => $included[$announcement->audience])
            ->values();
    }
}
