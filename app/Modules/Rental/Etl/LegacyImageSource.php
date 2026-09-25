<?php

namespace App\Modules\Rental\Etl;

use Illuminate\Support\Collection;

/**
 * What `ImageImporter` and `ImageReconciler` need from the legacy `prokat`
 * database — E-07, docs/tasks/E-07-product-images-etl.md.
 * `LegacyImageRepository` is the real, read-only implementation;
 * `Tests\Support\Rental\FakeLegacyImageSource` is the fixture stand-in
 * (CLAUDE.md: "Тести не ходять у легасі-базу").
 *
 * Deliberately does **not** touch the filesystem — that is
 * `LegacyImageFileLocator`'s job, kept separate because it has nothing to do
 * with a database connection and needs its own, filesystem-only fixture in
 * tests (a real temp directory, not the legacy_prokat connection).
 */
interface LegacyImageSource
{
    /**
     * `shop_product_images` of the 201 rental products already in
     * `catalogue_products` — **1 220 rows** (measured 2026-09-25). Fields:
     * id, product_id, sort, width, height, size, filename,
     * original_filename, ext.
     *
     * @return Collection<int, object{id:int, product_id:int, sort:int, width:int, height:int, size:?int, filename:string, original_filename:?string, ext:?string}>
     */
    public function images(): Collection;

    /**
     * `shop_product_skus.image_id` for rental SKUs whose value is set and
     * non-zero — **16 rows** (measured 2026-09-25). Fields: sku_id (=
     * `shop_product_skus.id`), image_id (= `shop_product_images.id`).
     *
     * @return Collection<int, object{sku_id:int, image_id:int}>
     */
    public function variantImageLinks(): Collection;
}
