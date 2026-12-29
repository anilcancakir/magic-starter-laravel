<?php

namespace AnilcanCakir\MagicStarter\Support;

use AnilcanCakir\MagicStarter\Contracts\RecordsStoreTransaction;
use AnilcanCakir\MagicStarter\Enums\BillingProvider;
use AnilcanCakir\MagicStarter\Enums\ProductType;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * One store purchase, or the refund of one, as {@see RecordsStoreTransaction}
 * receives it.
 */
readonly class StoreTransaction
{
    /**
     * Construct this with named arguments: several neighbouring fields share a
     * type, and a transposed pair would raise nothing.
     *
     * @param  Model  $billable  The subject the purchase belongs to, whatever the application bills.
     * @param  BillingProvider  $provider  `APP_STORE` or `PLAY_STORE`.
     * @param  ProductType  $type  The catalogue's type for a product it lists. For any other product:
     *                             `SUBSCRIPTION`, or `CONSUMABLE` for every one-off purchase, because the
     *                             store does not say whether that is used up or kept.
     * @param  string  $transactionId  The store's own id. Unique together with `$provider`.
     * @param  string|null  $originalTransactionId  The transaction that started the subscription. Null when
     *                                              unknown, which is every swept purchase.
     * @param  string  $productId  The rail-native product id, `<subscription_id>:<base_plan_id>` on Play.
     * @param  int|null  $priceMinor  What was paid, or on a refund what was given back: never negative, in the
     *                                minor unit {@see Currency::exponent()} gives for `$currency` (999 is 9.99
     *                                USD, 999 JPY and 0.999 KWD). For the whole transaction, not per unit of
     *                                `$quantity`. Null when unknown, and then `$currency` is null as well.
     * @param  string|null  $currency  The ISO 4217 code the customer paid in, upper case.
     * @param  bool  $sandbox  True for a test purchase, which nobody paid for: keep it out of every total.
     * @param  CarbonInterface  $purchasedAt  When the store sold it, on a refund too.
     * @param  CarbonInterface|null  $refundedAt  Set only for a refund: when RevenueCat reported it, which can be
     *                                            later than the moment the store returned the money.
     * @param  string|null  $eventId  RevenueCat's id for the delivery, or null for a swept purchase. A purchase
     *                                and its refund are two events, so this is not a key for the transaction.
     * @param  int|null  $quantity  How many were bought in this one transaction, at least 1. Null when
     *                              RevenueCat did not say, which is not a claim that it was one: it sends the
     *                              quantity of some one-off purchases only, and never to a sweep.
     * @param  float|null  $taxShare  The fraction of the price RevenueCat estimates goes to taxes, 0 to 1. Null
     *                                when it did not say, which is every swept purchase.
     * @param  float|null  $commissionShare  The fraction it estimates the store keeps, 0 to 1. Null likewise.
     * @param  bool  $trialConversion  True for the renewal that ends a free trial.
     */
    public function __construct(
        public Model $billable,
        public BillingProvider $provider,
        public ProductType $type,
        public string $transactionId,
        public ?string $originalTransactionId,
        public string $productId,
        public ?int $priceMinor,
        public ?string $currency,
        public bool $sandbox,
        public CarbonInterface $purchasedAt,
        public ?CarbonInterface $refundedAt = null,
        public ?string $eventId = null,
        public ?int $quantity = null,
        public ?float $taxShare = null,
        public ?float $commissionShare = null,
        public bool $trialConversion = false,
    ) {}

    public function isRefund(): bool
    {
        return $this->refundedAt !== null;
    }
}
