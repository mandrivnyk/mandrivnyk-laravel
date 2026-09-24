# P-13: каталог перестає називатися прокатом

```
ID:           P-13
Назва:        Перейменувати rental_products і rental_categories у catalogue_*
Мета:         Назва таблиці каже правду: це каталог сайту прокату, а не «товари, що
              здаються». Дані при цьому не рухаються.
Виконавець:   schema-builder, sonnet
Залежності:   ADR 0021
Статус:       todo
Після картки:
```

## Чому зараз

За ADR 0021 каталог сайту прокату містить і те, що здається, і те, що тільки продається —
чотири газові балони вже чекають на перенесення. Назва `rental_products` бреше вже сьогодні
й брехатиме голосніше з кожною карткою.

Перейменування таблиці з даними дешевшає лише в один бік: чим більше коду на неї
посилається, тим дорожче. Зараз це **52 файли й 390 згадок** — виміряно 2026-09-24.

## Що перейменовуємо

Таблиці:

| Було | Стало |
|---|---|
| `rental_products` | `catalogue_products` |
| `rental_product_translations` | `catalogue_product_translations` |
| `rental_categories` | `catalogue_categories` |
| `rental_category_translations` | `catalogue_category_translations` |
| `rental_category_product` | `catalogue_category_product` |

Колонки:

| Було | Стало |
|---|---|
| `rental_product_id` | `catalogue_product_id` |
| `rental_category_id` | `catalogue_category_id` |

Класи, ресурси й теки — за тим самим правилом: `RentalProduct` → `CatalogueProduct`,
`RentalCategory` → `CatalogueCategory`, `RentalProductResource` → `CatalogueProductResource`,
теки `Filament/Resources/RentalProducts` → `CatalogueProducts`, і так само для перекладів
і сторінок.

## Що **не** перейменовуємо

Усе, що справді про прокат, лишається з префіксом `rental_`:

`rental_tariffs`, `rental_tariff_tiers`, `rental_bookings`, `rental_booking_events`,
`rental_settings`. А також `fleet_units`, `fleet_unit_events`, `occupancies`, `locations` —
вони й так без префікса.

Модуль лишається `app/Modules/Rental`. Розділяти його на `Catalogue` і `Rental` зараз не
треба: переміщення файлів між модулями дешеве в будь-який момент, бо не чіпає даних. Ця
картка робить саме те, що дорожчає.

## Як робимо

Одна міграція з `Schema::rename()` і перейменуванням колонок. Дані не рухаються й не
копіюються.

- `down()` повертає всі назви назад — **доведи**: `migrate:rollback`, потім `migrate`, і
  покажи вивід обох;
- індекси й зовнішні ключі несуть у собі старі назви (`rental_category_product_category_sort_index`,
  `rental_category_product_product_category_unique` — виміряно). Перейменуй і їх, інакше
  наступний, хто читатиме схему, шукатиме таблицю, якої немає;
- у моделях онови `$table`, зв'язки, зовнішні ключі у `belongsToMany`, `#[Fillable]`;
- старі файли міграцій **не чіпай**: вони історія, і свіжий `migrate` спершу створить старі
  назви, а потім перейменує. Це правильно.

## Готово, коли

- `php artisan migrate` проходить на **наявній** базі, і після нього в ній рівно ті самі
  дані: 201 товар, 75 категорій, 294 зв'язки, 189 із канонічною категорією. Перевір
  запитом **до і після**, числа назви у звіті;
- `migrate:fresh` теж проходить — тобто ланцюг «створити старе → перейменувати» цілий;
- `down()` доведено виводом обох команд;
- у `app/`, `tests/`, `resources/` не лишилось жодної згадки старих назв — покажи вивід
  `grep -rn 'rental_product\|rental_categor\|RentalProduct\|RentalCategor' app tests resources`;
  єдине дозволене місце — `database/migrations` зі старими файлами;
- уся збірка зелена. На момент написання картки — 229 тестів;
- `docs/architecture/rental-schema.md` оновлено: нові назви скрізь, і один абзац про те,
  чому каталог більше не `rental_`.

## Межі

- **Тільки перейменування.** Жодних нових колонок, жодної логіки, жодних варіантів — вони
  наступною карткою.
- Не чіпати тарифи, бронювання, парк, зайнятість, локації.
- Не ділити модуль на два.
- **Легасі-база не потрібна.**
- **База застосунку:** лише міграція. Нічого не вставляти й не видаляти; перевірки, яким
  потрібна непорожня таблиця, роби в тестовій базі через `artisan test`.

## Промпт для запуску

```
Запусти субагента schema-builder. Повна постановка у docs/tasks/P-13-catalogue-rename.md — прочитай її, потім ADR 0021 і docs/architecture/rental-schema.md, і лише тоді берись до коду.
```
