<?php

namespace App\Modules\Orders\Etl;

use Illuminate\Support\Collection;

/**
 * What the orders ETL needs from the legacy `prokat` database — P-59,
 * docs/tasks/P-59-orders-etl.md. `LegacyOrderRepository` is the real,
 * read-only implementation (`legacy_prokat` connection, user `legacy_ro`);
 * `Tests\Support\Orders\FakeLegacyOrderSource` is the fixture stand-in
 * (CLAUDE.md: "Тести не ходять у легасі-базу").
 *
 * Scope everywhere: `shop_order.state_id NOT IN ('deleted','refunded')`
 * (owner decision 2026-10-01, docs/architecture/order-schema.md). Personal
 * data (`comment`, item names) lives behind this interface: nothing that
 * implements it may print a value, only counts and legacy ids.
 */
interface LegacyOrderSource
{
    /**
     * In-scope orders, ordered by id, one object each: id, contact_id (?int),
     * created_at, updated_at (?string, raw datetimes), total, discount,
     * shipping (decimal strings), currency, comment (?string) and
     * sales_channel (?string, `shop_order_params.sales_channel`).
     *
     * @return Collection<int, object>
     */
    public function orders(): Collection;

    /**
     * Every `shop_order_items` row of an in-scope order, ordered by item id,
     * left-joined to `shop_prokat_order_items`: item_id, order_id,
     * product_id, sku_id, name, price, quantity (the order's own figures),
     * and — null when the item is not a rental — rental_id, date_from,
     * date_to, total_days, weekend, rental_price, deposit_price,
     * rental_quantity, is_v1 (bool: `service_order_item_id IS NULL` or the
     * `legacy_order_item` snapshot), rental_created_at.
     *
     * @return Collection<int, object>
     */
    public function items(): Collection;

    /**
     * Independent aggregates, each from its own SQL over legacy — never from
     * `orders()`/`items()`. Keys: orders, rental_orders, items, rental_items,
     * sale_items, total, discount, shipping, discounted_orders, items_sum,
     * bookings_sum, unit_sum, deposit_known, deposit_unknown, deposit_v1,
     * deposit_known_sum, contacts, orders_without_contact, excluded.
     * Money values are decimal strings at four places.
     *
     * @return array<string, int|string>
     */
    public function aggregates(): array;

    /**
     * `shop_order.id` of the orders that are NOT transferred (`deleted`,
     * `refunded`): the reconciler proves none of them is in the app.
     *
     * @return array<int, int>
     */
    public function excludedOrderIds(): array;

    /**
     * `shop_order_items.id` of in-scope items whose `sku_id` is absent from
     * legacy's own `shop_product_skus` (Webasyst has no foreign key there).
     * An evidence that does not depend on our catalogue at all: such an item
     * can never be linked, whatever we imported.
     *
     * @return array<int, int>
     */
    public function itemIdsWithoutLegacySku(): array;

    /**
     * P-63: the `shop_order_log` rows of in-scope orders that are events —
     * `action_id <> ''` (the rest are Shop-Script's own record of a sent
     * letter, not history of the order) — ordered by id: id, order_id,
     * contact_id (?int), action_id, datetime, before_state_id,
     * after_state_id (strings, `''` = none), text (?string) and is_staff
     * (bool: `wa_contact.is_user`, false when there is no contact).
     *
     * @return Collection<int, object>
     */
    public function events(): Collection;

    /**
     * P-63: independent aggregates over the log, each from its own SQL and
     * never from `events()`. Keys: log_rows (all in-scope rows), mail_rows
     * (`action_id = ''`), events (`action_id <> ''`), with_transition,
     * without_transition, staff_rows (events by an employee), client_rows
     * (events by a contact who is not one), no_contact_rows, text_rows,
     * text_length (CHAR_LENGTH sum of non-`create` event text),
     * by_type (action_id => rows), pairs ("before>after" => rows, over events
     * whose states differ; `''` for no state), orders_without_one_create
     * (in-scope orders whose count of `create` rows is not exactly one).
     *
     * @return array<string, mixed>
     */
    public function eventAggregates(): array;

    /**
     * P-273: the delivery facts of every in-scope order, ordered by order id:
     * order_id, shipping_name (?string: `shop_order_params.shipping_name`, null
     * when the order has no such row), city (?string:
     * `shipping_address.city`), street (?string: `shipping_address.street`).
     * Raw values: an empty string stays an empty string here, it is the
     * importer's job to read it as "unknown".
     *
     * @return Collection<int, object>
     */
    public function deliveries(): Collection;

    /**
     * P-273: independent aggregates over the delivery params of in-scope
     * orders, each from its own SQL and never from `deliveries()`. Keys:
     * by_name (shipping_name => orders), city_rows (orders with a city row,
     * empty included), city_filled (non-empty), street_rows, street_filled,
     * method_rows (orders with a shipping_name row), branch_rows and
     * branch_filled (`shipping_address.vddlennya-5`, NOT imported - counted
     * only so that the report can say what stayed out).
     *
     * @return array<string, mixed>
     */
    public function deliveryAggregates(): array;
}
