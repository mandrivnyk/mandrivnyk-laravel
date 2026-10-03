<?php

namespace App\Modules\Rental\Etl;

use App\Modules\Rental\Enums\AttributeValueType;
use App\Modules\Rental\Models\CatalogueAttribute;
use App\Modules\Rental\Models\CatalogueAttributeTranslation;
use App\Modules\Rental\Models\CatalogueAttributeValue;
use App\Modules\Rental\Models\CatalogueAttributeValueOption;
use App\Modules\Rental\Models\CatalogueAttributeValueOptionTranslation;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductType;
use App\Modules\Rental\Models\CatalogueProductTypeTranslation;
use App\Modules\Rental\Models\CatalogueProductVariant;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * `rental:catalogue:features:import` — docs/tasks/P-89-features-etl.md,
 * ADR 0022, P-31 (the schema).
 *
 * Idempotent like `CatalogueImporter`: every write is an `updateOrCreate`
 * keyed by `legacy_id` (types, attributes) or by the unique key the schema
 * already has:
 *  - value options: `(catalogue_attribute_id, legacy_id)` — **not** `legacy_id`
 *    alone: the four legacy dictionary tables number their rows independently,
 *    so `shop_feature_values_varchar.id = 5` and `_color.id = 5` both exist.
 *    The attribute fixes the table, so the pair is unique;
 *  - translations: `(parent, locale)`;
 *  - values: `(product, variant, attribute, option)`. This table has no
 *    `legacy_id` (P-31 left it out on purpose); the key is compared with
 *    `IS NULL` for a product-level value, because a unique index does not
 *    stop two NULL variants from coexisting — the importer has to.
 *
 * Runs after `rental:catalogue:import` and `rental:catalogue:variants:import`:
 * values attach to products and (sku-level ones) to variants by `legacy_id`.
 * A product or variant that is missing stops the run with an exception, as in
 * `VariantImporter` — silently dropping a value is the thing to avoid.
 *
 * Three rules from the card that look like details and are not:
 *  - **"Не указано" is not `false`.** A legacy boolean stores only 0 (No) and
 *    1 (Yes); the third state is the *absence of a row*. Nothing is written for
 *    an absent pair, so it stays absent. The dictionary of a boolean attribute
 *    holds exactly two options, and there is no way to store a third.
 *  - **A value carries its unit.** `value` is the text shown (`5.6 kg`),
 *    `unit` the unit as typed, `value_numeric` the number in the base unit.
 *    The unit is in the text too, because the dictionary is unique on
 *    `(attribute, value)` and `100 cm` and `100 m` are two different values.
 *  - **Data is carried as it is.** The colour dictionary holds names such as
 *    `999985` and `14` (codes that leaked into the name field) and two blank
 *    names; they are transferred unchanged and counted by the reconciler. A
 *    blank name gets no translation row (an empty row is worse than none), but
 *    the option itself is kept.
 *
 * Ukrainian: a `locale='uk'` row exists only where `mylang` has non-blank
 * text. Russian: always from the legacy column, unless that is blank.
 */
class FeatureImporter
{
    public function __construct(private readonly LegacyFeatureSource $legacy) {}

    public function import(): FeatureImportSummary
    {
        $summary = new FeatureImportSummary;

        DB::transaction(function () use ($summary) {
            $typeIdMap = $this->importTypes($summary);
            $attributeMap = $this->importAttributes($summary);
            $this->importTypeAttributes($summary, $typeIdMap, $attributeMap['byLegacyId'], $attributeMap['typeByLegacyId']);
            $optionMap = $this->importOptions($summary, $attributeMap);
            $this->importValues($summary, $attributeMap['byLegacyId'], $optionMap);
            $this->assignProductTypes($summary, $typeIdMap);
        });

        return $summary;
    }

