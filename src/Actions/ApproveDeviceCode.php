<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\ApprovesDeviceCodes;
use AnilcanCakir\MagicStarter\Models\DeviceCode;
use AnilcanCakir\MagicStarter\Support\DeviceUserCodes;
use AnilcanCakir\MagicStarter\Support\NetworkAddress;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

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
        return DB::transaction(function () use ($user, $userCode, $typed, $ip): ?string {
            $row = $this->decidable($userCode)->lockForUpdate()->first();

            if ($row === null) {
                return self::INVALID_CODE;
            }

            // A forwarded link must not sign a stranger's device into this account.
            if (! $typed && ! NetworkAddress::sameNetwork($ip, $row->issue_ip)) {
                return self::CODE_MUST_BE_TYPED;
            }

            $row->forceFill([
                'status' => DeviceCode::STATUS_APPROVED,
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
        return DB::transaction(function () use ($user, $userCode): bool {
            $row = $this->decidable($userCode)->lockForUpdate()->first();

            if ($row === null) {
                return false;
            }

            $row->forceFill([
                'status' => DeviceCode::STATUS_DENIED,
                'user_id' => $user->getKey(),
            ])->save();

            return true;
        });
    }

    /**
     * @return Builder<DeviceCode>
     */
    private function decidable(string $userCode): Builder
    {
        return DeviceCode::query()
            ->where('user_code', DeviceUserCodes::normalise($userCode))
            ->where('status', DeviceCode::STATUS_PENDING)
            ->where('expires_at', '>', now());
    }
}
