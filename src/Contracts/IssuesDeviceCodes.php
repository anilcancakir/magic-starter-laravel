<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use Illuminate\Database\UniqueConstraintViolationException;
use RuntimeException;

/**
 * Contract for starting a device-code sign-in (RFC 8628 section 3.2) for a device nobody is signed in on.
 */
interface IssuesDeviceCodes
{
    /**
     * Open a pending device code and answer what the device shows and polls with.
     *
     * The device code leaves through the return value alone; only its sha256 hex is stored.
     *
     * @param  string|null  $reportedName  The name the device gave itself, at most 60 characters.
     * @param  string|null  $country  ISO 3166-1 alpha-2 of the calling address, when the edge resolved one.
     * @return array{
     *     device_code: string,
     *     user_code: string,
     *     verification_uri: string,
     *     verification_uri_complete: string,
     *     expires_in: int,
     *     interval: int,
     * } `user_code` in its display form (`XXXX-XXXX` as shipped); `expires_in` and `interval` in seconds.
     *
     * @throws RuntimeException When `magic-starter.device_code` holds no `verification_uri`, a
     *                          `verification_uri_complete` with no `{code}` in it, or an unusable `user_code`.
     * @throws UniqueConstraintViolationException When every user code drawn collided.
     */
    public function issue(?string $reportedName, ?string $ip, ?string $userAgent, ?string $country): array;
}