    /**
     * @return array<int, int> legacy shop_type.id => catalogue_product_types.id
     */
    private function importTypes(FeatureImportSummary $summary): array
    {
        $map = [];

        foreach ($this->legacy->types() as $row) {
            $type = CatalogueProductType::updateOrCreate(
                ['legacy_id' => (int) $row->id],
                [
                    // Legacy has no code (P-31 deviation 5). `type-<id>` is a
                    // stable placeholder, not a name: the owner can rename it.
                    'code' => 'type-'.(int) $row->id,
                    'icon' => $this->blankToNull($row->icon),
                    'sort' => (int) $row->sort,
                ],
            );
            $map[(int) $row->id] = $type->id;
            $summary->types++;

            if ($this->blankToNull($row->name) !== null) {
                CatalogueProductTypeTranslation::updateOrCreate(
                    ['catalogue_product_type_id' => $type->id, 'locale' => 'ru'],
                    ['name' => $row->name],
                );
                $summary->typeTranslationsRu++;
            }
            // No uk: `mylang` has no `type` rows at all (measured 2026-10-03).
        }

        return $map;
    }

    /**
     * @return array{byLegacyId: array<int, int>, typeByLegacyId: array<int, string>}
     */
    private function importAttributes(FeatureImportSummary $summary): array
    {
        $ukNames = $this->legacy->featureUkNames();
        $byLegacyId = [];
        $typeByLegacyId = [];

        // Containers first, so a component can name its parent whatever the id order.
        $features = $this->legacy->features()->sortBy(fn ($f) => LegacyFeatureType::isComposite($f->type) ? 0 : 1)->values();

        foreach ($features as $row) {
            $valueType = LegacyFeatureType::valueType($row->type);
            if ($valueType === null) {
                throw new RuntimeException(
                    "FeatureImporter: shop_feature.id={$row->id} has type '{$row->type}', which maps to no AttributeValueType. ".
                    'Stop and ask: this is a ninth type nobody planned for.'
                );
            }

            $hasParent = $row->parent_id !== null && (int) $row->parent_id !== 0;
            if ($hasParent && ! isset($byLegacyId[(int) $row->parent_id])) {
                throw new RuntimeException(
                    "FeatureImporter: shop_feature.id={$row->id} is a component of {$row->parent_id}, which is not a carried container."
                );
            }

            $attribute = CatalogueAttribute::updateOrCreate(
                ['legacy_id' => (int) $row->id],
                [
                    'code' => $row->code,
                    'value_type' => $valueType->value,
                    'unit' => LegacyFeatureType::baseUnit($row->type),
                    'is_selectable' => (int) $row->selectable !== 0,
                    'is_multiple' => (int) $row->multiple !== 0,
                    'status' => $row->status,
                    'parent_id' => $hasParent ? $byLegacyId[(int) $row->parent_id] : null,
                    'component_index' => LegacyFeatureType::componentIndex($row->code, $row->parent_id),
                ],
            );
            $byLegacyId[(int) $row->id] = $attribute->id;
            $typeByLegacyId[(int) $row->id] = $valueType->value;
            $summary->attributes++;
            $valueType->isContainer() && $summary->containers++;
            $hasParent && $summary->components++;

            if ($this->blankToNull($row->name) !== null) {
                CatalogueAttributeTranslation::updateOrCreate(
                    ['catalogue_attribute_id' => $attribute->id, 'locale' => 'ru'],
                    ['name' => $row->name],
                );
                $summary->attributeTranslationsRu++;
            }

            $uk = $ukNames[(int) $row->id] ?? null;
            if ($uk !== null) {
                CatalogueAttributeTranslation::updateOrCreate(
                    ['catalogue_attribute_id' => $attribute->id, 'locale' => 'uk'],
                    ['name' => $uk],
                );
                $summary->attributeTranslationsUk++;
            }
        }

        return ['byLegacyId' => $byLegacyId, 'typeByLegacyId' => $typeByLegacyId];
    }

    /**
     * @param  array<int, int>  $typeIdMap
     * @param  array<int, int>  $attributeIdMap
     * @param  array<int, string>  $attributeTypes  legacy feature id => value_type
     */
    private function importTypeAttributes(FeatureImportSummary $summary, array $typeIdMap, array $attributeIdMap, array $attributeTypes): void
    {
        $wanted = [];

        foreach ($this->legacy->typeFeatures() as $row) {
            $typeId = $typeIdMap[(int) $row->type_id] ?? null;
            $attributeId = $attributeIdMap[(int) $row->feature_id] ?? null;

            if ($typeId === null) {
                throw new RuntimeException("FeatureImporter: shop_type_features points at type {$row->type_id}, which was not imported.");
            }
            if ($attributeId === null) {
                throw new RuntimeException("FeatureImporter: shop_type_features points at feature {$row->feature_id}, which was not imported.");
            }

            if (AttributeValueType::from($attributeTypes[(int) $row->feature_id])->isContainer()) {
                $summary->typeAttributeLinksOnContainers++;
            }

            $wanted[$typeId][$attributeId] = ['sort' => (int) $row->sort];
            $summary->typeAttributeLinks++;
        }

        foreach ($typeIdMap as $typeId) {
            CatalogueProductType::findOrFail($typeId)->attributes()->sync($wanted[$typeId] ?? []);
        }
    }

