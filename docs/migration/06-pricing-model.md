# Модель ціноутворення прокату

Дослідження виконав `legacy-scout` за карткою `docs/tasks/R-02-pricing-model.md`
(звіряється власником, 2026-09-22). Шляхи відносно
`../legacy/prokat/wa-apps/shop/plugins/prokat/`, якщо не вказано інше.

## Q1. Формула ціни за одиницю

`shopProkatPricing::unitPrice()` (`lib/classes/shopProkatPricing.class.php:5-17`):

```php
$days = max(1, (int) $days);
if ($weekend) return self::money($tariff['price_2'] ?? 0);
if ($days <= 14) return self::money($tariff['price_'.$days] ?? 0);
$price_14 = $tariff['price_14'] ?? 0; $price_next = $tariff['price_next'] ?? 0;
return self::money($price_14 + ($days - 14) * $price_next);
```

- Межі: 1 день → `price_1`; 14 днів → `price_14`; 15 і більше →
  `price_14 + (days-14)*price_next`, лінійно, без додаткового округлення кроку.
  Підтверджено тестом: `tests/run.php:126-127` — 14 днів = 1400 (`price_14`),
  16 днів = 1400 + 2×60 = 1520.
- Якщо потрібного `price_N` немає або дорівнює 0 — `unitPrice()` тихо повертає 0, винятку в
  самому класі немає. Виняток кидає викликач: `.../frontend/shopProkatPluginFrontendProkatAdd
  .controller.php:49-52` — `Для вибраного строку не налаштовано тариф прокату`.
  У `prokatCalculate.controller.php:33-40` такої перевірки немає — контролер мовчки поверне
  `unit_price: 0`, `total: 0`. Розбіжність поведінки між `/prokat/add` і `/prokat/calculate`,
  не критична (калькулятор лише показує суму, кошик усе одно блокує 0), але варта фіксації
  при переносі.
- Ціни в БД — цілі числа (`lib/config/db.php:14-28`, `price_1`…`price_14`, `price_next` —
  `int(10)`), тож округлення до 4 знаків (`money()`) на практиці не змінює значення одиничної
  ставки; дробові суми зʼявляються лише після множення на кількість/курс.

## Q2. `price_next` понад 14 днів

`price_14 + (days - 14) * price_next`, лінійно, без ступінчастого округлення.
Округлення (`money()`, 4 знаки, `shopProkatPricing.class.php:29-32`) застосовується один раз
до суми за одиницю і ще раз у `total()` до підсумку × кількість (`:19-22`) — подвійне
округлення технічно є, але оскільки джерельні значення завжди цілі, ефекту не дає.

## Q3. Застава (`deposit_price`) — поточний стан гілки

`shopProkatProductPolicy::depositPrice()` (`lib/classes/shopProkatProductPolicy.class.php
:32-36`):

```php
$rules = self::sanitize($tariff);
return $rules['deposit_price'] > 0 ? $rules['deposit_price'] : max(0.0, (float) $default_price);
```

- `0` на товарі (`shop_prokat.deposit_price`) означає не «застави немає», а «немає ручного
  перевизначення — застосувати розрахунковий дефолт»; явний нуль виставити через це поле
  неможливо (сентинел, підтверджено тестом `tests/run.php:433-434,453`).
- «Розрахунковий дефолт» — нове правило з ціни б/в: `shopProkatPurchaseOfferPolicy
  ::usedPriceFromSkus()` (`lib/classes/shopProkatPurchaseOfferPolicy.class.php:31-50`) шукає
  серед SKU товару ті, чия назва/артикул відповідають регексу «б/в», «б.в», «б-в», «вживан*»,
  «used» (`:39`), бере мінімальну додатну `primary_price` серед доступних. Якщо такого SKU
  немає — дефолт падає до звичайної роздрібної ціни товару.
- Джерело роздрібної ціни-дефолту різне за контекстом виклику, але це один і той самий
  бізнес-намір («застава = ціна доступного б/в, інакше повна ціна»), реалізований різними
  джерелами «повної ціни» залежно від того, які дані вже під рукою в місці виклику:
  - додавання в кошик: `sku_primary_price` = `$sku['primary_price'] ?? $sku['price']`
    (`.../frontend/shopProkatPluginFrontendProkatAdd.controller.php:69,116-119`);
  - картка товару: `$data['price']` (`shopProkatPluginV2Trait.class.php:77-87`);
  - таблиця цін на вітрині: `product_price` = `shop_product.price` (`shopProkat.plugin.php
    :962,1049-1052`);
  - SEO-лендінги (`rentalKit`): `tariffs[$productId]['product_price']` (`shopProkat.plugin.php
    :703-707`).
