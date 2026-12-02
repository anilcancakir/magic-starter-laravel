<?php

namespace AnilcanCakir\MagicStarter\Models;

use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Support\ConditionallyUsesUuids;
use AnilcanCakir\MagicStarter\Support\DeviceUserCodes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One device-code sign-in (RFC 8628): a device asks for it, a signed-in person approves or denies it by
 * `user_code`, and the device's poll trades the approval for one token.
 *
 * The device code is kept only as its sha256 hex, and `$hidden` keeps even that out of every serialisation;
 * `user_code` is stored in {@see DeviceUserCodes}' normalised form. `user_id` and the decision columns are set by
 * the approval, never from a request body, so they are not fillable.
 *
 * @property string|int $id
 * @property string $user_code
 * @property string $device_code_hash sha256 hex of the device code, never the code.
 * @property string $status One of the `STATUS_*` constants.
 * @property string|int|null $user_id The deciding user; null while pending.
 * @property int $interval Seconds the device waits between polls; grows on each `slow_down`.
 * @property Carbon|null $last_polled_at
 * @property string|null $issue_ip
 * @property string|null $issue_user_agent
 * @property string|null $issue_country ISO 3166-1 alpha-2 of the issuing address, when resolvable.
 * @property string|null $reported_name The name the device sent, at most 60 characters.
 * @property Carbon $expires_at
 * @property Carbon|null $approved_at
 * @property Carbon|null $consumed_at When the poll minted the token; a consumed row never mints again.
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Model|null $user
 */
class DeviceCode extends Model
{
    use ConditionallyUsesUuids;
    use Prunable;

    /**
     * Waiting for a person's decision.
     *
     * @var string
     */
    public const STATUS_PENDING = 'pending';

    /**
     * Approved; the next poll mints the token.
     *
     * @var string
     */
    public const STATUS_APPROVED = 'approved';

    /**
     * Denied by the person; the device's poll answers `access_denied`.
     *
     * @var string
     */
    public const STATUS_DENIED = 'denied';

    /**
     * The token was minted; every later poll answers `expired_token`.
     *
     * @var string
     */
    public const STATUS_CONSUMED = 'consumed';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_code',
        'device_code_hash',
        'interval',
        'last_polled_at',
        'issue_ip',
        'issue_user_agent',
        'issue_country',
        'reported_name',
        'expires_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'device_code_hash',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::STATUS_PENDING,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'interval' => 'integer',
            'last_polled_at' => 'datetime',
            'expires_at' => 'datetime',
            'approved_at' => 'datetime',
            'consumed_at' => 'datetime',
        ];
    }

    /**
     * The person who decided it.
     *
     * @return BelongsTo<Model, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(MagicStarter::userModel());
    }

    /**
     * Rows a day past their expiry, whatever their status: by then no poll can mint from one.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where('expires_at', '<', now()->subDay());
    }
}
