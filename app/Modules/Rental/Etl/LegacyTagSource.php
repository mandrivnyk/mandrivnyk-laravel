<?php

namespace App\Modules\Rental\Etl;

use Illuminate\Support\Collection;

/**
 * What `TagImporter` and `TagReconciler` need from the legacy `prokat`
 * database — P-92, docs/tasks/P-92-product-tags-keywords.md.
 * `LegacyTagRepository` is the real read-only implementation;
 * `Tests\Support\Rental\FakeLegacyTagSource` is the fixture stand-in.
 *
 * **Scope** is the one every other catalogue ETL uses (P-46,
 * `LegacyRentalScope`): a tag comes across when at least one in-scope product
 * carries it, and a link comes across when its product is in scope. A tag that
 * only out-of-scope products carry is not invented into the catalogue.
 */
interface LegacyTagSource
{
    /**
     * `shop_tag` rows carried by at least one in-scope product. Fields: id,
     * name (the Russian name; legacy has no other column for it).
     *
     * @return Collection<int, object{id:int, name:string}>
     */
    public function tags(): Collection;

    /**
     * `shop_product_tags` rows of in-scope products. Fields: product_id, tag_id.
     *
     * @return Collection<int, object{product_id:int, tag_id:int}>
     */
    public function productTags(): Collection;

    /**
     * Whole-table numbers, scope ignored, so the report can say what the
     * scope left out. Keys: tags, links.
     *
     * @return array{tags:int, links:int}
     */
    public function totals(): array;

    /**
     * uk_UA tag names, `mylang` (type=tag, subtype=value), keyed by
     * `shop_tag.id`, **unscoped**; non-blank only. Includes ids that no
     * `shop_tag` row has (measured 2026-10-03: 8 of 90), so the reconciliation
     * can name them rather than lose them silently.
     *
     * @return array<int, string>
     */
    public function tagUkNames(): array;

    /**
     * In-scope products whose `shop_product.meta_keywords` is not blank.
     * Fields: product_id, keywords. Measured 2026-10-03: none of 190. The
     * importer does not read this; the reconciliation does, to go red the day
     * it stops being empty, because there is no column for them (P-92).
     *
     * @return Collection<int, object{product_id:int, keywords:string}>
     */
    public function productKeywords(): Collection;
}
