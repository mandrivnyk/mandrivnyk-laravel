# Легасі: модель замовлення

Дослідження `R-03` виконував `legacy-scout`; його опис коду додається окремим розділом нижче.
Цей розділ — заміри з бази, зроблені людиною 2026-09-23, бо доступу до `legacy-db` агент не має.

## Заміри

### Застава історично не зафіксована

| | Значення |
|---|---|
| Орендних рядків із `deposit_price = 0` | 4 320 |
| Рядків із заповненою заставою | 76 |
| Замовлень, де є хоч один нульовий рядок | 1 892 з 1 929 |
| Діапазон дат | 2020-03-06 … 2026-09-23 |

Нуль тут означає «успадкувати типове значення», а не «застави не брали» — той самий сентинел,
що й у налаштуваннях товару (ADR 0014). Важливо, що це **не ознака старих замовлень**: нулі
йдуть суцільно до сьогодні. Отже **історичні суми застав не відновлювані** — їх можна лише
перерахувати з ціни товару, і ETL має заявляти це прямо, а не вдавати точність.

### Знижки й купони практично не використовуються

Знижку має **14 замовлень із 2 047**, разом 1 196,75 грн, найбільша — 200 грн. Налаштування
`discount_flexdiscount` і `discount_order_total` порожні. Купонів у базі **нуль рядків**.

Куплений плагін `flexdiscount` фактично не працює. Механізм знижок у новій системі будувати
не треба; 14 історичних значень переносяться як є, у поле суми знижки замовлення.

### Оплата: жодного плагіна

У `shop_plugin` немає **жодного** запису типу `payment`. Це узгоджується з тим, що менеджер
надсилає реквізити вручну (ADR 0010): онлайн-оплати ніколи не існувало.

### Доставка виявилася ручною

| Метод | Плагін | Стан |
|---|---|---|
| Доставка Новою Поштою | `dummy` | **увімкнено** |
| Самовивіз | `dummy` | **увімкнено** |
| Нова Пошта | `novaposhta2` | вимкнено |
| Самовивіз | `pickup` | вимкнено |

Справжні плагіни доставки **вимкнені**. Працюють два методи на `dummy` — це порожні заглушки
Shop-Script без розрахунку вартості й без API. Вибір міста й відділення забезпечує латка
в ядрі (`shopCheckoutShipping`, див. `00-prokat.md`), а не плагін.

Наслідок: переносити розрахунок доставки немає з чого. Його не існує.

Уточнення за налаштуваннями (`shop_plugin_settings`, 38 рядків): **усі вони належать вимкненим
плагінам** — `novaposhta2` має 35 налаштувань, `pickup` три. В увімкнених `dummy`-методів немає
жодного, лише порожній `{"tax_id":""}` у полі `options`. Тобто справжню Нову Пошту колись
ретельно налаштували й вимкнули, а працюють дві порожні заглушки-назви.

Це має наслідок для бага з `total_zalog` (`08-core-patches.md`): у коді він реальний —
`shopFrontendShipping` передає `null` замість суми кошика в розрахунок ставок, — але **сплячий
у продакшні**, бо ввімкнені методи нічого із суми не рахують. Він оживе, щойно хтось увімкне
справжній плагін доставки.

### Службова позиція не доживає до замовлення

`shop_service` id 2 — «Прокат спорядження». У **2 047 замовленнях нуль рядків** типу `service`
з цим ідентифікатором.

Отже хук `orderActionCreate` справді видаляє службову позицію при створенні замовлення, і за
шість років вона не лишилася в жодному. **Відмова від цього обхідного шляху не коштує нічого.**

Заразом це знімає підозру на баг зі звіту: сценарій «рядок кошика зник, службова позиція
лишилася» жодного разу не стався.

## Опис коду (legacy-scout)

Звіт `legacy-scout` за карткою `R-03`, звірений власником 2026-09-23. Шляхи відносно
`../legacy/prokat/`; `db.php` без префікса — ядро `wa-apps/shop/lib/config/db.php`, якщо
з контексту не випливає плагінний. Твердження з позначкою *«поза межами коду»* — висновки,
яких код сам не доводить; їх залишено з цією позначкою свідомо.

Обсяг: `wa-apps/shop/plugins/prokat/` (порядок 30 класів) і мінімально потрібні шматки ядра
Shop-Script (`wa-apps/shop/lib/`) та плагіна `flexdiscount`. Магазин і `stocksync` не досліджувались.

