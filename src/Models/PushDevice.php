<?php

namespace AnilcanCakir\MagicStarter\Models;

use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Support\ConditionallyUsesUuids;
use AnilcanCakir\MagicStarter\Support\TokenLife;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/**
 * One push subscription a person's client has reported the delivery state of.
 *
 * A "device" here is exactly one push subscription: no name, no platform, no
 * push token, because the table answers two questions: where a push to a person
 * goes, and whether one sent now would arrive. The shape is the client's
 * `PushDeliverySnapshot.toMap()` (`magic_notifications`), stored beside the
 * facts the server adds: who posted it, on which access token, and when it
 * arrived. The row is deleted with that token, by its foreign key.
 *
 * Ask through {@see canReachByPush()}: its conditions are what keep a row
 * from vouching for more than it knows. {@see subscriptionIdsFor()} is where
 * the push is sent.
 *
 * @property string|int $id
 * @property string|int $user_id
 * @property string|int|null $personal_access_token_id null on a row from before the column and on a cookie session's
 * @property string|null $external_id
 * @property string|null $subscription_id
 * @property string $reachability
 * @property Carbon $captured_at
 * @property Carbon $reported_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Model $user
 */
class PushDevice extends Model
{
    use ConditionallyUsesUuids;

    /**
     * The one reachability value that means a push sent now would arrive.
     *
     * The client's `PushReachability` has three other cases (`unavailable`,
     * `blocked`, `off`), and all three mean "not now" here.
     *
     * @var string
     */
    public const REACHABLE = 'on';

    /**
     * Every value the client may report, in the client's own vocabulary.
     *
     * @var list<string>
     */
    public const REACHABILITY_VALUES = [
        'unavailable',
        'blocked',
        'off',
        self::REACHABLE,
    ];

    /**
     * How long a device's report speaks for it, in hours.
     *
     * Chosen by which error is cheap. Expiring a device that is fine costs a
     * log line: the push is still sent and an escalation walks on to somebody
     * it can prove. Trusting a device that went silent (wiped, reinstalled,
     * permission revoked while the app was closed) costs a page nobody hears,
     * and OneSignal reports no failure for it. A client reports on every
     * launch, sign-in and permission change, so a device in daily use refreshes
     * well inside a day.
     *
     * @var int
     */
    public const FRESH_FOR_HOURS = 24;

    /**
     * How long a device tied to no access token counts after its last report,
     * in days, unless `magic-starter.onesignal.untied_device_days` says otherwise.
     *
     * @var int
     */
    public const UNTIED_FOR_DAYS = 30;

    /**
     * How many subscriptions OneSignal accepts in one message
     * (documentation.onesignal.com/reference/create-message).
     *
     * @var int
     */
    public const MAX_SUBSCRIPTIONS_PER_SEND = 20000;