    /**
     * @param  array{byLegacyId: array<int, int>, typeByLegacyId: array<int, string>}  $attributeMap
     * @return array<int, array<int, int>> legacy feature id => (legacy value id => option id)
     */
    private function importOptions(FeatureImportSummary $summary, array $attributeMap): array
    {
        $uk = $this->legacy->valueUkNames();
        $map = [];

        foreach ($this->legacy->dictionary() as $row) {
            $attributeId = $attributeMap['byLegacyId'][(int) $row->feature_id] ?? null;
            $valueType = $attributeMap['typeByLegacyId'][(int) $row->feature_id] ?? null;
            if ($attributeId === null || $valueType === null) {
                continue;
            }

            $attrs = match ($valueType) {
                AttributeValueType::Varchar->value => [
                    'value' => (string) $row->value, 'value_numeric' => null, 'unit' => null, 'color_code' => null,
                ],
                AttributeValueType::Color->value => [
                    'value' => (string) $row->value, 'value_numeric' => null, 'unit' => null,
                    'color_code' => $row->code === null ? null : (int) $row->code,
                ],
                AttributeValueType::Double->value => [
                    'value' => LegacyFeatureType::displayNumber((float) $row->value),
                    'value_numeric' => (float) $row->value, 'unit' => null, 'color_code' => null,
                ],
                default => [
                    'value' => LegacyFeatureType::displayNumber((float) $row->value, $row->unit),
                    'value_numeric' => (float) $row->base,
                    'unit' => $this->blankToNull($row->unit),
                    'color_code' => null,
                ],
            };

            $option = CatalogueAttributeValueOption::updateOrCreate(
                ['catalogue_attribute_id' => $attributeId, 'legacy_id' => (int) $row->id],
                $attrs + ['sort' => (int) $row->sort],
            );
            $map[(int) $row->feature_id][(int) $row->id] = $option->id;
            $summary->options++;

            if (in_array($valueType, [AttributeValueType::Varchar->value, AttributeValueType::Color->value], true)) {
                if ($this->blankToNull($attrs['value']) !== null) {
                    CatalogueAttributeValueOptionTranslation::updateOrCreate(
                        ['catalogue_attribute_value_option_id' => $option->id, 'locale' => 'ru'],
                        ['value' => $attrs['value']],
                    );
                    $summary->optionTranslationsRu++;
                }

                $text = $uk[$valueType][(int) $row->id] ?? null;
                if ($text !== null) {
                    CatalogueAttributeValueOptionTranslation::updateOrCreate(
                        ['catalogue_attribute_value_option_id' => $option->id, 'locale' => 'uk'],
                        ['value' => $text],
                    );
                    $summary->optionTranslationsUk++;
                }
            }
        }

        // A boolean has no dictionary table: two rows, whose `legacy_id` is
        // the literal 0 / 1 legacy keeps in `feature_value_id`. Russian text
        // from Webasyst's own ru locale ("Да"/"Нет"); its uk locale file
        // carries the same Russian words, so no uk row.
        foreach ($attributeMap['typeByLegacyId'] as $featureId => $valueType) {
            if ($valueType !== AttributeValueType::Boolean->value) {
                continue;
            }

            foreach ([[0, 'Нет'], [1, 'Да']] as [$legacyValue, $text]) {
                $option = CatalogueAttributeValueOption::updateOrCreate(
                    ['catalogue_attribute_id' => $attributeMap['byLegacyId'][$featureId], 'legacy_id' => $legacyValue],
                    ['value' => $text, 'value_numeric' => null, 'unit' => null, 'color_code' => null, 'sort' => $legacyValue],
                );
                $map[$featureId][$legacyValue] = $option->id;
                $summary->options++;
                $summary->booleanOptions++;

                CatalogueAttributeValueOptionTranslation::updateOrCreate(
                    ['catalogue_attribute_value_option_id' => $option->id, 'locale' => 'ru'],
                    ['value' => $text],
                );
                $summary->optionTranslationsRu++;
            }
        }

        return $map;
    }

