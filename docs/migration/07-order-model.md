# Модель замовлення в легасі

> **Не перевірено.** Сирий звіт `legacy-scout` за карткою `docs/tasks/R-03-legacy-order-model.md`
> (отримано 2026-09-23). Вибіркова звірка з кодом і заміри з розділу «Питання масштабу» ще не
> виконані. Спиратися на нього до рев'ю не можна.
>
> Місця, які на рев'ю варто перевірити першими:
> - п. 6: твердження, що персональні дані не потрапляють у `wa_contact`, — з коду прокату цього не видно;
> - п. 7: конвертація валюти названа такою, що нічого не змінює, «на практиці» — це висновок, а не замір
>   (`SELECT DISTINCT currency FROM shop_order`);
> - п. 7: відповідність тексту застави («права + половина готівкою») двом рядкам ADR 0015 — тлумачення субагента;
> - «Схоже на баг»: «кука на 30 днів» подана без посилання на код.

Шляхи відносно `../legacy/prokat/`; `db.php` без префікса — ядро `wa-apps/shop/lib/config/db.php`,
якщо з контексту не випливає плагінний.

Обсяг: `wa-apps/shop/plugins/prokat/` (порядок 30 класів) + мінімально потрібні шматки ядра Shop-Script (`wa-apps/shop/lib/`) і плагіна `flexdiscount`. Магазин і `stocksync` не чіпав.

## 1. Структура замовлення

Ядрові таблиці визначені в Shop-Script, не в прокаті:

- `shop_order` — `wa-apps/shop/lib/config/db.php:363-390`. Прокатно-значущі поля: `contact_id`, `state_id` (varchar 32), `total`/`tax`/`shipping`/`discount` (усі `decimal(15,4)`), `currency` (`char 3`), `rate` (`decimal(15,8)`).
- `shop_order_items` — `db.php:391-415`. Значущі: `order_id`, `type` (`enum('product','service')`), `price` `decimal(15,4)`, `quantity` `int`, `parent_id` (звʼязує службову позицію-сервіс із батьківською товарною), `service_id`/`service_variant_id`.
- `shop_order_params` — `db.php:442-450`, `(order_id, name) → value varchar(255)` — довільні пари, зокрема `coupon_id`/`coupon_discount` (`shopDiscounts.class.php:331-402`).

Мертві для прокату поля `shop_order`/`shop_order_items` (перевірено `grep` по всьому плагіну — жодного вжитку): `paid_year`, `paid_quarter`, `paid_month`, `paid_date`, `is_first`, `unsettled`, `assigned_contact_id`, `shipping_datetime`; у `shop_order_items` — `stock_id`, `virtualstock_id`, `purchase_price`, `tax_percent`, `tax_included`, `sku_code`. Це ядрові поля Shop-Script, які прокат не читає й не пише; вони можуть бути потрібні магазину.

Прокатна таблиця — `shop_prokat_order_items`, оголошена окремим `CREATE TABLE`, не через `db.php`: `wa-apps/shop/plugins/prokat/lib/config/install.php:76-98`. Поля: `order_id`, `order_item_id` (унікальний, = id батьківської товарної позиції `shop_order_items`), `service_order_item_id` (nullable — id службової позиції, зʼїденої при створенні замовлення), `product_id`, `sku_id`, `service_variant_id`, `date_from`/`date_to`, `total_days`, `weekend` (`tinyint`), `rental_price` `decimal(15,4)`, `deposit_price` `decimal(15,4)`, `quantity` `decimal(15,3)`, `snapshot` (`TEXT`, JSON: `product_name`, `sku_name`, `prokat_name`, `description`, `extra_info`, `weight`).

## 2. Робочий процес статусів

Стани й переходи описані в стандартному Shop-Script, не в прокаті: `wa-apps/shop/lib/config/data/workflow.php:4-259`. Стани: `new → processing → paid → shipped → completed`, плюс `refunded` і `deleted` (`restore` повертає з `deleted`). Прокат не додає жодного власного стану й не має обробника переходів (**у коді цього немає**) — переконано `grep`: увесь плагін лише читає `orders.state_id NOT IN ('deleted', 'refunded')` для фільтрації активних замовлень в аналітиці й доступності (`shopProkatAvailability.class.php:58`, `shopProkatAnalytics.class.php:129,152,697`). Часткових оплат немає: `shopWorkflowRefundAction.class.php:1-56` скидає лише `paid_date/paid_year/paid_month/paid_quarter` на замовлення й повертає товар на склад — суми `total`/`discount` не змінюються, окремого поля «сплачено частково» немає.

