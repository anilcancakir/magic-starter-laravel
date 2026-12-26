<?php

namespace AnilcanCakir\MagicStarter\Support;

use AnilcanCakir\MagicStarter\Console\ReconcileBillingEntitlements;
use AnilcanCakir\MagicStarter\Contracts\WritesEntitlement;
use AnilcanCakir\MagicStarter\Enums\BillingEventType;
use AnilcanCakir\MagicStarter\Enums\BillingProvider;
use AnilcanCakir\MagicStarter\Enums\BillingSource;
use AnilcanCakir\MagicStarter\Enums\PlanStatus;
use AnilcanCakir\MagicStarter\Enums\PlanTimeEndReason;
use AnilcanCakir\MagicStarter\Enums\PlanTimeKind;
use AnilcanCakir\MagicStarter\Models\BillingPlanTime;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Brings a billable's local trial and earned months in line with what is true
 * now. The one step every trigger runs: the trial and earn actions, the
 * listener on an applied entitlement, the hourly command and a take-back.
 *
 * It is idempotent and order-blind: it reads the state under the billable's row
 * lock and does what that state asks, whatever brought it here.
 *
 * 1. Time that ran out is closed. A month closed before the news of a paid
 *    subscription that began inside it arrived gets the overlap back.
 * 2. While a paid rail, a paused store plan, a manual grant or a plan the
 *    application wrote itself holds the record, a running earned month goes back
 *    to waiting with what is left of it, and a running trial ends.
 * 3. Otherwise a running trial stays on the record, and waiting months start,
 *    consecutive months of one plan as one unbroken block, so no job has to
 *    run between them.
 * 4. With nothing left, a plan this time put on the record is taken off.
 *
 * Every write is a projection (`authoritative: false`): plan time never takes
 * the record from a rail that is billing.
 */
class PlanTimeSettlement
{
    use ReadsPaidRail;

    public function __construct(
        protected WritesEntitlement $entitlements,
        protected BillingEventRecorder $recorder,
        protected ReconcileBillingEntitlements $reconciler,
    ) {}

    /**
     * Settle one billable in its own transaction, under its row lock.
     */
    public function settle(Model $billable, BillingSource $source = BillingSource::PLAN_TIME): void
    {
        DB::transaction(function () use ($billable, $source): void {
            $fresh = $billable->newQuery()->whereKey($billable->getKey())->lockForUpdate()->first();

            if ($fresh instanceof Model) {
                $this->apply($fresh, $source);
            }
        });
    }

    /**
     * Settle a billable whose row the caller has already locked.
     */
    public function apply(Model $fresh, BillingSource $source = BillingSource::PLAN_TIME): void
    {
        $now = CarbonImmutable::now()->startOfSecond();

        // 1. Who holds the record, and since when: a paid rail's own last event
        //    dates the takeover, so a late delivery does not eat earned time.
        $paid = $this->paidRail($fresh);
        $held = $paid !== null
            || $this->grantOnRecord($fresh) !== null
            || $this->holdsForeignPlan($fresh)
            || $this->holdsPausedStorePlan($fresh);
        $at = $held ? $this->takenOverAt($fresh, $paid, $now) : $now;

        if ($paid !== null) {
            $this->reopen($fresh, $at);
        }

        $open = BillingPlanTime::forBillable($fresh)
            ->open()
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        // 2. Close what ran out before that moment.
        [$over, $open] = $open->partition(
            static fn (BillingPlanTime $row): bool => $row->ends_at !== null && $row->ends_at->lessThanOrEqualTo($at),
        );

        $over->each(function (BillingPlanTime $row) use ($fresh, $source): void {
            $this->end($row, PlanTimeEndReason::RAN, $row->ends_at);
            $this->record(BillingEventType::PLAN_TIME_ENDED, $fresh, $row, $source);
        });

        if ($held) {
            $this->yieldTo($fresh, $open, $paid, $at, $source);

            return;
        }

        if ($open->isEmpty()) {
            $this->expire($fresh, $source);

            return;
        }

        // 3. A running trial holds the record; earned months wait behind it.
        $trial = $open->first(static fn (BillingPlanTime $row): bool => $row->kind === PlanTimeKind::TRIAL);

        if ($trial instanceof BillingPlanTime) {
            $this->put($fresh, $trial, PlanStatus::TRIALING, $trial->ends_at, $source);

            return;
        }

        $this->start($fresh, $open, $now, $source);
    }

