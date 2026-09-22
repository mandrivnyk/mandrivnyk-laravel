# Mandrivnyk — Laravel

Спільний бекенд для двох сайтів: прокат `prokat.mandrivnyk.kiev.ua` і магазин `mandrivnyk.kiev.ua`.
Обидва зараз працюють на Webasyst і переписуються на Laravel.
Аналіз легасі, рішення та план — у `docs/`. Прочитай їх перед задачею з міграції.
Ролі агентів і межі їхніх прав — у `docs/agents.md`.

## Розташування

```
~/mandrivnyk/
├── app/           цей репозиторій
├── legacy/prokat  Webasyst прокату — ТІЛЬКИ ЧИТАННЯ
├── legacy/store   Webasyst магазину — ТІЛЬКИ ЧИТАННЯ
└── legacy-data/   дампи продакшн-баз — ТІЛЬКИ ЧИТАННЯ
```

## Середовище: усе через Docker

PHP, Composer і Node на хості не встановлені. Не запускай їх напряму:

```bash
docker compose exec app php artisan <команда>
docker compose exec app composer <команда>
docker compose exec app php artisan test
docker compose run --rm node npm install
docker compose --profile legacy up -d --wait legacy-db
docker compose --profile legacy stop legacy-db
```

- Compose-проєкт `mandrivnyk`; сервіси: app, queue, scheduler, mariadb, redis, node (профіль build), legacy-db (профіль legacy).
- Застосунок: http://192.168.178.30:8080; вітрини за доменами `prokat.mandrivnyk.test` і `mandrivnyk.test`.
- У скриптах, що подають команди через stdin (`ssh ... bash -s`), додавай `</dev/null` до `docker compose exec`, інакше він з'їсть решту скрипту.
- Laravel Boost не встановлено; його інструкції про встановлення PHP на хост до цього проєкту не застосовуються.

## Легасі-БД

Дві бази в сервісі `legacy-db`: `prokat` і `mandrivnyk`. Доступ лише на читання, користувач `legacy_ro`:

```bash
docker compose --profile legacy exec -T legacy-db sh -c 'mariadb -ulegacy_ro -p"$LEGACY_DB_RO_PASSWORD" prokat -e "..."' </dev/null
```

Права на запис не видані нікому. У базах є персональні дані клієнтів: у звітах лише агрегати.

## Заборонено

- Змінювати будь-що в `../legacy` і `../legacy-data`.
- Читати або друкувати секрети з `.env`; значення конфігу дивись через `php artisan tinker`.
- Чіпати інші Docker-проєкти на сервері (зупинений стек `docker` з `~/Projects/de-lang`).
- `docker system prune`, `docker container prune`, `docker volume prune`, `docker image prune -a`.
- Видаляти том `mandrivnyk_legacy-db-data` без рішення людини.

## Структура коду

`app/Modules/`: Sites, Rental, Store, Customers, Orders, Suppliers, Delivery, Locations, Content, Seo, Legacy —
звичайні простори імен Laravel. Вітрини на Blade і Alpine.js: шаблони в `resources/views/sites/{prokat,store}`,
маршрути в `routes/prokat.php` і `routes/store.php`. Livewire використовує лише адмінка Filament.

## Правила міграції

- Бізнес-логіку прокату портуй 1:1. Не «покращуй» правила; знайдений баг фіксуй у звіті, а не виправляй.
- Спершу тести, потім порт. Кейси — з `../legacy/prokat/wa-apps/shop/plugins/prokat/tests/run.php`.
- ETL: artisan-команди, ідемпотентні, з `legacy_id` у кожній моделі. Кожна має звірку: COUNT з обох боків,
  суми грошових полів і перевірку кирилиці бінарним порівнянням (`LIKE BINARY`), бо колація легасі
  `utf8mb3_uca1400_ai_ci` вважає `Ñ` рівним `N`.
- URL вітрин зберігаються 1:1, зі слешем у кінці; решта — через 301.

## Конвенції

Код і коміти англійською, інтерфейс uk/ru, документація українською.
Кожне виміряне число в документації йде з датою виміру: «479 URL (виміряно 2026-09-14)».
Число без дати вважай застарілим, поки не переміряв — легасі й продакшн змінюються.
Коміти: `feat(scope): …`, `fix(scope): …`. Архітектурні рішення дописуй у `docs/decisions/`.