## 3. Прокатні позиції та службова позиція (обхідний шлях)

Механізм (V2, актуальний):

1. **Додавання в кошик** — `shopProkatPluginFrontendProkatAdd.controller.php:69-123`. Рахується `$adjustment = shopProkatPricing::adjustment($unit_price, $sku_primary_price)` = `unit_price − sku_primary_price` (`shopProkatPricing.class.php:24-27`, округлення до 4 знаків). Створюється **новий** `shopServiceVariantsModel` рядок з `price = $adjustment` — `shopProkatAdjustmentService::createVariant()` (`shopProkatAdjustmentService.class.php:7-17`); підвʼязується до товарної позиції кошика як сервіс. Разом зі стандартним товаром (SKU, ціна = `sku_primary_price`) у кошик Shop-Script потрапляє пара «товар + сервіс», сума яких дорівнює реальній ціні оренди `unit_price`. Паралельно пишеться повний знімок у `shop_prokat_cart` (`ProkatAdd.controller.php:105-123`) — саме звідти беруться справжні `rental_price`/`deposit_price`/дати.
2. **Службова позиція** «Прокат спорядження» + технічний тариф-варіант «Тариф прокату» — ліниво створюється й кешується в `waAppSettingsModel` під ключем `adjustment_service_id` (`shopProkatAdjustmentService.class.php:19-60`); одна на весь магазин, спільна для всіх орендних позицій.
3. **Створення замовлення** — хук `order_action.create → orderActionCreate` (`plugin.php:21`, реалізація `shopProkatPluginV2Trait.class.php:250-311`). Для кожної товарної позиції зі знайденим сервісом і рядком `shop_prokat_cart`: вставляється рядок `shop_prokat_order_items` (копія знімка + `order_item_id`/`service_order_item_id`); **ціна батьківської товарної позиції перезаписується** на `shop_currency($rental['rental_price'], $primary_currency, $order_currency, false)` (`V2Trait.class.php:301-303`); якщо в знімку є `prokat_name` — назва позиції теж перезаписується; **службова позиція видаляється** (`deleteById($service_item['id'])`, рядок 308) і рядок кошика прибирається (рядок 309).

**Підсумок про суми**: через службову позицію проходить лише *різниця* `unit_price − sku_primary_price` (може бути відʼємною), і лише до моменту створення замовлення. У готовому замовленні службової позиції вже немає — фінальна ціна товарної позиції й так дорівнює повній `rental_price`. Тобто відмова від цього обхідного шляху нічого не втрачає: усе, що потрібно перенести (`rental_price`, `deposit_price`, дати, `weekend`, `quantity`, найменування), уже лежить у `shop_prokat_order_items`/`shop_prokat_cart`, а не в сумі сервісу.

**Крайовий випадок (V1, дореліз плагіна)**: `shopProkatLegacyOrderBackfill.class.php:1-89` імпортує старі замовлення, де оренда зберігалася напряму в нестандартних колонках `shop_order_items.from/to/totaldays/weekend` (додані поза цим репозиторієм — код лише перевіряє `SHOW COLUMNS` і мовчки вимикається, якщо їх нема: `isAvailable()`, рядки 73-88). Такі рядки копіюються в `shop_prokat_order_items` з **`deposit_price = 0`** і **`service_variant_id = 0`, `service_order_item_id = NULL`** (рядки 28-37) — застава для них об’єктивно невідома, це не «застави не було». Розрізнити V1/V2-рядки можна за `snapshot = '{"source":"legacy_order_item"}'` (константа `SOURCE`, рядок 12) або за `service_order_item_id IS NULL`.

## 4. Знижки (flexdiscount)

