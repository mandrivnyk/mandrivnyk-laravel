<?php

namespace App\Modules\Rental\Etl;

use Illuminate\Support\Collection;

/**
 * What `FeatureImporter` and `FeatureReconciler` need from the legacy
 * `prokat` database — P-89, docs/tasks/P-89-features-etl.md.
 * `LegacyFeatureRepository` is the real, read-only implementation;
 * `Tests\Support\Rental\FakeLegacyFeatureSource` is the fixture stand-in.
 *
 * **Scope** (the same rule the products were carried over by, P-46
 * `LegacyRentalScope`): only the legacy products that are in the catalogue.
 * Everything else is derived from them:
 *  - types: the `shop_product.type_id` of those products;
 *  - features: used by their links, plus bound to those types (`shop_type_features`);
 *  - dictionary: the whole value dictionary of each such feature (a type's
 *    form offers the whole list, not only what is already used);
 *  - links: `shop_product_features` of those products.
 */
interface LegacyFeatureSource
{
    /**
     * In-scope legacy products. Fields: id, type_id.
     *
     * @return Collection<int, object{id:int, type_id:int}>
     */
    public function products(): Collection;

    /**
     * `shop_type` rows of the in-scope products' types. Fields: id, name,
     * icon, sort.
     *
     * @return Collection<int, object{id:int, name:?string, icon:?string, sort:int}>
     */
    public function types(): Collection;

    /**
     * `shop_feature` rows in scope, **containers included** (`2d.`/`3d.`, P-95:
     * carried as container attributes; a component's container is always in
     * scope with it). Fields: id, parent_id, code, status, name, type, selectable,
     * multiple.
     *
     * @return Collection<int, object{id:int, parent_id:?int, code:string, status:string, name:?string, type:string, selectable:int, multiple:int}>
     */
    public function features(): Collection;

    /**
     * `shop_type_features` rows of the in-scope types, unfiltered by feature
     * (links on containers included). Fields: type_id, feature_id, sort.
     *
     * @return Collection<int, object{type_id:int, feature_id:int, sort:int}>
     */
    public function typeFeatures(): Collection;

    /**
     * Dictionary rows of every in-scope non-container, non-boolean feature,
     * read from the table its `type` names (`shop_feature_values_varchar`,
     * `_color`, `_dimension`, `_double`). Fields: feature_id, id, sort, value
     * (varchar/color: text; dimension/double: the number), unit (dimension
     * only, else null), base (dimension `value_base_unit`, else null), code
     * (color only, else null).
     *
     * @return Collection<int, object{feature_id:int, id:int, sort:int, value:mixed, unit:?string, base:mixed, code:mixed}>
     */
    public function dictionary(): Collection;

    /**
     * `shop_product_features` rows of the in-scope products. For a `boolean`
     * feature `feature_value_id` is literally 0 (No) or 1 (Yes); a pair with
     * no row at all is the third state, "Не указано". Fields: product_id,
     * sku_id (nullable), feature_id, feature_value_id.
     *
     * @return Collection<int, object{product_id:int, sku_id:?int, feature_id:int, feature_value_id:int}>
     */
    public function links(): Collection;

    /**
     * uk_UA feature names, `mylang` (type=feature, subtype=name), keyed by
     * `shop_feature.id`, unscoped; non-blank only.
     *
     * @return array<int, string>
     */
    public function featureUkNames(): array;

    /**
     * uk_UA value texts, `mylang` (type=feature_value, subtype=varchar|color),
     * keyed by `[subtype][shop_feature_values_<subtype>.id]`, unscoped;
     * non-blank only.
     *
     * @return array{varchar: array<int, string>, color: array<int, string>}
     */
    public function valueUkNames(): array;
}
