# Наскрізна звірка перенесеного з легасі

Картка `docs/tasks/R-06-legacy-audit.md`. **Усі числа виміряні 2026-09-27** на базі `prokat`
(`legacy_ro`, лише `SELECT`) і на dev-базі застосунку. Запити — у кінці.

Звіт **нічого не виправляє** й не пропонує схему: кожен пункт стає окремою карткою.

**Вердикт у кожного рядка — один із трьох.** «Свідомо не переносимо» **без посилання** на ADR,
картку чи рядок документа записано як **прогалину**, навіть там, де рішення виглядає очевидним:
саме ця різниця і є сенсом картки.

**Підмножина:** 201 товар (`catalogue_products.legacy_id`), 75 категорій, 664 варіанти,
1 220 зображень. Зауважте: сьогодні вранці в `catalogue_products` було **199** рядків
(`docs/migration/09-product-features.md`), зараз знову 201 — хтось перезапустив імпорт.

---

## `shop_category` → `catalogue_categories` + `catalogue_category_translations`

| Легасі | Наше | Вердикт |
|---|---|---|
| `id` | `legacy_id` | перенесено |
| `parent_id` | `parent_id` | перенесено |
| `left_key`, `right_key`, `depth` | — | свідомо не переносимо: `P-06` («Схема дерева — `parent_id`, без nested set») |
| `name` | `…_translations.name` | перенесено |
| `description` | `…_translations.description` | перенесено (mediumtext → text, див. «Помилки») |
| `meta_title`, `meta_description` | `seo_title`, `seo_description` | перенесено |
| `meta_keywords` | — | **прогалина**, 10 категорій |
| `url`, `full_url` | — | **прогалина**, 75 категорій. `CLAUDE.md` вимагає зберегти URL 1:1, а поля під адресу в категорії немає взагалі |
| `status` | `is_active` | перенесено (19 приховано) |
| `type` | — | свідомо не переносимо: динамічних категорій у прокаті **0** — перевірено, не припущено |
| `conditions` | — | свідомо не переносимо: заповнено в **0** категоріях |
| `filter` | — | **прогалина**, 8 категорій |
| `sort_products` | — | свідомо не переносимо: `NULL` у **всіх** категоріях бази |
| `include_sub_categories` | — | **прогалина**, 8 категорій |
| `show_main_page` | — | **прогалина**, 6 категорій |
| `sort_price_table` | — | **прогалина**, 69 категорій із власним значенням; це порядок таблиці цін прокату (`08-core-patches.md`, латка 19) |
| `count` | — | свідомо не переносимо: кеш-лічильник, `P-31` («Лічильники `count` — кеш») |
| `create_datetime`, `edit_datetime` | `created_at`, `updated_at` | перенесено |
| — | `sort` | наше: у легасі порядок задають `left_key` |

**`shop_category_params`** (`category_id`, `name`, `value`): **23 рядки на 20 категоріях**,
імена — `prokat_palatki`, `show_on_homepage`, `show_subcategories`. Відповідника немає, рішення
не записане → **прогалина**. `prokat_palatki` виглядає як прокатний прапорець, а не магазинний.

## `shop_category_products` → `catalogue_category_product`

| Легасі | Наше | Вердикт |
|---|---|---|
| `product_id`, `category_id` | обидва | перенесено (294 звʼязки, `E-03`) |
| `sort` | `sort` | перенесено |

## `shop_product` → `catalogue_products` + переклади

