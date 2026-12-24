<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use AnilcanCakir\MagicStarter\Models\DeviceCode;
use AnilcanCakir\MagicStarter\Support\NetworkAddress;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Model;

/**
 * Contract for a signed-in person's decision on a device code (RFC 8628 section 3.3), found by its user code.
 *
 * Only a pending, unexpired code can be read or decided. Every other code, unknown, expired, already decided or spent,
 * answers the same {@see self::INVALID_CODE}, so the approver endpoints are no oracle for which codes exist. Who may
 * decide is the caller's to judge before it calls.
 */
interface ApprovesDeviceCodes
{
    // The default action reads a code by `magic-starter.device_code.user_code`, so with an unusable shape there every
    // method below throws a RuntimeException.

    public const INVALID_CODE = 'invalid_code';

    /**
     * The code arrived through a link from another network than the device's, so it was never read off the screen.
     */
    public const CODE_MUST_BE_TYPED = 'code_must_be_typed';

    /**
     * The pending, unexpired code a person typed or followed, in any case and with any separator; no side effect.
     */
    public function find(string $userCode): ?DeviceCode;

    /**
     * Bind the code to the approving user, so the device's next poll mints that user's token.
     *
     * The row is locked from the read to the write, so two decisions on one code are judged one after the other and
     * only the first lands. A code that came through a link (`$typed` false) approves only from the network that issued
     * it; one the person typed approves from anywhere, since typing it proves they read it off the device.
     *
     * @param  string|null  $ip  The approver's source address, compared with the issuing one by {@see NetworkAddress}.
     * @return string|null Null once approved, else {@see self::INVALID_CODE} or {@see self::CODE_MUST_BE_TYPED}.
     *
     * @throws AuthenticationException When the approver's account was claimed or reset while this ran.
     */
    public function approve(Model $user, string $userCode, bool $typed, ?string $ip): ?string;

    /**
     * Refuse the code for good; the device's next poll answers `access_denied`.
     *
     * @return bool False when no pending, unexpired code matched.
     *
     * @throws AuthenticationException When the approver's account was claimed or reset while this ran.
     */
    public function deny(Model $user, string $userCode): bool;
}
