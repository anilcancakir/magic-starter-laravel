<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\IssuesDeviceCodes;
use AnilcanCakir\MagicStarter\Models\DeviceCode;
use AnilcanCakir\MagicStarter\Support\DeviceCodeConfig;
use AnilcanCakir\MagicStarter\Support\DeviceUserCodes;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Default action for starting a device-code sign-in.
 *
 * The device code is 32 random bytes in unpadded base64url; the user code is drawn again while the unique index
 * refuses it.
 */
class IssueDeviceCode implements IssuesDeviceCodes
{
    /**
     * Draws of a user code before a unique violation is let through as the failure it then is.
     */
    private const ATTEMPTS = 5;

    /**
     * {@inheritDoc}
     */
    public function issue(?string $reportedName, ?string $ip, ?string $userAgent, ?string $country): array
    {
        // 1. A code nobody can approve is worse than no code, so a missing uri fails before anything is stored.
        $verificationUri = config('magic-starter.device_code.verification_uri');

        if (! is_string($verificationUri) || $verificationUri === '') {
            throw new RuntimeException(
                'The device-code sign-in is on but magic-starter.device_code.verification_uri is not set.',
            );
        }

        // 2. Only the hash is stored; the plain code leaves through the answer.
        $deviceCode = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $lifetime = DeviceCodeConfig::codeTtl();
        $interval = DeviceCodeConfig::interval();

        $row = new DeviceCode([
            'device_code_hash' => hash('sha256', $deviceCode),
            'interval' => $interval,
            'issue_ip' => $ip,
            'issue_user_agent' => $userAgent,
            'issue_country' => $country,
            'reported_name' => $reportedName,
            'expires_at' => now()->addSeconds($lifetime),
        ]);

        // 3. Persist under a user code nobody else holds.
        $this->saveWithUniqueUserCode($row);

        $userCode = DeviceUserCodes::display($row->user_code);

        return [
            'device_code' => $deviceCode,
            'user_code' => $userCode,
            'verification_uri' => $verificationUri,
            'verification_uri_complete' => $verificationUri
                . (str_contains($verificationUri, '?') ? '&' : '?')
                . 'code=' . $userCode,
            'expires_in' => $lifetime,
            'interval' => $interval,
        ];
    }

    /**
     * Each save runs in its own transaction (a savepoint inside a caller's), so on PostgreSQL a collision rolls back
     * only that save and the next draw can still write.
     *
     * @throws UniqueConstraintViolationException When every draw collided.
     */
    private function saveWithUniqueUserCode(DeviceCode $row): void
    {
        for ($attempt = 1; ; $attempt++) {
            $row->user_code = DeviceUserCodes::draw();

            try {
                DB::transaction(fn (): bool => $row->save());

                return;
            } catch (UniqueConstraintViolationException $violation) {
                if ($attempt >= self::ATTEMPTS) {
                    throw $violation;
                }
            }
        }
    }
}
