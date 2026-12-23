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
 */
class DiscardStoreTransaction implements RecordsStoreTransaction
{
    public function record(StoreTransaction $transaction): void {}
}