| Легасі | Наше | Вердикт |
|---|---|---|
| `id` | `legacy_id` | перенесено |
| `name`, `description`, `summary` | `…_translations` | перенесено |
| `meta_title`, `meta_description` | `seo_title`, `seo_description` | перенесено |
| `meta_keywords` | — | свідомо не переносимо: заповнено в **0** товарах |
| `url` | `slug` | перенесено |
| `status` | `is_published` | перенесено `P-45` (ADR 0024), булевою, 1:1. Домен виміряно 2026-10-01 по 201 товару прокату: лише `0` — **50** і `1` — **151**; 50 неопублікованих лишаються неопублікованими (рішення власника). Попередній запис «свідомо не переносимо» (`E-06`) скасовано; число 39 з `OVERVIEW.md` застаріло. Перетин з `enabled` (`P-44`): `enabled=1` і `status=0` — 39, `enabled=0` і `status=1` — 4, обидві осі зняті — 11, обидві ввімкнені — 147 (виміряно 2026-10-01) |
| `category_id` | `catalogue_category_id` | перенесено |
| `type_id` | `catalogue_product_type_id` | схема є (`P-31`), даних немає: **201** товар має тип у легасі, у нас 0 — це ETL-картка, не прогалина |
| `image_id`, `image_filename`, `ext` | — | свідомо не переносимо: галерея має власний `sort`, `P-16` |
| `video_url` | — | **прогалина, 61 товар** |
| `badge` | — | **прогалина**, 2 товари |
| `cross_selling`, `upselling` | — | **прогалина**, 16 і 20 товарів |
| `sku_id` (головний артикул) | — | **прогалина**, 200 товарів. `P-15` зробила ціну похідною від варіантів, але «головний артикул» — інше поняття |
| `price`, `min_price`, `max_price`, `base_price_selectable` … | — | свідомо не переносимо: `P-15` (ціни похідні від варіантів) |
| `compare_price` | — | **прогалина**, 5 товарів |
| `currency` | `rental_tariffs.currency` | перенесено (не-UAH: 0 товарів) |
| `tax_id` | — | **прогалина**, заповнено у **всіх 201** |
| `count`, `sku_count`, `sku_type` | — | свідомо не переносимо: кеші й власний запас, `E-06` |
| `rating`, `rating_count` | — | свідомо не переносимо: відгуків у прокаті немає (0 оцінених) |
| `total_sales` | — | **прогалина**, 162 товари (історія продажів) |
| `scanbarcode_barcode` | — | **прогалина**, 5 товарів (штрихкод на товарі, не на артикулі) |
| `contact_id` | — | свідомо не переносимо: персональні дані, `CLAUDE.md` |
| `prokat` (прапорець) | — | свідомо не переносимо: `ADR 0017`/`0021` — вид визначає каталог, а не колонка |
| — | `min_rental_days`, `max_quantity`, `servicing_days`, `deposit_amount` | з `shop_prokat`, див. нижче |

## `shop_product_skus` → `catalogue_product_variants` + переклади

| Легасі | Наше | Вердикт |
|---|---|---|
| `id` | `legacy_id` | перенесено |
| `sku` | `article` | перенесено |
| `scanbarcode_barcode` | `barcode` | перенесено |
| `name` | `…_translations.name` | перенесено |
| `price` | `price` | перенесено (645 заповнених; `price` = `primary_price` у **всіх** рядках — перевірено) |
| `primary_price` | — | свідомо не переносимо: дорівнює `price`, бо валюта одна |
| `available` | `is_available` | перенесено |
| `sort` | `sort` | перенесено |
| `image_id` | `catalogue_variant_image` | перенесено, 16 звʼязків. **40** артикулів мають `image_id`, але **24** з них указують на рядок зображення, якого в базі немає — це висяча ссилка легасі, не наша втрата |
| `count` | — | свідомо не переносимо: `E-06` (заглушки, не облік). 488 артикулів мають значення |
| `purchase_price` | — | свідомо не переносимо: 0 рядків заповнено |
| `compare_price` | — | **прогалина**, 19 артикулів |
| `dimension_id` | — | свідомо не переносимо: 0 рядків |
| `file_name`, `file_size`, `file_description`, `virtual` | — | свідомо не переносимо: 0 рядків (цифрові товари) |
| — | `condition` | наше: `ADR 0021`, виводиться з назви артикула |

## `shop_product_images` → `catalogue_images`, `catalogue_variant_image`