**Ядро Shop-Script пропатчене у 32 файлах** (порівняння з еталоном 7.5.1 з `wa-sources`,
виміряно 2026-09-23). Тому цей опис точно описує плагін прокату, але не гарантовано описує ядро:
там, де нижче сказано «стандартний Shop-Script», мається на увазі еталонна поведінка, а реальна
могла бути змінена латкою. Деталі — `00-prokat.md`, розділ «Ядро Shop-Script пропатчене».

### 1. Структура замовлення

Ядрові таблиці визначені в Shop-Script, не в прокаті:

- `shop_order` — `wa-apps/shop/lib/config/db.php:363-390`. Прокатно-значущі поля: `contact_id`, `state_id` (varchar 32), `total`/`tax`/`shipping`/`discount` (усі `decimal(15,4)`), `currency` (`char 3`), `rate` (`decimal(15,8)`).
- `shop_order_items` — `db.php:391-415`. Значущі: `order_id`, `type` (`enum('product','service')`), `price` `decimal(15,4)`, `quantity` `int`, `parent_id` (звʼязує службову позицію-сервіс із батьківською товарною), `service_id`/`service_variant_id`.
- `shop_order_params` — `db.php:442-450`, `(order_id, name) → value varchar(255)` — довільні пари, зокрема `coupon_id`/`coupon_discount` (`shopDiscounts.class.php:331-402`).

Мертві для прокату поля `shop_order`/`shop_order_items` (перевірено `grep` по всьому плагіну — жодного вжитку): `paid_year`, `paid_quarter`, `paid_month`, `paid_date`, `is_first`, `unsettled`, `assigned_contact_id`, `shipping_datetime`; у `shop_order_items` — `stock_id`, `virtualstock_id`, `purchase_price`, `tax_percent`, `tax_included`, `sku_code`. Це ядрові поля Shop-Script, які прокат не читає й не пише; вони можуть бути потрібні магазину.

Прокатна таблиця — `shop_prokat_order_items`, оголошена окремим `CREATE TABLE`, не через `db.php`: `wa-apps/shop/plugins/prokat/lib/config/install.php:76-98`. Поля: `order_id`, `order_item_id` (унікальний, = id батьківської товарної позиції `shop_order_items`), `service_order_item_id` (nullable — id службової позиції, зʼїденої при створенні замовлення), `product_id`, `sku_id`, `service_variant_id`, `date_from`/`date_to`, `total_days`, `weekend` (`tinyint`), `rental_price` `decimal(15,4)`, `deposit_price` `decimal(15,4)`, `quantity` `decimal(15,3)`, `snapshot` (`TEXT`, JSON: `product_name`, `sku_name`, `prokat_name`, `description`, `extra_info`, `weight`).

### 2. Робочий процес статусів

Стани й переходи описані в стандартному Shop-Script, не в прокаті: `wa-apps/shop/lib/config/data/workflow.php:4-259`. Стани: `new → processing → paid → shipped → completed`, плюс `refunded` і `deleted` (`restore` повертає з `deleted`). Прокат не додає жодного власного стану й не має обробника переходів (**у коді цього немає**) — перевірено `grep`: увесь плагін лише читає `orders.state_id NOT IN ('deleted', 'refunded')` для фільтрації активних замовлень в аналітиці й доступності (`shopProkatAvailability.class.php:58`, `shopProkatAnalytics.class.php:129,152,697`). Часткових оплат немає: `shopWorkflowRefundAction.class.php:1-56` скидає лише `paid_date/paid_year/paid_month/paid_quarter` на замовлення й повертає товар на склад — суми `total`/`discount` не змінюються, окремого поля «сплачено частково» немає.

### 3. Прокатні позиції та службова позиція (обхідний шлях)

Механізм (V2, актуальний):

