<?php

namespace AnilcanCakir\MagicStarter\Support\RemoteSwitches;

use AnilcanCakir\MagicStarter\Enums\ClientPlatform;
use Illuminate\Http\Request;

/**
 * What a caller says about its own app: the platform and the build number.
 *
 * Both come from request headers and are untrusted. A caller can send any value, so a rule that
 * reads them is a rollout tool, never a security boundary. A header that is missing, unknown or
 * malformed, or sent more than once, is null here, and only a rule for all clients applies to such
 * a caller.
 */
final readonly class ClientContext
{
    /** `ios`, `android` or `web`, exactly as written. */
    public const PLATFORM_HEADER = 'X-Client-Platform';

    /** A whole number from 1 to {@see self::MAX_BUILD}, digits only. */
    public const BUILD_HEADER = 'X-Client-Build';

    /** PostgreSQL stores an unsignedInteger as a signed integer. */
    public const MAX_BUILD = 2147483647;

    public function __construct(
        public ?ClientPlatform $platform,
        public ?int $build,
    ) {}

    public static function fromRequest(Request $request): self
    {
        return new self(
            platform: ClientPlatform::tryFrom(self::soleValue($request, self::PLATFORM_HEADER)),
            build: self::parseBuild(self::soleValue($request, self::BUILD_HEADER)),
        );
    }

    /**
     * The header's value, or an empty string unless it was sent exactly once.
     */
    private static function soleValue(Request $request, string $header): string
    {
        $values = $request->headers->all($header);

        return count($values) === 1 ? (string) $values[0] : '';
    }

    /**
     * The length is bounded before the cast, so a longer number cannot saturate into the range.
     */
    private static function parseBuild(string $value): ?int
    {
        if (preg_match('/\A[1-9][0-9]{0,9}\z/', $value) !== 1) {
            return null;
        }

        $build = (int) $value;

        return $build <= self::MAX_BUILD ? $build : null;
    }
}
