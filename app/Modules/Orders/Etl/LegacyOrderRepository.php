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

    /** `wa_contact.is_user = 1` is the employee marker (P-63, decision 4); never a list of ids. */
    public function events(): Collection
    {
        return $this->db()->table('shop_order_log as l')
            ->join('shop_order as o', 'o.id', '=', 'l.order_id')
            ->leftJoin('wa_contact as c', 'c.id', '=', 'l.contact_id')
            ->whereRaw(self::SCOPE)
            ->where('l.action_id', '<>', '')
            ->orderBy('l.id')
            ->selectRaw('l.id, l.order_id, l.contact_id, l.action_id, l.datetime, l.before_state_id, l.after_state_id, l.text, COALESCE(c.is_user = 1, 0) as is_staff')
            ->get()
            ->map(function ($row) {
                $row->is_staff = (bool) $row->is_staff;

                return $row;
            });
    }

    public function eventAggregates(): array
    {
        $db = $this->db();
        $scope = self::SCOPE;
        $from = 'FROM shop_order_log l JOIN shop_order o ON o.id = l.order_id';
        $differs = "l.before_state_id <> l.after_state_id AND l.before_state_id <> 'deleted' AND l.after_state_id <> 'deleted' AND l.after_state_id <> ''";

        $one = (array) $db->selectOne("SELECT COUNT(*) log_rows, COALESCE(SUM(l.action_id = ''),0) mail_rows,
            COALESCE(SUM(l.action_id <> ''),0) events,
            COALESCE(SUM(l.action_id <> '' AND {$differs}),0) with_transition,
            COALESCE(SUM(l.action_id <> '' AND NOT ({$differs})),0) without_transition,
            COALESCE(SUM(l.action_id <> '' AND l.contact_id IS NULL),0) no_contact_rows,
            COALESCE(SUM(l.action_id <> '' AND l.text IS NOT NULL AND l.text <> ''),0) text_rows,
            COALESCE(SUM(CASE WHEN l.action_id <> '' AND l.action_id <> 'create' THEN CHAR_LENGTH(COALESCE(l.text,'')) ELSE 0 END),0) text_length
            {$from} WHERE {$scope}");
        $one['staff_rows'] = (int) $db->selectOne("SELECT COUNT(*) n {$from} JOIN wa_contact c ON c.id = l.contact_id WHERE {$scope} AND l.action_id <> '' AND c.is_user = 1")->n;
        $one['client_rows'] = (int) $one['events'] - (int) $one['staff_rows'] - (int) $one['no_contact_rows'];

        $one['by_type'] = collect($db->select("SELECT l.action_id a, COUNT(*) n {$from} WHERE {$scope} AND l.action_id <> '' GROUP BY l.action_id"))
            ->mapWithKeys(fn ($r) => [(string) $r->a => (int) $r->n])->all();
        $one['pairs'] = collect($db->select("SELECT l.before_state_id b, l.after_state_id a, COUNT(*) n {$from} WHERE {$scope} AND l.action_id <> '' AND l.before_state_id <> l.after_state_id GROUP BY l.before_state_id, l.after_state_id"))
            ->mapWithKeys(fn ($r) => [$r->b.'>'.$r->a => (int) $r->n])->all();
        $one['orders_without_one_create'] = (int) $db->selectOne("SELECT COUNT(*) n FROM shop_order o WHERE {$scope}
            AND (SELECT COUNT(*) FROM shop_order_log l WHERE l.order_id = o.id AND l.action_id = 'create') <> 1")->n;

        foreach (['log_rows', 'mail_rows', 'events', 'with_transition', 'without_transition', 'no_contact_rows', 'text_rows', 'text_length'] as $k) {
            $one[$k] = (int) $one[$k];
        }

        return $one;
    }

    public function deliveries(): Collection
    {
        $param = fn (string $alias, string $name) => fn ($j) => $j->on("{$alias}.order_id", '=', 'o.id')->where("{$alias}.name", '=', $name);

        return $this->db()->table('shop_order as o')
            ->leftJoin('shop_order_params as m', $param('m', 'shipping_name'))
            ->leftJoin('shop_order_params as c', $param('c', 'shipping_address.city'))
            ->leftJoin('shop_order_params as s', $param('s', 'shipping_address.street'))
            ->whereRaw(self::SCOPE)
            ->orderBy('o.id')
            ->get(['o.id as order_id', 'm.value as shipping_name', 'c.value as city', 's.value as street']);
    }

    public function deliveryAggregates(): array
    {
        $db = $this->db();
        $scope = self::SCOPE;
        $from = "FROM shop_order_params p JOIN shop_order o ON o.id = p.order_id WHERE {$scope}";
        $count = fn (string $name, bool $filled) => (int) $db->selectOne(
            "SELECT COUNT(*) n {$from} AND p.name = ?".($filled ? " AND p.value <> ''" : ''), [$name]
        )->n;

        return [
            'by_name' => collect($db->select("SELECT CAST(p.value AS BINARY) v, COUNT(*) n {$from} AND p.name = 'shipping_name' GROUP BY CAST(p.value AS BINARY)"))
                ->mapWithKeys(fn ($r) => [(string) $r->v => (int) $r->n])->all(),
            'method_rows' => $count('shipping_name', false),
            'city_rows' => $count('shipping_address.city', false),
            'city_filled' => $count('shipping_address.city', true),
            'street_rows' => $count('shipping_address.street', false),
            'street_filled' => $count('shipping_address.street', true),
            'branch_rows' => $count('shipping_address.vddlennya-5', false),
            'branch_filled' => $count('shipping_address.vddlennya-5', true),
        ];
    }
}
