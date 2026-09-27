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
- Тести йдуть на MariaDB, не на SQLite: база `mandrivnyk_app_test`, налаштована в `phpunit.xml`.
  Колація скрізь `utf8mb4_uca1400_ai_ci` — як типова для MariaDB 11.8; вона нечутлива до
  діакритики, тож звірки ETL порівнюють кирилицю через `LIKE BINARY`.
- Застосунок: http://192.168.178.30:8080; вітрини за доменами `prokat.mandrivnyk.test` і `mandrivnyk.test`.
- У скриптах, що подають команди через stdin (`ssh ... bash -s`), додавай `</dev/null` до `docker compose exec`, інакше він з'їсть решту скрипту.
- Laravel Boost не встановлено; його інструкції про встановлення PHP на хост до цього проєкту не застосовуються.

## Легасі-БД

Дві бази в сервісі `legacy-db`: `prokat` і `mandrivnyk`. Доступ лише на читання, користувач `legacy_ro`:

```bash
docker compose --profile legacy exec -T legacy-db sh -c 'mariadb -ulegacy_ro -p"$LEGACY_DB_RO_PASSWORD" prokat -e "..."' </dev/null
```

Права на запис не видані нікому. У базах є персональні дані клієнтів: у звітах лише агрегати.

**Хто зупиняє `legacy-db`, коли сесій дві.** Правило «підняв на час роботи — зупини після»
писалося для одного виконавця й з двома конфліктує: 2026-09-27 агент коректно зупинив базу,
а за кілька секунд вона знову була піднята, бо її тримала інша сесія. Зупинити її тоді
означало б обірвати чужий прогін посеред запиту.

Уточнення: **зупиняй лише те, що підняв сам, і лише коли на дошці немає картки в роботі.**
Не знаєш, хто ще нею користується — **лиши піднятою й скажи про це в звіті**. Забута
піднятою база коштує дешевше за обірваний чужий імпорт: вона на локальній мережі й портів
назовні не має. Останній, хто завершує роботу, зупиняє.

## Ти не єдина сесія в цьому репозиторії

Сесій дві: ця, на сервері, і сесія на робочому ПК власника. Працюють з тими самими файлами,
і git від зіткнення не рятує — доки зміни не закомічені, друга сесія просто перезапише файл,
і жоден конфлікт не спливе.

- **Одна сесія володіє робочою копією за раз.** Береш файл у роботу — скажи про це власникові.
- **Кожна одиниця роботи завершується комітом.** Незакомічене дерево — єдине місце, де можлива
  тиха втрата чужої правки.
- **Перед правкою перечитай файл**, навіть якщо бачив його хвилину тому.

Розподіл ролей: тут — виконання (запуск агентів, застосування їхніх звітів, механічні правки
документів, git). Рішення, ADR, ревʼю звітів і ретро — у сесії на ПК, бо там уся історія
проєкту: чому кожне рішення ухвалене і що вже спростовано. Тут цього контексту немає, є лише
`docs/`.

**Наткнувся на архітектурну розвилку — зупинись і винеси її власникові.** Не ухвалюй рішення
самотужки й не дописуй ADR: ризик не в якості міркування, а в тому, що частина підстав
лишилася за межами репозиторію.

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
Artisan-команди модулів лежать у `app/Modules/<Модуль>/Console/Commands/` і реєструються
списком в `AppServiceProvider`: автовиявлення Laravel бачить лише `app/Console/Commands`.
Додаєш команду — дописуй у той самий список, не заводь власного механізму.

## Правила міграції

- Бізнес-логіку прокату портуй 1:1. Не «покращуй» правила; знайдений баг фіксуй у звіті, а не виправляй.
  Відступ від цього правила можливий лише через ADR: без нього наступний виконавець поверне як було.
  Чинні відступи — ADR 0014.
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

**Утилітарні класи Tailwind у шаблонах адмінки не працюють.** Панель вантажить лише власний
скомпільований CSS Filament; `truncate`, `ml-4`, `flex-1` і подібних у ньому немає, і сторінка
рендериться без стилів — мовчки, без помилки, і жоден тест цього не бачить. Власний CSS адмінки
пиши звичайним файлом із власним префіксом класів і реєструй через `FilamentAsset::register()`
(ADR 0019). Tailwind і `resources/css/app.css` — це вітрина, не адмінка.

**Писати в базу застосунку можна лише через тестову базу.** Перевірки, що потребують
непорожньої таблиці, беруть `mandrivnyk_app_test` через `artisan test`, а не dev-базу.
Dev-база — тільки на читання, включно з «тимчасово вставити рядок і прибрати»: двічі це
скінчилося тим, що прибрали не те (`E-03`) або лишили своє (`P-12`).

## Як відновити dev-базу

Вона **відтворювана**, і це навмисно: 2026-09-25 агент виконав `migrate:fresh` і стер її
цілком, а дампа не було. Після того все, що не приходить із легасі, лежить у сидерах.

Легасі-база потрібна **усім** імпортам, тож зупиняємо її в кінці, а не посередині.

```
docker compose --profile legacy up -d legacy-db
docker compose exec app php artisan migrate
docker compose exec app php artisan storage:link
docker compose exec app php artisan db:seed --class=LocationSeeder
docker compose exec app php artisan rental:catalogue:import
docker compose exec app php artisan rental:catalogue:verify
docker compose exec app php artisan rental:catalogue:variants:import
docker compose exec app php artisan rental:catalogue:variants:verify
docker compose exec app php artisan rental:catalogue:images:import
docker compose exec app php artisan rental:catalogue:images:verify
docker compose --profile legacy stop legacy-db
```

Не відновлюється одне — **облікові записи адмінки**: у них паролі, тож їх створює людина,
а потім видає доступ `php artisan user:staff <email>`.

**На dev-базі дозволено тільки `migrate` вперед.** `migrate:fresh`, `migrate:refresh`,
`migrate:reset`, `db:wipe` — ніколи. Відкат і перестворення схеми — лише на тестовій базі
через `artisan test`.
