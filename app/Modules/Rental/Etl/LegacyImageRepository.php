<?php

namespace App\Modules\Rental\Etl;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read-only access to the legacy `prokat` database for E-07
 * (docs/tasks/E-07-product-images-etl.md). Every method queries the
 * `legacy_prokat` connection, bound to the `legacy_ro` user — read grants
 * only, enforced by the database itself (same as `LegacyCatalogueRepository`
 * and `LegacyVariantRepository`).
 */
class LegacyImageRepository implements LegacyImageSource
{
    private function connection()
    {
        return DB::connection('legacy_prokat');
    }

    public function images(): Collection
    {
        return $this->connection()->table('shop_product_images as i')
            ->join('shop_prokat as sk', 'sk.product_id', '=', 'i.product_id')
            ->tap(fn ($q) => LegacyRentalScope::apply($q))
            ->select([
                'i.id', 'i.product_id', 'i.sort', 'i.width', 'i.height',
                'i.size', 'i.filename', 'i.original_filename', 'i.ext',
            ])
            ->orderBy('i.id')
            ->get();
    }

    public function variantImageLinks(): Collection
    {
        return $this->connection()->table('shop_product_skus as s')
            ->join('shop_prokat as sk', 'sk.product_id', '=', 's.product_id')
            ->tap(fn ($q) => LegacyRentalScope::apply($q))
            ->whereNotNull('s.image_id')
            ->where('s.image_id', '<>', 0)
            ->select(['s.id as sku_id', 's.image_id'])
            ->orderBy('s.id')
            ->get();
    }
}
