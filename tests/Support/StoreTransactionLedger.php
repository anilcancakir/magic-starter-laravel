<?php

namespace AnilcanCakir\MagicStarter\Tests\Support;

use AnilcanCakir\MagicStarter\Contracts\RecordsStoreTransaction;
use AnilcanCakir\MagicStarter\Support\StoreTransaction;
use RuntimeException;

/**
 * Records every transaction it is handed, and fails on demand the way an
 * application's own table can.
 */
class StoreTransactionLedger implements RecordsStoreTransaction
{
    /** @var list<StoreTransaction> */
    public array $transactions = [];

    /** How many of the next calls throw instead of recording. */
    public int $failures = 0;

    public function record(StoreTransaction $transaction): void
    {
        if ($this->failures > 0) {
            $this->failures--;

            throw new RuntimeException('The purchase table is unreachable.');
        }

        $this->transactions[] = $transaction;
    }
}
