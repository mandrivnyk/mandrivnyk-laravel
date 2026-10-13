<?php

namespace Tests\Support\Orders;

use App\Modules\Orders\Etl\LegacyOrderSource;
use Illuminate\Support\Collection;

/**
 * In-memory stand-in for the legacy `prokat` order tables, P-59 — CLAUDE.md:
 * "Тести не ходять у легасі-базу". Every value is invented; none is taken
 * from legacy. `aggregates()` is computed here by plain loops over the
 * arrays, the way the real repository does it by separate SQL: it never
 * looks at the app database.
 */
class FakeLegacyOrderSource implements LegacyOrderSource
{
    /** @var array<int, array<string, mixed>> */
    private array $orders = [];

    /** @var array<int, array<string, mixed>> */
    private array $items = [];

    /** @var array<int, int> */
    private array $excluded = [];

    /** @var array<int, array<string, mixed>> P-63: `shop_order_log` rows, mails (`action_id = ''`) included */
    private array $log = [];

    /** @var array<int, int>|null sku ids that legacy's own shop_product_skus has; null = all of them */
    private ?array $legacySkus = null;

    /** @param array<int, int> $skuIds */
    public function legacyHasSkus(array $skuIds): static
    {
        $this->legacySkus = $skuIds;

        return $this;
    }

    public function itemIdsWithoutLegacySku(): array
    {
        if ($this->legacySkus === null) {
            return [];
        }
        $rows = $this->items;
        ksort($rows);

        return array_values(array_map(fn ($i) => $i['item_id'], array_filter($rows, fn ($i) => ! in_array($i['sku_id'], $this->legacySkus, true))));
    }

    public function addOrder(
        int $id,
        ?int $contactId,
        string $total = '1000.0000',
        string $discount = '0.0000',
        string $shipping = '0.0000',
        string $createdAt = '2024-05-01 10:00:00',
        ?string $comment = null,
        ?string $salesChannel = 'storefront:prokat.example.test',
    ): static {
        $this->orders[$id] = [
            'id' => $id, 'contact_id' => $contactId, 'created_at' => $createdAt, 'updated_at' => null,
            'total' => $total, 'discount' => $discount, 'shipping' => $shipping, 'currency' => 'UAH',
            'comment' => $comment, 'sales_channel' => $salesChannel,
        ];
        // every legacy order has exactly one `create` row, `'' -> new`, by the client themselves
        $this->addLogRow(100000 + $id, $id, 'create', '', 'new', $contactId, false, null, $createdAt);

        return $this;
    }

    public function addLogRow(
        int $id,
        int $orderId,
        string $action,
        string $before = '',
        string $after = '',
        ?int $contactId = null,
        bool $staff = false,
        ?string $text = null,
        string $datetime = '2024-05-02 12:00:00',
    ): static {
        $this->log[$id] = [
            'id' => $id, 'order_id' => $orderId, 'contact_id' => $contactId, 'action_id' => $action, 'datetime' => $datetime,
            'before_state_id' => $before, 'after_state_id' => $after, 'text' => $text, 'is_staff' => $staff,
        ];

        return $this;
    }

    public function removeLogRow(int $id): static
    {
        unset($this->log[$id]);

        return $this;
    }

    public function events(): Collection
    {
        $rows = array_filter($this->log, fn ($r) => $r['action_id'] !== '' && isset($this->orders[$r['order_id']]));
        ksort($rows);

        return collect($rows)->map(fn ($r) => (object) $r)->values();
    }