    /**
     * The report timestamps: the app restamps them on every launch, sign-in and
     * permission check, so a report that changed nothing else writes no audit
     * row. A reachability change still does. The access token is the server's
     * own bookkeeping and changes with every sign-in.
     *
     * @var list<string>
     */
    protected array $auditIgnore = [
        'captured_at',
        'reported_at',
        'personal_access_token_id',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'personal_access_token_id',
        'external_id',
        'subscription_id',
        'reachability',
        'captured_at',
        'reported_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'captured_at' => 'datetime',
            'reported_at' => 'datetime',
        ];
    }

    /**
     * The person whose client posted this report.
     *
     * @return BelongsTo<Model, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(MagicStarter::userModel());
    }

    /**
     * Whether a push sent to the user right now would reach at least one of
     * their devices.
     *
     * ANY device, not every one: a person holding a phone that rings is
     * reachable whatever their browser tabs say. A device counts when all five
     * hold:
     *
     * 1. It said `on`.
     * 2. It holds a subscription id OneSignal can read, the address a push is delivered to.
     * 3. It is subscribed as THIS person, not a previous user of a shared phone.
     * 4. Its session is live, see {@see reachableDevices()}.
     * 5. It was heard from inside {@see FRESH_FOR_HOURS}, on the server's clock.
     *
     * No row reads as false, which is the safe direction.
     */
    public static function canReachByPush(Model $user): bool
    {
        $since = now()->subHours(self::FRESH_FOR_HOURS);

        return self::reachableDevices($user)
            ->contains(static fn (self $device): bool => $device->reported_at->gte($since));
    }

    /**
     * The subscription ids a push to the user is sent to, latest report first.
     *
     * The conditions are those of {@see canReachByPush()} without the
     * freshness: an app nobody opened today still has to ring. Nobody has more
     * devices than one message takes, so the surplus of an account that says it
     * does is dropped rather than sent apart.
     *
     * @return list<string>
     */
    public static function subscriptionIdsFor(Model $user): array
    {
        return array_values(self::reachableDevices($user)
            ->map(static fn (self $device): string => (string) $device->subscription_id)
            ->all());
    }

    /**
     * The user's devices a push can be addressed to, latest report first.
     *
     * A device tied to an access token counts while that token signs in; the
     * row itself stays until the token is pruned. Nothing ends the session of a
     * device tied to none, so it counts for
     * `magic-starter.onesignal.untied_device_days` after its last report. A
     * subscription id that is no UUID is left out, because OneSignal refuses
     * the whole message for one it cannot read.
     *
     * @return Collection<int, self>
     */
    private static function reachableDevices(Model $user): Collection
    {
        $externalId = self::externalIdFor($user);

        if ($externalId === null) {
            return new Collection;
        }

        $devices = self::query()
            ->where('user_id', $user->getKey())
            ->where('reachability', self::REACHABLE)
            ->where('external_id', $externalId)
            ->whereNotNull('subscription_id')
            ->latest('reported_at')
            ->limit(self::MAX_SUBSCRIPTIONS_PER_SEND)
            ->get()
            ->filter(static fn (self $device): bool => Str::isUuid($device->subscription_id));

        $liveTokens = self::liveTokenKeys($devices);
        $untiedSince = now()->subDays(self::untiedDays());

        return $devices->filter(static function (self $device) use ($liveTokens, $untiedSince): bool {
            $tokenKey = $device->tokenKey();

            return $tokenKey === null
                ? $device->reported_at->gte($untiedSince)
                : isset($liveTokens[$tokenKey]);
        });
    }

    /**
     * The keys of the access tokens behind the devices that still sign in.
     *
     * @param  Collection<int, self>  $devices
     * @return array<string|int, true>
     */
    private static function liveTokenKeys(Collection $devices): array
    {
        $keys = $devices->map(static fn (self $device): string|int|null => $device->tokenKey())->filter()->unique();

        if ($keys->isEmpty()) {
            return [];
        }

        return Sanctum::personalAccessTokenModel()::query()
            ->whereKey($keys->values()->all())
            ->get()
            ->filter(static fn (Model $token): bool => TokenLife::isLive($token))
            ->mapWithKeys(static fn (Model $token): array => [$token->getKey() => true])
            ->all();
    }

    /**
     * The access token of the row's last report, or null; null too while the table lacks the column.
     */
    private function tokenKey(): string|int|null
    {
        return $this->getAttributes()['personal_access_token_id'] ?? null;
    }

    /**
     * How long a row tied to no token counts, in days; the default for anything that is no limit.
     */
    private static function untiedDays(): int
    {
        // A config published before the key has an `onesignal` block without it.
        $days = config('magic-starter.onesignal.untied_device_days');

        return is_numeric($days) && (int) $days > 0 ? (int) $days : self::UNTIED_FOR_DAYS;
    }

    /**
     * Remove one of the user's devices because the person on it signed out.
     *
     * Addressed by (this user, this subscription id), the key a report writes
     * under, so a caller can only release a row of their own and their OTHER
     * devices keep vouching. The row is removed rather than blanked, because a
     * device nobody is signed into makes no statement about reachability.
     *
     * @return bool Whether a row of this user's was removed.
     */
    public static function release(Model $user, string $subscriptionId): bool
    {
        $subscriptionId = trim($subscriptionId);

        if ($subscriptionId === '') {
            return false;
        }

        return self::query()
            ->where('user_id', $user->getKey())
            ->where('subscription_id', $subscriptionId)
            ->delete() > 0;
    }

    /**
     * The OneSignal alias a push to the user is addressed to, or null when the
     * user has none.
     *
     * Read back through `routeNotificationForOneSignal()` rather than composed
     * from the prefix, because that method is what the application says its
     * devices carry, and one that overrides it would otherwise disagree with its
     * own deliveries. A user model that forgot the `HasNotifications` trait gets
     * what the trait would have answered.
     */
    public static function externalIdFor(Model $user): ?string
    {
        if (! method_exists($user, 'routeNotificationForOneSignal')) {
            return is_a($user, MagicStarter::userModel())
                ? MagicStarter::onesignalExternalIdPrefix() . $user->getKey()
                : null;
        }

        $aliases = $user->routeNotificationForOneSignal();
        $externalIds = $aliases['external_id'] ?? [];
        $first = is_array($externalIds) ? ($externalIds[0] ?? null) : null;

        return is_string($first) && trim($first) !== '' ? $first : null;
    }
}
