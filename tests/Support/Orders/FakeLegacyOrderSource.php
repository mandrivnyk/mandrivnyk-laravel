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

        return $this;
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
