# Mandrivnyk — Laravel

Спільний бекенд і дві вітрини замість двох сайтів на Webasyst:

- **prokat.mandrivnyk.kiev.ua** — прокат туристичного спорядження: тарифна сітка за днями оренди,
  застава, парк фізичних одиниць, бронювання з усіх каналів.
- **mandrivnyk.kiev.ua** — магазин: каталог, продаж нового й б/у, фіди маркетплейсів.

Один застосунок, одна адмінка на Filament, дві вітрини на Blade і Alpine.js. Обидві двомовні:
українська в корені, російська під префіксом `/ru/`.

## Стан

Проєктування й розгортання. Доменного коду ще немає: у репозиторії скелет Laravel 13,
Docker-оточення, інструкції для агентів і документація рішень. Наступний крок —
перша дослідницька задача з `docs/tasks/`.

## З чого почати читати

| Куди | Навіщо |
|---|---|
| [`docs/architecture/overview.md`](docs/architecture/overview.md) | як влаштована система: модулі, принципи, схема |
| [`docs/decisions/`](docs/decisions/) | ADR: що вирішено, з якого контексту й з якими наслідками |
| [`docs/migration/`](docs/migration/) | що саме є в легасі: обидва сайти, перекриття каталогів, SEO, операційна таблиця прокату |
| [`docs/tasks/`](docs/tasks/) | картки задач для агентів і порядок роботи |
| [`docs/agents.md`](docs/agents.md) | ролі агентів, межі їхніх прав і коли агент не потрібен |
| [`CLAUDE.md`](CLAUDE.md) | робочі правила: Docker, легасі, заборони, конвенції |

Якщо часу мало, то три рішення, від яких залежить усе інше:

- [0003](docs/decisions/0003-separate-product-records.md) — у кожного сайту свої товарні записи.
- [0010](docs/decisions/0010-no-blocking-availability-private.md) — замовлення не блокуються,
  доступність не виходить за межі бекенда.
- [0011](docs/decisions/0011-unit-availability-is-a-state.md) — доступність одиниці це стан,
  а не проміжок дат.

## Оточення

Потрібен лише Docker. PHP, Composer і Node на хості не потрібні й не використовуються.

```bash
cp .env.example .env                  # заповнити паролі: openssl rand -hex 16
docker compose up -d --wait
docker compose exec app php artisan key:generate
docker compose exec app php artisan migrate
curl -s -o /dev/null -w '%{http_code}\n' http://localhost:8080/up    # очікується 200
```

Паролі БД треба вписати **до** першого запуску: `mariadb` створює базу під час ініціалізації тому.

Сервіси: `app` (порт 8080), `queue`, `scheduler`, `mariadb` 11.8, `redis`.
Окремо за профілем: `legacy-db` (`legacy`) з двома легасі-базами лише на читання — його тримають
зупиненим. Збірки фронтенду немає (ADR 0019, 0033): `node` у compose і `package.json` прибрано (`P-381`).

```bash
docker compose exec app php artisan test
docker compose --profile legacy up -d --wait legacy-db
docker compose --profile legacy stop legacy-db
```

## Легасі

Копії обох сайтів на Webasyst і продакшн-дампи лежать **поза репозиторієм**, поруч із ним:

```
~/mandrivnyk/
├── app/           цей репозиторій
├── legacy/prokat  Webasyst прокату, 3.1 ГБ — тільки читання
├── legacy/store   Webasyst магазину, 1.1 ГБ — тільки читання
└── legacy-data/   продакшн-дампи обох баз — тільки читання
```

У git вони не потрапляють: завеликі, а в дампах є персональні дані клієнтів. Щоб працювати
над міграцією, ці копії треба мати локально; самого репозиторію для цього недостатньо.

## Конвенції

- Архітектурні рішення — окремим ADR у `docs/decisions/` за шаблоном `TEMPLATE.md`.
- Задачі для агентів — картки в `docs/tasks/`, де критерії приймання визначені **до** старту.
- Код і коміти англійською, документація українською, інтерфейс uk та ru.