| Легасі | Наше | Вердикт |
|---|---|---|
| `id` | `legacy_id` | перенесено |
| `filename`, `ext` | `path`, `ext` | перенесено |
| `original_filename` | `original_filename` | перенесено |
| `width`, `height`, `size` | ті самі | перенесено (для копій — виміряні з файлу, `E-08`) |
| `sort` | `sort` | перенесено |
| `description` | — | свідомо не переносимо: `rental-schema.md` («`alt` рахується на льоту»). **Але підстава хибна:** там сказано «`description` NULL у кожному рядку», а насправді заповнений у **2** |
| `badge_type`, `badge_code` | — | свідомо не переносимо: 0 рядків |
| `upload_datetime`, `edit_datetime` | `created_at`, `updated_at` | перенесено |
| — | `source` | наше: `E-08` (оригінал чи копія) |

## `shop_prokat` → `rental_tariffs`, `rental_tariff_tiers`, колонки товару

| Легасі | Наше | Вердикт |
|---|---|---|
| `product_id` | `catalogue_product_id` | перенесено |
| `enabled` | `catalogue_products.is_rentable` (до P-44 — `status`) | перенесено (186 увімкнених, виміряно до P-44) |
| `prokat_name`, `prokat_description`, `prokat_extra_info` | переклади товару | перенесено |
| `price_1`…`price_14` | `rental_tariff_tiers` | перенесено, `ADR 0014` (розріджені сходинки + `tier_count`) |
| `price_next` | `rental_tariffs.price_next` | перенесено |
| `deposit_price` | `deposit_amount` | перенесено, `ADR 0014` (`NULL` замість `0`). **Заповнено у 0 рядках** |
| `minimum_rental_days_override` | `min_rental_days` | перенесено. **Заповнено у 0 рядках** |
| `maximum_quantity` | — | було `max_quantity`, **заповнено у 0 рядках**; колонку прибрано в P-107 (вона означала ліміт на одного клієнта, а не кількість у парку) |
| `buffer_days` | `servicing_days` | перенесено. **Заповнено у 0 рядках** |
| `weekend_mode` | `rental_tariffs.weekend_mode` | перенесено. **Не задано в жодному рядку** (усі `-1`) |
| `weight` | — | **прогалина, 176 товарів** |
| `create_datetime`, `edit_datetime` | `created_at`, `updated_at` | перенесено |

**Пʼять перенесених налаштувань не мають у легасі жодного значення** — усі 201 рядок тримають
нуль або `-1`. Перенесення правильне, але поведінка, яку вони описують, у продакшні ніколи не
вмикалася; тестових даних для неї немає.

## Решта таблиць плагіна прокату — **жодна не розібрана рішенням**

| Таблиця | Рядків | Вердикт |
|---|---|---|
| `shop_prokat_order_items` | **4 396** | **прогалина**: історія прокату. `R-03` дослідив `shop_order`, але не цю |
| `shop_prokat_exchange_rate` | **6 096** | **прогалина**: курси валют на дати |
| `shop_prokat_historical_summary` | 168 | **прогалина** |
| `shop_prokat_cart` | 66 | **прогалина**: незавершені кошики |
| `shop_prokat_analytics_event` | 12 | **прогалина** (дрібне) |

## `shop_stocksync_*` → `suppliers`, `catalogue_variant_supplier_stocks`

| Легасі | Наше | Вердикт |
|---|---|---|
| `shop_stocksync_supplier` (6) | `suppliers` | перенесено |
| `shop_stocksync_item` (**75 751**) | поточна кількість у 97 рядках | свідомо не переносимо історію: `E-06`. Але **обсяг не названий ніде** → прогалина в документі, не в схемі |
| `shop_stocksync_run` (43) | — | **прогалина**: журнал синхронізацій |

## `locations`

Джерело — **не легасі**: `LocationSeeder` створює один рядок `shop` («Магазин», м. Буча).
У легасі є `shop_stock` із двома рядками — «В магазине» і «Склад», — і це кошики запасу, а не
пункти видачі; `E-06` і `P-29` вирішили не переносити їх узагалі. Вердикт: **перенесено не
було, рішення записане**. Колонка `locations.legacy_id` при цьому існує й завжди `NULL`.