    public function eventAggregates(): array
    {
        $rows = array_filter($this->log, fn ($r) => isset($this->orders[$r['order_id']]));
        $events = array_filter($rows, fn ($r) => $r['action_id'] !== '');
        $differs = fn ($r) => $r['before_state_id'] !== $r['after_state_id'] && $r['before_state_id'] !== 'deleted'
            && $r['after_state_id'] !== 'deleted' && $r['after_state_id'] !== '';
        $byType = $pairs = [];
        $text = $textLength = $staff = $noContact = $with = 0;
        foreach ($events as $r) {
            $byType[$r['action_id']] = ($byType[$r['action_id']] ?? 0) + 1;
            if ($r['before_state_id'] !== $r['after_state_id']) {
                $key = $r['before_state_id'].'>'.$r['after_state_id'];
                $pairs[$key] = ($pairs[$key] ?? 0) + 1;
            }
            $with += $differs($r) ? 1 : 0;
            $text += ($r['text'] !== null && $r['text'] !== '') ? 1 : 0;
            $textLength += $r['action_id'] === 'create' ? 0 : mb_strlen((string) $r['text']);
            $staff += $r['is_staff'] ? 1 : 0;
            $noContact += $r['contact_id'] === null ? 1 : 0;
        }
        $withoutOneCreate = 0;
        foreach (array_keys($this->orders) as $orderId) {
            $creates = count(array_filter($rows, fn ($r) => $r['order_id'] === $orderId && $r['action_id'] === 'create'));
            $withoutOneCreate += $creates === 1 ? 0 : 1;
        }

        return [
            'log_rows' => count($rows), 'mail_rows' => count($rows) - count($events), 'events' => count($events),
            'with_transition' => $with, 'without_transition' => count($events) - $with,
            'staff_rows' => $staff, 'no_contact_rows' => $noContact, 'client_rows' => count($events) - $staff - $noContact,
            'text_rows' => $text, 'text_length' => $textLength, 'by_type' => $byType, 'pairs' => $pairs,
            'orders_without_one_create' => $withoutOneCreate,
        ];
    }

    /** @var array<int, array{shipping_name: ?string, city: ?string, street: ?string}> P-273: `shop_order_params` delivery rows by order id */
    private array $delivery = [];

    /** P-273: an order without a call to this has no delivery params at all, as most old legacy orders. */
    public function addDelivery(int $orderId, ?string $shippingName, ?string $city = null, ?string $street = null): static
    {
        $this->delivery[$orderId] = ['shipping_name' => $shippingName, 'city' => $city, 'street' => $street];

        return $this;
    }

    public function deliveries(): Collection
    {
        $rows = [];
        foreach ($this->orders as $id => $o) {
            $rows[$id] = (object) (['order_id' => $id] + ($this->delivery[$id] ?? ['shipping_name' => null, 'city' => null, 'street' => null]));
        }
        ksort($rows);

        return collect($rows)->values();
    }

    public function deliveryAggregates(): array
    {
        $byName = [];
        $agg = ['method_rows' => 0, 'city_rows' => 0, 'city_filled' => 0, 'street_rows' => 0, 'street_filled' => 0, 'branch_rows' => 0, 'branch_filled' => 0];
        foreach ($this->delivery as $id => $d) {
            if (! isset($this->orders[$id])) {
                continue;
            }
            if ($d['shipping_name'] !== null) {
                $byName[$d['shipping_name']] = ($byName[$d['shipping_name']] ?? 0) + 1;
                $agg['method_rows']++;
            }
            foreach (['city', 'street'] as $k) {
                if ($d[$k] !== null) {
                    $agg["{$k}_rows"]++;
                    $agg["{$k}_filled"] += $d[$k] !== '' ? 1 : 0;
                }
            }
        }

        return ['by_name' => $byName] + $agg;
    }

    public function addExcluded(int $id): static
    {
        $this->excluded[] = $id;

        return $this;
    }

    public function addSaleItem(int $itemId, int $orderId, int $productId, int $skuId, string $name = 'Тест товар', string $price = '100.0000', int $quantity = 1): static
    {
        $this->items[$itemId] = [
            'item_id' => $itemId, 'order_id' => $orderId, 'product_id' => $productId, 'sku_id' => $skuId,
            'name' => $name, 'price' => $price, 'quantity' => $quantity,
            'rental_id' => null, 'date_from' => null, 'date_to' => null, 'total_days' => null, 'weekend' => null,
            'rental_price' => null, 'deposit_price' => null, 'rental_quantity' => null, 'rental_created_at' => null, 'is_v1' => null,
        ];

        return $this;
    }

