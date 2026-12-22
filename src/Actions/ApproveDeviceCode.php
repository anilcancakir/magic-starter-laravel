<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\ApprovesDeviceCodes;
use AnilcanCakir\MagicStarter\Enums\DeviceCodeStatus;
use AnilcanCakir\MagicStarter\Models\DeviceCode;
use AnilcanCakir\MagicStarter\Support\DeviceUserCodes;
use AnilcanCakir\MagicStarter\Support\NetworkAddress;
use AnilcanCakir\MagicStarter\Support\SignInStamp;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Default action for a signed-in person's decision on a device code.
 */
class ApproveDeviceCode implements ApprovesDeviceCodes
{
    /**
     * {@inheritDoc}
     */
    public function find(string $userCode): ?DeviceCode
    {
        return $this->decidable($userCode)->first();
    }

    /**
     * {@inheritDoc}
     */
    public function approve(Model $user, string $userCode, bool $typed, ?string $ip): ?string
    {
        return SignInStamp::guard($user, function () use ($user, $userCode, $typed, $ip): ?string {
            $row = $this->decidable($userCode)->lockForUpdate()->first();

            if (! $this->stillDecidable($row)) {
                return self::INVALID_CODE;
            }

            // A forwarded link must not sign a stranger's device into this account.
            if (! $typed && ! NetworkAddress::sameNetwork($ip, $row->issue_ip)) {
                return self::CODE_MUST_BE_TYPED;
            }

            $row->forceFill([
                'status' => DeviceCodeStatus::APPROVED,
                'user_id' => $user->getKey(),
                'approved_at' => now(),
            ])->save();

            return null;
        });
    }

    /**
     * {@inheritDoc}
     */
    public function deny(Model $user, string $userCode): bool
    {
        return SignInStamp::guard($user, function () use ($user, $userCode): bool {
            $row = $this->decidable($userCode)->lockForUpdate()->first();

            if (! $this->stillDecidable($row)) {
                return false;
            }

            $row->forceFill([
                'status' => DeviceCodeStatus::DENIED,
                'user_id' => $user->getKey(),
            ])->save();

            return true;
        });
    }

    /**
     * The query's `expires_at` bound is the clock before the lock wait, so the locked row is judged again on the
     * clock after it: a decision must not land on a code that expired, or was decided, while it waited.
     *
     * @phpstan-assert-if-true DeviceCode $row
     */
    private function stillDecidable(?DeviceCode $row): bool
    {
        return $row !== null && $row->status === DeviceCodeStatus::PENDING && $row->expires_at->isFuture();
    }

    /**
     * @return Builder<DeviceCode>
     */
    private function decidable(string $userCode): Builder
    {
        return DeviceCode::query()
            ->where('user_code', DeviceUserCodes::normalise($userCode))
            ->where('status', DeviceCodeStatus::PENDING)
            ->where('expires_at', '>', now());
    }
}
