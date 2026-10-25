<?php

namespace App\Modules\Rental\Etl;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read-only access to `shop_wmimageincat_images` in the legacy `prokat`
 * database (P-51), over the `legacy_prokat` connection bound to `legacy_ro`.
 *
 * The scope is not a list of ids written here: it is whatever
 * `LegacyCatalogueSource::categories()` returns, the same 75-branch rental
 * tree the category import uses, so the two cannot drift apart. The rows of
 * the other categories (20 of 63, measured 2026-10-01; the owner decided not
 * to carry them over) are only counted, by `totalRows()`.
 */
class LegacyCategoryImageRepository implements LegacyCategoryImageSource
{
    public function __construct(private readonly LegacyCatalogueSource $catalogue) {}

    private function connection()
    {
        return DB::connection('legacy_prokat');
    }

    public function rows(): Collection
    {
        $ids = $this->catalogue->categories()->pluck('id')->map(fn ($id) => (int) $id)->all();

        // P-462: the hand-made repair category is outside the rental tree on purpose (P-311), but
        // its legacy twin's picture is carried over. One named id, nothing else widens.
        $ids[] = RepairServiceCategory::LEGACY_ID;
        $ids = array_values(array_unique($ids));

        return $this->connection()->table('shop_wmimageincat_images')
            ->whereIn('category_id', $ids)
            ->select(['id', 'category_id', 'type_image', 'file_name', 'ext', 'width', 'height', 'size'])
            ->orderBy('id')
            ->get();
    }

    public function totalRows(): int
    {
        return (int) $this->connection()->table('shop_wmimageincat_images')->count();
    }
}
