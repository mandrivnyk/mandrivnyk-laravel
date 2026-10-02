<?php

namespace App\Modules\Orders\Etl;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read-only access to the legacy `prokat` order tables — P-59. Grants of
 * `legacy_ro` are read-only, enforced by the database.
 */
class LegacyOrderRepository implements LegacyOrderSource
{
    /**
     * The one definition of "an order we transfer". The clients ETL (P-68)
     * reuses it so that "a client exists while a transferred order of theirs
     * exists" cannot drift from what this importer actually takes.
     */
    public const SCOPE = "o.state_id NOT IN ('deleted','refunded')";

    private const V1 = "(p.service_order_item_id IS NULL OR COALESCE(p.snapshot LIKE '%legacy_order_item%', 0))";

    private function db(): ConnectionInterface
    {
        return DB::connection('legacy_prokat');
    }

    public function orders(): Collection
    {
        return $this->db()->table('shop_order as o')
            ->leftJoin('shop_order_params as sc', fn ($j) => $j->on('sc.order_id', '=', 'o.id')->where('sc.name', '=', 'sales_channel'))
            ->whereRaw(self::SCOPE)
            ->orderBy('o.id')
            ->get([
                'o.id', 'o.contact_id', 'o.create_datetime as created_at', 'o.update_datetime as updated_at',
                'o.total', 'o.discount', 'o.shipping', 'o.currency', 'o.comment', 'sc.value as sales_channel',
            ]);
    }

    public function items(): Collection
    {
        return $this->db()->table('shop_order_items as i')
            ->join('shop_order as o', 'o.id', '=', 'i.order_id')
            ->leftJoin('shop_prokat_order_items as p', 'p.order_item_id', '=', 'i.id')
            ->whereRaw(self::SCOPE)
            ->orderBy('i.id')
            ->selectRaw(
                'i.id as item_id, i.order_id, i.product_id, i.sku_id, i.name, i.price, i.quantity, '
                .'p.id as rental_id, p.date_from, p.date_to, p.total_days, p.weekend, p.rental_price, p.deposit_price, '
                .'p.quantity as rental_quantity, p.create_datetime as rental_created_at, '
                .'IF(p.id IS NULL, NULL, '.self::V1.') as is_v1'
            )
            ->get()
            ->map(function ($row) {
                $row->is_v1 = $row->is_v1 === null ? null : (bool) $row->is_v1;

                return $row;
            });
    }

    public function aggregates(): array
    {
        $db = $this->db();
        $scope = self::SCOPE;
        $one = fn (string $sql) => (array) $db->selectOne($sql);

        $orders = $one("SELECT COUNT(*) orders, COALESCE(SUM(o.total),0) total, COALESCE(SUM(o.discount),0) discount,
            COALESCE(SUM(o.shipping),0) shipping, COALESCE(SUM(o.discount <> 0),0) discounted_orders,
            COUNT(DISTINCT o.contact_id) contacts, COALESCE(SUM(o.contact_id IS NULL OR o.contact_id = 0),0) orders_without_contact
            FROM shop_order o WHERE {$scope}");
        $rental = $one('SELECT COUNT(DISTINCT p.order_id) rental_orders, COUNT(*) rental_items,
            COALESCE(SUM(p.rental_price * p.quantity),0) bookings_sum, COALESCE(SUM(p.rental_price),0) unit_sum,
            COALESCE(SUM(NOT '.self::V1.' AND p.deposit_price <> 0),0) deposit_known,
            COALESCE(SUM('.self::V1.' OR p.deposit_price = 0),0) deposit_unknown,
            COALESCE(SUM('.self::V1.'),0) deposit_v1,
            COALESCE(SUM(CASE WHEN NOT '.self::V1." AND p.deposit_price <> 0 THEN p.deposit_price ELSE 0 END),0) deposit_known_sum
            FROM shop_prokat_order_items p JOIN shop_order o ON o.id = p.order_id WHERE {$scope}");
        $items = $one("SELECT COUNT(*) items, COALESCE(SUM(i.price * i.quantity),0) items_sum
            FROM shop_order_items i JOIN shop_order o ON o.id = i.order_id WHERE {$scope}");
        $excluded = $one('SELECT COUNT(*) excluded FROM shop_order o WHERE NOT ('.$scope.')');

        $all = $orders + $rental + $items + $excluded;
        $all['sale_items'] = (int) $all['items'] - (int) $all['rental_items'];

        foreach (['total', 'discount', 'shipping', 'bookings_sum', 'unit_sum', 'deposit_known_sum', 'items_sum'] as $money) {
            $all[$money] = bcadd((string) $all[$money], '0', 4);
        }

        return $all;
    }

    public function excludedOrderIds(): array
    {
        return $this->db()->table('shop_order as o')
            ->whereRaw('NOT ('.self::SCOPE.')')
            ->orderBy('o.id')
            ->pluck('o.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public function itemIdsWithoutLegacySku(): array
    {
        return $this->db()->table('shop_order_items as i')
            ->join('shop_order as o', 'o.id', '=', 'i.order_id')
            ->whereRaw(self::SCOPE)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('shop_product_skus as s')->whereColumn('s.id', 'i.sku_id'))
            ->orderBy('i.id')
            ->pluck('i.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
