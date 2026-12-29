<?php

namespace AnilcanCakir\MagicStarter\Models;

use AnilcanCakir\MagicStarter\Enums\BillingProvider;
use AnilcanCakir\MagicStarter\Enums\BillingSaleKind;
use AnilcanCakir\MagicStarter\Support\ConditionallyUsesUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * One row of the sales record: a sale, a refund, a trial that started or an auto-renewal switched off.
 *
 * `record_key` says what the row is (`<provider>:<purchase|refund|trial_started|auto_renew_off>:<id>`) and is
 * unique, so a delivery that comes twice writes one row. The id is the transaction's, except on a Stripe
 * refund, where it is the refund's own: one payment can be refunded in parts.
 *
 * `gross_minor` is what was paid, or on a `refund` row what was given back, never negative, in the minor unit
 * {@see \AnilcanCakir\MagicStarter\Support\Currency::exponent()} gives for `currency`. Null means unknown.
 * `tax_share` and `commission_share` are fractions of it, between 0 and 1. A row with `sandbox` true is a
 * test that nobody paid for.
 *
 * `billable_type` and `billable_id` are plain strings with no foreign key, as in `billing_events`, so a row
 * outlives the account it is about and then names it by key alone.
 *
 * @property string|int $id
 * @property string $record_key
 * @property string $billable_type
 * @property string $billable_id
 * @property BillingProvider $provider
 * @property string|null $product_id
 * @property string|null $product_key
 * @property BillingSaleKind $kind
 * @property int|null $gross_minor
 * @property string|null $currency
 * @property int|null $tax_minor
 * @property float|null $tax_share
 * @property float|null $commission_share
 * @property bool $sandbox
 * @property Carbon $occurred_at
 * @property string $transaction_id
 * @property string|null $event_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Model|null $billable
 */
class BillingSale extends Model
{
    use ConditionallyUsesUuids;

    protected $table = 'billing_sales';

    /** @var list<string> */
    protected $fillable = [
        'record_key',
        'billable_type',
        'billable_id',
        'provider',
        'product_id',
        'product_key',
        'kind',
        'gross_minor',
        'currency',
        'tax_minor',
        'tax_share',
        'commission_share',
        'sandbox',
        'occurred_at',
        'transaction_id',
        'event_id',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'provider' => BillingProvider::class,
            'kind' => BillingSaleKind::class,
            'gross_minor' => 'integer',
            'tax_minor' => 'integer',
            'tax_share' => 'float',
            'commission_share' => 'float',
            'sandbox' => 'boolean',
            'occurred_at' => 'datetime',
        ];
    }

    /**
     * The subject the money is about, or null once it was deleted.
     *
     * @return MorphTo<Model, $this>
     */
    public function billable(): MorphTo
    {
        return $this->morphTo();
    }
}
