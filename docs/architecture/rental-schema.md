# Схема модуля Rental

Зібрана з двох досліджень: `migration/05-occupancy-period.md` (зайнятість) і
`migration/06-pricing-model.md` (тариф). Втілює ADR 0009–0013.

## Головна ідея: зайнятість — окрема сутність

Недоступність має три незалежні причини, і одна з них не має бронювання взагалі (ADR 0011).
Тому доступність не можна рахувати пошуком по бронюваннях.

`occupancies` — не кеш, а нормалізація. Бронювання тримає **комерційні** факти: клієнт, ціна,
статус. Зайнятість тримає **фізичні**: що, де, коли. Одне бронювання породжує кілька рядків
зайнятості; обслуговування породжує рядок без бронювання.

```
 rental_bookings ──1:N──> occupancies <──N:1── fleet_units  (nullable до видачі)
   date_from                 cause: booking | transit_out | transit_back
   date_to                          | servicing | transfer
   billed_days               planned_from / planned_to   ← брони наперед
   is_weekend                actual_from  / actual_to    ← заповнюють події
   status                    rental_product_id, location_id
```

Доступність моделі M у пункті L на період = **кількість одиниць M у L мінус максимальне
перекриття зайнятостей**. Один запит, незалежно від причини. За ADR 0010 результат ніколи
не виходить за межі бекенда.

`planned_*` проти `actual_*` — та сама зайнятість у двох оцінках. Планову використовують,
щоб брати брони наперед, і вона навмисно песимістична. Фактичну рухають події. Повернення
Новою Поштою звільняє планову при відправці клієнтом, фактичну — після огляду.

## Локації

**`locations`** — `id`, `code`, `name`, `role`, `address`, `is_active`, `legacy_id`.
`role` = `customer` (видача, повернення, продаж) або `storage` (лише зберігання). Від ролі
залежить правило доступності: прокат і б/у рахуються тільки по клієнтських локаціях,
продаж нового — сумою по всіх (ADR 0012).

## Каталог

**`rental_categories`** — `id`, `parent_id` (**nullable**: корінь дерева не має батька),
`sort`, `is_active`, `legacy_id`.

**`rental_products`** — `id`, `rental_category_id`, `slug`, `article`, `status`, `condition`
(`new` або `used`), `min_rental_days` (nullable, перекриває глобальне), `max_quantity`,
`servicing_days` (планова оцінка обслуговування, спадкоємець `buffer_days`),
`deposit_amount` (**nullable**), `store_product_id` (nullable, звʼязок «та сама модель»),
`legacy_id`.

`slug` лежить на товарі, а не в перекладі: за ADR 0009 адреса спільна для обох мов,
відрізняється лише префікс.

**`rental_product_translations`** — `rental_product_id`, `locale`, `name`, `summary`,
`description`, `extra_info` (nullable), `seo_title`, `seo_description`. Унікальний ключ
`(rental_product_id, locale)`. Категорії мають таку саму таблицю перекладів.

`extra_info` — прокатна довідка під описом: комплектація, характеристики, умови видачі.
У легасі це `shop_prokat.prokat_extra_info`, заповнене в 153 із 201 конфігурації.

**Звідки береться назва.** У легасі прокат накладав власні поля поверх магазинних:
`shop_prokat.prokat_name` (184 із 201) і `prokat_description` (171) перекривали назву й опис
товару. У новій системі накладання не потрібне — за ADR 0003 у прокату свої товарні записи,
тож прокатна назва і є назвою. При ETL: беремо `prokat_name`, якщо він заповнений, інакше
`shop_product.name`; так само для опису.

## Тариф

**`rental_settings`** — одиничний рядок із значеннями за замовчуванням: `weekend_enabled`,
`weekend_pickup_weekday`, `weekend_return_weekday`, `weekend_billed_days`, `weekend_tier_day`,
`min_rental_days`, `min_lead_days`, `max_advance_days`, `blocked_dates`.

**`rental_tariffs`** — `id`, `rental_product_id`, `currency`, `price_next`,
`tier_count` (довжина сходів, за замовчуванням 14), `weekend_mode` (nullable: успадкувати,
увімкнути, вимкнути), `legacy_id`.

`tier_count` зберігається окремо й **не виводиться з набору рядків `rental_tariff_tiers`**.
Сходинки лежать розріджено, тож найбільший наявний день ≠ довжина сходів: у легасі колонки
`price_1..price_14` існують завжди, і відсутня сходинка всередині діапазону читається як нуль,
а не зсуває межу, після якої вмикається `price_next`. На цьому спіткнулася картка `P-01`:
тариф зі сходинками {1, 2, 3} і `price_next` 60 давав за 5 днів 420 замість нуля.

Обʼєкт `App\Modules\Rental\Pricing\Tariff` вимагає `tierCount` явно, другим аргументом
конструктора. Будуючи його з бази, **передавай аргументи іменованими** — позиційний виклик,
написаний під стару сигнатуру, не впаде з помилкою, а тихо дасть інше число.

**`rental_tariff_tiers`** — `tariff_id`, `day`, `price`. Унікальний ключ `(tariff_id, day)`.
Сходинок стільки, скільки заповнено: порожні не зберігаються, розширення понад 14 днів
не потребує міграції.

## Парк

**`fleet_units`** — `id`, `rental_product_id`, `inventory_no` (унікальний), `size`,
`condition_note`, `current_location_id`, `status`, `acquired_at`, `legacy_id`.
`status` = `ready`, `cleaning`, `recompleting`, `repair`, `written_off` (ADR 0011).

