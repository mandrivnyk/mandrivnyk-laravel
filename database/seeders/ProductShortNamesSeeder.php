<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * docs/tasks/P-257-short-names-are-filled-by-a-command.md. The short names the owner dictated on 2026-10-12
 * (docs/tasks/P-185-model-row-is-cut.md). They do not come from legacy, so by the rule in CLAUDE.md they live
 * in a seeder: restoring dev must bring them back. This is the ONLY place the seven values are written down;
 * `rental:catalogue:short-names:fill` reads {@see self::NAMES} and applies them.
 *
 * Keys are `catalogue_products.id`, NOT `legacy_id`. Id 6 is "маска Clear" on purpose: the owner first said
 * "Mojo Clear" and corrected himself; the legacy name of that product has no "Mojo" in it.
 *
 * Never overwrites: a `short_name` somebody already filled (by hand, in the admin) is left as it is.
 */
class ProductShortNamesSeeder extends Seeder
{
    /** @var array<int, string> */
    public const NAMES = [
        8 => 'FreeRide',
        20 => 'Mountain 80',
        60 => 'SOL Fisher',
        7 => 'Mojo Vermillon',
        5 => 'Mojo Lemon',
        4 => 'SkyFall',
        6 => 'маска Clear',
    ];

    public function run(): void
    {
        self::apply();
    }

    /** @return \Illuminate\Support\Collection<int, ?string> the stored value per id, for the seven ids that exist */
    public static function current(): \Illuminate\Support\Collection
    {
        return DB::table('catalogue_products')->whereIn('id', array_keys(self::NAMES))->pluck('short_name', 'id');
    }

    /** Writes each name into an EMPTY short_name of an existing product; returns how many rows changed. */
    public static function apply(): int
    {
        $changed = 0;
        foreach (self::NAMES as $id => $name) {
            $changed += DB::table('catalogue_products')
                ->where('id', $id)
                ->where(fn ($q) => $q->whereNull('short_name')->orWhere('short_name', ''))
                ->update(['short_name' => $name]);
        }

        return $changed;
    }
}
