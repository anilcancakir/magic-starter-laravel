<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\EarnsPlanTime;
use AnilcanCakir\MagicStarter\Enums\BillingEventType;
use AnilcanCakir\MagicStarter\Enums\BillingProvider;
use AnilcanCakir\MagicStarter\Enums\BillingSource;
use AnilcanCakir\MagicStarter\Enums\PlanTimeEndReason;
use AnilcanCakir\MagicStarter\Enums\PlanTimeKind;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Models\BillingPlanTime;
use AnilcanCakir\MagicStarter\Support\BillingAdministrationRefused;
use AnilcanCakir\MagicStarter\Support\BillingEventRecorder;
use AnilcanCakir\MagicStarter\Support\PlanTimeBalance;
use AnilcanCakir\MagicStarter\Support\PlanTimeSettlement;
use AnilcanCakir\MagicStarter\Support\ReadsPaidRail;
use AnilcanCakir\MagicStarter\Support\SystemActor;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * The package's earned months: one row per month, so each one can wait, run,
 * be interrupted or be taken back on its own.
 */
class EarnPlanTime implements EarnsPlanTime
{
    use ReadsPaidRail;

    protected const MAXIMUM_MONTHS = 120;

    protected const MAXIMUM_REASON_LENGTH = 500;

    protected const MAXIMUM_KEY_LENGTH = 191;

    public function __construct(
        protected PlanTimeSettlement $settlement,
        protected BillingEventRecorder $recorder,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function earn(Model $billable, string $plan, int $months, string $reason, string $key): bool
    {
        // 1. The faults of the calling code, before anything is opened.
        $this->requireFeature();

        if (! $this->isGrantablePlan($plan)) {
            throw new InvalidArgumentException("[{$plan}] is not a plan of the tier order.");
        }

        if ($months < 1 || $months > self::MAXIMUM_MONTHS) {
            throw new InvalidArgumentException('Earned months must be between 1 and ' . self::MAXIMUM_MONTHS . '.');
        }

        $this->requireText('reason', $reason, self::MAXIMUM_REASON_LENGTH);
        $this->requireText('key', $key, self::MAXIMUM_KEY_LENGTH);

        try {
            return DB::transaction(function () use ($billable, $plan, $months, $reason, $key): bool {
                // 2. Under the row lock, so two workers with one key count it once.
                $fresh = $this->lockedCopy($billable);

                $recorded = BillingPlanTime::forBillable($fresh)
                    ->where('kind', PlanTimeKind::EARNED->value)
                    ->where('key', $key)
                    ->exists();

                if ($recorded) {
                    return false;
                }

                for ($sequence = 1; $sequence <= $months; $sequence++) {
                    BillingPlanTime::query()->create([
                        'billable_type' => $fresh->getMorphClass(),
                        'billable_id' => (string) $fresh->getKey(),
                        'kind' => PlanTimeKind::EARNED,
                        'key' => $key,
                        'sequence' => $sequence,
                        'plan' => $plan,
                        'reason' => $reason,
                    ]);
                }

                $this->recorder->record(
                    BillingEventType::PLAN_TIME_EARNED,
                    BillingSource::PLAN_TIME,
                    $fresh,
                    provider: BillingProvider::MANUAL,
                    properties: [
                        'plan' => $plan,
                        'months' => $months,
                        'reason' => $reason,
                        'key' => $key,
                    ],
                );

                // 3. Start them now, unless somebody else holds the record.
                $this->settlement->apply($fresh);

                return true;
            });
        } catch (UniqueConstraintViolationException) {
            // MySQL inside a caller's own transaction reads an older snapshot:
            // the index then says what the check could not see.
            return false;
        }
    }

    /**
     * {@inheritDoc}
     */
    public function balance(Model $billable): PlanTimeBalance
    {
        $now = CarbonImmutable::now();
        $waiting = 0;
        $running = 0;
        $ran = 0;

        $months = BillingPlanTime::forBillable($billable)
            ->where('kind', PlanTimeKind::EARNED->value)
            ->get();

        foreach ($months as $month) {
            if ($month->end_reason === PlanTimeEndReason::RAN
                || ($month->ended_at === null && $month->ends_at !== null && $month->ends_at->lessThanOrEqualTo($now))
            ) {
                $ran++;
            } elseif ($month->ended_at !== null) {
                continue;
            } elseif ($month->starts_at !== null && $month->starts_at->lessThanOrEqualTo($now)) {
                $running++;
            } else {
                $waiting++;
            }
        }

        return new PlanTimeBalance($waiting, $running, $ran);
    }

    /**
     * {@inheritDoc}
     */
    public function takeBack(Authenticatable $actor, BillingPlanTime $time, string $reason): void
    {
        $this->requireFeature();
        $this->requireText('reason', $reason, self::MAXIMUM_REASON_LENGTH);

        $billable = $time->billable;

        if (! $billable instanceof Model) {
            throw new InvalidArgumentException('The billable of this plan time no longer exists.');
        }

        try {
            DB::transaction(function () use ($actor, $billable, $time, $reason): void {
                $this->applyTakeBack($actor, $this->lockedCopy($billable), $time, $reason);
            });
        } catch (BillingAdministrationRefused $refusal) {
            // Recorded after the rollback, or the row would roll back with it.
            $this->recorder->record(
                BillingEventType::REQUEST_REFUSED,
                $this->sourceOfActor($actor),
                $billable,
                provider: $refusal->provider(),
                reason: $refusal->reason(),
                properties: [
                    'operation' => 'takeBack',
                ],
                actor: $actor,
            );

            throw $refusal;
        }
    }

    /**
     * Interrupt what is scheduled, close the one row, and let the settlement
     * lay the rest out again from now.
     *
     * @throws BillingAdministrationRefused `plan_time_over`, which rolls it back
     */
    protected function applyTakeBack(Authenticatable $actor, Model $fresh, BillingPlanTime $time, string $reason): void
    {
        $rows = BillingPlanTime::forBillable($fresh)
            ->open()
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $row = $rows->first(static fn (BillingPlanTime $open): bool => $open->getKey() === $time->getKey());

        if (! $row instanceof BillingPlanTime || ! $row->isUnfinished()) {
            throw new BillingAdministrationRefused('plan_time_over', BillingProvider::MANUAL);
        }

        $now = CarbonImmutable::now()->startOfSecond();

        $this->settlement->pause($rows->filter(static fn (BillingPlanTime $open): bool => $open->isUnfinished()), $now);
        $this->settlement->end($row, PlanTimeEndReason::REVOKED, $now);

        $this->recorder->record(
            BillingEventType::PLAN_TIME_TAKEN_BACK,
            $this->sourceOfActor($actor),
            $fresh,
            provider: BillingProvider::MANUAL,
            properties: [
                'plan_time_id' => $row->getKey(),
                'kind' => $row->kind->value,
                'plan' => $row->plan,
                'reason' => $reason,
            ],
            actor: $actor,
        );

        $this->settlement->apply($fresh, $this->sourceOfActor($actor));
    }

    private function sourceOfActor(Authenticatable $actor): BillingSource
    {
        return $actor instanceof SystemActor ? BillingSource::SYSTEM : BillingSource::ADMIN;
    }

    private function requireFeature(): void
    {
        if (! Features::hasPlanTimeFeatures()) {
            throw new LogicException('Plan time needs the billing and plan-time features.');
        }
    }

    private function requireText(string $name, string $value, int $maximum): void
    {
        if (trim($value) === '' || mb_strlen($value) > $maximum) {
            throw new InvalidArgumentException("The {$name} must be 1 to {$maximum} characters.");
        }
    }
}