Плагін встановлений (`wa-config/apps/shop/plugins.php:18`). Власних таблиць для *підсумкової* знижки немає — таблиця `shop_flexdiscount` (`lib/config/db.php:7-19`) зберігає лише *правила* (маска категорії/типу/бренду → % або фіксована сума), не факт застосування. Купони — окремі таблиці `shop_flexdiscount_coupon`/`shop_flexdiscount_coupon_order` (`lib/models/shopFlexdiscountCouponPlugin.model.php:10`, `shopFlexdiscountCouponOrderPlugin.model.php:10`), не перетинаються зі стандартним `shop_coupon`.

Розрахунок відбувається щоразу заново через хук `order_calculate_discount → orderCalculateDiscount` (`shopFlexdiscount.plugin.php:9-78`, реєстрація `lib/config/plugin.php:13`), викликається з ядра `shopDiscounts::calculate()` (`wa-apps/shop/lib/classes/shopDiscounts.class.php:60-64`). Плагін повертає **лише агрегатне число** (не масив `items`), тому ядро (`castComponentDiscount`, `shopDiscounts.class.php:551-583`) трактує його як **загальну знижку замовлення**, а не порядкову: вона потрапляє в `$order_discount`, не в `shop_order_items.total_discount`. Отже, кінцева знижка зберігається лише **агрегатом** у `shop_order.discount` — жодного «слід» на рівні рядка чи повторного зберігання правила немає; при перерахунку замовлення (`shopDiscounts::reapply`) сума перераховується наново з поточних правил `shop_flexdiscount`, а не береться зі старого значення.

Увімкненість самого типу знижки — прапорець ядра `discount_flexdiscount`, який регулюється через Налаштування → Знижки (`shopDiscounts::isEnabled()`, `shopDiscounts.class.php:211-214`); значення не в файлах, **потребує заміру**: таблиця `wa_app_settings`, `app='shop'`, `name='discount_flexdiscount'` (і `discounts_combine` — `sum` чи `max`).

## 5. Доставка й оплата

Оплата: прокат **зовсім не має власної логіки** (перевірено `grep -i payment` по всьому плагіну — 0 збігів поза тестами). Використовується стандартний Shop-Script workflow (`paid`-стан) і стандартні payment-плагіни, реєстр яких — таблиця `shop_plugin` (`type='payment'`, `status`), `wa-apps/shop/lib/model/shopPlugin.model.php:3-7`; конкретний набір і налаштування **потребують заміру** в БД (файлів конфігурації для payment/shipping-плагінів у цьому дереві немає — вони інсталюються в БД, а не в `wa-config`).

Доставка: прокат втручається в перелік способів доставки на рівні *фільтрації й підказок*, не зберігає нічого нового в `shop_order`:
- `shopProkatFulfillmentPolicy.class.php:1-147` вирішує, чи спосіб — самовивіз (`isPickupMethod`), за плагіном `pickup` або за списком назв з налаштування `pickup_method_names` (`lib/config/settings.php:104-110`), і приховує способи згідно з прапорцями `pickup_enabled`/`delivery_enabled` (`settings.php:70-116`) — з захистом «не лишити клієнта без жодного способу» (`isFilterSafe`, рядки 96-106).
- Нова Пошта: `shopProkatNovaPoshta.class.php` — пошук міст/відділень через власний cURL-виклик до API НП (ключ береться із стандартного shipping-плагіна `novaposhta2` через `shopPluginSettingsModel`, рядки 15-19), і валідація вибраного відділення. Це підключено **не з плагіна**, а прямо в модифіковане ядро чекауту: `wa-apps/shop/lib/classes/checkout/shopCheckoutShipping.class.php:731-781` містить `class_exists('shopProkatNovaPoshta')`-виклики — тобто core-файл чекауту вручну доопрацьований під бізнес прокату, залежність «ядро → плагін» іде в неприродному напрямку. Обране відділення (`np_city_ref`/`np_warehouse_ref`) записується в поля адреси контакту (`$contact->set($field, $value)`, `shopCheckoutShipping.class.php:786-806`) — це ядровий механізм адрес чекауту, не прокатне поле.
- Вартість доставки — стандартне поле `shop_order.shipping` (`decimal(15,4)`); прокат його не читає й не змінює.

## 6. Звʼязок із клієнтом

