<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\ReleasesUserBilling;
use AnilcanCakir\MagicStarter\Contracts\SchedulesUserDeletion;
use AnilcanCakir\MagicStarter\Enums\BillingProvider;
use AnilcanCakir\MagicStarter\Enums\DeviceCodeStatus;
use AnilcanCakir\MagicStarter\Events\UserDeletionScheduled;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Jobs\PurgeUserNow;
use AnilcanCakir\MagicStarter\Models\DeviceCode;
use AnilcanCakir\MagicStarter\Models\PushDevice;
use AnilcanCakir\MagicStarter\Support\BillingReleaseFailed;
use AnilcanCakir\MagicStarter\Support\OwnedTeams;
use AnilcanCakir\MagicStarter\Support\ReadsBillableAttributes;
use AnilcanCakir\MagicStarter\Support\SignInStamp;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Default deletion scheduler: refuse what the purge could not finish, then lock
 * the account in one transaction and stamp the date the grace period runs from.
 *
 * Locking means every Sanctum token is revoked and every push device row is
 * deleted, so the account stops signing in and stops ringing the moment the
 * user asks, while the rows that hold their data stay until the purge. Nothing
 * is deleted here: the HTTP request that asks for a deletion is not the place to
 * do something irreversible, and an immediate deletion only queues
 * {@see PurgeUserNow} once the lock has committed.
 *
 * The refusals mirror the purge's own, through {@see OwnedTeams}. A shared team
 * would take other people's data with it, and a billing team (or, under user
 * billing, the user's own subscription) would strand a charge, so a user who
 * could still act on either is told now rather than surprised in thirty days. An
 * orphan skips both: the provider has deleted the identity, nobody is left to
 * act, and the purge decides what happens to their teams.
 *
 * With `account_deletion.hand_on_shared_teams` on, a shared team is no longer a
 * refusal for anyone: the purge hands it to a member. The billing refusals are
 * not affected, since handing a team on never settles what bills it.
 *
 * With `account_deletion.billing` set to `release`, the user's own subscription
 * is no longer a refusal either: {@see ReleasesUserBilling} ends the card rail's
 * subscriptions and reports a store's, and the report is what this returns. That
 * is a remote call, so it runs after the refusals and before the lock
 * transaction, which therefore never waits on Stripe. A request refused before
 * it cancels nothing. One whose account is claimed or reset while the rail is
 * being called is refused by the lock, and what was cancelled stays cancelled.
 * A caller that wraps this action in a transaction of its own (the Apple
 * notification handler does, to apply a notification atomically) holds that one
 * open across the call; a failure then rolls the whole notification back, and
 * the provider's redelivery is processed.
 * A rail that fails refuses the request with 422 `billing_release_failed` and
 * locks nothing, so an account is never scheduled with its subscription still
 * charging. An orphan is released too: nobody is left to cancel for them, and the
 * purge no longer holds the account for a subscription.
 *
 * @phpstan-import-type BillingRelease from ReleasesUserBilling
 */
class ScheduleUserDeletion implements SchedulesUserDeletion
{
    use ReadsBillableAttributes;

    /**
     * The two columns the pipeline reads, both added by
     * `add_deletion_columns_to_users_table.php`.
     */
    protected const COLUMNS = [
        'deletion_scheduled_at',
        'orphaned_at',
    ];

    public function __construct(
        protected ReleasesUserBilling $billing,
    ) {}

