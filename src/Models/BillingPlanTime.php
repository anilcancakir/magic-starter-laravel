<?php

namespace AnilcanCakir\MagicStarter\Models;

use AnilcanCakir\MagicStarter\Enums\BillingProvider;
use AnilcanCakir\MagicStarter\Enums\PlanTimeEndReason;
use AnilcanCakir\MagicStarter\Enums\PlanTimeKind;
use AnilcanCakir\MagicStarter\Support\ConditionallyUsesUuids;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * Free plan time of one billable: its local trial, or one earned month.
 *
 * A row is waiting while `starts_at` is null or ahead, running between
 * `starts_at` and `ends_at`, and over once `ends_at` passed or `ended_at` is
 * set. The state follows from the clock, so it is right before the hourly
 * command has closed the row.
 *
 * @property string|int $id
 * @property string $billable_type
 * @property string $billable_id
 * @property PlanTimeKind $kind
 * @property string $key
 * @property int $sequence
 * @property string $plan
 * @property string $reason
 * @property int|null $remaining_seconds
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 * @property Carbon|null $ended_at
 * @property PlanTimeEndReason|null $end_reason
 * @property array<string, int>|null $replaced_events
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Model|null $billable
 */
class BillingPlanTime extends Model
{
    use ConditionallyUsesUuids;

    /** @var string */
    protected $table = 'billing_plan_time';

    /** @var list<string> */
    protected $fillable = [
        'billable_type',
        'billable_id',
        'kind',
        'key',
        'sequence',
        'plan',
        'reason',
        'remaining_seconds',
        'starts_at',
        'ends_at',
        'ended_at',
        'end_reason',
        'replaced_events',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => PlanTimeKind::class,
            'sequence' => 'integer',
            'remaining_seconds' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'ended_at' => 'datetime',
            'end_reason' => PlanTimeEndReason::class,
            'replaced_events' => 'array',
        ];
    }

    /**
     * The subject the time belongs to, or null once that subject was deleted.
     *
     * @return MorphTo<Model, $this>
     */
    public function billable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Rows not closed yet.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('ended_at');
    }

    /**
     * Keep the newest stamp of a paid rail this time replaced, one per rail.
     */
    public function rememberReplaced(BillingProvider $provider, CarbonInterface $at): void
    {
        $events = $this->replaced_events ?? [];
        $events[$provider->value] = max($events[$provider->value] ?? 0, $at->getTimestamp());

        $this->forceFill(['replaced_events' => $events])->save();
    }

    /**
     * Whether the time is still ahead or running: not closed and not past.
     */
    public function isUnfinished(): bool
    {
        return $this->ended_at === null && ($this->ends_at === null || $this->ends_at->isFuture());
    }

    /**
     * The value the entitlement this row writes stores in `plan_product_id`.
     */
    public function productId(): string
    {
        return $this->kind->value . ':' . $this->getKey();
    }

    /**
     * Whether a `plan_product_id` names plan time rather than a rail's product.
     */
    public static function ownsProductId(?string $productId): bool
    {
        foreach (PlanTimeKind::cases() as $kind) {
            if (str_starts_with((string) $productId, $kind->value . ':')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Drop a deleted billable's rows, where the table was ever migrated.
     */
    public static function forget(Model $billable): void
    {
        $model = new self;

        if ($model->getConnection()->getSchemaBuilder()->hasTable($model->getTable())) {
            static::forBillable($billable)->delete();
        }
    }

    /**
     * Every row of one billable. The key is bound as a string, which a bare
     * integer would miss on PostgreSQL.
     *
     * @return Builder<static>
     */
    public static function forBillable(Model $billable): Builder
    {
        return static::query()
            ->where('billable_type', $billable->getMorphClass())
            ->where('billable_id', (string) $billable->getKey());
    }
}