1. **Додавання в кошик** — `shopProkatPluginFrontendProkatAdd.controller.php:69-123`. Рахується `$adjustment = shopProkatPricing::adjustment($unit_price, $sku_primary_price)` = `unit_price − sku_primary_price` (`shopProkatPricing.class.php:24-27`, округлення до 4 знаків). Створюється **новий** `shopServiceVariantsModel` рядок з `price = $adjustment` — `shopProkatAdjustmentService::createVariant()` (`shopProkatAdjustmentService.class.php:7-17`); підвʼязується до товарної позиції кошика як сервіс. Разом зі стандартним товаром (SKU, ціна = `sku_primary_price`) у кошик Shop-Script потрапляє пара «товар + сервіс», сума яких дорівнює реальній ціні оренди `unit_price`. Паралельно пишеться повний знімок у `shop_prokat_cart` (`ProkatAdd.controller.php:105-123`) — саме звідти беруться справжні `rental_price`/`deposit_price`/дати.
2. **Службова позиція** «Прокат спорядження» + технічний тариф-варіант «Тариф прокату» — ліниво створюється й кешується в `waAppSettingsModel` під ключем `adjustment_service_id` (`shopProkatAdjustmentService.class.php:19-60`); одна на весь магазин, спільна для всіх орендних позицій.
3. **Створення замовлення** — хук `order_action.create → orderActionCreate` (`plugin.php:21`, реалізація `shopProkatPluginV2Trait.class.php:250-311`). Для кожної товарної позиції зі знайденим сервісом і рядком `shop_prokat_cart`: вставляється рядок `shop_prokat_order_items` (копія знімка + `order_item_id`/`service_order_item_id`); **ціна батьківської товарної позиції перезаписується** на `shop_currency($rental['rental_price'], $primary_currency, $order_currency, false)` (`V2Trait.class.php:301-303`); якщо в знімку є `prokat_name` — назва позиції теж перезаписується; **службова позиція видаляється** (`deleteById($service_item['id'])`, рядок 308) і рядок кошика прибирається (рядок 309).

**Підсумок про суми**: через службову позицію проходить лише *різниця* `unit_price − sku_primary_price` (може бути відʼємною), і лише до моменту створення замовлення. У готовому замовленні службової позиції вже немає — фінальна ціна товарної позиції й так дорівнює повній `rental_price`. Тобто відмова від цього обхідного шляху нічого не втрачає: усе, що потрібно перенести (`rental_price`, `deposit_price`, дати, `weekend`, `quantity`, найменування), уже лежить у `shop_prokat_order_items`/`shop_prokat_cart`, а не в сумі сервісу.

**Крайовий випадок (V1, дореліз плагіна)**: `shopProkatLegacyOrderBackfill.class.php:1-89` імпортує старі замовлення, де оренда зберігалася напряму в нестандартних колонках `shop_order_items.from/to/totaldays/weekend` (додані поза цим репозиторієм — код лише перевіряє `SHOW COLUMNS` і мовчки вимикається, якщо їх нема: `isAvailable()`, рядки 73-88). Такі рядки копіюються в `shop_prokat_order_items` з **`deposit_price = 0`** і **`service_variant_id = 0`, `service_order_item_id = NULL`** (рядки 28-37) — застава для них об’єктивно невідома, це не «застави не було». Розрізнити V1/V2-рядки можна за `snapshot = '{"source":"legacy_order_item"}'` (константа `SOURCE`, рядок 12) або за `service_order_item_id IS NULL`.

### 4. Знижки (flexdiscount)

Плагін встановлений (`wa-config/apps/shop/plugins.php:18`). Власних таблиць для *підсумкової* знижки немає — таблиця `shop_flexdiscount` (`lib/config/db.php:7-19`) зберігає лише *правила* (маска категорії/типу/бренду → % або фіксована сума), не факт застосування. Купони — окремі таблиці `shop_flexdiscount_coupon`/`shop_flexdiscount_coupon_order` (`lib/models/shopFlexdiscountCouponPlugin.model.php:10`, `shopFlexdiscountCouponOrderPlugin.model.php:10`), не перетинаються зі стандартним `shop_coupon`.

Розрахунок відбувається щоразу заново через хук `order_calculate_discount → orderCalculateDiscount` (`shopFlexdiscount.plugin.php:9-78`, реєстрація `lib/config/plugin.php:13`), викликається з ядра `shopDiscounts::calculate()` (`wa-apps/shop/lib/classes/shopDiscounts.class.php:60-64`). Плагін повертає **лише агрегатне число** (не масив `items`), тому ядро (`castComponentDiscount`, `shopDiscounts.class.php:551-583`) трактує його як **загальну знижку замовлення**, а не порядкову: вона потрапляє в `$order_discount`, не в `shop_order_items.total_discount`. Отже, кінцева знижка зберігається лише **агрегатом** у `shop_order.discount` — жодного «сліду» на рівні рядка чи повторного зберігання правила немає; при перерахунку замовлення (`shopDiscounts::reapply`) сума перераховується наново з поточних правил `shop_flexdiscount`, а не береться зі старого значення.

Увімкненість самого типу знижки — прапорець ядра `discount_flexdiscount`, який регулюється через Налаштування → Знижки (`shopDiscounts::isEnabled()`, `shopDiscounts.class.php:211-214`); значення в базі — див. «Заміри».

### 5. Доставка й оплата

