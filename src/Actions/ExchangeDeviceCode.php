<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\ExchangesDeviceCodes;
use AnilcanCakir\MagicStarter\Enums\DeviceCodeStatus;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Models\DeviceCode;
use AnilcanCakir\MagicStarter\Notifications\DeviceSignedInNotification;
use AnilcanCakir\MagicStarter\Support\SessionAgent;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Throwable;

/**
 * Default action for a device's poll of its device code.
 *
 * The refusal is returned out of the transaction rather than thrown in it: the slow-down bookkeeping is a write that
 * has to commit with the refusal it explains.
 */
class ExchangeDeviceCode implements ExchangesDeviceCodes
{
    /**
     * The token name when neither the device's agent nor its reported name says what it is.
     */
    private const GENERIC_LABEL = 'Device';

    /**
     * The ability a device token carries when neither `token_abilities` nor `required_ability` names one: anything
     * but `*`, so the token can never approve another device.
     */
    private const DEVICE_ABILITY = 'device';

    /**
     * The shipped `token_lifetime_minutes` (ninety days), for a published block that omits it or holds no positive
     * number.
     */
    private const DEFAULT_LIFETIME_MINUTES = 129600;

    /**
     * {@inheritDoc}
     */
    public function exchange(string $deviceCode, Closure $mint): array|string
    {
        return DB::transaction(fn (): array|string => $this->decide($deviceCode, $mint));
    }

    /**
     * @param  Closure(Model, string, list<string>, int): string  $mint
     * @return array{user: Model, token: string}|string
     */
    private function decide(string $deviceCode, Closure $mint): array|string
    {
        $row = DeviceCode::query()
            ->where('device_code_hash', hash('sha256', $deviceCode))
            ->lockForUpdate()
            ->first();

        // 1. Unknown, past its lifetime or already spent: one answer, so a probe learns nothing.
        if ($row === null || $row->expires_at->isPast() || $row->status === DeviceCodeStatus::CONSUMED) {
            return self::EXPIRED_TOKEN;
        }

        return match ($row->status) {
            DeviceCodeStatus::DENIED => self::ACCESS_DENIED,
            DeviceCodeStatus::APPROVED => $this->mint($row, $mint),
            default => $this->pending($row),
        };
    }

    /**
     * `authorization_pending`, or `slow_down` with the interval grown when the previous poll is fewer than
     * `interval - 1` seconds ago (never below one). The stored poll time has second precision, so a device keeping
     * the interval exactly can read a second short and must not be slowed for it. Either way this poll is the new
     * reference point.
     */
    private function pending(DeviceCode $row): string
    {
        $now = now();
        $threshold = max(1, $row->interval - 1);
        $early = $row->last_polled_at !== null && $row->last_polled_at->diffInSeconds($now) < $threshold;

        if ($early) {
            $row->interval += (int) config('magic-starter.device_code.slow_down_step');
        }

        $row->last_polled_at = $now;
        $row->save();

        return $early ? self::SLOW_DOWN : self::AUTHORIZATION_PENDING;
    }

    /**
     * Mint the approving user's token and spend the code under the row lock the caller holds.
     *
     * @param  Closure(Model, string, list<string>, int): string  $mint
     * @return array{user: Model, token: string}|string
     */
    private function mint(DeviceCode $row, Closure $mint): array|string
    {
        $user = MagicStarter::userModel()::query()->find($row->user_id);

        // 1. The approver may be gone; the code is then worth what an unknown one is.
        if (! $user instanceof Model) {
            return self::EXPIRED_TOKEN;
        }

        // 2. Mint, then spend the code in the same transaction, so a later poll finds it consumed or nothing at all.
        $label = $this->label($row);

        $token = $mint(
            $user,
            $label,
            $this->abilities(),
            $this->lifetimeMinutes(),
        );

        $row->status = DeviceCodeStatus::CONSUMED;
        $row->consumed_at = now();
        $row->save();

        // 3. Tell the account only once the token is committed; a rolled-back mint signed nobody in. A failed dispatch
        //    is reported, never thrown: the token is committed and spent, and an error answer would lose it to the
        //    device for good.
        $notification = new DeviceSignedInNotification($label, Str::before($token, '|'), $row->issue_country);

        DB::afterCommit(static function () use ($user, $notification): void {
            try {
                Notification::send($user, $notification);
            } catch (Throwable $exception) {
                report($exception);
            }
        });

        return [
            'user' => $user,
            'token' => $token,
        ];
    }

    /**
     * The configured `token_abilities` when set, else the host's `required_ability`, else a single non-`*` ability.
     * A configured list holding `*` is the host's explicit choice and is minted as given.
     *
     * @return list<string>
     */
    private function abilities(): array
    {
        $configured = config('magic-starter.device_code.token_abilities');

        if (is_array($configured)) {
            return array_values(array_map('strval', $configured));
        }

        $required = config('magic-starter.required_ability');

        return [
            is_string($required) && $required !== '' ? $required : self::DEVICE_ABILITY,
        ];
    }

    /**
     * The configured lifetime when it is a positive number of minutes. Missing, null or not positive would mint a
     * token that is expired on arrival, after the code is already spent, so the shipped default stands in.
     */
    private function lifetimeMinutes(): int
    {
        $minutes = (int) config('magic-starter.device_code.token_lifetime_minutes');

        return $minutes > 0 ? $minutes : self::DEFAULT_LIFETIME_MINUTES;
    }

    /**
     * What the session list and the notification call the device: its agent as `<app or browser> (<platform>)`,
     * else the name it reported, else a generic word.
     */
    private function label(DeviceCode $row): string
    {
        $agent = SessionAgent::parse((string) $row->issue_user_agent);
        $name = $agent['app'] !== '' ? $agent['app'] : $agent['browser'];

        $label = match (true) {
            $name !== '' && $agent['platform'] !== '' => $name . ' (' . $agent['platform'] . ')',
            $name !== '' => $name,
            default => $agent['platform'],
        };

        if ($label !== '') {
            return $label;
        }

        return $row->reported_name !== null && $row->reported_name !== '' ? $row->reported_name : self::GENERIC_LABEL;
    }
}
