<?php

namespace AnilcanCakir\MagicStarter\Http\Controllers;

use AnilcanCakir\MagicStarter\Http\Middleware\RequireTokenAbility;
use AnilcanCakir\MagicStarter\Http\Requests\ListAnnouncementsRequest;
use AnilcanCakir\MagicStarter\Http\Resources\AnnouncementResource;
use AnilcanCakir\MagicStarter\Support\AnnouncementFeed;
use Illuminate\Http\JsonResponse;

/**
 * Serves the live announcements to any client, signed in or not.
 *
 * Intentionally without an auth middleware: a client asks before a session
 * exists, and a dead token has to read as no token instead of a 401.
 */
class AnnouncementController
{
    /**
     * The notices live now for the caller, newest first. Never cached, because the answer differs per caller.
     */
    public function index(ListAnnouncementsRequest $request): JsonResponse
    {
        $announcements = AnnouncementFeed::liveFor(RequireTokenAbility::bearer(), $request->platform());

        return AnnouncementResource::collection($announcements)
            ->response()
            ->header('Cache-Control', 'private, no-store');
    }
}