`shop_customer` (`db.php:185-195`): `contact_id`, `total_spent`, `affiliate_bonus`, `number_of_orders`, `last_order_id`, `source`. Прокат використовує лише `orders.contact_id > 0` як лічильник унікальних/повторних клієнтів в аналітиці (`shopProkatAnalytics.class.php:434-441`) — жодних інших полів `wa_contact`/`shop_customer` (телефон, email, адреса) прокатний код не читає напряму; це підтверджує, що персональні дані клієнтів, які відстежує окрема операційна таблиця менеджера, до `wa_contact` не потрапляють (узгоджено з `docs/architecture/rental-schema.md`).

## 7. Гроші: поля, валюта, округлення

- `shop_order.total/tax/shipping/discount` — `decimal(15,4)`; `rate` — `decimal(15,8)` (курс валюти замовлення). У прокаті мультивалютність фактично не використовується (див. `rental-schema.md`: «конвертації валют у прокаті немає, ціни в гривні») — конверсійний виклик `shop_currency($rental['rental_price'], $primary_currency, $order_currency, false)` (`V2Trait.class.php:302`) на практиці no-op, бо `$order_currency` завжди дорівнює `$primary_currency`.
- `shopProkatPricing::money()` округлює до **4** знаків (`shopProkatPricing.class.php:29-32`) — узгоджено з `rental_bookings.unit_price/total_price = decimal(15,4)` у новій схемі.
- `shop_prokat.price_1..14`/`price_next` — цілі (`int(10)`), без копійок (`db.php:14-28`); `shop_prokat.deposit_price` — `decimal(15,2)` (`db.php:9`), а обчислена застава на рядку кошика/замовлення — уже `decimal(15,4)` (`install.php:65,89`) — вужчий вхід, ширший вихід, без утрати точності.
- Агрегатна застава замовлення **ніде не зберігається окремим полем** — вона щоразу рахується на льоту сумою `deposit_price * quantity` по всіх `shop_prokat_order_items` замовлення, і в адмінці (`shopProkatPluginV2Trait.class.php:322-326`, шаблон `templates/backend/Order.html:11-21`), і в кошику/чекауті (`V2Trait.class.php:193-196, 221-224`). Це узгоджується з рішенням ADR 0015 «`deposits.expected_amount` — сума, порахована з позицій» — легасі вже так робить.
- Часткових оплат немає (п. 2). Знижка — округлюється в `waCurrency::round()` (`shopDiscounts.class.php:568`) до точності валюти замовлення.
- Клієнтський текст застави (`templates/frontend/Checkout.html:13-20`, `templates/backend/Order.html:11-20`): повна сума готівкою **АБО** водійські права/закордонний паспорт + **половина** суми готівкою. Це бізнес-правило (текст для клієнта двома мовами), не суперечність — і воно структурно відповідає ADR 0015 («готівка плюс документ — два рядки»): у легасі документ покриває рівно половину застави, друга половина — готівкою.

## 8. Мертве

- Поля `shop_order`/`shop_order_items`, перелічені в п. 1 — прокат їх не чіпає.
- Немає прокатних статусів замовлення — використовується стандартний workflow «як є» (п. 2).
- Немає жодної логіки оплати з боку прокату (п. 5) — повністю делеговано ядру.
- Аналітичний тип події `order`/`checkout` відсутній у `shopProkatAnalyticsEvent` (константи лише `QUOTE`, `CART`, `UNAVAILABLE` — `shopProkatAnalyticsEvent.class.php:7-9`) — завершене замовлення в аналітиці рахується прямим join `shop_order` × `shop_prokat_order_items`, а не окремою подією.
- Купонна частина `flexdiscount` (`shop_flexdiscount_coupon*`) технічно підключена (`backendSettingsDiscounts`), але чи є активні купони — **потребує заміру**: `SELECT COUNT(*) FROM shop_flexdiscount_coupon WHERE expire_datetime IS NULL OR expire_datetime > NOW()`.

## Крайові випадки

