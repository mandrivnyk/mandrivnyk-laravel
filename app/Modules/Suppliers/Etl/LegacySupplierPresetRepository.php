<?php

namespace App\Modules\Suppliers\Etl;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * P-514: read-only access to the legacy's supplier profiles, over `legacy_prokat` (`legacy_ro`,
 * read grants only).
 *
 * THE COLUMNS ARE LISTED, AND FOUR OF THEM ARE MISSING ON PURPOSE. `auth_login`, `auth_password`,
 * `auth_url` and `auth_extra` are live credentials of third parties - not ours, not test ones - and
 * they are not «read and then not printed»: they are NOT ASKED FOR. A `SELECT *` on this very table
 * once printed two live passwords into a session (CLAUDE.md), which is why the rule about listing
 * columns exists and why it is spelled out here instead of being assumed.
 *
 * `auth_type` IS carried, so the admin form can show which kind of entrance is missing.
 * `stock_id` is not carried (P-485: we keep one stock per variant), and `variant_rules` exists in
 * the legacy's db.php but not in its live table, so there is nothing to carry.
 */
class LegacySupplierPresetRepository
{
    /** Everything the profile is made of, except the four that are credentials. */
    public const COLUMNS = [
        'id', 'code', 'name', 'enabled', 'sort',
        'source_type', 'source_path', 'source_url', 'media_url',
        'auth_type',
        'sheet_index', 'skip_rows', 'column_map', 'brands',
        'price_multiplier', 'price_round', 'default_quantity',
        'update_price', 'update_stock', 'zero_missing',
        'used_update', 'used_multiplier', 'used_round',
        'create_datetime', 'edit_datetime',
    ];

    /** The four that stay in the legacy. Named so that a test can assert they are never selected. */
    public const CREDENTIALS = ['auth_login', 'auth_password', 'auth_url', 'auth_extra'];

    private function connection()
    {
        return DB::connection('legacy_prokat');
    }

    /** @return Collection<int, object> the profiles in the legacy's own order */
    public function presets(): Collection
    {
        return $this->connection()->table('shop_stocksync_supplier')
            ->select(self::COLUMNS)
            ->orderBy('id')
            ->get();
    }

    public function total(): int
    {
        return $this->connection()->table('shop_stocksync_supplier')->count();
    }

    /**
     * The reconciliation's cyrillic check. The legacy's collation is `utf8mb3_uca1400_ai_ci`, which
     * holds `Ñ` equal to `N`, so the comparison is BINARY (CLAUDE.md) - otherwise «Власний склад»
     * would match a name that merely looks like it.
     */
    public function nameMatchesExactly(string $code, string $name): bool
    {
        return $this->connection()->table('shop_stocksync_supplier')
            ->where('code', $code)
            ->whereRaw('name LIKE BINARY ?', [$name])
            ->exists();
    }
}
