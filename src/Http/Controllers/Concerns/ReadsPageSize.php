<?php

namespace AnilcanCakir\MagicStarter\Http\Controllers\Concerns;

use Illuminate\Http\Request;

/**
 * Reads the `per_page` of a list route, bounded so a caller can never ask for the whole table.
 */
trait ReadsPageSize
{
    /**
     * The page size asked for, held between 1 and the list's maximum; 15 when it is absent or not a number.
     */
    protected function pageSize(Request $request, int $max): int
    {
        $asked = $request->input('per_page');

        // Compared before the cast: a number past the integer range has no defined integer value.
        return is_numeric($asked) ? (int) max(1, min((float) $asked, $max)) : 15;
    }
}
