<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Decides who belongs to an audience only the host knows, such as a paid tier.
 *
 * OPTIONAL, and shipped with no binding. It is asked for the keys listed in
 * `magic-starter.announcements.audiences` and never for a built-in audience,
 * once per key and request. With nothing bound, staff cannot pick a host
 * audience and a notice that already has one is hidden. An exception hides the
 * notice too and is logged once per process, so a failing resolver never breaks
 * the feed.
 */
interface ResolvesAnnouncementAudience
{
    /**
     * Whether the caller belongs to the audience.
     *
     * @param  Authenticatable|null  $user  The caller; null without a valid token. A guest account is passed as it is.
     * @param  string  $audience  A key of `magic-starter.announcements.audiences`.
     */
    public function includes(?Authenticatable $user, string $audience): bool;
}
