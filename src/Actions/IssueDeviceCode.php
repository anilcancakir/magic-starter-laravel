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
     * What a configured `verification_uri_complete` holds where the code goes.
     */
    private const PLACE_OF_CODE = '{code}';

    /**
     * {@inheritDoc}
     */
    public function issue(?string $reportedName, ?string $ip, ?string $userAgent, ?string $country): array
    {
        // 1. A code nobody can approve is worse than no code, so an unusable uri fails before anything is stored.
        $verificationUri = config('magic-starter.device_code.verification_uri');

        if (! is_string($verificationUri) || $verificationUri === '') {
            throw new RuntimeException(
                'The device-code sign-in is on but magic-starter.device_code.verification_uri is not set.',
            );
        }

        $completeUri = $this->completeUri();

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
            'verification_uri_complete' => $completeUri === null
                ? $this->withCodeInQuery($verificationUri, $userCode)
                : str_replace(self::PLACE_OF_CODE, $userCode, $completeUri),
            'expires_in' => $lifetime,
            'interval' => $interval,
        ];
    }

    private function withCodeInQuery(string $uri, string $userCode): string
    {
        $address = explode('#', $uri, 2)[0];
        $separator = str_contains($address, '?') ? '&' : '?';

        return $address . $separator . 'code=' . $userCode . substr($uri, strlen($address));
    }

    /**
     * The host's own address for the QR code, with {@see PLACE_OF_CODE} still in it, or null for the verification uri
     * with the code in its query.
     *
     * @throws RuntimeException When it has no place for the code.
     */
    private function completeUri(): ?string
    {
        $configured = config('magic-starter.device_code.verification_uri_complete');

        if ($configured === null || $configured === '') {
            return null;
        }

        if (! is_string($configured) || ! str_contains($configured, self::PLACE_OF_CODE)) {
            throw new RuntimeException(
                'magic-starter.device_code.verification_uri_complete has to hold ' . self::PLACE_OF_CODE
                . '. In an .env file an address with a # in it stands in quotes, or the # starts a comment.',
            );
        }

        return $configured;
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
