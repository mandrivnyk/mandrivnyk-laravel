<?php

namespace App\Modules\Suppliers\Profile;

use App\Modules\Rental\Models\CatalogueAttribute;
use App\Modules\Suppliers\Models\StockSyncSupplier;

/**
 * P-686: the read side of a profile's `attribute_map` - the supplier's own characteristic names against OUR
 * catalogue attributes. Names only: nothing here reads or writes a product's value.
 */
final class SupplierAttributeMap
{
    /**
     * What the profile's select offers: `code => «name (code)»`, sorted by name. The name is the Ukrainian one,
     * then any other the attribute has, then the code itself (14 of the attributes have no Ukrainian name).
     *
     * A code the profile already holds but the catalogue no longer has is offered too, marked as such: the select
     * validates against its options, and a stale entry must not make the whole profile unsavable.
     *
     * @return array<string, string>
     */
    public static function options(?StockSyncSupplier $supplier = null): array
    {
        $options = [];
        foreach (CatalogueAttribute::query()->with('translations')->orderBy('code')->get() as $attribute) {
            $names = $attribute->translations->pluck('name', 'locale');
            $name = trim((string) ($names['uk'] ?? $names->first() ?? ''));
            $options[$attribute->code] = $name === '' ? $attribute->code : $name.' ('.$attribute->code.')';
        }
        asort($options, SORT_NATURAL | SORT_FLAG_CASE);

        foreach (SupplierProfileForm::sanitizeAttributeMap($supplier?->attribute_map) as $code) {
            $options[$code] ??= $code.' ('.__('такого атрибута в каталозі немає').')';
        }

        return $options;
    }

    /**
     * The saved map with each code turned into the words the window shows. A code the catalogue no longer has
     * keeps its code and says so - the entry is the owner's, and a silent «skipped» would hide that it is stale.
     *
     * @return array<string, string> param => label
     */
    public static function targets(StockSyncSupplier $supplier): array
    {
        $map = SupplierProfileForm::sanitizeAttributeMap($supplier->attribute_map);
        if ($map === []) {
            return [];
        }
        $options = self::options($supplier);

        $targets = [];
        foreach ($map as $param => $code) {
            $targets[(string) $param] = $options[$code];
        }

        return $targets;
    }
}
