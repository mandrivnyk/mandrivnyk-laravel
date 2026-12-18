<?php

namespace App\Modules\Suppliers\Catalogue;

use App\Modules\Rental\Models\CatalogueAttribute;
use App\Modules\Rental\Models\CatalogueAttributeValue;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Suppliers\Models\StockSyncSupplier;
use App\Modules\Suppliers\Profile\SupplierAttributeMap;
use App\Modules\Suppliers\Profile\SupplierProfileForm;
use Illuminate\Support\Facades\DB;

/**
 * P-688: the characteristics of a supplier's offer that the profile MAPS (P-686), turned into values of the
 * draft product. Two halves with one rule between them: `plan()` only LOOKS - the window shows what each
 * line would become and the operator leaves the ones he wants - and `write()` creates, for the kept lines
 * only, the options a line needs and the value rows that point at them.
 *
 * A line the profile does not map, or maps to a code the catalogue lost, is not in the plan at all: it was
 * already shown as «пропускається» (P-686). A line is KEYED by its own words, not by its place in the list,
 * so the key the window sent is still the same line when the source is read again to write.
 *
 * No type is given to the product: the card's block reads every value of the product and marks the ones
 * outside its type (AttributesBlockPresenter), so a draft without a type still shows them.
 */
final class SupplierAttributeValues
{
    /**
     * @param  list<array{name: string, value: string}>  $pairs  the source's own characteristics
     * @return list<array{key: string, name: string, value: string, attribute: CatalogueAttribute, attributeLabel: string, option: ?string, new: bool, refused: ?string, crowded: bool}>
     */
    public function plan(StockSyncSupplier $supplier, array $pairs): array
    {
        $map = SupplierProfileForm::sanitizeAttributeMap($supplier->attribute_map);
        if ($map === [] || $pairs === []) {
            return [];
        }
        $labels = SupplierAttributeMap::targets($supplier);
        $attributes = CatalogueAttribute::query()->whereIn('code', array_values($map))->get()->keyBy('code');
        $resolver = new SupplierAttributeOption;

        $lines = [];
        $seen = [];
        foreach ($pairs as $pair) {
            $code = $map[$pair['name']] ?? null;
            $attribute = $code === null ? null : $attributes->get($code);
            $value = trim($pair['value']);
            if ($attribute === null || $value === '') {
                continue;
            }
            // The same word twice on one attribute is one line (and, written, one row).
            $same = $attribute->id.'|'.SupplierAttributeOption::normalize($value);
            if (isset($seen[$same])) {
                continue;
            }
            $seen[$same] = true;

            $refused = match (true) {
                $attribute->value_type->isContainer() => 'container',
                mb_strlen($value) > SupplierAttributeOption::MAX_LENGTH => 'long',
                default => null,
            };
            $option = $refused === null ? $resolver->find($attribute, $value) : null;

            $lines[] = [
                'key' => substr(sha1($pair['name']."\0".$pair['value']), 0, 12),
                'name' => $pair['name'],
                'value' => $value,
                'attribute' => $attribute,
                'attributeLabel' => $labels[$pair['name']] ?? $code,
                'option' => $option?->value,
                'new' => $refused === null && $option === null,
                'refused' => $refused,
                'crowded' => false,
            ];
        }

        // A one-valued attribute that two different words would land on: said, not decided (the operator keeps one).
        $perAttribute = [];
        foreach ($lines as $line) {
            if ($line['refused'] === null) {
                $perAttribute[$line['attribute']->id] = ($perAttribute[$line['attribute']->id] ?? 0) + 1;
            }
        }
        foreach ($lines as $i => $line) {
            $lines[$i]['crowded'] = $line['refused'] === null
                && ! $line['attribute']->is_multiple
                && $perAttribute[$line['attribute']->id] > 1;
        }

        return $lines;
    }

    /**
     * Writes the kept lines into the product. Idempotent per (product, attribute, option): the unique key of the
     * table does not hold a NULL variant, so the guard is here.
     *
     * @param  list<array{value: string, attribute: CatalogueAttribute, refused: ?string}>  $kept
     * @return array{written: int, options: int}
     */
    public function write(CatalogueProduct $product, array $kept): array
    {
        $resolver = new SupplierAttributeOption;

        return DB::transaction(function () use ($product, $kept, $resolver): array {
            $written = 0;
            $created = 0;
            foreach ($kept as $line) {
                if ($line['refused'] !== null) {
                    continue;
                }
                ['option' => $option, 'new' => $new] = $resolver->resolve($line['attribute'], $line['value']);
                $created += $new ? 1 : 0;

                $exists = CatalogueAttributeValue::query()
                    ->where('catalogue_product_id', $product->id)
                    ->where('catalogue_attribute_id', $line['attribute']->id)
                    ->where('catalogue_attribute_value_option_id', $option->id)
                    ->whereNull('catalogue_product_variant_id')
                    ->exists();
                if ($exists) {
                    continue;
                }

                $last = CatalogueAttributeValue::where('catalogue_product_id', $product->id)
                    ->where('catalogue_attribute_id', $line['attribute']->id)->max('sort');
                CatalogueAttributeValue::create([
                    'catalogue_product_id' => $product->id,
                    'catalogue_attribute_id' => $line['attribute']->id,
                    'catalogue_attribute_value_option_id' => $option->id,
                    'catalogue_product_variant_id' => null,
                    'sort' => $last === null ? 0 : (int) $last + 1,
                ]);
                $written++;
            }

            return ['written' => $written, 'options' => $created];
        });
    }
}