---

## Прогалини, впорядковані за тим, що втрачається

### Втрачаються дані

1. **`shop_prokat.weight`** — 176 товарів. Вага спорядження; у прокаті це те, що питають перед
   походом.
2. **`shop_product.video_url`** — 61 товар.
3. **`shop_prokat_order_items`** — 4 396 рядків історії прокату.
4. **`shop_prokat_exchange_rate`** — 6 096 курсів на дати; без них старі замовлення не
   перерахувати.
5. **`shop_category.url` / `full_url`** — 75 категорій. Поля під адресу категорії немає в
   схемі взагалі, а `CLAUDE.md` вимагає зберегти URL 1:1.
6. **`shop_prokat_historical_summary`** (168) і **`shop_prokat_cart`** (66).
7. **`shop_product.total_sales`** — 162 товари.
8. **`shop_category_params`** — 23 рядки, серед них `prokat_palatki`.

### Втрачається поведінка

9. **`shop_product.sku_id`** — 200 товарів: який артикул головний. Впливає на те, що показує
   картка без вибору варіанта.
10. **`sort_price_table`** — 69 категорій: порядок таблиці цін прокату (латка 19).
11. **`include_sub_categories`** (8) і **`show_main_page`** (6) — поведінка категорії на
    вітрині.
12. **`shop_category.filter`** (8) — набір фільтрів гілки.
13. **Вісь публікації** — рішення записане (`E-06`), але **число в документах застаріле**: 39
    проти виміряних 50.

### Дрібне

14. `tax_id` (201), `compare_price` (5 товарів + 19 артикулів), `badge` (2),
    `cross_selling`/`upselling` (16/20), `meta_keywords` категорій (10),
    `scanbarcode_barcode` на товарі (5), `shop_stocksync_run` (43),
    `shop_prokat_analytics_event` (12).

## Помилки: перенесене неправильно

Втрати даних **сьогодні немає жодної** — усі чотири пункти нижче про запас міцності, і в
кожного виміряно, скільком рядкам це вже шкодить.

1. **`catalogue_product_variants.price` — `decimal(15,2)` проти `decimal(15,4)` у легасі.**
   Звужено на два знаки. Зачеплено **0** рядків: копійок дрібніше за сотую немає.
2. **Описи: `text` (64 КБ) проти `mediumtext` (16 МБ).** Найдовший опис товару — 3 562 знаки,
   категорії — 6 319. Зачеплено **0** рядків.
3. **`catalogue_images.original_filename` і `ext` — `NOT NULL`, у легасі обидва nullable.**
   Зачеплено **0** рядків. Наша схема строгіша за джерело — це не помилка даних, але при
   повторному імпорті іншої підмножини впаде на першому ж `NULL`.
4. **`locations.legacy_id`** існує й завжди `NULL`: локації не з легасі. Колонка обіцяє
   походження, якого немає.

## Що можна покращити структурно (без змісту)

- **Немає адреси категорії.** Ні `slug`, ні `url` — при тому що в товару `slug` є. Це і
  прогалина в даних (пункт 5), і структурна: URL вітрини нічим не тримається.
- **`varchar(255)` за замовчуванням там, де домен маленький:** `catalogue_products.status`,
  `rental_tariffs.currency` (3 знаки), `locations.role`, `catalogue_images.source`,
  `catalogue_category_translations.locale` (у варіантів уже `varchar(5)` — наші власні таблиці
  перекладів розходяться між собою).
- **Два різні стилі pivot:** `catalogue_category_product` має сурогатний `id`, а
  `catalogue_type_attribute` (`P-31`) — складений первинний ключ. Один із двох зайвий.
- **`catalogue_category_translations.summary`** не має джерела в легасі: у категорії там немає
  такого поля.

## Документ проти дійсності

| Документ каже | Виміряно сьогодні |
|---|---|
| `rental-schema.md`: `shop_product_images.description` — «NULL у кожному рядку» | заповнений у **2** рядках |
| `OVERVIEW.md`, план: 39 товарів увімкнені, але не опубліковані | **50** |
| `09-product-features.md` (сьогодні): підмножина — 199 товарів | знову **201** |
| `OVERVIEW.md`: «24 % характеристик на рівні артикула» | 5,6 % у прокаті (`09-product-features.md`) |

