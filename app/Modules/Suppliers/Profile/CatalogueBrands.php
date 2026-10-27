<?php

namespace App\Modules\Suppliers\Profile;

use Illuminate\Support\Facades\DB;

/**
 * P-520: the right-hand list of "Бренди постачальника" - the legacy's `shopStocksyncReconciler::brands()`:
 * the values of the catalogue's "Бренд" feature that some product actually carries, empty ones left out,
 * in alphabetical order. Our feature is the attribute with code `brand` (the same one SupplierScope reads).
 */
class CatalogueBrands
{
    /** @return list<string> */
    public static function all(): array
    {
        return DB::table('catalogue_attribute_values as av')
            ->join('catalogue_attribute_value_options as o', 'o.id', '=', 'av.catalogue_attribute_value_option_id')
            ->join('catalogue_attributes as a', 'a.id', '=', 'o.catalogue_attribute_id')
            ->where('a.code', 'brand')
            ->where('o.value', '!=', '')
            ->orderBy('o.value')
            ->select('o.value as brand')
            ->pluck('brand')
            // DISTINCT would fold "Ñ" into "N" under the table's collation; PHP compares bytes.
            ->unique()
            ->values()
            ->all();
    }
}
