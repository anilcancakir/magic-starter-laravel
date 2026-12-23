<?php

namespace AnilcanCakir\MagicStarter\Http\Controllers\Concerns;

use Illuminate\Http\Request;

/**
 * Reads the `per_page` and `page` of a list route, bounded so a caller can neither ask for the whole table
 * nor for an offset past the integer range.
 */
trait ReadsPagination
{
    /**
     * The page size asked for, held between 1 and the list's maximum; 15 when it is absent or not a number.
     */
    protected function pageSize(Request $request, int $max): int
    {
        return $this->boundedInput($request, 'per_page', $max) ?? 15;
    }

    /**
     * The page asked for, held between 1 and a million, far past any list's last page; 1 when it is absent or
     * not a number.
     *
     * Laravel's own reader takes any integer, and the offset of a huge one wraps to 0 and answers the first page.
     */
    protected function pageNumber(Request $request): int
    {
        return $this->boundedInput($request, 'page', 1_000_000) ?? 1;
    }

    /**
     * The number held between 1 and the maximum, or null when the input is not one.
     */
    private function boundedInput(Request $request, string $key, int $max): ?int
    {
        $asked = $request->input($key);

        // Compared before the cast: a number past the integer range has no defined integer value.
        return is_numeric($asked) ? (int) max(1, min((float) $asked, $max)) : null;
    }
}
