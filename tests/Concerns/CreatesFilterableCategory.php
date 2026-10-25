<?php

namespace Tests\Concerns;

use App\Modules\Rental\Enums\AttributeStatus;
use App\Modules\Rental\Enums\AttributeValueType;
use App\Modules\Rental\Models\CatalogueAttribute;
use App\Modules\Rental\Models\CatalogueAttributeValue;
use App\Modules\Rental\Models\CatalogueAttributeValueOption;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;

/**
 * P-460: a category with a filter list and products that carry values of those characteristics, built the way the ETL leaves them
 * (a boolean has two options whose legacy_id is 1 and 0; a weight is a dimension whose option holds the number in the canonical unit).
 */
trait CreatesFilterableCategory
{
    private int $filterSort = 0;

    protected function characteristic(CatalogueCategory $category, string $code, AttributeValueType $type, string $uk, ?string $unit = null, bool $selectable = true): CatalogueAttribute
    {
        $attribute = CatalogueAttribute::create([
            'code' => $code, 'value_type' => $type, 'unit' => $unit, 'is_selectable' => $selectable,
            'is_multiple' => false, 'status' => AttributeStatus::Public, 'sort' => 1,
        ]);
        $attribute->translations()->create(['locale' => 'uk', 'name' => $uk]);
        $attribute->translations()->create(['locale' => 'ru', 'name' => 'ru '.$uk]);
        $category->filters()->attach($attribute->id, ['sort' => $this->filterSort++]);

        return $attribute;
    }

    /** @return array{0: int, 1: int} the ids of the options "yes" and "no" of a boolean characteristic */
    protected function yesNo(CatalogueAttribute $attribute): array
    {
        $no = CatalogueAttributeValueOption::create(['catalogue_attribute_id' => $attribute->id, 'value' => 'Нет', 'legacy_id' => 0, 'sort' => 0]);
        $yes = CatalogueAttributeValueOption::create(['catalogue_attribute_id' => $attribute->id, 'value' => 'Да', 'legacy_id' => 1, 'sort' => 1]);

        return [$yes->id, $no->id];
    }

    protected function option(CatalogueAttribute $attribute, string $value, ?float $numeric = null, ?string $uk = null): CatalogueAttributeValueOption
    {
        $option = CatalogueAttributeValueOption::create(['catalogue_attribute_id' => $attribute->id, 'value' => $value, 'value_numeric' => $numeric, 'sort' => 0]);
        if ($uk !== null) {
            $option->translations()->create(['locale' => 'uk', 'value' => $uk]);
        }

        return $option;
    }

    protected function give(CatalogueProduct $product, CatalogueAttribute $attribute, CatalogueAttributeValueOption $option, ?int $variantId = null): void
    {
        CatalogueAttributeValue::create([
            'catalogue_product_id' => $product->id, 'catalogue_attribute_id' => $attribute->id,
            'catalogue_attribute_value_option_id' => $option->id, 'catalogue_product_variant_id' => $variantId, 'sort' => 0,
        ]);
    }
}