    public function addRentalItem(
        int $itemId,
        int $orderId,
        int $rentalId,
        int $productId,
        int $skuId,
        string $name = 'Тест оренда',
        string $price = '500.0000',
        string $deposit = '0.0000',
        bool $v1 = false,
        string $rentalQuantity = '1.000',
        string $dateFrom = '2024-05-02',
        string $dateTo = '2024-05-04',
        int $days = 2,
        int $weekend = 0,
    ): static {
        $this->items[$itemId] = [
            'item_id' => $itemId, 'order_id' => $orderId, 'product_id' => $productId, 'sku_id' => $skuId,
            'name' => $name, 'price' => $price, 'quantity' => (int) $rentalQuantity,
            'rental_id' => $rentalId, 'date_from' => $dateFrom, 'date_to' => $dateTo, 'total_days' => $days, 'weekend' => $weekend,
            'rental_price' => $price, 'deposit_price' => $deposit, 'rental_quantity' => $rentalQuantity,
            'rental_created_at' => '2024-05-01 10:00:01', 'is_v1' => $v1,
        ];

        return $this;
    }

    public function changeOrder(int $id, string $field, mixed $value): static
    {
        $this->orders[$id][$field] = $value;

        return $this;
    }

    public function changeItem(int $id, string $field, mixed $value): static
    {
        $this->items[$id][$field] = $value;

        return $this;
    }

    public function orders(): Collection
    {
        $rows = $this->orders;
        ksort($rows);

        return collect($rows)->map(fn ($r) => (object) $r)->values();
    }

    public function items(): Collection
    {
        $rows = $this->items;
        ksort($rows);

        return collect($rows)->map(fn ($r) => (object) $r)->values();
    }

    public function excludedOrderIds(): array
    {
        return $this->excluded;
    }

    public function aggregates(): array
    {
        $money = fn (string $acc, string $v) => bcadd($acc, $v, 4);
        $total = $discount = $shipping = $itemsSum = $bookings = $units = $depositSum = '0.0000';
        $contacts = [];
        $discounted = $noContact = 0;
        foreach ($this->orders as $o) {
            $total = $money($total, $o['total']);
            $discount = $money($discount, $o['discount']);
            $shipping = $money($shipping, $o['shipping']);
            $discounted += bccomp($o['discount'], '0', 4) !== 0 ? 1 : 0;
            if ($o['contact_id'] === null || $o['contact_id'] === 0) {
                $noContact++;
            } else {
                $contacts[$o['contact_id']] = true;
            }
        }

        $rentalOrders = [];
        $rental = $known = $unknown = $v1 = 0;
        foreach ($this->items as $i) {
            $itemsSum = $money($itemsSum, bcmul($i['price'], (string) $i['quantity'], 4));
            if ($i['rental_id'] === null) {
                continue;
            }
            $rental++;
            $rentalOrders[$i['order_id']] = true;
            $bookings = $money($bookings, bcmul($i['rental_price'], $i['rental_quantity'], 4));
            $units = $money($units, $i['rental_price']);
            $v1 += $i['is_v1'] ? 1 : 0;
            if ($i['is_v1'] || bccomp($i['deposit_price'], '0', 4) === 0) {
                $unknown++;
            } else {
                $known++;
                $depositSum = $money($depositSum, $i['deposit_price']);
            }
        }

        return [
            'orders' => count($this->orders), 'rental_orders' => count($rentalOrders), 'items' => count($this->items),
            'rental_items' => $rental, 'sale_items' => count($this->items) - $rental,
            'total' => $total, 'discount' => $discount, 'shipping' => $shipping, 'discounted_orders' => $discounted,
            'items_sum' => $itemsSum, 'bookings_sum' => $bookings, 'unit_sum' => $units,
            'deposit_known' => $known, 'deposit_unknown' => $unknown, 'deposit_v1' => $v1, 'deposit_known_sum' => $depositSum,
            'contacts' => count($contacts), 'orders_without_contact' => $noContact, 'excluded' => count($this->excluded),
        ];
    }
}
