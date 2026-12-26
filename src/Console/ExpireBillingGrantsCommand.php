<?php

namespace AnilcanCakir\MagicStarter\Console;

use AnilcanCakir\MagicStarter\Actions\AdministerBilling;
use AnilcanCakir\MagicStarter\Contracts\AdministersBilling;
use AnilcanCakir\MagicStarter\Enums\GrantEndReason;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Models\BillingGrant;
use AnilcanCakir\MagicStarter\Models\BillingPlanTime;
use AnilcanCakir\MagicStarter\Support\PlanTimeSettlement;
use Illuminate\Console\Command;
use Throwable;

/**
 * Ends the manual plan grants whose time has come: an expired grant the
 * billable is still on is revoked and closed as `expired`, and an open grant
 * the billable has moved off (a paid rail or a newer grant took the record) is
 * closed as `superseded` without any write.
 *
 * Every open grant is visited, not only the expired ones, because a grant a
 * paid rail took over would otherwise stay open until its expiry and then be
 * mistaken for the one on record. Each grant is settled by
 * {@see AdministerBilling::settleGrant()}, which ends it whatever the write
 * path answers, so a dropped revocation is not retried every hour.
 *
 * The package action is injected rather than the {@see AdministersBilling}
 * contract: settling a grant is this sweep's step, not an operator's act, so it
 * is not part of the contract a consumer overrides.
 *
 * Each grant is settled on its own: one that fails (a billable whose model
 * is gone, a database fault) is reported, counted and passed over, so it
 * cannot hold back every grant after it. The run then exits non-zero.
 *
 * With the `plan-time` feature on, the same run then settles every local trial
 * and earned month ({@see PlanTimeSettlement}).
 *
 * Scheduled hourly by the provider while billing is on. A table the adopter
 * has not migrated yet is skipped with a line rather than failing the run.
 */
class ExpireBillingGrantsCommand extends Command
{
    public const NAME = 'magic-starter:billing:expire-grants';

    /**
     * Open grants held in memory at once.
     */
    public const CHUNK_SIZE = 100;

    /**
     * @var string
     */
    protected $signature = self::NAME;

    /**
     * @var string
     */
    protected $description = 'End expired or replaced manual plan grants, then settle trials and earned months';

    /**
     * Settle the grants, then the plan time behind them.
     *
     * @return int non-zero when anything failed to settle
     */
    public function handle(AdministerBilling $administer, PlanTimeSettlement $settlement): int
    {
        // Grants first: the one that ran out has to leave the record before
        // the plan time behind it can begin.
        $grants = $this->expireGrants($administer);
        $planTime = $this->settlePlanTime($settlement);

        return $grants === self::SUCCESS && $planTime === self::SUCCESS ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Settle every open grant and print how many ended.
     */
    protected function expireGrants(AdministerBilling $administer): int
    {
        if (! (new BillingGrant)->getConnection()->getSchemaBuilder()->hasTable((new BillingGrant)->getTable())) {
            $this->components->info('Skipped grant expiry: billing_grants does not exist.');

            return self::SUCCESS;
        }

        $expired = 0;
        $superseded = 0;
        $failed = 0;

        // Keyset pagination, so closing a grant inside the walk does not shift
        // the page under it.
        BillingGrant::query()
            ->open()
            ->lazyById(self::CHUNK_SIZE)
            ->each(function (BillingGrant $grant) use ($administer, &$expired, &$superseded, &$failed): void {
                try {
                    $outcome = $administer->settleGrant($grant);
                } catch (Throwable $failure) {
                    report($failure);
                    $failed++;

                    return;
                }

                if ($outcome === GrantEndReason::EXPIRED) {
                    $expired++;
                } elseif ($outcome === GrantEndReason::SUPERSEDED) {
                    $superseded++;
                }
            });

        $this->components->info(sprintf('Expired %d grant(s), superseded %d.', $expired, $superseded));

        if ($failed === 0) {
            return self::SUCCESS;
        }

        $this->components->error(sprintf('%d grant(s) could not be settled; see the reported exceptions.', $failed));

        return self::FAILURE;
    }

    /**
     * Settle every billable holding an open trial or earned month, while the
     * feature is on. Each on its own, like a grant.
     */
    protected function settlePlanTime(PlanTimeSettlement $settlement): int
    {
        $model = new BillingPlanTime;

        if (! Features::hasPlanTimeFeatures()
            || ! $model->getConnection()->getSchemaBuilder()->hasTable($model->getTable())
        ) {
            return self::SUCCESS;
        }

        $seen = [];
        $failed = 0;

        BillingPlanTime::query()
            ->open()
            ->lazyById(self::CHUNK_SIZE)
            ->each(function (BillingPlanTime $row) use ($settlement, &$seen, &$failed): void {
                $subject = $row->billable_type . ':' . $row->billable_id;

                if (isset($seen[$subject])) {
                    return;
                }

                $seen[$subject] = true;

                try {
                    // A trashed or removed billable is left as it is: its
                    // delete action takes the rows along.
                    $billable = $row->billable;

                    if ($billable !== null) {
                        $settlement->settle($billable);
                    }
                } catch (Throwable $failure) {
                    report($failure);
                    $failed++;
                }
            });

        $this->components->info(sprintf('Settled the plan time of %d billable(s).', count($seen) - $failed));

        if ($failed === 0) {
            return self::SUCCESS;
        }

        $this->components->error(sprintf('%d billable(s) could not be settled; see the reported exceptions.', $failed));

        return self::FAILURE;
    }
}
