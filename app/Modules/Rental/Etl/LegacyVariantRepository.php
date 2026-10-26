<?php

namespace App\Modules\Rental\Etl;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read-only access to the legacy `prokat` database for E-06
 * (docs/tasks/E-06-product-variants-etl.md). Every method queries the
 * `legacy_prokat` connection, bound to the `legacy_ro` user — read grants
 * only, enforced by the database itself (same as `LegacyCatalogueRepository`).
 */
class LegacyVariantRepository implements LegacyVariantSource
{
    private function connection()
    {
        return DB::connection('legacy_prokat');
    }

    public function variants(): Collection
    {
        return $this->connection()->table('shop_product_skus as s')
            ->join('shop_prokat as sk', 'sk.product_id', '=', 's.product_id')
            ->tap(fn ($q) => LegacyRentalScope::apply($q))
            ->select([
                's.id', 's.product_id', 's.name', 's.sku',
                's.scanbarcode_barcode', 's.price', 's.available', 's.sort', 's.count',
            ])
            ->orderBy('s.id')
            ->get();
    }

    /**
     * `mylang` has no dedicated `sku` type: Shop-Script stores a SKU's
     * uk_UA name under `type='product'`, `subtype='skuname_<sku id>'`,
     * keyed by the *product's* `type_id` — the SKU id lives only in the
     * subtype string, confirmed empirically against legacy-db 2026-09-25
     * (`mylang` has no `type='sku'` rows at all).
     */
    public function variantUkNames(): array
    {
        $rows = $this->connection()->table('mylang')
            ->where('type', 'product')
            ->where('locale', 'uk_UA')
            ->where('subtype', 'like', 'skuname\\_%')
            ->whereNotNull('text')
            ->where('text', '<>', '')
            ->select(['subtype', 'text'])
            ->get();

        $names = [];
        foreach ($rows as $row) {
            if (preg_match('/^skuname_(\d+)$/', $row->subtype, $matches) === 1) {
                $names[(int) $matches[1]] = $row->text;
            }
        }

        return $names;
    }

    public function suppliers(): Collection
    {
        return $this->connection()->table('shop_stocksync_supplier')
            ->select(['id', 'code', 'name', 'enabled'])
            ->orderBy('id')
            ->get();
    }

    public function shopStockRows(): Collection
    {
        return $this->connection()->table('shop_product_stocks as ps')
            ->join('shop_product_skus as s', 's.id', '=', 'ps.sku_id')
            ->join('shop_prokat as sk', 'sk.product_id', '=', 's.product_id')
            ->tap(fn ($q) => LegacyRentalScope::apply($q))
            ->where('ps.stock_id', 1)
            ->select(['ps.sku_id', 'ps.count'])
            ->orderBy('ps.sku_id')
            ->get();
    }

    public function warehouseStockRows(): Collection
    {
        return $this->connection()->table('shop_product_stocks as ps')
            ->join('shop_product_skus as s', 's.id', '=', 'ps.sku_id')
            ->join('shop_prokat as sk', 'sk.product_id', '=', 's.product_id')
            ->tap(fn ($q) => LegacyRentalScope::apply($q))
            ->where('ps.stock_id', 2)
            ->select(['ps.sku_id', 'ps.count'])
            ->orderBy('ps.sku_id')
            ->get();
    }

    /**
     * Ordered ascending by (run_id, id) and folded into an array keyed by
     * sku_id: each later row overwrites the earlier one, so the surviving
     * value is the item from the highest run_id (ties broken by the
     * highest item id) — "останній запуск" without a window function.
     * `sku_id = 0` is the stocksync plugin's own "row did not match any
     * SKU" sentinel (confirmed empirically 2026-09-25: it is the only
     * sku_id shared by more than one distinct supplier_id), not a real
     * `shop_product_skus.id`, and is dropped explicitly rather than left
     * to accidentally collide with a real id.
     */
    public function warehouseSupplierBySku(): array
    {
        $rows = $this->connection()->table('shop_stocksync_item')
            ->select(['sku_id', 'supplier_id', 'run_id', 'id'])
            ->orderBy('sku_id')
            ->orderBy('run_id')
            ->orderBy('id')
            ->get();

        $bySku = [];
        foreach ($rows as $row) {
            $bySku[(int) $row->sku_id] = (int) $row->supplier_id;
        }
        unset($bySku[0]);

        return $bySku;
    }

    /**
     * P-34, docs/tasks/P-34-main-variant.md. `sku_id` is a plain int column
     * (confirmed via DESCRIBE shop_product, 2026-09-28), so `<> 0` compares
     * number to number — not the "text column vs number" comparison
     * CLAUDE.md warns against.
     */
    public function mainSkuIds(): array
    {
        $rows = $this->connection()->table('shop_prokat as sk')
            ->join('shop_product as sp', 'sp.id', '=', 'sk.product_id')
            ->tap(fn ($q) => LegacyRentalScope::apply($q, 'sk', 'sp'))
            ->whereNotNull('sp.sku_id')
            ->where('sp.sku_id', '<>', 0)
            ->select(['sp.id as product_id', 'sp.sku_id'])
            ->orderBy('sp.id')
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row->product_id] = (int) $row->sku_id;
        }

        return $map;
    }
}
