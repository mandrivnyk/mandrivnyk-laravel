<?php

namespace App\Modules\Rental\Etl;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Read-only access to the legacy tables for P-309, over `legacy_prokat` (`legacy_ro`). No WHERE anywhere. */
class LegacyCollectionRepository implements LegacyCollectionSource
{
    public function sets(): Collection
    {
        return $this->db()->table('shop_set')->selectRaw('id, name, type, `rule`, `count`, sort, create_datetime, edit_datetime')->orderBy('id')->get();
    }

    public function setProducts(): Collection
    {
        return $this->db()->table('shop_set_products')->select('set_id', 'product_id', 'sort')->orderBy('set_id')->orderBy('product_id')->get();
    }

    public function related(): Collection
    {
        return $this->db()->table('shop_product_related')->select('product_id', 'type', 'related_product_id')
            ->orderBy('product_id')->orderBy('type')->orderBy('related_product_id')->get();
    }

    public function products(): Collection
    {
        return $this->db()->table('shop_product')->select('id', 'status')->orderBy('id')->get();
    }

    private function db()
    {
        return DB::connection('legacy_prokat');
    }
}
