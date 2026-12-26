<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\StartsLocalTrials;
use AnilcanCakir\MagicStarter\Enums\BillingEventType;
use AnilcanCakir\MagicStarter\Enums\BillingProvider;
use AnilcanCakir\MagicStarter\Enums\BillingSource;
use AnilcanCakir\MagicStarter\Enums\LocalTrialOutcome;
use AnilcanCakir\MagicStarter\Enums\PlanStatus;
use AnilcanCakir\MagicStarter\Enums\PlanTimeKind;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Models\BillingGrant;
use AnilcanCakir\MagicStarter\Models\BillingPlanTime;
use AnilcanCakir\MagicStarter\Support\BillingEventRecorder;
use AnilcanCakir\MagicStarter\Support\PlanTimeSettlement;
use AnilcanCakir\MagicStarter\Support\ReadsPaidRail;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The package's local trial: one `trial` row per billable and the entitlement
 * it writes, decided under the billable's row lock.
 */
class StartLocalTrial implements StartsLocalTrials
{
    use ReadsPaidRail;

    /** The `key` of the one trial row, which the unique index makes once-only. */
    protected const KEY = 'local';

    public function __construct(
        protected PlanTimeSettlement $settlement,
        protected BillingEventRecorder $recorder,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function start(Model $billable): LocalTrialOutcome
    {
        // 1. A trial that cannot be started is a configuration fault, said loudly.
        [$plan, $days] = $this->configured();

        try {
            return DB::transaction(function () use ($billable, $plan, $days): LocalTrialOutcome {
                // 2. Everything else is decided on the locked row, so a purchase
                //    or a second worker cannot slip between check and write.
                $fresh = $this->lockedCopy($billable);

                if ($this->used($fresh)) {
                    return LocalTrialOutcome::ALREADY_USED;
                }

                if ($this->planIsActive($fresh)) {
                    return LocalTrialOutcome::PLAN_ACTIVE;
                }

                return $this->open($fresh, $plan, $days);
            });
        } catch (UniqueConstraintViolationException) {
            // MySQL inside a caller's own transaction reads an older snapshot:
            // the index then says what the check could not see.
            return LocalTrialOutcome::ALREADY_USED;
        }
    }

    /**
     * {@inheritDoc}
     */
    public function used(Model $billable): bool
    {
        return BillingPlanTime::forBillable($billable)
            ->where('kind', PlanTimeKind::TRIAL->value)
            ->exists();
    }

    /**
     * Write the row and the entitlement, together or neither.
     */
    protected function open(Model $fresh, string $plan, int $days): LocalTrialOutcome
    {
        $startsAt = CarbonImmutable::now()->startOfSecond();

        $trial = BillingPlanTime::query()->create([
            'billable_type' => $fresh->getMorphClass(),
            'billable_id' => (string) $fresh->getKey(),
            'kind' => PlanTimeKind::TRIAL,
            'key' => self::KEY,
            'sequence' => 1,
            'plan' => $plan,
            'reason' => 'local_trial',
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->addDays($days),
        ]);

        // The write rules may still refuse it (a tier set by hand, say): the
        // trial is then not used up.
        if (! $this->settlement->put($fresh, $trial, PlanStatus::TRIALING, $trial->ends_at, BillingSource::PLAN_TIME)) {
            $trial->delete();

            return LocalTrialOutcome::PLAN_ACTIVE;
        }

        $this->recorder->record(
            BillingEventType::LOCAL_TRIAL_STARTED,
            BillingSource::PLAN_TIME,
            $fresh,
            provider: BillingProvider::MANUAL,
            properties: [
                'plan_time_id' => $trial->getKey(),
                'plan' => $plan,
                'ends_at' => $trial->ends_at->toIso8601ZuluString(),
            ],
        );

        return LocalTrialOutcome::STARTED;
    }

    /**
     * Whether something is running a trial would shorten or sit on: a paid
     * rail, a manual grant that has not expired, a plan the application wrote
     * itself, or earned time still to run.
     */
    protected function planIsActive(Model $fresh): bool
    {
        if ($this->paidRail($fresh) !== null
            || $this->holdsForeignPlan($fresh)
            || $this->holdsPausedStorePlan($fresh)
        ) {
            return true;
        }

        $grant = $this->grantOnRecord($fresh);

        if ($grant instanceof BillingGrant && ($grant->expires_at === null || $grant->expires_at->isFuture())) {
            return true;
        }

        return BillingPlanTime::forBillable($fresh)
            ->open()
            ->get()
            ->contains(static fn (BillingPlanTime $row): bool => $row->isUnfinished());
    }

    /**
     * @return array{0: string, 1: int} the configured plan and length in days
     *
     * @throws LogicException
     */
    protected function configured(): array
    {
        if (! Features::hasPlanTimeFeatures()) {
            throw new LogicException('Local trials need the billing and plan-time features.');
        }

        $plan = config('magic-starter.billing.local_trial.plan');
        $days = (int) config('magic-starter.billing.local_trial.days');

        if (! is_string($plan) || ! $this->isGrantablePlan($plan) || $days < 1) {
            throw new LogicException(
                'magic-starter.billing.local_trial needs a plan of the tier order and at least one day.',
            );
        }

        return [
            $plan,
            $days,
        ];
    }
}
