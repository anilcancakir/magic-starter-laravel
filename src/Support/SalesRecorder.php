<?php

namespace AnilcanCakir\MagicStarter\Support;

use AnilcanCakir\MagicStarter\Enums\BillingProvider;
use AnilcanCakir\MagicStarter\Enums\BillingSaleKind;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Models\BillingSale;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use RuntimeException;

/**
 * The one writer of the sales record. Callers check `Features::hasSalesRecordFeatures()` first.
 *
 * Deliveries come at least once and in no order, so a row is found by its key and written once. A later
 * delivery or sweep fills in what the row did not know, and changes nothing it did: an unknown price never
 * replaces a known one, and the billable a transaction was first recorded for stays.
 */
class SalesRecorder
{
    /**
     * The columns a later call may fill in while they are still null.
     */
    private const FILLABLE_LATER = [
        'product_id',
        'product_key',
        'gross_minor',
        'currency',
        'tax_minor',
        'tax_share',
        'commission_share',
        'event_id',
    ];

    /**
     * Write one row, or complete the one already there. An amount without its currency is dropped, and so is
     * a share outside 0 to 1.
     *
     * @param  Model|null  $billable  Null when the caller cannot resolve one. The row is then written only for a
     *                                transaction already on record, under that row's billable.
     * @param  string|null  $refundId  A Stripe refund's own id, which keys its row in place of the transaction's.
     *
     * @throws RuntimeException When the database refuses the write. A query's own exception quotes its values,
     *                          and no amount may reach a log, so it is not passed on.
     */
    public function record(
        BillingSaleKind $kind,
        ?Model $billable,
        BillingProvider $provider,
        string $transactionId,
        CarbonInterface $occurredAt,
        bool $sandbox,
        ?string $productId = null,
        ?int $grossMinor = null,
        ?string $currency = null,
        ?int $taxMinor = null,
        ?float $taxShare = null,
        ?float $commissionShare = null,
        ?string $eventId = null,
        ?string $refundId = null,
    ): void {
        $priced = $grossMinor !== null && $currency !== null;
        $values = [
            'product_id' => $productId,
            'product_key' => BillingCatalogue::productForRailId($productId)['key'] ?? null,
            'gross_minor' => $priced ? $grossMinor : null,
            'currency' => $priced ? $currency : null,
            'tax_minor' => $taxMinor,
            'tax_share' => $this->share($taxShare),
            'commission_share' => $this->share($commissionShare),
            'event_id' => $eventId,
        ];
        $recordKey = implode(':', [$provider->value, $kind->keyFamily(), $refundId ?? $transactionId]);
        $attributes = [
            'provider' => $provider,
            'kind' => $kind,
            'sandbox' => $sandbox,
            'occurred_at' => $occurredAt->copy()->setTimezone((string) config('app.timezone')),
            'transaction_id' => $transactionId,
        ];

        try {
            $this->write($recordKey, $billable, $values, $attributes);
        } catch (QueryException $failure) {
            throw new RuntimeException(sprintf(
                'The sales record row [%s] could not be written (SQLSTATE %s).',
                $recordKey,
                $failure->getCode(),
            ));
        }
    }

    /**
     * Whether a row of this provider's transaction is on record.
     */
    public function holds(BillingProvider $provider, string $transactionId): bool
    {
        return $this->query()
            ->where('provider', $provider->value)
            ->where('transaction_id', $transactionId)
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $values  The columns a later call may still fill.
     * @param  array{provider: BillingProvider, kind: BillingSaleKind, sandbox: bool, occurred_at: CarbonInterface, transaction_id: string}  $attributes
     */
    private function write(string $recordKey, ?Model $billable, array $values, array $attributes): void
    {
        $sale = $this->query()->where('record_key', $recordKey)->first();

        if ($sale === null) {
            $subject = $this->billableOf($billable, $attributes['provider'], $attributes['transaction_id']);

            if ($subject === null) {
                return;
            }

            $sale = $this->query()->createOrFirst(['record_key' => $recordKey], [
                ...$values,
                ...$subject,
                ...$attributes,
            ]);
        }

        foreach (self::FILLABLE_LATER as $column) {
            if ($sale->getAttribute($column) === null && $values[$column] !== null) {
                $sale->setAttribute($column, $values[$column]);
            }
        }

        if ($sale->isDirty()) {
            $sale->save();
        }
    }

    /**
     * Take back the row of a refund that did not happen after all.
     */
    public function forgetRefund(BillingProvider $provider, string $refundId): void
    {
        $key = implode(':', [$provider->value, BillingSaleKind::REFUND->keyFamily(), $refundId]);

        $this->query()->where('record_key', $key)->delete();
    }

    /**
     * The billable a row of this transaction names: the one already on record for it, else the caller's.
     *
     * @return array{billable_type: string, billable_id: string}|null
     */
    private function billableOf(?Model $billable, BillingProvider $provider, string $transactionId): ?array
    {
        $first = $this->query()
            ->where('provider', $provider->value)
            ->where('transaction_id', $transactionId)
            ->first();

        if ($first instanceof BillingSale) {
            return ['billable_type' => $first->billable_type, 'billable_id' => $first->billable_id];
        }

        return $billable === null
            ? null
            : ['billable_type' => $billable->getMorphClass(), 'billable_id' => (string) $billable->getKey()];
    }

    private function share(?float $share): ?float
    {
        return $share !== null && $share >= 0 && $share <= 1 ? round($share, 6) : null;
    }

    /**
     * @return Builder<BillingSale>
     */
    private function query(): Builder
    {
        $model = MagicStarter::billingSaleModel();

        return $model::query();
    }
}