    /**
     * Schedule the user's account for deletion.
     *
     * Scheduling an already scheduled account keeps the earlier date, so a
     * provider notification delivered twice cannot push the purge back.
     *
     * @param  bool  $orphan  true when the identity provider deleted the account
     * @param  bool  $immediately  true to queue the purge now instead of after the grace period
     * @return BillingRelease what {@see ReleasesUserBilling::release()} did: both lists are empty
     *                        unless billing is released and something bills the user
     *
     * @throws ValidationException When a shared or billing owned team, or the
     *                             user's own subscription, refuses it, or a
     *                             billing rail could not release the user.
     * @throws RuntimeException When the users table lacks the deletion columns,
     *                          or `account_deletion.billing` is not a mode.
     * @throws AuthenticationException When the account was claimed or reset while a request of its user ran.
     */
    public function schedule(Authenticatable $user, bool $orphan = false, bool $immediately = false): array
    {
        // 1. Without the columns no purge could ever find this account, and
        //    locking it would strand it signed out forever.
        $this->ensureDeletionColumns($user);

        // 2. Refuse what only the user can resolve, while they still can, and then
        //    a request whose account was claimed or reset since it loaded it.
        if (! $orphan) {
            $this->refuseUnlessDeletable($user);
            SignInStamp::guard($user, static fn (): null => null);
        }

        // 3. End what bills the user, after the refusals so a request already
        //    refused cancels nothing, and before the lock so no transaction waits
        //    on a rail.
        $released = $this->releaseBilling($user);

        // 4. Lock and stamp atomically: a stamp without the lock would leave
        //    live tokens on an account that is going away. A person's own request
        //    is held to the account it loaded once more, since a claim may have
        //    landed during step 3. A provider's notification acts on a link, which
        //    a claim can remove just as well, so the caller has to hold the user's
        //    lock and find the link still there before it schedules an orphan.
        $lock = function () use ($user, $orphan): void {
            // An approval nobody polled yet would still sign its device in, and so cancel the deletion.
            if (Features::hasDeviceCodeFeatures()) {
                DeviceCode::query()
                    ->where('user_id', $user->getAuthIdentifier())
                    ->where('status', DeviceCodeStatus::APPROVED)
                    ->delete();
            }

            $user->tokens()->delete();

            if (Schema::hasTable((new PushDevice)->getTable())) {
                PushDevice::query()->where('user_id', $user->getAuthIdentifier())->delete();
            }

            $stamp = now();

            $user->forceFill([
                'deletion_scheduled_at' => $user->getAttribute('deletion_scheduled_at') ?? $stamp,
                // A request made for an orphan stands on its own, whatever way in the account still has.
                'orphaned_at' => $orphan
                    ? ($user->getAttribute('orphaned_at') ?? $stamp)
                    : null,
            ])->save();
        };

        $orphan ? DB::transaction($lock) : SignInStamp::guard($user, $lock);

        // 5. Only once the lock has committed, so a listener pausing the host's
        //    resources and the purge both read the stamped row.
        Event::dispatch(new UserDeletionScheduled($user, $immediately));

        // 6. Queued, never run here: a team cascade can outlast the request.
        if ($immediately) {
            PurgeUserNow::dispatch($user->getAuthIdentifier());
        }

        return $released;
    }

    /**
     * End what bills the user when the host releases billing; otherwise nothing.
     *
     * @return BillingRelease
     *
     * @throws ValidationException With `billing_release_failed` when a rail could not release the user.
     */
    protected function releaseBilling(Authenticatable $user): array
    {
        if (! OwnedTeams::releasesBilling()) {
            return [
                'cancelled' => [],
                'store' => [],
            ];
        }

        try {
            return $this->billing->release($user);
        } catch (BillingReleaseFailed $failure) {
            report($failure);

            $this->refuse('billing_release_failed', new Collection);
        }
    }

    /**
     * Refuse a user who owns a shared team (unless the purge hands those on) or
     * a billing team, or whom a subscription bills directly under user billing
     * (unless billing is released).
     *
     * @throws ValidationException
     */
    protected function refuseUnlessDeletable(Authenticatable $user): void
    {
        $shared = OwnedTeams::shared($user);

        if ($shared->isNotEmpty() && ! OwnedTeams::handsOnShared()) {
            $this->refuse('owns_shared_teams', $shared);
        }

        $billing = OwnedTeams::billing($user);

        if ($billing->isNotEmpty()) {
            $this->refuse('team_has_active_subscription', $billing, $this->providersOf($billing));
        }

        // Released billing ends the user's own subscription once the request is
        // accepted, so it is no reason to refuse.
        if (! OwnedTeams::releasesBilling() && $user instanceof Model && OwnedTeams::isBilling($user)) {
            $this->refuse('subscription_active', new Collection);
        }
    }