---

## Запити

```bash
# підмножини
docker compose exec app php artisan tinker --execute='echo DB::table("catalogue_products")->whereNotNull("legacy_id")->pluck("legacy_id")->implode(","), PHP_EOL;'
docker compose exec app php artisan tinker --execute='echo DB::table("catalogue_categories")->whereNotNull("legacy_id")->pluck("legacy_id")->implode(","), PHP_EOL;'
```

```sql
-- поколонкове зіставлення: обидві схеми з information_schema
SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLUMN_KEY
  FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='prokat'
  AND TABLE_NAME IN ('shop_category','shop_category_params','shop_category_products',
                     'shop_product','shop_product_skus','shop_product_images','shop_prokat')
  ORDER BY TABLE_NAME, ORDINAL_POSITION;

-- прогалини на товарі
SELECT SUM(video_url<>''), SUM(badge<>''), SUM(compare_price>0), SUM(tax_id IS NOT NULL),
       SUM(cross_selling IS NOT NULL), SUM(upselling IS NOT NULL), SUM(total_sales>0),
       SUM(scanbarcode_barcode<>''), SUM(sku_id IS NOT NULL), SUM(status=0), SUM(type_id IS NOT NULL)
  FROM shop_product WHERE id IN (…201…);

-- прогалини на категорії
SELECT SUM(type<>0), SUM(conditions<>''), SUM(filter<>''), SUM(sort_products<>''),
       SUM(include_sub_categories=1), SUM(show_main_page=1), SUM(meta_keywords<>''),
       SUM(status=0), SUM(sort_price_table<>100)
  FROM shop_category WHERE id IN (…75…);
SELECT COUNT(*), COUNT(DISTINCT category_id), GROUP_CONCAT(DISTINCT name) FROM shop_category_params WHERE category_id IN (…75…);

-- висячі ссилки легасі
SELECT COUNT(*), SUM(i.id IS NOT NULL) FROM shop_product_skus s
  LEFT JOIN shop_product_images i ON i.id=s.image_id
  WHERE s.product_id IN (…201…) AND s.image_id IS NOT NULL;
SELECT COUNT(*), SUM(s.id IS NULL) FROM shop_product p LEFT JOIN shop_product_skus s ON s.id=p.sku_id
  WHERE p.id IN (…201…) AND p.sku_id IS NOT NULL;

-- налаштування прокату, які нікуди не ввімкнені
SELECT SUM(weight<>''), SUM(minimum_rental_days_override>0), SUM(weekend_mode<>-1),
       SUM(maximum_quantity>0), SUM(buffer_days>0), SUM(deposit_price>0)
  FROM shop_prokat WHERE product_id IN (…201…);

-- запас міцності типів
SELECT SUM(price*100 <> ROUND(price*100)) FROM shop_product_skus WHERE product_id IN (…201…);
SELECT MAX(CHAR_LENGTH(description)) FROM shop_product WHERE id IN (…201…);
SELECT MAX(CHAR_LENGTH(description)) FROM shop_category WHERE id IN (…75…);
SELECT SUM(original_filename IS NULL), SUM(ext IS NULL) FROM shop_product_images WHERE product_id IN (…201…);

-- таблиці плагіна й синхронізації
SELECT COUNT(*) FROM shop_prokat_order_items;  -- і так само решта пʼяти
```

Код легасі, читаний для правил поза DDL: `lib/model/shopCategory.model.php`,
`lib/classes/shopCategories.class.php`, `lib/config/shopSitemapConfig.class.php` (усі три
спираються на `left_key`), `wa-plugins/shipping`/`shopProkat.plugin.php` (таблиця цін і
`sort_price_table`, див. `08-core-patches.md`).

Персональних даних у звіті немає: лише агрегати та ідентифікатори товарів і категорій.
