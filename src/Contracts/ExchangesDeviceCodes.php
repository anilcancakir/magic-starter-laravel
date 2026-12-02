<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use Closure;
use Illuminate\Database\Eloquent\Model;

/**
 * Contract for judging a device's poll of its device code (RFC 8628 section 3.4) and minting its token once.
 */
interface ExchangesDeviceCodes
{
    /**
     * Nobody has decided the code yet; poll again after the interval.
     */
    public const AUTHORIZATION_PENDING = 'authorization_pending';

    /**
     * Polled before the interval had passed; the stored interval has grown.
     */
    public const SLOW_DOWN = 'slow_down';

    public const ACCESS_DENIED = 'access_denied';

    /**
     * The code is unknown, past its lifetime, or already traded for its token.
     */
    public const EXPIRED_TOKEN = 'expired_token';

    /**
     * Judge one poll and, when the code is approved, mint its token and spend the code.
     *
     * The code's row is locked for the whole decision, so two polls of one code are judged one after the other:
     * the slow-down clock never interleaves and only one poll mints. An unknown, expired and spent code answer the
     * same {@see self::EXPIRED_TOKEN}, so the poll is no oracle for which codes exist.
     *
     * @param  Closure(Model, string, list<string>, int): string  $mint  Issues the token for the user under the given
     *                                                                   name, abilities and lifetime in minutes, and
     *                                                                   returns its plain text, `<id>|<secret>`.
     * @return array{user: Model, token: string}|string The user and the plain-text token, or one of the error codes.
     */
    public function exchange(string $deviceCode, Closure $mint): array|string;
}