    /**
     * Put one row's plan on the record until `$until`, unless the record shows
     * it already. The paid rail it takes over from is remembered on the row.
     *
     * @return bool false when the ordering rules dropped the write
     */
    public function put(
        Model $fresh,
        BillingPlanTime $row,
        PlanStatus $status,
        CarbonInterface $until,
        BillingSource $source,
    ): bool {
        if ($this->shows($fresh, $row, $status, $until)) {
            return true;
        }

        $provider = BillingProvider::fromWire($this->stringAttribute($fresh, 'plan_provider'));
        $replacedAt = $this->storedEventAt($fresh);

        $written = $this->entitlements->write(new EntitlementWrite(
            billable: $fresh,
            plan: $row->plan,
            status: $status,
            provider: BillingProvider::MANUAL,
            eventAt: $this->eventAtAfterRecord($fresh, BillingProvider::MANUAL),
            authoritative: false,
            source: $source,
            productId: $row->productId(),
            currentPeriodEnd: $until,
            renews: false,
        ));

        if ($written && $provider->isPaid() && $replacedAt !== null) {
            $row->rememberReplaced($provider, $replacedAt);
        }

        return $written;
    }

    /**
     * Close a row.
     */
    public function end(BillingPlanTime $row, PlanTimeEndReason $reason, ?CarbonInterface $at = null): void
    {
        $row->forceFill([
            'ended_at' => $at ?? CarbonImmutable::now(),
            'end_reason' => $reason,
        ])->save();
    }

    /**
     * Send every started earned month back to waiting, keeping what is left of
     * the one that ran at `$at`.
     *
     * @param  Collection<int, BillingPlanTime>  $rows
     */
    public function pause(Collection $rows, CarbonInterface $at): void
    {
        foreach ($rows as $row) {
            if ($row->kind !== PlanTimeKind::EARNED || $row->starts_at === null) {
                continue;
            }

            $row->forceFill([
                'remaining_seconds' => $row->starts_at->lessThan($at)
                    ? (int) $at->diffInSeconds($row->ends_at, true)
                    : $row->remaining_seconds,
                'starts_at' => null,
                'ends_at' => null,
            ])->save();
        }
    }

    /**
     * Step aside for a paid rail or a grant.
     *
     * @param  Collection<int, BillingPlanTime>  $open
     */
    protected function yieldTo(
        Model $fresh,
        Collection $open,
        ?BillingProvider $paid,
        CarbonInterface $at,
        BillingSource $source,
    ): void {
        $started = $open->filter(static fn (BillingPlanTime $row): bool => $row->starts_at !== null);

        foreach ($started as $row) {
            if ($row->kind === PlanTimeKind::TRIAL) {
                $this->end($row, PlanTimeEndReason::SUPERSEDED, $at);
                $this->record(BillingEventType::PLAN_TIME_ENDED, $fresh, $row, $source);
            }
        }

        $months = $started->filter(static fn (BillingPlanTime $row): bool => $row->kind === PlanTimeKind::EARNED);

        if ($months->isNotEmpty()) {
            $this->pause($months, $at);
            $this->record(BillingEventType::PLAN_TIME_PAUSED, $fresh, $months->first(), $source, [
                'months' => $months->count(),
                'rail' => $paid?->value,
            ]);
        }

        // Cashier's local row says somebody pays and the record is still this
        // time's: the scheduled reconciler never reads a manual record, so the
        // card claim is put on it from here.
        if ($paid === BillingProvider::STRIPE
            && BillingPlanTime::ownsProductId($this->stringAttribute($fresh, 'plan_product_id'))
        ) {
            $this->reconciler->reconcileStripeSubject($fresh, $source);
        }
    }

    /**
     * Give back what a month closed as run still had at `$at`, when a paid
     * subscription that began inside it was only heard of afterwards.
     */
    protected function reopen(Model $fresh, CarbonInterface $at): void
    {
        $overlapping = BillingPlanTime::forBillable($fresh)
            ->where('kind', PlanTimeKind::EARNED->value)
            ->where('end_reason', PlanTimeEndReason::RAN->value)
            ->get()
            ->filter(static fn (BillingPlanTime $row): bool => $row->ends_at?->greaterThan($at) === true)
            ->each(static fn (BillingPlanTime $row) => $row->forceFill([
                'ended_at' => null,
                'end_reason' => null,
            ]));

        $this->pause($overlapping, $at);
    }