Оплата: прокат **зовсім не має власної логіки** (перевірено `grep -i payment` по всьому плагіну — 0 збігів поза тестами). Використовується стандартний Shop-Script workflow (`paid`-стан); реєстр payment-плагінів — таблиця `shop_plugin` (`type='payment'`, `status`), `wa-apps/shop/lib/model/shopPlugin.model.php:3-7`. Що в ній насправді — див. «Заміри».

Доставка: працюють ручні заглушки `dummy`, а вибір міста й відділення Нової Пошти забезпечує латка в ядрі, не плагін доставки (`novaposhta2` і `pickup` вимкнені — див. «Заміри»). Прокат втручається в перелік способів доставки на рівні *фільтрації й підказок*, нічого нового в `shop_order` не зберігає:
- `shopProkatFulfillmentPolicy.class.php:1-147` вирішує, чи спосіб — самовивіз (`isPickupMethod`), за плагіном `pickup` або за списком назв з налаштування `pickup_method_names` (`lib/config/settings.php:104-110`), і приховує способи згідно з прапорцями `pickup_enabled`/`delivery_enabled` (`settings.php:70-116`) — з захистом «не лишити клієнта без жодного способу» (`isFilterSafe`, рядки 96-106).
- Нова Пошта: `shopProkatNovaPoshta.class.php` — пошук міст/відділень через власний cURL-виклик до API НП (ключ береться з налаштувань shipping-плагіна `novaposhta2` через `shopPluginSettingsModel`, рядки 15-19; сам плагін при цьому вимкнений) і валідація вибраного відділення. Викликається з пропатченого ядра чекауту: `wa-apps/shop/lib/classes/checkout/shopCheckoutShipping.class.php:731-781` містить виклики, захищені `class_exists('shopProkatNovaPoshta')` — залежність «ядро → плагін» іде в неприродному напрямку. Обране відділення (`np_city_ref`/`np_warehouse_ref`) записується в поля адреси контакту (`$contact->set($field, $value)`, `wa-apps/shop/lib/classes/checkout/shopCheckoutShipping.class.php:786-806`) — це ядровий механізм адрес чекауту, не прокатне поле.
- Вартість доставки — стандартне поле `shop_order.shipping` (`decimal(15,4)`); прокат його не читає й не змінює.

### 6. Звʼязок із клієнтом

`shop_customer` (`db.php:185-195`): `contact_id`, `total_spent`, `affiliate_bonus`, `number_of_orders`, `last_order_id`, `source`. Прокат використовує лише `orders.contact_id > 0` як лічильник унікальних/повторних клієнтів в аналітиці (`shopProkatAnalytics.class.php:434-441`) — жодних інших полів `wa_contact`/`shop_customer` (телефон, email, адреса) прокатний код не читає напряму. Висновок, що персональні дані клієнтів, які відстежує окрема операційна таблиця менеджера, до `wa_contact` не потрапляють (узгоджено з `docs/architecture/rental-schema.md`), — *поза межами коду*: з коду прокату видно лише, що він цих полів не читає.

### 7. Гроші: поля, валюта, округлення

- `shop_order.total/tax/shipping/discount` — `decimal(15,4)`; `rate` — `decimal(15,8)` (курс валюти замовлення). У прокаті мультивалютність фактично не використовується (див. `rental-schema.md`: «конвертації валют у прокаті немає, ціни в гривні»). Що конверсійний виклик `shop_currency($rental['rental_price'], $primary_currency, $order_currency, false)` (`V2Trait.class.php:302`) на практиці нічого не змінює, бо `$order_currency` завжди дорівнює `$primary_currency`, — *поза межами коду*: це висновок зі схеми, не замір.
- `shopProkatPricing::money()` округлює до **4** знаків (`shopProkatPricing.class.php:29-32`) — узгоджено з `rental_bookings.unit_price/total_price = decimal(15,4)` у новій схемі.
- `shop_prokat.price_1..14`/`price_next` — цілі (`int(10)`), без копійок (`db.php:14-28`); `shop_prokat.deposit_price` — `decimal(15,2)` (`db.php:9`), а обчислена застава на рядку кошика/замовлення — уже `decimal(15,4)` (`install.php:65,89`) — вужчий вхід, ширший вихід, без утрати точності.
- Агрегатна застава замовлення **ніде не зберігається окремим полем** — вона щоразу рахується на льоту сумою `deposit_price * quantity` по всіх `shop_prokat_order_items` замовлення, і в адмінці (`shopProkatPluginV2Trait.class.php:322-326`, шаблон `templates/backend/Order.html:11-21`), і в кошику/чекауті (`V2Trait.class.php:193-196, 221-224`). Це узгоджується з рішенням ADR 0015 «`deposits.expected_amount` — сума, порахована з позицій» — легасі вже так робить.
- Часткових оплат немає (п. 2). Знижка округлюється в `waCurrency::round()` (`shopDiscounts.class.php:568`) до точності валюти замовлення.
- Клієнтський текст застави (`templates/frontend/Checkout.html:13-20`, `templates/backend/Order.html:11-20`): повна сума готівкою **АБО** водійські права/закордонний паспорт + **половина** суми готівкою. Це бізнес-правило (текст для клієнта двома мовами), не суперечність. Відповідність ADR 0015 («готівка плюс документ — два рядки», де документ покриває рівно половину застави, друга половина — готівкою) — *поза межами коду*: це тлумачення, а не властивість коду.