- Округлення застави: `shopProkatProductPolicy::money()` (`:77-80`) округлює до **2 знаків**,
  тоді як `shopProkatPricing::money()` (ціна оренди) — до **4**. Колонки `deposit_price` в
  `shop_prokat_cart`/`shop_prokat_order_items` — `DECIMAL(15,4)` (`lib/config/install.php
  :65,89`), тобто зберігають зайву точність, якої джерело ніколи не заповнить — не баг, а
  невикористаний запас точності.

## Q4. `minimum_rental_days` vs `minimum_rental_days_override`

`shopProkatProductPolicy::applyToSettings()` (`:20-30`):

```php
if ($rules['minimum_rental_days_override'] > 0) {
    $settings['minimum_rental_days'] = $rules['minimum_rental_days_override'];
}
```

- Override застосовується лише якщо `> 0`; `0` (дефолт колонки, `lib/config/db.php:10`) —
  сентинел «успадкувати глобальне значення», як і в заставі.
- Обидва межі — `[0,30]` через `sanitize()` (`:13`, `boundedInt`), глобальне
  `minimum_rental_days` — `[1,30]` (`lib/config/settings.php:124-132`). Конфлікту немає:
  товарне значення або відсутнє (0), або повністю замінює глобальне — ніякого «максимуму з
  двох» чи попередження про розбіжність.
- Крайовий випадок (документований у `05-occupancy-period.md`, підтверджено тестом
  `tests/run.php:151-162`): для акції Weekend `minimum_rental_days`/override **не діють** —
  `billed_days` дорівнює `weekend_price_days`, а не порівнюється з мінімумом
  (`shopProkatDatePolicy.class.php:156-158`).

## Q5. `maximum_quantity`

- Сховище: `shop_prokat.maximum_quantity`, `SMALLINT UNSIGNED`, `[0,999]` через `sanitize()`
  (`:15`); `0` = без ліміту.
- Перевіряється сервером у двох місцях, обидва через `assertQuantity()` (`:43-51`), яка кидає
  `Для цього товару можна замовити не більше N шт.`: `.../ProkatAdd.controller.php:29` і
  `.../ProkatCalculate.controller.php:31`.
- Клієнтський UI також обмежує степер кількості (`js/prokat-v2.js:250,254,460`,
  `templates/frontend/Calculator.html`, атрибут `max`).

## Q6. `adjustment()`, `sku_primary_price` і навіщо різниця потрапляє в замовлення

`shopProkatPricing::adjustment($rental_unit_price, $sku_primary_price)` (`:24-27`) =
`money(rental_unit_price - sku_primary_price)`, може бути відʼємною (тест: `200 - 1000 = -800`,
`tests/run.php:129`).

Механізм-міст (`.../ProkatAdd.controller.php:69-95`):

1. Товар додається в кошик Shop-Script за своєю звичайною роздрібною ціною
   (`sku_primary_price`, `:69`).
2. Різниця `adjustment` записується як окрема «послуга» через
   `shopProkatAdjustmentService::createVariant()` (`:7-17`) і додається до того ж рядка кошика.
3. Разом (`товар за роздрібом` + `service adjustment`) кошик Shop-Script підсумовує рівно
   `rental_unit_price × quantity` — ціна оренди «протягується» крізь стандартний рушій кошика
   Shop-Script, не патчачи саму ціну SKU.
4. При створенні замовлення (`orderActionCreate()`, `shopProkatPluginV2Trait.class.php
   :250-311`) трюк розгортається назад: ціні товарної позиції присвоюється `rental_price`
   (конвертована через `shop_currency()`, `:301-303`), службова позиція видаляється
   (`:307-308`). У готовому замовленні «adjustment»-рядка вже немає — це тимчасовий механізм
   рівня кошика.

## Q7. Валюта й округлення

- `money()` у `shopProkatPricing` — `round(value, 4)` (`:29-32`); у `shopProkatProductPolicy`
  (застава) — `round(max(0,...), 2)` (`:77-80`). Узгоджено з колонками БД (`shop_prokat
  .deposit_price` — `DECIMAL(15,2)`, `.rental_price`/`.deposit_price` в кошику/замовленні —
  `DECIMAL(15,4)`).
- `shopProkatExchangeRate` (`lib/classes/shopProkatExchangeRate.class.php`) **у ціноутворенні
  оренди участі не бере**. Це кеш історичних курсів USD/НБУ (`:9-50,52-62`), який живить лише
  ретроспективну аналітику доходу в доларах (`shopProkatAnalytics.class.php:125`), з
  надбавкою `analytics_exchange_markup` (`:130-139`, `settings.php:260-269`). Тарифи
  `price_1…price_next` — завжди в основній валюті магазину (грн).