    /**
     * @param  array<int, int>  $attributeIdMap
     * @param  array<int, array<int, int>>  $optionMap
     */
    private function importValues(FeatureImportSummary $summary, array $attributeIdMap, array $optionMap): void
    {
        $productIdByLegacyId = CatalogueProduct::whereNotNull('legacy_id')->pluck('id', 'legacy_id');
        $variantIdByLegacyId = CatalogueProductVariant::whereNotNull('legacy_id')->pluck('id', 'legacy_id');

        $touched = [];

        foreach ($this->legacy->links() as $row) {
            $productId = $productIdByLegacyId[(int) $row->product_id] ?? null;
            if ($productId === null) {
                throw new RuntimeException(
                    "FeatureImporter: shop_product_features row for legacy product {$row->product_id} has no catalogue_products row. ".
                    'Run rental:catalogue:import first.'
                );
            }

            $attributeId = $attributeIdMap[(int) $row->feature_id] ?? null;
            $optionId = $optionMap[(int) $row->feature_id][(int) $row->feature_value_id] ?? null;
            if ($attributeId === null || $optionId === null) {
                throw new RuntimeException(
                    "FeatureImporter: link (product {$row->product_id}, feature {$row->feature_id}, value {$row->feature_value_id}) ".
                    'points at a feature or dictionary row that was not imported.'
                );
            }

            $variantId = null;
            if ($row->sku_id !== null) {
                $variantId = $variantIdByLegacyId[(int) $row->sku_id] ?? null;
                if ($variantId === null) {
                    throw new RuntimeException(
                        "FeatureImporter: a value of legacy product {$row->product_id} hangs on sku {$row->sku_id}, ".
                        'which has no catalogue_product_variants row. Run rental:catalogue:variants:import first.'
                    );
                }
            }

            $query = CatalogueAttributeValue::where('catalogue_product_id', $productId)
                ->where('catalogue_attribute_id', $attributeId)
                ->where('catalogue_attribute_value_option_id', $optionId);
            $variantId === null
                ? $query->whereNull('catalogue_product_variant_id')
                : $query->where('catalogue_product_variant_id', $variantId);

            $value = $query->first() ?? new CatalogueAttributeValue([
                'catalogue_product_id' => $productId,
                'catalogue_attribute_id' => $attributeId,
                'catalogue_attribute_value_option_id' => $optionId,
                'catalogue_product_variant_id' => $variantId,
            ]);
            $value->sort = 0;
            $value->save();

            $touched[$value->id] = true;
            $summary->values++;
            if ($variantId !== null) {
                $summary->valuesOnVariants++;
            }
        }

        // A value legacy no longer has must not outlive it — same as the
        // pivot `sync()` of `CatalogueImporter`. Only products of this scope.
        $stale = CatalogueAttributeValue::whereIn('catalogue_product_id', $productIdByLegacyId->only(
            $this->legacy->products()->pluck('id')->map(fn ($v) => (int) $v)->all()
        )->values())->pluck('id')->reject(fn ($id) => isset($touched[$id]));

        foreach ($stale->chunk(500) as $chunk) {
            $summary->valuesPruned += CatalogueAttributeValue::whereIn('id', $chunk->all())->delete();
        }
    }

    /**
     * `catalogue_products.catalogue_product_type_id` — the only product column
     * this card writes (ADR 0022: the type decides which characteristics a
     * product shows). Written below Eloquent so `updated_at` and every other
     * column stay exactly as they were.
     *
     * @param  array<int, int>  $typeIdMap
     */
    private function assignProductTypes(FeatureImportSummary $summary, array $typeIdMap): void
    {
        $productIdByLegacyId = CatalogueProduct::whereNotNull('legacy_id')->pluck('id', 'legacy_id');

        foreach ($this->legacy->products() as $row) {
            $productId = $productIdByLegacyId[(int) $row->id] ?? null;
            $typeId = $typeIdMap[(int) $row->type_id] ?? null;
            if ($productId === null || $typeId === null) {
                continue;
            }

            CatalogueProduct::where('id', $productId)->toBase()->update(['catalogue_product_type_id' => $typeId]);
            $summary->productsTyped++;
        }
    }

    private function blankToNull(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
