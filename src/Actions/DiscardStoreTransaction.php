<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\RecordsStoreTransaction;
use AnilcanCakir\MagicStarter\Support\StoreTransaction;

/**
 * The package default: no purchase history is kept.
 *
 * The package ships no table for one, because what a purchase is for is the
 * application's own business. While this class is bound the store job does not
 * read a transaction at all.
 *
 * Final, unlike the other defaults: there is no behaviour here to extend, and
 * the job skips this class, so a subclass would never be called.
 */
final class DiscardStoreTransaction implements RecordsStoreTransaction
{
    public function record(StoreTransaction $transaction): void {}
}