- Конвертація валюти замовлення (якщо потрібна) — стандартний `shop_currency()` Shop-Script
  при перенесенні `rental_price` в ціну позиції замовлення (`shopProkatPluginV2Trait.class.php
  :301-303`) — вбудований механізм ядра, не власний код прокату.
- Округлення відбувається двічі: на рівні одиниці в `unitPrice()` і ще раз на рівні підсумку в
  `total()` — без практичного ефекту, бо джерельні ціни цілі (Q1).

## Q8. Таблиця цін на вітрині проти розрахунку в кошику

Дві незалежні реалізації, які не проходять через один спільний код:

- Таблиця на вітрині (`shopProkatPlugin::showProkatPricesTable()`, `lib/shopProkat.plugin.php
  :926-1094`) читає стовпці `price_1…price_7` напряму з SQL (`:957-971`) і виводить їх як є
  (`:1044-1046`), **оминаючи `shopProkatPricing::unitPrice()` повністю**. Для 1–7 днів без
  вікенду числа за визначенням збігаються з тим, що дав би `unitPrice()` — формула для
  `days ≤ 14` це той самий стовпець. Розбіжностей по сумі тут немає.
- Таблиця **не враховує `minimum_rental_days`/override**: показує ціну «за 1 день» навіть для
  товару з мінімальним строком 3+ днів. Клієнт бачить ціну, якої в кошику досягти не можна —
  `shopProkatDatePolicy::normalize()` автоматично подовжить період і порахує більшу суму. Крім
  загальних приміток про Weekend/корпоративний прокат (`price_table_weekend_note`,
  `price_table_corporate_note`, `:1078-1082`), нічого прямо не попереджає про мінімальний
  строк — жодного тексту чи налаштування, що визнавало б це обмеження навмисним, не знайдено.
- `rentalKit()` (`:655-715`, SEO-лендінги) на відміну від таблиці **проходить через
  `shopProkatPricing::total()`** (`:700`), додатково округлюючи підсумок до цілого для показу —
  на практиці не розходиться з кошиком, бо джерельні ціни й так цілі.
- Кеш таблиці (`price_table_cache_hours`, до 720 год) явно очищається при збереженні тарифу
  прокату чи видаленні товару (`shopProkatPluginV2Trait.class.php:179,186`,
  `shopProkatPriceTablePolicy::clearCache()`) — узгоджено з текстом налаштування («після зміни
  тарифу», `settings.php:206`). Але якщо зміна зачіпає лише ціну SKU (роздрібну чи «б/в»), не
  сам тариф прокату — кеш не скидається, бо збереження продукту Shop-Script не викликає
  `clearCache()` плагіна прокату. Буквально відповідає власному тексту налаштування — не баг,
  а точна межа автоматичного очищення кешу, варта згадки як крайовий випадок.

## Схоже на баг

1. **Вікенд завжди тарифікується за `price_2`, ігноруючи `weekend_price_days`.**
   `shopProkatPricing::unitPrice()` (`:8-10`) при `weekend=true` бере жорстко `price_2`, так само
   повторено в `shopProkatCategoryHub.class.php:216-217,316`. Водночас саме налаштування
   `weekend_price_days` (`settings.php:61-69`) описане як «за тариф якого дня буде розраховано
   повний період акції» і дозволене в діапазоні 1–14 — текст прямо обіцяє, що зміна значення
   (наприклад, на 3) перемкне й застосовану ставку. Насправді `weekend_price_days` впливає лише
   на `billed_days`/`total_days`, сума завжди рахується за `price_2`. Жодної альтернативної
   гілки (`price_{$weekend_price_days}`) в коді немає (перевірено грепом по всьому плагіну).
   Класифіковано як **справжній баг**, а не бізнес-правило: код суперечить власному опису
   налаштування. **Підтверджено заміром** (2026-09-22): збережене значення `weekend_price_days`
   у налаштуваннях плагіна (`app_id = 'shop.prokat'`) дорівнює дефолтним 2, тож зараз розбіжності
   не видно — це латентний баг, ризик спрацює, лише якщо адмін колись змінить це одне глобальне
   налаштування (перевизначення на товарі не існує).
2. **Товар id 485 (`prokat-palatki-minima-4`) на живому сайті показує ціну прокату 0 грн при
   заставі 15 050 грн.** `/product/prokat-palatki-minima-4/` віддає `200` (виміряно 2026-09-22).
   Причина — Q1/Q3: `price_1`…`price_14` і `price_next` для цього товару нульові (сходинка
   `unitPrice()` тихо повертає 0, `prokatCalculate` не кидає винятку), а `deposit_price`
   виставлено окремо й ненульово. Це не гіпотетичний, а вже проявлений на продакшні випадок
   бага з Q1 — товар опубліковано з незаповненим тарифом.