    /**
     * Raise the refusal as a 422 carrying the stable code and the teams behind it.
     *
     * A {@see ValidationException} so the status and the message are the ones
     * every other refusal on the profile endpoints answers with, carrying its
     * own response because the client switches on `code` and needs `team_ids`
     * to point the user at the teams to resolve.
     *
     * @param  string  $code  a key of `lang/<locale>/social.php`
     * @param  Collection<int, Model>  $teams
     * @param  array<string, BillingProvider>  $providers  team id to the rail billing it; the
     *                                                     `team_providers` key is left out when empty
     *
     * @throws ValidationException
     */
    protected function refuse(string $code, Collection $teams, array $providers = []): never
    {
        $message = (string) __('magic-starter::social.' . $code);

        $exception = ValidationException::withMessages([
            'user' => $message,
        ]);

        $body = [
            'message' => $message,
            'code' => $code,
            'team_ids' => $teams->map(fn (Model $team): string => (string) $team->getKey())->all(),
        ];

        if ($providers !== []) {
            $body['team_providers'] = array_map(
                static fn (BillingProvider $provider): string => $provider->value,
                $providers,
            );
        }

        $exception->response = new JsonResponse($body + ['errors' => $exception->errors()], 422);

        throw $exception;
    }

    /**
     * The rail billing each of these teams, keyed by team id.
     *
     * A store is named when the store guard is what refused
     * ({@see SubscriptionGuardedDeleteTeam::storeBlocksDeletion()}), so a
     * cancelled store subscription is never named: `plan_charging_provider`,
     * the store that will charge again, which can differ from the tier's
     * `plan_provider` when a team holds a subscription on each store, and
     * `plan_provider` while that column is unset. Anything else that refused
     * did so on Cashier's own rows, so it is Stripe whatever the provenance
     * column says: that column is written by the webhook and can lag or be
     * absent on a team Cashier is already billing.
     *
     * @param  Collection<int, Model>  $teams
     * @return array<string, BillingProvider>
     */
    protected function providersOf(Collection $teams): array
    {
        $providers = [];

        foreach ($teams as $team) {
            $providers[(string) $team->getKey()] = SubscriptionGuardedDeleteTeam::storeBlocksDeletion($team)
                ? BillingProvider::fromWire(
                    $this->chargingProviderOf($team) ?? $this->stringAttribute($team, 'plan_provider'),
                )
                : BillingProvider::STRIPE;
        }

        return $providers;
    }

    /**
     * The store that will charge this team again, or null when the row does not
     * carry the column (the adopter has not published its migration, and a
     * strict model would throw on reading a missing attribute) or holds none.
     */
    protected function chargingProviderOf(Model $team): ?string
    {
        if (! array_key_exists('plan_charging_provider', $team->getAttributes())) {
            return null;
        }

        return $this->stringAttribute($team, 'plan_charging_provider');
    }

    /**
     * Fail loudly when the users table predates the deletion migration.
     *
     * @throws RuntimeException
     */
    protected function ensureDeletionColumns(Authenticatable $user): void
    {
        $table = $user instanceof Model ? $user->getTable() : 'users';

        foreach (self::COLUMNS as $column) {
            if (! Schema::hasColumn($table, $column)) {
                throw new RuntimeException(sprintf(
                    'Account deletion needs the [%s.%s] column. Publish and run the '
                    . 'magic-starter migrations (add_deletion_columns_to_users_table).',
                    $table,
                    $column,
                ));
            }
        }
    }
}