**`fleet_unit_events`** — `id`, `fleet_unit_id`, `actor_id` (nullable), `location_id`, `type`,
`occurred_at`, `from_status`, `to_status`, `note`. Дія без людини пишеться без актора (ADR 0013).

## Бронювання

**`rental_bookings`** — `id`, `order_id`, `rental_product_id`, `quantity`, `date_from`,
`date_to`, `billed_days`, `is_weekend`, `unit_price`, `total_price`, `deposit_amount`,
`status`, `channel`, `pickup_location_id`, `return_location_id`, `legacy_id`.

`status` — драбинка сили з ADR 0010: `request` → `verbal` → `paid` → `issued` → `returned`,
плюс `cancelled`. Сильніший статус витісняє слабший **лише рішенням менеджера**; система
показує конфлікт і не витісняє сама.

`date_from`/`date_to` — оплачуваний період, `billed_days` — оплачувані дні. Вони не збігаються
з календарною різницею при акції вихідних, і легасі вже зберігає обидві величини.

**`rental_booking_events`** — `id`, `booking_id`, `actor_id` (nullable), `location_id`,
`from_status` (**nullable**), `to_status`, `occurred_at`, `note`.

`from_status` порожній у першої події сутності: до створення попереднього стану не існує.
Синтетичний стан «створено» не заводимо — його довелося б окремо обробляти в кожному запиті
й звіті. Те саме правило діє для `fleet_unit_events`.

## Зайнятість

**`occupancies`** — `id`, `rental_product_id`, `fleet_unit_id` (nullable до видачі),
`location_id`, `cause`, `booking_id` (nullable), `planned_from`, `planned_to`,
`actual_from` (nullable), `actual_to` (nullable), `note`.

Індекс за `(rental_product_id, location_id, planned_from, planned_to)` — саме за ним іде
розрахунок доступності.

## Точність грошових колонок

Задається схемою, а не на розсуд виконавця, бо має збігатися з округленням у коді:

| Колонка | Тип | Чому |
|---|---|---|
| `rental_bookings.unit_price`, `.total_price` | `decimal(15,4)` | `PriceCalculator::money()` округлює до **4** знаків; у легасі це `DECIMAL(15,4)` |
| `rental_bookings.deposit_amount`, `rental_products.deposit_amount` | `decimal(15,2)` | `DepositResolver` округлює до 2; у легасі `shop_prokat.deposit_price` — `DECIMAL(15,2)` |
| `rental_tariff_tiers.price`, `rental_tariffs.price_next` | `decimal(12,2)` | у легасі сходинки — цілі `int(10)`, дробових не буває |

Два знаки на ціні бронювання мовчки обрізали б те, що порахував калькулятор.

## Звʼязки з модулями, яких ще немає

`rental_products.store_product_id` і `rental_bookings.order_id` вказують на таблиці, що
зʼявляться з модулями `Store` і `Orders`. До того часу це прості `unsignedBigInteger` з індексом
і **без зовнішнього ключа**; перетворити на повноцінні FK — окрема картка після тих модулів.

Таблиці перекладів `legacy_id` не мають і не потребують: унікальний ключ
`(entity_id, locale)` вже слугує ключем ідемпотентності для upsert під час ETL.

## Три свідомі відступи від легасі

`CLAUDE.md` вимагає портувати бізнес-логіку 1:1. Ці три відступи ухвалені власником
2026-09-22 і зафіксовані в ADR 0014 — без нього наступний виконавець «виправив» би їх назад.

| Відступ | Було в легасі | Стало | Чому |
|---|---|---|---|
| Ставка вихідних | `price_2` захардкоджено, хоч налаштування обіцяє обрану сходинку | ставка береться зі сходинки `weekend_tier_day` | код суперечив власному опису налаштування; поведінка не змінюється, бо значення й далі 2 |
| Застава за замовчуванням | `0` означає «успадкувати», явний нуль неможливий | `NULL` означає «успадкувати», `0` — це нуль | сентинел назавжди забороняв товар без застави |
| Сходинки тарифу | 14 колонок `price_1..price_14` | таблиця `rental_tariff_tiers` | розширення понад 14 днів не потребує міграції |

До ставки вихідних додається валідація, якої в легасі немає: тривалість акції
(`weekend_return_weekday − weekend_pickup_weekday`) і `weekend_billed_days` перевіряються разом.
Зараз це 3 і 2; при зміні днів акція мовчки переставала б відповідати обіцянці клієнтові.

## Що має відтворити ETL

- `date_from`/`date_to` → однойменні поля, `total_days` → `billed_days`, `weekend` → `is_weekend`.
  Обидві величини вже є в легасі, реконструювати нічого не треба.
- Зайнятість породжується з бронювань: `planned_from`/`planned_to` дорівнюють періоду оренди.
  **Транзит і обслуговування в легасі не зафіксовані**, тож історичну зайнятість за ними
  відтворити неможливо — вона починається з дня запуску.
- **`fleet_units` з легасі не переносяться, бо їх там немає.** Джерело — колонки календарів
  в операційній таблиці менеджера (`migration/04-rental-operations.md`), і це ручна робота
  при переході.
- Перевірити під час звірки: 8 рядків із `weekend = 1`, де оплачені дні дорівнюють календарним;
  7 увімкнених товарів із повністю нульовим тарифом, один із них опублікований
  (`migration/06-pricing-model.md`).

## Чого свідомо немає

- Поля «менеджер» у бронюванні — лише події з актором (ADR 0013).
- Кешу доступності — `occupancies` і є представленням, а не похідною.
- Конвертації валют у прокаті: ціни зберігаються в гривні, як у легасі.
- Будь-якого поля, що виходить на вітрину з інформацією про зайнятість (ADR 0010).
