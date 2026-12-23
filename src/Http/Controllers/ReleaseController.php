<?php

namespace AnilcanCakir\MagicStarter\Http\Controllers;

use AnilcanCakir\MagicStarter\Support\ReleaseFeed;
use Illuminate\Http\JsonResponse;

/**
 * Serves the published app releases to any client, signed in or not.
 *
 * Intentionally unauthenticated: a client reads the release notes, and the
 * latest build it should compare itself against, before a session exists.
 * Drafts never leave; see {@see ReleaseFeed}.
 */
class ReleaseController
{
    /**
     * Return the feed of published releases: the cached `{data, meta.latest_build}` body plus
     * `meta.minimum_build`, which is read on every request: the value staff stored, else config.
     */
    public function index(): JsonResponse
    {
        return response()->json(ReleaseFeed::payload());
    }
}
