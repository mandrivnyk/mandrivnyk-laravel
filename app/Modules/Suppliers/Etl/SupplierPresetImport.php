<?php

namespace App\Modules\Suppliers\Etl;

use App\Modules\Suppliers\Models\StockSyncSupplier;

/**
 * P-514: the legacy's five supplier profiles become ours, and their credentials do not.
 *
 * The whole stocksync chain (P-485 … P-490) was carried over and never once run on a real profile,
 * because the table was empty: P-490 had never touched dev at all and everything was proved by
 * tests and `--file`. This fills the table.
 *
 * Three habits, all of them the project's own:
 *   - it is a DRY RUN unless told otherwise, like P-489's preview;
 *   - a profile already in the database is NOT touched without `--overwrite`: the owner may have
 *     corrected something by hand, and an import must not wipe that;
 *   - the identity is `code`, which is unique on both sides. There is no `legacy_id` column here
 *     and this card does not add one - the legacy's own key for a profile IS its code.
 *
 * What this import does NOT prove is written in the card: the column layouts travel VERBATIM and
 * UNVERIFIED. The one real file we hold is a snapshot of an older upload whose layout no longer
 * matches the live profile (measured 27.10: travel_extreme's price column is 18, and that file has
 * ten columns), so the first real price list P-487 fetches is what will check them. Inventing a
 * check without the file would check our own assumptions.
 */
class SupplierPresetImport
{
    /** Carried straight across, same name on both sides. */
    private const SAME = [
        'code', 'name', 'sort',
        'source_type', 'source_path', 'source_url', 'media_url',
        'auth_type',
        'sheet_index', 'skip_rows',
        'price_round', 'default_quantity',
        'used_round',
    ];

    private const BOOLEANS = ['update_price', 'update_stock', 'zero_missing', 'used_update'];

    private const DECIMALS = ['price_multiplier', 'used_multiplier'];

    /**
     * The legacy row as the profile we would store. The four credential columns are set EMPTY here,
     * not omitted: a profile must look like a stored one, and «empty» is the statement the admin
     * form reads as «the entrance is still missing».
     *
     * @return array<string, mixed>
     */
    public static function attributes(object $row): array
    {
        $attributes = [];
        foreach (self::SAME as $column) {
            $attributes[$column] = $row->{$column} ?? '';
        }
        foreach (self::BOOLEANS as $column) {
            $attributes[$column] = (bool) ($row->{$column} ?? false);
        }
        foreach (self::DECIMALS as $column) {
            $attributes[$column] = (float) ($row->{$column} ?? 0);
        }

        // `enabled` is the legacy's name for it, and it travels AS IS: `own` arrives switched off,
        // which is right - it is switched off in the legacy too.
        $attributes['is_enabled'] = (bool) ($row->enabled ?? false);
        $attributes['column_map'] = self::json($row->column_map ?? null);
        $attributes['brands'] = self::json($row->brands ?? null) ?? [];
        // In the legacy's db.php but not in its live table: there is nothing to carry.
        $attributes['variant_rules'] = null;

        $attributes['auth_login'] = '';
        $attributes['auth_password'] = null;
        $attributes['auth_url'] = '';
        $attributes['auth_extra'] = null;

        return $attributes;
    }

    /**
     * @param  iterable<object>  $rows
     * @return array{create: list<string>, update: list<string>, keep: list<string>, written: int}
     */
    public static function run(iterable $rows, bool $apply = false, bool $force = false): array
    {
        $plan = ['create' => [], 'update' => [], 'keep' => [], 'written' => 0];

        foreach ($rows as $row) {
            $attributes = self::attributes($row);
            $code = (string) $attributes['code'];
            $existing = StockSyncSupplier::where('code', $code)->first();

            if ($existing === null) {
                $plan['create'][] = $code;
            } elseif ($force) {
                $plan['update'][] = $code;
            } else {
                $plan['keep'][] = $code;

                continue;
            }

            if (! $apply) {
                continue;
            }

            // On `--overwrite` the credentials the owner has already typed in are LEFT ALONE: the four
            // columns are dropped from the update, not overwritten with the empty ones above. An
            // import that erased a password the owner had entered by hand would be worse than no
            // import at all.
            $write = $attributes;
            if ($existing !== null) {
                foreach (LegacySupplierPresetRepository::CREDENTIALS as $column) {
                    unset($write[$column]);
                }
            }
            StockSyncSupplier::updateOrCreate(['code' => $code], $write);
            $plan['written']++;
        }

        return $plan;
    }

    /** @return array<mixed>|null */
    private static function json(mixed $raw): ?array
    {
        if (is_array($raw)) {
            return $raw;
        }
        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? $decoded : null;
    }
}