- **Скасування/видалення/повернення коштів** — `state_id` міняється на `deleted`/`refunded`, рядки `shop_prokat_order_items` **не видаляються й не позначаються** — історія оренди лишається, її виключає лише аналітика (`state_id NOT IN ('deleted','refunded')`, п. 2). Ставки на склад повертає ядро (`returnProductsToStocks`, `shopWorkflowRefundAction.class.php:30`), рахунок клієнта — `shopCustomer::recalculateTotalSpent` (рядок 36).
- **Зміна складу замовлення після створення** — хук `order_action.create` спрацьовує лише один раз, на створення. Якщо адміністратор пізніше додає товарну позицію просто в замовленні (дія `edit`), для неї немає ні кошика, ні службової позиції — прокатних даних (дати, ціна оренди, застава) на неї ніколи не зʼявиться. У коді немає жодного хука на редагування замовлення в прокатному плагіні.
- **Замовлення зі змішаними позиціями** (прокатні + звичайні товари магазину) — підтримується штатно: `orderActionCreate` перебирає лише ті `shop_order_items`, для яких є відповідний сервіс і рядок кошика; звичайні товарні позиції просто ігноруються.
- **V1-замовлення без реального `deposit_price`** — див. п. 3, потребує явного рішення при ETL застав (не трактувати `0` як «застави не брали»).

## Схоже на баг

**Втрата фолдингу ціни/приховання службової позиції при гонці з кошиком.** `orderActionCreate` (`shopProkatPluginV2Trait.class.php:274-282`):

```php
foreach ($services as $variant_id => $service_item) {
    $rental = $cart_model->getByField('service_variant_id', $variant_id);
    if (!$rental || $order_rental_model->getByField('order_item_id', $service_item['parent_id'])) {
        continue;
    }
    $product_item = $items_model->getById($service_item['parent_id']);
    if (!$product_item) {
        continue;
    }
    ...
}
```

Якщо на момент створення замовлення рядок `shop_prokat_cart` уже відсутній (наприклад, кошик очищено паралельно, кука `shop_cart` втрачена/змінена між підтвердженням оформлення й виконанням хука) — код мовчки `continue`, **не видаляє** службову позицію «Прокат спорядження» і **не перезаписує** ціну товарної позиції на `rental_price`. Замовлення лишається зі щойно перевіреним технічним артефактом видимим клієнту/менеджеру, і ціна товарної позиції — це базова ціна SKU, а не орендна. Перевірено на ознаки наміру: жодного налаштування, прапорця чи клієнтського тексту для цього сценарію немає — виглядає саме як необроблений крайовий випадок, не бізнес-правило. Ймовірність невисока (кука на 30 днів), але оскільки Orders 1:1 портує саме цю логіку — варто явно вирішити, чи відтворювати цю поведінку відмови, чи це і є той рідкісний легасі-баг, який фіксуємо в звіті, а не виправляємо мовчки (за правилом `CLAUDE.md`).

## Питання масштабу (потребують заміру)

| Питання | Таблиця.колонка |
|---|---|
| Скільки V1-замовлень (без реальної застави) досі не мігровано | `shop_prokat_order_items.snapshot` (`= '{"source":"legacy_order_item"}'` або `service_order_item_id IS NULL`) |
| Скільки замовлень має застосовану знижку flexdiscount | `shop_order.discount > 0`, плюс прапорець `wa_app_settings(app='shop', name='discount_flexdiscount')` |
| Активні купони flexdiscount | `shop_flexdiscount_coupon.expire_datetime`, `.limit`, `.used` |
| Які payment/shipping-плагіни реально активні | `shop_plugin.type IN ('payment','shipping')`, `.status` |
| Скільки замовлень зачепив описаний вище «схоже на баг» (застряглий сервіс без фолдингу) | `shop_order_items.type='service' AND name LIKE 'Прокат спорядження%'` — join на `shop_prokat_order_items.service_order_item_id`, шукати сирітські сервісні рядки без відповідного `shop_prokat_order_items` |
| Комбінування знижок sum/max | `wa_app_settings(app='shop', name='discounts_combine')` |

## Архітектурний нюанс для людини (не рішення, а прапорець)

Ядро чекауту (`wa-apps/shop/lib/classes/checkout/shopCheckoutShipping.class.php`) явно залежить від плагінного класу `shopProkatNovaPoshta` (через `class_exists`). Це не суперечить постановці R-03 (я нічого не вирішую й не пропоную), але важливо для проєктування `Delivery`: у новій системі ця залежність «ядро → бізнес-логіка» зникне сама собою, оскільки ядра Shop-Script не буде, але сам факт, що вибір відділення Нової Пошти валідується під час кроку доставки чекауту, а не після — поведінку варто явно перенести в модуль `Delivery`/`Rental`, а не загубити при заміні ядра.
