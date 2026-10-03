<?php

namespace App\Modules\Rental\Etl;

use Illuminate\Support\Collection;

/**
 * What `CategoryFieldsImporter` and `CategoryFieldsReconciler` need from the
 * legacy `prokat` database — P-90, docs/tasks/P-90-category-fields.md.
 * `LegacyCategoryFieldsRepository` is the real, read-only implementation;
 * `Tests\Support\Rental\FakeLegacyCategoryFieldsSource` is the fixture one.
 */
interface LegacyCategoryFieldsSource
{
    /**
     * The category fields of the rental branches only (the same 75 as
     * `LegacyCatalogueSource::categories()`). Row fields: `id`,
     * `include_sub_categories` (0/1), `show_main_page` (read only to be
     * reported, never carried), `filter` (the raw comma separated string),
     * `meta_keywords`, `show_on_homepage_param` (the value of the category
     * parameter of that name, or null when the parameter is absent).
     *
     * @return Collection<int, object>
     */
    public function categories(): Collection;

    /**
     * uk_UA `meta_keywords`, `mylang` (type=category), keyed by
     * `shop_category.id`, for every legacy category. Absent key = none.
     *
     * @return array<int, string>
     */
    public function ukKeywords(): array;

    /**
     * Every `shop_category` row, in scope or not — 118 (measured 2026-10-04).
     */
    public function totalCategories(): int;

    /**
     * The numbers P-90 stands on to leave five fields behind, measured over
     * the whole legacy table: `sort_products_filled` (0), `routes_rows` (1),
     * `og_rows` (0), `dynamic_categories` (0) and `image_kinds_other` (rows of
     * `shop_wmimageincat_images` whose `type_image` is not `image`, 0).
     *
     * @return array<string, int>
     */
    public function sentinels(): array;
}