3. **`maximum_quantity` не перевіряється повторно при зміні кількості прямо в кошику**
   (штатне поле `input.qty` Shop-Script, `templates/frontend/Cart.html:44-46`) — лише при
   додаванні в кошик і при `/prokat/calculate`. `shopProkatPluginV2Trait::getCartRentals()`
   (`:336-377`) лише синхронізує `shop_prokat_cart.quantity` з кошиком Shop-Script (`:366-373`),
   не перевіряючи ліміт повторно; прив'язаного хука на зміну кількості в кошику в плагіні немає.
   Ознак навмисності (налаштування, що дозволяло б це) не знайдено.
4. **Таблиця цін на вітрині не враховує мінімальний строк оренди** (Q8) — показує `price_1`
   навіть коли товар не можна орендувати на 1 день. Позначено обережно: можливо, малося на
   увазі показувати «стартову» ставку орієнтовно, але прямого підтвердження такого наміру в
   коді чи налаштуваннях немає.

## Чого в коді немає

- Окремого прапорця чи поля «застава = 0» — значення `0` завжди означає «успадкувати дефолт»,
  явний нуль неможливий (сентинел, підтверджено тестом).
- Валідації узгодженості `weekend_pickup_day`/`weekend_return_day` з `weekend_price_days` —
  той самий корінь, що й пункт 1 «схоже на баг»; розбіжність для нестандартних днів уже
  задокументована в `05-occupancy-period.md` як не-гарантована акція.
- Розгалуження ціни за способом доставки чи самовивозу — ціноутворення повністю завершується
  до вибору способу доставки (узгоджується з `05-occupancy-period.md`, Q4).

## Заміри (виконано власником у `legacy-db`, дамп на 2026-09-22)

`legacy-scout` не мав доступу до `legacy-db` (лише `Read`/`Grep`/`Glob`) і позначив ці числа як
такі, що потребують заміру людиною; заміри виконано під час ревʼю:

- `price_next = 0` у **7 увімкнених товарах** таблиці `shop_prokat`, у решти 179 увімкнених —
  більше нуля.
- Ті самі 7 товарів мають нульовими **всі** сходинки `price_1…price_14` (таблиця `shop_prokat`,
  колонки `price_1`…`price_14`, `price_next`) — це не окремий випадок з `price_next`, а товар
  узагалі без заповненого тарифу. Шість із семи не опубліковані; один опублікований —
  `id 485`, `prokat-palatki-minima-4`.
- Наслідок на живому сайті — описано вище, у «Схоже на баг», пункт 2.
- `weekend_price_days` — **глобальне налаштування плагіна** (`app_id = 'shop.prokat'`), не
  поколонкове поле товару; перевизначення на рівні товару не існує. Тому питання «скільки
  товарів має інше значення» некоректне за визначенням — значення одне на весь плагін, і воно
  дорівнює дефолтним 2 (див. «Схоже на баг», пункт 1).

## Файли, задіяні в дослідженні

- `lib/classes/shopProkatPricing.class.php`
- `lib/classes/shopProkatProductPolicy.class.php`
- `lib/classes/shopProkatPurchaseOfferPolicy.class.php`
- `lib/classes/shopProkatPriceTablePolicy.class.php`
- `lib/classes/shopProkatExchangeRate.class.php`
- `lib/classes/shopProkatAdjustmentService.class.php`
- `lib/classes/shopProkatPluginV2Trait.class.php`
- `lib/classes/shopProkatCategoryHub.class.php`
- `lib/classes/shopProkatDatePolicy.class.php` (лише межі вікенду/`billed_days`, деталі —
  `05-occupancy-period.md`)
- `lib/actions/frontend/shopProkatPluginFrontendProkatAdd.controller.php`
- `lib/actions/frontend/shopProkatPluginFrontendProkatCalculate.controller.php`
- `lib/shopProkat.plugin.php` (`showProkatPricesTable()`, `rentalKit()`, `faqPriceExamples()`)
- `lib/config/settings.php`, `lib/config/db.php`, `lib/config/install.php`
- `templates/frontend/Cart.html`
- `tests/run.php` (рядки 90-238, 420-469, 674-723)

## Наступний крок

Разом із `05-occupancy-period.md` — підстава для схеми `Rental`: зайнятість і тариф.
Баг №1 (вікенд ігнорує `weekend_price_days`) переноситься 1:1 як є (CLAUDE.md: «Бізнес-логіку
прокату портуй 1:1, знайдений баг фіксуй у звіті, а не виправляй»), фіксацію дублювати в
рішенні при проєктуванні схеми тарифів.
