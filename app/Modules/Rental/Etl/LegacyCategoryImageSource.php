<?php

namespace App\Modules\Rental\Etl;

use Illuminate\Support\Collection;

/**
 * What `CategoryImageImporter` and `CategoryImageReconciler` need from the
 * legacy `prokat` database — P-51, docs/tasks/P-51-category-image.md.
 * `LegacyCategoryImageRepository` is the real, read-only implementation;
 * `Tests\Support\Rental\FakeLegacyCategoryImageSource` is the fixture one.
 * Files are not touched here: that is `LegacyCategoryImageFiles`.
 */
interface LegacyCategoryImageSource
{
    /**
     * `shop_wmimageincat_images` rows of the categories we carry over — 43
     * of 63 (measured 2026-10-01), plus the picture of the repair category's
     * legacy twin 58 (P-462; 44 of 63, measured 2026-10-25). Fields: id, category_id, type_image,
     * file_name, ext, width, height, size. `width`/`height`/`size` describe
     * the legacy original and are not trusted for a file on our side.
     *
     * @return Collection<int, object{id:int, category_id:int, type_image:string, file_name:string, ext:string, width:int, height:int, size:int}>
     */
    public function rows(): Collection;

    /**
     * Every row in the table, in scope or not — 63 (measured 2026-10-01).
     */
    public function totalRows(): int;
}
