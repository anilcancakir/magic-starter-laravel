<?php

namespace AnilcanCakir\MagicStarter\Enums;

/**
 * Where a device-code sign-in stands, as `device_codes.status` stores it.
 *
 * The values are stored and read back, so a value never changes once shipped.
 */
enum DeviceCodeStatus: string
{
    /** Waiting for a person's decision. */
    case PENDING = 'pending';

    /** Approved; the next poll mints the token. */
    case APPROVED = 'approved';

    /** Denied by the person; the device's poll answers `access_denied`. */
    case DENIED = 'denied';

    /** The token was minted; every later poll answers `expired_token`. */
    case CONSUMED = 'consumed';
}