### 8. Мертве

- Поля `shop_order`/`shop_order_items`, перелічені в п. 1 — прокат їх не чіпає.
- Немає прокатних статусів замовлення — використовується стандартний workflow «як є» (п. 2).
- Немає жодної логіки оплати з боку прокату (п. 5) — повністю делеговано ядру.
- Аналітичний тип події `order`/`checkout` відсутній у `shopProkatAnalyticsEvent` (константи лише `QUOTE`, `CART`, `UNAVAILABLE` — `shopProkatAnalyticsEvent.class.php:7-9`) — завершене замовлення в аналітиці рахується прямим join `shop_order` × `shop_prokat_order_items`, а не окремою подією.
- Купонна частина `flexdiscount` (`shop_flexdiscount_coupon*`) технічно підключена (`backendSettingsDiscounts`); чи є купони в базі — див. «Заміри».

### Крайові випадки

- **Скасування/видалення/повернення коштів** — `state_id` міняється на `deleted`/`refunded`, рядки `shop_prokat_order_items` **не видаляються й не позначаються** — історія оренди лишається, її виключає лише аналітика (`state_id NOT IN ('deleted','refunded')`, п. 2). Залишки на складі повертає ядро (`returnProductsToStocks`, `shopWorkflowRefundAction.class.php:30`), рахунок клієнта — `shopCustomer::recalculateTotalSpent` (рядок 36).
- **Зміна складу замовлення після створення** — хук `order_action.create` спрацьовує лише один раз, на створення. Якщо адміністратор пізніше додає товарну позицію просто в замовленні (дія `edit`), для неї немає ні кошика, ні службової позиції — прокатних даних (дати, ціна оренди, застава) на неї ніколи не зʼявиться. У коді немає жодного хука на редагування замовлення в прокатному плагіні.
- **Замовлення зі змішаними позиціями** (прокатні + звичайні товари магазину) — підтримується штатно: `orderActionCreate` перебирає лише ті `shop_order_items`, для яких є відповідний сервіс і рядок кошика; звичайні товарні позиції просто ігноруються.
- **V1-замовлення без реального `deposit_price`** — див. п. 3, потребує явного рішення при ETL застав (не трактувати `0` як «застави не брали»).

### Схоже на баг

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

Якщо на момент створення замовлення рядка `shop_prokat_cart` уже немає (наприклад, кошик очищено паралельно, кука `shop_cart` втрачена/змінена між підтвердженням оформлення й виконанням хука) — код мовчки робить `continue`, **не видаляє** службову позицію «Прокат спорядження» і **не перезаписує** ціну товарної позиції на `rental_price`. Замовлення лишається з технічним артефактом, видимим клієнту й менеджеру, а ціна товарної позиції — базова ціна SKU, а не орендна. Перевірено на ознаки наміру: жодного налаштування, прапорця чи клієнтського тексту для цього сценарію немає — виглядає як необроблений крайовий випадок, не бізнес-правило. Ймовірність невисока: кука кошика живе 30 днів (`time() + 30 * 86400`, `wa-apps/shop/plugins/prokat/lib/actions/frontend/shopProkatPluginFrontendProkatAdd.controller.php:58`; так само в ядрі — `wa-apps/shop/lib/actions/frontend/shopFrontendCartAdd.controller.php:27`).

### Питання масштабу

Усі шість питань закриті цифрами — див. розділ «Заміри» вище.

### Архітектурний нюанс

Ядро чекауту (`wa-apps/shop/lib/classes/checkout/shopCheckoutShipping.class.php`) явно залежить від плагінного класу `shopProkatNovaPoshta` (через `class_exists`). У новій системі ця залежність зникне сама собою, бо ядра Shop-Script не буде, але поведінку — вибір і перевірку відділення Нової Пошти на кроці доставки чекауту — треба явно перенести в модуль `Delivery`/`Rental`, а не загубити разом із ядром.
