# Карта «легасі → Laravel»

Попередня відповідність, уточнюється на етапі схеми БД.

## Прокат (Webasyst + плагін `prokat` 2.0.38)

| Легасі | Нова система |
|---|---|
| `shop_prokat` (14 колонок цін, депозит, буфер) | `Rental`: тариф рядками (день від-до, ціна), депозит, буфер, мінімальний строк |
| `shop_prokat_cart`, `shop_prokat_order_items` | `Rental`: бронювання з періодом оренди і періодом зайнятості |
| колонки календаря в Google-таблиці | `Rental`: одиниці парку (інвентарний номер, стан, статус) |
| `shopProkatPricing::unitPrice` | `Rental`: калькулятор ціни |
| `shopProkatAvailability` | `Rental`: сервіс доступності (перетин періодів плюс буфер) |
| `shopProkatDatePolicy`, `ProductPolicy`, `FulfillmentPolicy` | `Rental`: політики дат, товару, виконання |
| `shopProkatNovaPoshta`, плагін `novaposhta2` | `Delivery` |
| `shop_prokat_analytics_event`, `historical_summary` | `Rental`: звіти завантаженості й виручки |
| `shop_prokat_exchange_rate` | курси валют (`Suppliers` або `Rental`) |
| хуки `frontend_cart`, `order_action.create` | події й слухачі Laravel |
| маршрути `prokat/add`, `prokat/calculate`, `prokat/nova-poshta` | JSON-ендпоінти вітрини |
| плагін `stocksync` 1.96.22 | `Suppliers` |
| плагін `schemajsonld` 1.1.0 | `Seo` |
| тема `supreme`, 60 шаблонів | `resources/views/sites/prokat` |

## Магазин (Webasyst, власних плагінів немає)

| Легасі | Нова система |
|---|---|
| `shop_product`, `shop_product_skus` | `Store`: товари й варіанти |
| `shop_category`, 38 категорій | `Store`: дерево категорій магазину |
| `shop_order`, `shop_order_items` | `Orders` |
| `wa_contact`, `shop_customer` | `Customers` |
| фіди `rozetkaxml`, `exportmarket`, `yandexmarket` | експорт фідів |
| тема `supreme` магазину | `resources/views/sites/store` |
| єдиний локаль `ru_RU`, перекладів немає | `Store`: українська версія пишеться з нуля (ADR 0009) |

## Спільне

| Легасі | Нова система |
|---|---|
| `shop_stock`: «В магазине» і «Склад» | дві локації з різними ролями: клієнтська й лише зберігання (ADR 0012) |
| `shop_product_stocks.count` | залишки магазину після чищення; з прокату не переносяться — там це заглушки |
| `shop_order_log`: `contact_id`, `action_id`, стан до і після | події замовлення з актором у `Orders` (ADR 0013) |


`mylang` (переклади) переходить у механізм перекладів `Sites` і `Content`;
контакти обох сайтів зводяться в один `Customers` з дедуплікацією;
редиректи з `.htaccess` і карта URL переходять у `Seo`.
