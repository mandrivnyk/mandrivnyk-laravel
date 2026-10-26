<?php

namespace App\Modules\Suppliers\PriceList;

/**
 * P-486: a price list opened for reading. The legacy had no interface - `shopStocksyncXlsx`,
 * `shopStocksyncXls` and `shopStocksyncYml` simply carried the same two methods, and the rest of the
 * plugin relied on that. Here that agreement is written down, and nothing else changes.
 *
 * A row is a list of cells as STRINGS, indexed by column (A = 0), with the gaps filled by '' - so a
 * profile that names column 7 reads column 7 whether the file wrote that cell or not.
 */
interface Sheet
{
    /** @return list<string> */
    public function sheetNames(): array;

    /**
     * @param  int  $index  zero-based sheet number
     * @param  int  $maxRows  0 - no limit
     * @return array<int, array<int, string>>
     */
    public function readSheet(int $index = 0, int $maxRows = 0): array;
}
