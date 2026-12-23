<?php

namespace AnilcanCakir\MagicStarter\Support;

use AnilcanCakir\MagicStarter\Models\PersonalAccessToken;
use Illuminate\Database\Eloquent\Model;

/**
 * Whether a stored access token still signs its holder in.
 *
 * A token row outlives its session until something prunes it, so whoever reads
 * one without going through Sanctum's guard asks here.
 */
final class TokenLife
{
    /**
     * The guard's own time limits, and the package's idle one.
     *
     * Mirrors `Laravel\Sanctum\Guard::isValidAccessToken()`, which is protected:
     * the token's `expires_at`, and the age `sanctum.expiration` allows, where 0
     * and null both mean no limit. A callback given to
     * `Sanctum::authenticateAccessTokensUsing()` is not asked, because it may
     * read a request there is none of here.
     *
     * @param  Model  $token  An instance of Sanctum's token model.
     */
    public static function isLive(Model $token): bool
    {
        if ($token->getAttribute('expires_at')?->isPast()) {
            return false;
        }

        $expiration = (int) config('sanctum.expiration');

        if ($expiration > 0 && ! $token->getAttribute('created_at')?->gt(now()->subMinutes($expiration))) {
            return false;
        }

        return ! ($token instanceof PersonalAccessToken && $token->isIdle());
    }
}