    /**
     * Start the waiting months: the first one and every month of the same plan
     * behind it, end to end.
     *
     * @param  Collection<int, BillingPlanTime>  $open  earned rows, oldest first
     */
    protected function start(Model $fresh, Collection $open, CarbonImmutable $now, BillingSource $source): void
    {
        $head = $open->first();
        $cursor = $head->starts_at === null ? $now : CarbonImmutable::instance($head->starts_at);
        $starting = [];

        // Whole months are counted from where the unbroken run of them began,
        // so a short month does not move every later end.
        $anchor = $cursor;
        $months = 0;

        foreach ($open as $row) {
            if ($row->plan !== $head->plan) {
                break;
            }

            $whole = $row->remaining_seconds === null;

            if ($whole) {
                $months++;
            }

            if ($row->starts_at !== null) {
                $ends = CarbonImmutable::instance($row->ends_at);
            } else {
                // Never short of a month from its own start, which the anchor
                // alone is once the months before it have closed.
                $ends = $whole
                    ? $anchor->addMonthsNoOverflow($months)->max($cursor->addMonthNoOverflow())
                    : $cursor->addSeconds($row->remaining_seconds);

                $row->forceFill([
                    'starts_at' => $cursor,
                    'ends_at' => $ends,
                ]);
                $starting[] = $row;
            }

            if (! $whole) {
                $anchor = $ends;
                $months = 0;
            }

            $cursor = $ends;
        }

        // A dropped write leaves them waiting: nothing is saved before it lands.
        if (! $this->put($fresh, $head, PlanStatus::ACTIVE, $cursor, $source)) {
            return;
        }

        foreach ($starting as $row) {
            $row->save();
        }

        if ($starting !== []) {
            $this->record(BillingEventType::PLAN_TIME_STARTED, $fresh, $starting[0], $source, [
                'months' => count($starting),
                'until' => $cursor->toIso8601ZuluString(),
            ]);
        }
    }

    /**
     * Take a plan this time put on the record off it.
     */
    protected function expire(Model $fresh, BillingSource $source): void
    {
        $productId = $this->stringAttribute($fresh, 'plan_product_id');

        if (BillingProvider::fromWire($this->stringAttribute($fresh, 'plan_provider')) !== BillingProvider::MANUAL
            || ! BillingPlanTime::ownsProductId($productId)
            || ! PlanStatus::fromWire($this->stringAttribute($fresh, 'plan_status'))->grants()
        ) {
            return;
        }

        $now = CarbonImmutable::now()->startOfSecond();
        $end = $this->dateAttribute($fresh, 'plan_current_period_end');

        $this->entitlements->write(new EntitlementWrite(
            billable: $fresh,
            plan: null,
            status: PlanStatus::EXPIRED,
            provider: BillingProvider::MANUAL,
            eventAt: $this->eventAtAfterRecord($fresh, BillingProvider::MANUAL),
            authoritative: true,
            source: $source,
            productId: $productId,
            currentPeriodEnd: $end !== null && $end->lessThan($now) ? $end : $now,
            renews: false,
        ));
    }

    /**
     * Whether the record already says what [$row] would write.
     */
    protected function shows(Model $fresh, BillingPlanTime $row, PlanStatus $status, CarbonInterface $until): bool
    {
        return BillingProvider::fromWire($this->stringAttribute($fresh, 'plan_provider')) === BillingProvider::MANUAL
            && str_starts_with((string) $this->stringAttribute($fresh, 'plan_product_id'), $row->kind->value . ':')
            && $this->stringAttribute($fresh, 'plan') === $row->plan
            && $this->stringAttribute($fresh, 'plan_status') === $status->value
            && $this->dateAttribute($fresh, 'plan_current_period_end')?->getTimestamp() === $until->getTimestamp();
    }

    /**
     * When the holder took over: the paid record's own event, never later than now.
     */
    protected function takenOverAt(Model $fresh, ?BillingProvider $paid, CarbonImmutable $now): CarbonImmutable
    {
        $provider = BillingProvider::fromWire($this->stringAttribute($fresh, 'plan_provider'));
        $event = $provider === $paid ? $this->storedEventAt($fresh) : null;

        return $event !== null && $now->greaterThan($event) ? CarbonImmutable::instance($event) : $now;
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    protected function record(
        BillingEventType $type,
        Model $billable,
        BillingPlanTime $row,
        BillingSource $source,
        array $properties = [],
    ): void {
        $this->recorder->record(
            $type,
            $source,
            $billable,
            provider: BillingProvider::MANUAL,
            properties: [
                'plan_time_id' => $row->getKey(),
                'kind' => $row->kind->value,
                'plan' => $row->plan,
                ...$properties,
            ],
        );
    }
}
