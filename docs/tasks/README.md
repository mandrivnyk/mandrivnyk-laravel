# Дошка задач

Картки описуються за `TEMPLATE.md` і лежать у цій теці файлами виду `R-01-назва.md`.

Ця таблиця відповідає на питання «де це зараз». На питання «що це взагалі таке» відповідає
[OVERVIEW.md](OVERVIEW.md) — там кожна картка описана двічі: людськими словами й технічно.

`REPORT.md` відповідає на питання «що відбувається»: скільки лишилося по віхах, яка частка
роботи — переробка, до якої зданої картки поверталися найчастіше, як довго живе картка.
Він **генерується**, не пишеться: `docs:tasks:report`. Кожне число надруковане разом із
формулою, якою отримане, щоб його можна було перерахувати вручну.

`BACKLOG.md` тримає **залишок** — роботу, якої ще немає картками, з блокувальником на кожному
пункті: рішення власника, документ схеми або попередня картка. Дошка навмисно його не тримає:
картка без перевірюваних критеріїв — не постановка, а намір. Пункт стає карткою — рядок із
`BACKLOG.md` зникає.

| ID | Ярлик | Виконавець | Статус |
|---|---|---|---|
| R-01 | [Період зайнятості одиниці](R-01-occupancy-period.md) | legacy-scout | done |
| R-02 | [Модель ціноутворення](R-02-pricing-model.md) | legacy-scout | done |
| P-01 | [Розрахунок ціни як чистий сервіс](P-01-pricing-service.md) | porter | done |
| P-02 | [Міграції та моделі Rental](P-02-rental-migrations.md) | schema-builder | done |
| P-03 | [Знімок SEO-стану продакшну](P-03-seo-baseline.md) | porter | done |
| E-01 | [ETL каталогу прокату](E-01-rental-catalogue-etl.md) | etl-builder | done |
| E-02 | [Ціни каталогу прокату](E-02-rental-prices-etl.md) | etl-builder | done |
| P-04 | [Адмінка каталогу прокату](P-04-rental-catalogue-admin.md) | porter | done |
| R-03 | [Модель замовлення в легасі](R-03-legacy-order-model.md) | legacy-scout | done |
| R-04 | [Латки в ядрі Shop-Script](R-04-core-patches.md) | legacy-scout | done |
| P-05 | [Pivot «товар — категорія»](P-05-category-pivot.md) | schema-builder | done |
| E-03 | [Звуження каталогу прокату](E-03-rental-catalogue-scope.md) | etl-builder | done |
| P-06 | [Екран каталогу з деревом](P-06-rental-catalogue-page.md) | porter | done |
| P-07 | [Доступ до адмінки](P-07-admin-access.md) | porter | done |
| P-08 | [Ширина й колонки екрана каталогу](P-08-catalogue-layout.md) | porter | done |
| P-09 | [Масові дії й порядок товарів](P-09-catalogue-bulk-actions.md) | porter | done |
| P-10 | [Стилі дерева категорій](P-10-catalogue-tree-styles.md) | porter | done |
| P-11 | [Доведення екрана каталогу](P-11-catalogue-polish.md) | porter | done |
| P-15 | [Ціни й артикул стають похідними](P-15-derived-prices.md) | porter | done |
| P-16 | [Зображення товару й набір на варіант](P-16-product-images.md) | schema-builder | done |
| E-07 | [Перенести зображення з легасі](E-07-product-images-etl.md) | etl-builder | done |
| E-08 | [Зображення з згенерованих копій](E-08-images-from-derivatives.md) | etl-builder | done |
| P-12 | [Стан геть зі схеми](P-12-product-identifiers.md) | schema-builder | done |
| E-04 | [Артикул із легасі](E-04-product-identifiers-etl.md) | etl-builder | done |
| E-05 | [Ціна нового з правильного джерела](E-05-new-price-source.md) | etl-builder | скасовано |
| P-13 | [Каталог перестає називатися прокатом](P-13-catalogue-rename.md) | schema-builder | done |
| P-14 | [Варіанти товару та два види запасу](P-14-product-variants.md) | schema-builder | done |
| E-06 | [Перенести варіанти й наявність постачальника](E-06-product-variants-etl.md) | etl-builder | done |
| E-09 | [Похідні для вузького джерела, GIF як джерело](E-09-images-small-and-gif.md) | etl-builder | done |
| E-10 | [Перехресна перевірка вибору копії](E-10-image-source-crosscheck.md) | etl-builder | done |
| P-17 | [Колонка, яку скасував ADR 0021](P-17-drop-store-product-id.md) | schema-builder | done |
| P-18 | [Блок варіантів у картці товару](P-18-variants-block.md) | porter | done |
| P-19 | [Доведення блоку варіантів](P-19-variants-block-polish.md) | porter | done |
| P-20 | [Таблиця варіантів вміщається в картку](P-20-variants-block-layout.md) | porter | done |
| P-21 | [Перегляд фотографії у повному розмірі](P-21-image-viewer.md) | porter | done |
| P-22 | [Галерея на всю ширину](P-22-gallery-full-width.md) | porter | done |
| P-23 | [Тариф тримає товар](P-23-delete-product.md) | schema-builder | done |
| P-24 | [Обмеження видалення пояснюються словами](P-24-delete-guards.md) | porter | done |
| P-25 | [Галерея показує всі прев'ю](P-25-gallery-all-thumbs.md) | porter | done |
| P-26 | [Переглядач забирає фокус собі](P-26-viewer-focus.md) | porter | done |
| P-27 | [Діти не піднімаються в корінь мовчки](P-27-category-children.md) | schema-builder | done |
| P-28 | [Редагування галереї](P-28-gallery-editing.md) | porter | done |
| R-05 | [Характеристики товарів — розбір](R-05-product-features.md) | сесія на сервері | done |
| P-29 | [Звірка варіантів чекає на запас, якого немає](P-29-variant-stock-reconciliation.md) | etl-builder | done |
| P-30 | [Одна команда для всіх звірок](P-30-verify-all.md) | etl-builder | done |
| P-31 | [Схема характеристик](P-31-attribute-schema.md) | schema-builder | done |
| R-06 | [Звірка всього перенесеного з легасі](R-06-legacy-audit.md) | сесія на сервері | done |
| P-32 | [Адреси категорій](P-32-category-urls.md) | etl-builder | done |
| P-33 | [Відео товару](P-33-product-video.md) | etl-builder | done |
| P-34 | [Головний варіант товару](P-34-main-variant.md) | etl-builder | done |
| P-35 | [Структурна дрібниця](P-35-schema-tidy.md) | schema-builder | done |
| P-36 | [Ціна товару з б/в варіанта](P-36-price-from-used-variant.md) | porter | done |
| P-37 | [Яку ціну показують списки](P-37-used-price-column.md) | porter | done |
| P-38 | [Сирий Alpine на сторінці замість галереї](P-38-viewer-markup-broken.md) | porter | done |
| P-39 | [Зареєстрований стиль, якого немає на диску](P-39-published-assets.md) | porter | done |
| P-40 | [Варіант має називатися так, щоб його впізнали](P-40-variant-labels.md) | porter | done |
| P-41 | [Крапка замість підпису](P-41-assigned-marker.md) | porter | done |
| M-01 | [Команда, що звіряє картки з дошкою](M-01-tasks-check-command.md) | porter | done |
| M-02 | [Вид, віха й ярлик у картках](M-02-kind-and-milestone-backfill.md) | сесія на сервері | done |
| M-03 | [Звіт про стан робіт](M-03-tasks-report.md) | porter | done |
| M-04 | [Статус у OVERVIEW звіряється з карткою](M-04-overview-status.md) | porter | done |
| P-42 | [Схема застави](P-42-deposit-schema.md) | schema-builder | done |
| P-43 | [Адреса категорії у формі](P-43-category-slug-form.md) | porter | done |
| M-05 | [Віхи за гілками](M-05-milestones-by-branch.md) | сесія на сервері | done |
| P-44 | [Дві осі замість одного status](P-44-two-axes-schema.md) | schema-builder | done |
| P-45 | [Вісь публікації з легасі](P-45-publication-etl.md) | etl-builder | done |
| P-46 | [Чотири товари лише на продаж](P-46-sale-only-products.md) | etl-builder | done |
| P-47 | [Звірка тарифів без кругового очікування](P-47-tariff-expectation.md) | etl-builder | done |
| P-48 | [Видалене вручну фото не ламає звірку](P-48-deleted-etl-rows.md) | etl-builder | done |
| P-49 | [Борг --step у тестах відкату](P-49-step-debt.md) | schema-builder | done |
| P-50 | [Таблиці замовлень](P-50-order-schema-migrations.md) | schema-builder | done |
| R-07 | [Розбір stocksync](R-07-stocksync.md) | сесія на сервері | done |
| P-51 | [Зображення категорії](P-51-category-image.md) | etl-builder | done |
| M-06 | [Перевірка звіряється з репозиторієм](M-06-check-against-repo.md) | porter | done |
| P-52 | [Видалення переживає імпорт](P-52-deletion-survives-import.md) | etl-builder | done |
| P-53 | [Таблиця слідів видалення](P-53-removals-table.md) | schema-builder | done |
| P-54 | [Таблиці клієнтів](P-54-clients-schema-migrations.md) | schema-builder | done |
| P-55 | [ETL клієнтів](P-55-clients-etl.md) | etl-builder | done |
| P-56 | [Слід видалення розрізняє джерело](P-56-removals-source.md) | schema-builder | done |
| P-57 | [Керування зображенням категорії](P-57-category-image-editing.md) | porter | done |
| P-58 | [Застава бронювання вміє «невідомо»](P-58-booking-deposit-unknown.md) | schema-builder | done |
| P-59 | [ETL замовлень](P-59-orders-etl.md) | etl-builder | done |
| P-60 | [Замовлення в адмінці](P-60-orders-admin.md) | porter | done |
| P-61 | [Клієнти в адмінці](P-61-clients-admin.md) | porter | done |
| P-62 | [Посилання наперед стають ключами](P-62-forward-keys.md) | schema-builder | done |
| P-63 | [Події замовлень із журналу](P-63-order-events-from-log.md) | etl-builder | done |
| P-64 | [Створення варіанта](P-64-create-variant.md) | porter | done |
| P-65 | [Доведення картки замовлення](P-65-order-card-polish.md) | porter | done |
| P-66 | [Пошук за телефоном у списках](P-66-phone-search.md) | porter | done |
| P-67 | [Роль користувача](P-67-roles.md) | schema-builder | done |
| P-68 | [Клієнт існує, поки існує його замовлення](P-68-client-rule-alignment.md) | etl-builder | done |
| P-69 | [Екран замовлень за зразком легасі](P-69-orders-screen.md) | porter | done |
| P-70 | [Доставка в замовленні](P-70-order-delivery.md) | schema-builder | done |
| P-71 | [Доведення списку замовлень](P-71-orders-list-polish.md) | porter | done |
| P-72 | [Короткий формат телефона не вигадує](P-72-phone-format.md) | porter | done |
| P-73 | [Паралельний прогін тестів](P-73-parallel-tests.md) | porter | done |
| P-74 | [Журнал закінчується раніше за статус](P-74-journal-ends-before-status.md) | porter | done |
| P-75 | [Журнал показує внутрішні позначки](P-75-journal-shows-markers.md) | porter | done |
| P-76 | [Артикул із головного варіанта](P-76-article-follows-price.md) | porter | done |
| P-77 | [Уся ширина і 50 рядків](P-77-full-width-and-fifty.md) | porter | done |
| P-78 | [Стовпець ціни в списках товарів](P-78-price-column.md) | porter | done |
| P-79 | [Чому рядок лише для перегляду](P-79-why-read-only.md) | porter | done |
| P-80 | [Стовпці вимикаються в кожному списку](P-80-columns-toggle.md) | porter | done |
| M-07 | [Дошка не генерується без дат](M-07-board-needs-dates.md) | porter | done |
| M-08 | [Агент і тривалість у коміті](M-08-agent-trailers.md) | porter | done |
| P-81 | [Вкладка «Розробка»](P-81-development-screen.md) | porter | done |
| P-82 | [Де ми: модулі й повернення](P-82-where-we-are.md) | porter | done |
| M-09 | [Права на процесні бази з репозиторію](M-09-test-grants-init.md) | сесія на сервері | done |
| P-83 | [Перехід статусу замовлення](P-83-order-transition.md) | porter | done |
| P-84 | [Кнопки переходів](P-84-transition-buttons.md) | porter | done |
| P-85 | [Перехід лише на наших замовленнях](P-85-transition-only-ours.md) | porter | done |
| P-86 | [Створення замовлення](P-86-create-order.md) | porter | done |
| P-87 | [Нульова ціна не зберігається](P-87-no-zero-price.md) | porter | done |
| M-10 | [Файл дат разом із дошкою](M-10-dates-with-board.md) | porter | done |
| P-88 | [Посилання в репозиторій](P-88-repo-links.md) | porter | done |
| P-89 | [ETL характеристик](P-89-features-etl.md) | etl-builder | done |
| P-90 | [Поля категорії, яких бракує](P-90-category-fields.md) | etl-builder | done |
| P-91 | [Редаговані назви статусів](P-91-editable-statuses.md) | porter | done |
| P-92 | [Теги товарів і ключові слова](P-92-product-tags-keywords.md) | etl-builder | done |
| P-93 | [Налаштування прокату](P-93-shop-settings.md) | porter | done |
| P-94 | [Пошта клієнтів](P-94-client-emails.md) | etl-builder | done |
| P-95 | [Габарити як один вимір](P-95-container-features.md) | etl-builder | done |
| P-96 | [SEO товара переноситься](P-96-product-seo-import.md) | etl-builder | done |
| M-11 | [Свій префікс тестової бази](M-11-test-db-prefix.md) | сесія на сервері | done |
| P-97 | [Мова адмінки](P-97-admin-locale.md) | porter | done |
| P-98 | [Номер замовлення](P-98-order-number.md) | porter | done |
| P-99 | [Міграція не читає живого коду](P-99-migration-literal.md) | porter | done |
| M-12 | [Тризначні номери карток](M-12-three-digit-ids.md) | porter | done |
| M-13 | [Стан одиниці лише подією](M-13-unit-status-event.md) | porter | done |
| P-100 | [Номер до перемикання не видається](P-100-provisional-numbers.md) | porter | done |
| P-101 | [Парк одиниць](P-101-fleet-register.md) | porter | done |
| P-102 | [Дошка зайнятості](P-102-occupancy-board.md) | porter | done |
| P-103 | [Видача й повернення одиниці](P-103-issue-and-return.md) | porter | done |
| P-104 | [Видача групується за замовленням](P-104-group-by-order.md) | porter | done |
| P-105 | [Дошка як аркуш](P-105-board-as-the-sheet.md) | porter | done |
| M-14 | [Кнопка оновлення дошки](M-14-refresh-button.md) | сесія на сервері | done |
| P-106 | [Заголовок групи рахує показане](P-106-header-count.md) | porter | done |
| P-107 | [Одиниці або число](P-107-tracked-or-counted.md) | porter | done |
| P-108 | [Назва прокату двома мовами](P-108-settings-two-languages.md) | porter | done |
| M-15 | [Міграція на dev лише за шляхом](M-15-migrate-path-only.md) | сесія на сервері | done |
| P-109 | [Вкладки дошки](P-109-board-tabs.md) | porter | done |
| P-110 | [Коротка назва моделі](P-110-short-model-name.md) | porter | done |
| P-111 | [Перетягування порядку](P-111-drag-to-reorder.md) | porter | done |
| P-112 | [Тексти категорій](P-112-category-texts.md) | porter | done |
| P-113 | [Порядок блоків категорії](P-113-category-form-layout.md) | porter | done |
| P-114 | [Бліді рядки вимкнених](P-114-dim-unpublished-rows.md) | porter | done |
| P-115 | [Вкладка з підкатегоріями](P-115-tabs-follow-the-subtree.md) | porter | done |
| P-116 | [Назва товару при заповненій мові](P-116-product-required-with.md) | porter | done |
| M-16 | [Залишки прогонів](M-16-leftovers-of-a-run.md) | porter | done |
| P-117 | [Порожній перелік моделей](P-117-empty-model-list.md) | porter | done |
| P-118 | [Закріплення речі наперед](P-118-pin-unit-early.md) | porter | done |
| P-119 | [«Кол-во» в шапці дошки](P-119-kolvo-label.md) | porter | done |
| P-120 | [Перемикання в поштучний облік](P-120-switch-to-tracked.md) | porter | done |
| P-121 | [Кнопки закріплення](P-121-pin-buttons.md) | porter | done |
| P-122 | [Читання аркуша в пропозицію](P-122-fleet-from-sheet-read.md) | etl-builder | done |
| P-123 | [Пропозиція стає парком](P-123-fleet-from-sheet-apply.md) | etl-builder | done |
| P-124 | [Назви з решти вкладок](P-124-sheet-names-and-anomalies.md) | etl-builder | done |
| P-125 | [Нуль і порожнє в переліку](P-125-nought-is-not-empty.md) | etl-builder | done |
| M-17 | [ID не на своєму місці](M-17-id-in-the-wrong-place.md) | сесія на сервері | done |
| P-126 | [Файл відповідності моделей](P-126-model-map-file.md) | etl-builder | done |
| P-127 | [Бракує товарів прокату](P-127-missing-rental-products.md) | porter | done |
| P-128 | [Звірка й власні рядки](P-128-reconciler-own-rows.md) | porter | done |
| P-129 | [Екран пише півот](P-129-screen-writes-the-pivot.md) | porter | done |
| P-130 | [Звірка й власні категорії](P-130-reconciler-own-categories.md) | porter | done |
| P-131 | [Склеєне імʼя поля](P-131-glued-field-name.md) | porter | done |
| P-132 | [Редагування замовлення](P-132-edit-order.md) | porter | done |
| P-133 | [Екран відповідності моделей](P-133-model-map-screen.md) | porter | done |
| P-134 | [Перетягування категорій](P-134-category-tree-drag.md) | porter | done |
| P-135 | [Зміна зіставлення](P-135-map-decision-is-final.md) | porter | done |
| P-136 | [Чужий префікс у наших класах](P-136-our-class-foreign-prefix.md) | porter | done |
| P-137 | [Порядок і `updated_at`](P-137-reorder-touches-updated-at.md) | porter | done |
| P-138 | [HTTP-тести чотирьох екранів](P-138-http-tests-for-four-screens.md) | porter | done |
| P-139 | [Відмова називає можливе](P-139-read-only-says-what-works.md) | porter | done |
| P-140 | [Вертикальні заголовки одиниць](P-140-vertical-unit-headers.md) | porter | done |
| P-141 | [Порожнє поле місяця](P-141-month-field-blank.md) | porter | done |
| P-142 | [Вибір категорій на дошці](P-142-board-category-buttons.md) | сесія на сервері | done |
| P-143 | [Рядки коротких назв](P-143-map-screen-short-name-rows.md) | porter | done |
| M-18 | [Перевідкрита картка](M-18-reopened-card.md) | сесія на сервері | done |
| P-144 | [Броні з аркуша: замір](P-144-sheet-future-bookings-read.md) | etl-builder | done |
| P-145 | [Місткість переліком](P-145-bulk-capacity.md) | porter | done |
| P-146 | [Кнопка створення замовлення](P-146-orders-create-button.md) | porter | done |
| P-147 | [Інструкція прокату](P-147-how-rental-works.md) | porter | done |
| P-148 | [Спільні дати замовлення](P-148-order-lines-dates.md) | porter | done |
| P-149 | [Правила застави](P-149-deposit-rules.md) | porter | done |
| M-19 | [Опублікований стиль = джерело](M-19-published-style-matches-source.md) | сесія на сервері | done |
| P-150 | [Ширина форми замовлення](P-150-hint-once.md) | porter | done |
| P-151 | [Верстка налаштувань](P-151-settings-layout.md) | porter | done |
| P-152 | [Застава показує збережене](P-152-deposit-shows-what-is.md) | porter | done |
| P-153 | [Розділ наладки](P-153-settings-section.md) | porter | done |
| P-154 | [Календар по кліку](P-154-date-click-opens.md) | porter | done |
| P-155 | [Редагування не стан](P-155-edit-is-not-a-state.md) | porter | done |
| P-156 | [Згорнуті застереження дошки](P-156-board-notes-collapsed.md) | porter | done |
| P-157 | [Витік обробника в тестах](P-157-flaky-not-neighbours.md) | porter | done |
| P-158 | [Блоки картки замовлення](P-158-order-card-blocks.md) | porter | done |
| P-159 | [Перетягування блоків картки](P-159-block-order-preference.md) | porter | done |
| P-160 | [Парк за моделями](P-160-fleet-grouped-by-model.md) | porter | done |
| P-161 | [Над чим порахована група](P-161-group-count-says-over-what.md) | porter | done |
| P-162 | [Пройти ланцюг наскрізь](P-162-walk-the-chain.md) | porter | done |
| P-163 | [Ціна й доступність варіанта](P-163-price-ignores-availability.md) | porter | done |
| P-164 | [Непрочитані блоки 2026](P-164-sheet-2026-unread-blocks.md) | porter | done |
| P-165 | [Звірка ціла](P-165-verify-all-today.md) | porter | done |
| P-166 | [Календарний тест доступності](P-166-test-depends-on-today.md) | porter | done |
| P-167 | [Звірка власних рядків](P-167-verify-own-rows-orders.md) | porter | done |
| P-168 | [Застава як дія](P-168-deposit-is-never-taken.md) | porter | done |
| P-169 | [Скасування броні](P-169-cancel-a-booking.md) | porter | done |
| P-170 | [Згорнутий рядок і константа](P-170-folded-line-follows-the-constant.md) | porter | done |
| P-171 | [Місткість виправна](P-171-capacity-editable.md) | porter | done |
| P-172 | [Означення «в парку»](P-172-in-the-park-means.md) | porter | done |
| P-173 | [Позиція веде на товар](P-173-item-name-links-to-product.md) | porter | done |
| P-174 | [Стан кнопками](P-174-status-as-buttons.md) | porter | done |
| P-175 | [Зразок телефона](P-175-phone-has-no-shape.md) | porter | done |
| P-176 | [Продовження прокату](P-176-extend-a-rental.md) | porter | done |
| P-177 | [Замовлення з дошки](P-177-board-cell-opens-the-order.md) | porter | done |
| P-178 | [Позначки дошки](P-178-board-marks-are-editable.md) | porter | done |
| P-179 | [Звʼязок клієнта на боці імпортера](P-179-importer-guards-its-own-link.md) | porter | done |
| P-180 | [Де перевіряти](P-180-where-to-check.md) | porter | done |
| P-181 | [Згорнуті розділи Розробки](P-181-development-sections-fold.md) | porter | done |
| P-182 | [Сторожі меж ланцюга](P-182-boundary-tests-must-redden.md) | porter | done |
| P-184 | [Відкот лишає схему](P-184-rollback-leaves-the-schema-changed.md) | porter | done |
| P-185 | [Обрізана назва моделі](P-185-model-row-is-cut.md) | porter | done |
| P-183 | [Форсмажор і повернення](P-183-force-majeure.md) | porter | done |
| P-186 | [Повернення без подвоєння](P-186-refund-pressed-twice.md) | porter | done |
| P-187 | [Заміна доведена до кінця](P-187-accepted-replacement.md) | porter | done |
| P-188 | [Застава не раніше видачі](P-188-no-deposit-before-issue.md) | porter | done |
| P-189 | [Рядок видачі в екран](P-189-issuance-row-does-not-fit.md) | porter | done |
| P-190 | [Повернення зі списання](P-190-write-off-is-not-forever.md) | porter | done |
| P-191 | [Слова станів одиниці](P-191-unit-states-have-words.md) | porter | done |
| P-192 | [Товар із рук придатний](P-192-hand-made-product-has-no-price.md) | porter | done |
| P-193 | [Вісь публікації](P-193-publication-axis.md) | porter | done |
| P-194 | [Втрачений попит](P-194-lost-demand.md) | porter | done |
| P-195 | [Транзит як зайнятість](P-195-transit-is-occupancy.md) | porter | done |
| P-196 | [Повернення без скасування](P-196-refund-is-not-only-for-cancellation.md) | porter | done |
| P-197 | [Незакріплена відмова заміни](P-197-refusal-without-a-test.md) | porter | done |
| P-198 | [Сторож на фільтр причини](P-198-cause-filter-has-no-guard.md) | porter | done |
| P-199 | [Знижка в сумі замовлення](P-199-discount-not-in-the-total.md) | porter | done |
| P-200 | [Нестача без числа](P-200-shortfall-zero-means-what.md) | porter | done |
| P-201 | [Де збірка витрачає час](P-201-the-build-is-the-bottleneck.md) | porter | done |
| P-202 | [Зависання під новим префіксом](P-202-first-run-under-a-new-prefix.md) | porter | done |
| P-203 | [Вісім читань без причини](P-203-eight-reads-assume-booking.md) | porter | done |
| P-204 | [Знижка понад суму](P-204-discount-above-the-sum.md) | porter | done |
| P-205 | [Сума не відʼємна](P-205-sum-is-never-negative.md) | porter | done |
| P-206 | [Дати одним проходом](P-206-task-dates-one-pass.md) | porter | done |
| P-207 | [Сторож на дані дат](P-207-dates-have-no-guard.md) | porter | done |
| P-208 | [Хеш у примітці перевіряється](P-208-rule-23-checks-the-hash.md) | porter | done |
| P-209 | [Видно ненакочені міграції](P-209-pending-migrations-are-visible.md) | porter | done |
| P-210 | [Два «Видано»](P-210-two-meanings-of-issued.md) | porter | done |
| P-211 | [Текст відмови стережеться](P-211-what-the-person-reads.md) | porter | done |
| P-212 | [Демонстраційний стан на dev](P-212-nothing-to-look-at.md) | porter | done |
| P-213 | [Перевірки власника одним списком](P-213-checks-in-one-list.md) | porter | done |
| P-214 | [Сьогодні і прострочено](P-214-today-and-overdue.md) | porter | done |
| P-215 | [Дорожня карта](P-215-roadmap-block.md) | porter | done |
| P-216 | [Хиткий тест міграцій](P-216-pending-migrations-is-flaky.md) | porter | done |
| P-217 | [Номер власного замовлення](P-217-own-order-has-no-number.md) | porter | done |
| P-218 | [Демо-команда без охорони](P-218-demo-command-does-not-know-where-it-is.md) | porter | done |
| P-219 | [Доступність і пункт](P-219-availability-does-not-know-the-point.md) | porter | done |
| P-220 | [Запис у журналі](P-220-the-manager-cannot-leave-a-note.md) | porter | done |
| P-221 | [Канал замовлення](P-221-every-own-order-says-by-phone.md) | porter | done |
| R-08 | [Розбір вітрини](R-08-what-the-storefront-costs.md) | legacy-scout | done |
| P-222 | [Звірка подій звужена](P-222-reconciliation-counts-our-own-events.md) | porter | done |
| P-223 | [Виправлення каналу](P-223-the-channel-cannot-be-corrected.md) | porter | done |
| P-224 | [Три числа на одну множину](P-224-three-numbers-for-one-set.md) | porter | done |
| P-225 | [Готовність бачить мову](P-225-readiness-does-not-see-the-language.md) | porter | done |
| P-226 | [Шар навиворіт](P-226-a-domain-action-imports-the-screen.md) | porter | done |
| P-227 | [Імпорт поруч із нашим](P-227-import-runs-beside-our-rows.md) | porter | done |
| P-228 | [Осиротілі файли зображень](P-228-orphan-image-files.md) | porter | done |
| P-229 | [Ремонт спільної теки](P-229-the-shared-migrations-folder.md) | porter | done |
| P-230 | [Пошкоджена подія ETL](P-230-a-damaged-event-duplicates-quietly.md) | porter | done |
| P-231 | [Перевірки ведуть на екран](P-231-owner-checks-are-a-list-not-a-route.md) | porter | done |
| P-232 | [Скасування помилкової видачі](P-232-an-issue-by-mistake-is-forever.md) | porter | done |
| P-233 | [Екран пояснює себе](P-233-the-screen-explains-itself.md) | porter | done |
| P-234 | [Журнал одиниці словами](P-234-the-unit-journal-speaks-in-code.md) | porter | done |
| P-235 | [Історія броні на екрані](P-235-the-booking-has-no-visible-history.md) | porter | done |
| P-236 | [Дрібниці дорожньої карти](P-236-two-small-things-on-the-development-screen.md) | porter | done |
| P-237 | [Час київський](P-237-the-app-lives-on-greenwich-time.md) | porter | done |
| P-238 | [Дозволи під сторожем](P-238-permissions-nothing-guards.md) | porter | done |
| P-239 | [Куди йти, якщо позиція в парку](P-239-the-refusal-does-not-say-where-to-go.md) | porter | done |
| P-240 | [Статус видно одразу](P-240-the-status-is-found-not-seen.md) | porter | done |
| P-241 | [Ширина списку замовлень](P-241-the-orders-list-is-too-narrow.md) | porter | done |
| P-242 | [Ширина форми замовлення](P-242-the-edit-form-has-no-width-switch.md) | porter | done |
| P-243 | [Сповіщення називає замовлення](P-243-the-notification-does-not-name-the-order.md) | porter | done |
| P-244 | [Видимий стан агента](P-244-the-state-of-an-agent-is-invisible.md) | porter | done |
| P-245 | [Процеси збірки переміряні](P-245-four-processes-was-measured-on-the-disk.md) | porter | done |
| P-246 | [Тривалість у звіті](P-246-duration-is-written-and-never-read.md) | porter | done |
| R-09 | [Скільки доріжок](R-09-how-many-lanes-the-work-allows.md) | porter | done |
| P-248 | [Ролі й повноваження](P-248-roles-become-rows-with-powers.md) | porter | done |
| P-249 | [Доступ без прапорця](P-249-is-staff-becomes-a-consequence.md) | porter | done |
| P-250 | [Менше в картці замовлення](P-250-the-order-card-shows-too-much.md) | porter | done |
| P-251 | [Запис без модалки](P-251-the-note-opens-in-a-modal.md) | porter | done |
| P-252 | [Тягнути лише за ручку](P-252-blocks-are-dragged-by-the-grip-only.md) | porter | done |
| P-253 | [Прибирання тестових баз](P-253-the-server-is-littered-with-test-databases.md) | porter | done |
| P-254 | [Головне в заголовку блоку](P-254-block-headings-carry-the-main-fact.md) | porter | done |
| P-255 | [Сторож відсотка завеликий](P-255-the-guard-edits-our-vocabulary.md) | porter | done |
| P-247 | [Вхід для перевірки](P-247-a-way-into-the-admin-without-a-password.md) | porter | done |
| P-256 | [Сторож посилань на картки](P-256-a-reference-to-a-card-that-does-not-exist.md) | porter | done |
| P-257 | [Заповнювач коротких назв](P-257-short-names-are-filled-by-a-command.md) | porter | done |
| P-258 | [Екран ролей](P-258-the-roles-screen.md) | porter | done |
| P-259 | [Екран користувачів](P-259-the-users-screen.md) | porter | done |
| P-260 | [Охват сторожа короткої назви](P-260-the-guard-does-not-look-where-the-work-went.md) | porter | done |
| P-261 | [Звуження правила посилань](P-261-the-rule-catches-every-identifier.md) | porter | done |
| P-262 | [Червоне вікно доби](P-262-the-build-is-red-for-three-hours-a-day.md) | porter | done |
| P-263 | [Перевірене окремо від неперевіреного](P-263-the-queue-does-not-show-what-is-already-checked.md) | porter | done |
| P-264 | [Інструкція наздоганяє систему](P-264-the-instruction-tells-the-manager-things-that-are-no-longer-true.md) | porter | done |
| P-265 | [Місце під примітку](P-265-the-note-column-gets-the-least-room.md) | porter | done |
| P-266 | [Імʼя клієнта — посилання](P-266-the-client-name-is-not-a-way-to-the-client.md) | porter | done |
| P-267 | [Кольори строків у позиціях](P-267-different-dates-in-an-order-do-not-catch-the-eye.md) | porter | done |
| P-268 | [Згортання бічної панелі](P-268-the-sidebar-cannot-be-hidden.md) | porter | done |
| P-269 | [Доставка у формі замовлення](P-269-delivery-is-shown-but-editable-nowhere.md) | porter | done |
| P-270 | [Гроші з документом і повернення частинами](P-270-a-deposit-of-money-and-a-document-is-two-presses.md) | porter | done |
| P-271 | [Трафарет у журналі](P-271-the-journal-rows-run-together.md) | porter | done |
| P-272 | [Журнал доступу](P-272-who-gave-whom-access-is-not-recorded.md) | porter | done |
| P-273 | [Імпорт доставки](P-273-delivery-stayed-in-legacy.md) | etl-builder | done |
| P-274 | [Інструкція за роботою](P-274-the-instruction-fell-a-day-behind.md) | porter | done |
| P-275 | [Підсумок позицій](P-275-the-positions-block-does-not-add-up.md) | porter | done |
| P-276 | [Що дає галочка](P-276-a-tick-does-not-say-what-it-opens.md) | porter | done |
| P-277 | [Журнал налаштувань](P-277-settings-change-money-and-leave-no-trace.md) | porter | done |
| P-278 | [Журнал клієнта](P-278-correcting-a-client-is-seen-in-one-order-only.md) | porter | done |
| P-279 | [Журнал каталогу](P-279-the-catalogue-changes-without-a-trace.md) | porter | done |
| P-280 | [Зведений журнал](P-280-journals-live-in-four-places.md) | porter | done |
| P-281 | [Формат строку](P-281-a-range-repeats-the-year-it-already-said.md) | porter | done |
| P-282 | [Строк одним рядком](P-282-the-term-and-its-length-are-one-thing.md) | porter | done |
| P-283 | [Порядок стовпців](P-283-the-columns-of-the-lines-keep-the-order-someone-chose.md) | porter | done |
| P-284 | [Підсвітка рядка всюди](P-284-twelve-lists-of-fifteen-do-not-light-the-row.md) | porter | done |
| P-285 | [Вигляд строку](P-285-the-term-is-shown-the-way-the-owner-picks.md) | porter | done |
| P-286 | [Сітка списків](P-286-the-grid-of-a-list-is-a-setting.md) | porter | done |
| P-287 | [Кого фарбувати](P-287-colour-only-what-stands-out.md) | porter | done |
| P-288 | [Одна підсвітка на всю адмінку](P-288-two-shades-and-a-hundred-rows-with-none.md) | porter | done |
| P-289 | [Позиції плиткою](P-289-the-lines-of-an-order-as-tiles.md) | porter | done |
| P-290 | [Сітка доходить до Filament](P-290-the-grid-stops-at-our-own-lists.md) | porter | done |
| P-291 | [Строк не виходить за блок](P-291-the-term-in-one-line-runs-out-of-the-block.md) | porter | done |
| P-292 | [Нумерація рядків позицій](P-292-rows-of-the-positions-block-are-numbered.md) | сесія на ПК | done |
| P-293 | [Блоки замовлення мозаїкою](P-293-the-blocks-of-an-order-stand-side-by-side.md) | porter | done |
| P-294 | [Прибрати плитку позицій](P-294-the-tiles-of-the-positions-go-away.md) | porter | done |
| P-295 | [Кнопка ширини блока](P-295-the-button-changes-everything-but-its-own-block.md) | porter | done |
| P-296 | [Блоки пакуються щільно](P-296-the-blocks-pack-instead-of-lining-up.md) | porter | done |
| P-297 | [Кнопка на «Позиціях»](P-297-the-button-on-the-forced-block-promises-what-is-already-done.md) | porter | done |
| P-298 | [Темна тема без дірок](P-298-the-board-has-no-dark-theme-at-all.md) | porter | done |
| P-299 | [Шапка видачі](P-299-a-header-of-369-pixels-with-letters-in-a-column.md) | porter | done |
| P-300 | [Характеристики на товарі](P-300-two-thousand-values-that-nobody-can-see.md) | porter | done |
| P-301 | [Екран характеристик](P-301-the-dictionary-of-attributes-has-no-screen.md) | porter | done |
| P-302 | [Мовна готовність](P-302-the-storefront-would-serve-an-empty-name.md) | porter | done |
| P-303 | [Набір сторінок вітрини](P-303-which-pages-the-storefront-owes.md) | legacy-scout | done |
| P-304 | [Каркас вітрини](P-304-the-frame-that-answers-451-addresses.md) | porter | done |
| P-305 | [Сторінка категорії](P-305-the-category-page.md) | porter | done |
| P-306 | [Сторінка товару](P-306-the-product-page.md) | porter | done |
| P-307 | [Таблиця цін](P-307-the-price-table.md) | porter | done |
| P-308 | [Дані статичних сторінок](P-308-the-static-pages-have-no-table.md) | etl-builder | done |
| P-309 | [Добірки й супутні](P-309-collections-and-related-products.md) | etl-builder | done |
| P-310 | [Слаги чайників](P-310-two-slugs-the-live-site-cannot-find.md) | porter | done |
| P-311 | [Шість порожніх категорій](P-311-six-empty-categories.md) | porter | done |
| P-312 | [Сторінки на вітрині](P-312-the-static-pages-on-the-storefront.md) | porter | done |
| P-313 | [Дані блогу](P-313-the-blog-data.md) | etl-builder | done |
| P-314 | [Заголовки й описи](P-314-titles-and-descriptions.md) | porter | done |
| P-315 | [JSON-LD](P-315-json-ld.md) | porter | done |
| P-316 | [Відбиток читає чуже](P-316-the-flaky-red-nobody-owns.md) | porter | done |
| P-317 | [Старі адреси сторінок](P-317-the-retired-page-addresses.md) | porter | done |
| P-318 | [Старі адреси блогу](P-318-the-retired-blog-addresses.md) | porter | done |
| P-319 | [Старі адреси лендінгів](P-319-the-retired-landing-addresses.md) | porter | done |
| P-320 | [Блог на вітрині](P-320-the-blog-on-the-storefront.md) | porter | done |
| P-321 | [Лендінги намірів](P-321-the-intent-landings.md) | porter | done |
| P-322 | [Чесний нуль у звірці](P-322-the-honest-zero.md) | porter | done |
| P-323 | [Лічильники без сторожа](P-323-the-three-counters-that-cannot-redden.md) | porter | done |
| P-324 | [Свіжий дамп](P-324-the-fresh-dump.md) | etl-builder | done |
| P-325 | [Вигляд вітрини](P-325-the-storefront-has-no-look.md) | porter | done |
| P-326 | [Головна](P-326-the-home-page-is-a-heading.md) | porter | done |
| P-327 | [Ціна в переліку](P-327-the-card-shows-the-wrong-price.md) | porter | done |
| P-328 | [Пари постів](P-328-the-post-pairs-are-in-the-data-now.md) | etl-builder | done |
| P-329 | [Стара адреса поста](P-329-the-renamed-post-keeps-its-old-address.md) | porter | done |
| P-330 | [Інверсія маршрутів](P-330-production-inverted-the-routes.md) | etl-builder | done |
| P-331 | [Імпорт не прибирає](P-331-imports-keep-what-the-source-deleted.md) | etl-builder | done |
| P-332 | [Доробка головної](P-332-the-home-page-owes-four-answers.md) | porter | done |
| P-333 | [Прибрати зникле](P-333-remove-what-the-source-no-longer-has.md) | etl-builder | done |
| P-334 | [Текст товару](P-334-the-product-text-is-never-printed.md) | porter | done |
| P-335 | [SEO-тексти категорій](P-335-nineteen-seo-templates-tied-to-category-ids.md) | porter | done |
| P-336 | [Sitemap і robots](P-336-the-sitemap-answers-404.md) | porter | done |
| P-337 | [Картка посилання](P-337-no-card-when-a-link-is-shared.md) | porter | done |
| P-338 | [Ціни на сторінці товару](P-338-the-product-page-still-says-pokupka.md) | porter | done |
| P-339 | [Гайд і супутні](P-339-the-other-half-of-the-product-page.md) | porter | done |
| P-340 | [Калькулятор](P-340-the-calculator-on-the-product-page.md) | porter | done |
| P-341 | [Кошик](P-341-the-cart-that-never-refuses.md) | porter | done |
| P-342 | [Чекаут і заявка](P-342-the-checkout-makes-a-request-not-a-booking.md) | porter | done |
| P-343 | [Довідник НП](P-343-the-nova-poshta-directory.md) | porter | done |
| P-344 | [Сторінки міток](P-344-tags-are-text-with-nowhere-to-go.md) | porter | done |
| P-345 | [Решта старих адрес](P-345-find-every-remaining-old-address.md) | porter | done |
| P-346 | [Заголовки статичних](P-346-static-pages-have-no-titles-of-their-own.md) | porter | done |
| P-347 | [Головна й блог у звірку](P-347-eighteen-addresses-already-agree.md) | porter | done |
| P-348 | [Правило дати на вітрині](P-348-the-storefront-rule-guarded-in-substance.md) | porter | done |
| P-349 | [Образи соцкарток](P-349-the-home-page-shares-without-a-picture.md) | porter | done |
| P-350 | [Краї опису](P-350-four-descriptions-end-with-a-stray-newline.md) | porter | done |
| P-351 | [Порядок у сторожі наявності](P-351-the-guard-is-green-by-luck-of-the-worker.md) | porter | done |
| P-352 | [Форма в сторожі дати](P-352-the-date-guard-is-pinned-to-four-spaces.md) | porter | done |
| P-353 | [Поля довідника](P-353-the-directory-fields-come-from-the-tree.md) | porter | done |
| P-354 | [Стан довідника](P-354-a-directory-nobody-can-see.md) | porter | done |
| P-355 | [Тривалість на екрані](P-355-how-long-the-executor-worked.md) | porter | done |
| P-356 | [Відповіді мітки](P-356-two-tag-addresses-answer-the-wrong-thing.md) | porter | done |
| P-357 | [Сховані товари й ключ](P-357-the-hidden-product-rule-and-the-key.md) | porter | done |
| P-358 | [Перелік через міста](P-358-the-directory-enumerates-by-city.md) | porter | done |
| P-359 | [Присуд сліпої зони](P-359-the-blind-zone-row-pins-a-count.md) | porter | done |
| P-360 | [JSON-LD поза каталогом](P-360-the-pages-that-publish-no-structured-data.md) | porter | done |
| P-361 | [Попередження видно](P-361-in-the-light-theme-the-warning-is-invisible.md) | porter | done |
| P-362 | [Межа тесту чиста](P-362-livewire-state-leaks-between-tests.md) | porter | done |
| P-363 | [Автор поста](P-363-the-posts-have-no-author-name.md) | etl-builder | done |
| P-364 | [Одномовна сторінка](P-364-one-language-page-answers-500.md) | porter | done |
| P-365 | [Правило замість копій](P-365-one-value-written-294-times.md) | porter | done |
| P-366 | [Країна одним обходом](P-366-the-whole-country-answers.md) | porter | done |
| P-367 | [Свіжий означає повний](P-367-a-load-that-missed-pages-reads-as-fresh.md) | porter | done |
| P-368 | [Ключ відділення в замовленні](P-368-the-order-throws-away-the-ref-it-receives.md) | porter | done |
| P-369 | [Час у зоні крамниці](P-369-half-past-three-is-not-night.md) | porter | done |
| P-370 | [Короткий номер замовлення](P-370-the-number-of-our-own-order-says-100-twice.md) | porter | done |
| P-371 | [Залишок знає, що зроблено](P-371-the-remainder-says-the-storefront-does-not-exist.md) | porter | done |
| P-372 | [Прибирання дерев агентів](P-372-nothing-retires-the-tree-of-a-card-that-closed.md) | porter | done |
| P-373 | [Копія роботи поза сервером](P-373-two-days-of-work-exist-in-one-place.md) | porter | done |
| P-374 | [Перевірка чужих залежностей](P-374-nobody-ever-asked-whether-the-borrowed-code-has-holes.md) | porter | done |
| P-375 | [Перевірка після зведення](P-375-two-green-cards-made-one-red-build.md) | porter | done |
| P-376 | [Повідомлення про заявку](P-376-the-site-promises-a-call-and-wakes-nobody.md) | porter | done |
| P-377 | [Мертва умова в кроці доставки](P-377-the-script-header-lies-about-where-the-match-comes-from.md) | porter | done |
| P-378 | [Звіт на диску не бреше](P-378-the-report-on-disk-says-sixty-four-cards.md) | porter | done |
| P-379 | [Рядок міграції без файла](P-379-a-migration-row-with-no-file-and-no-history.md) | porter | done |
| P-380 | [Як влаштований проєкт](P-380-the-project-explains-how-it-is-built.md) | porter | done |
| P-381 | [Збірка JS без ужитку](P-381-the-javascript-toolchain-builds-nothing-anyone-serves.md) | porter | done |
| P-382 | [Недоставлене повідомлення видно](P-382-a-notice-that-never-went-looks-like-one-that-did.md) | porter | done |
| P-383 | [Інструкція нового проєкту](P-383-the-page-says-what-transfers-to-a-new-project.md) | porter | done |
| P-384 | [Доказ у тесті ролей](P-384-the-test-proves-the-framework-not-the-guard.md) | porter | done |
| P-385 | [Чинні налаштування вітрини](P-385-the-settings-production-actually-runs-on.md) | porter | done |
| P-386 | [Налаштування з живої бази](P-386-the-settings-were-read-from-a-dump-five-weeks-old.md) | porter | done |
| P-387 | [Минулі дати на вітрині](P-387-the-storefront-prices-dates-that-have-already-passed.md) | porter | done |
| P-388 | [Налаштування доходять до вітрини](P-388-the-manager-edits-settings-nobody-reads.md) | porter | done |
| P-389 | [Пропозиція викупу](P-389-the-storefront-never-says-buying-might-be-cheaper.md) | porter | done |
| P-390 | [Інфоблоки кроку доставки](P-390-the-step-never-says-where-to-collect-the-gear.md) | porter | done |
| P-391 | [Застава в таблиці цін](P-391-the-price-table-hides-what-the-client-pays-on-the-spot.md) | porter | done |
| P-392 | [Правило вікенду в коді](P-392-the-weekend-rule-is-right-by-coincidence.md) | porter | done |
| P-393 | [Вимикач вікенд-акції](P-393-the-weekend-promo-cannot-be-switched-off-for-the-shop.md) | porter | done |
| P-394 | [Смуга вкладок налаштувань](P-394-the-settings-tabs-no-longer-fit-in-one-row.md) | porter | done |
| P-395 | [Браузерні тести](P-395-nobody-looks-at-the-screens.md) | porter | done |
| P-396 | [Місто в текстах вітрини](P-396-the-town-in-prose-cannot-follow-the-data.md) | porter | done |
| P-397 | [Дерево під час прогону](P-397-verify-does-not-notice-the-tree-moving.md) | porter | done |
| P-398 | [Поля чужого способу доставки](P-398-the-delivery-step-shows-every-method-s-fields.md) | porter | done |
| P-399 | [Інвентар тестів](P-399-the-development-screen-does-not-know-our-tests.md) | porter | done |
| P-400 | [Браузерні тести в документах](P-400-the-documents-do-not-know-we-have-an-eye.md) | porter | done |
| P-401 | [Обхід екранів](P-401-nobody-has-seen-twenty-six-of-our-screens.md) | porter | done |
| P-402 | [Речення над порожніми полями](P-402-the-sentence-stands-over-nothing.md) | porter | done |
| P-403 | [Бюджет сторінки Розробка](P-403-well-enough-for-now-is-a-sign-not-a-rule.md) | porter | done |
| P-404 | [Закриті дати](P-404-the-storefront-obeys-closed-dates-nobody-can-change.md) | porter | done |
| P-405 | [Аналітика легасі](P-405-production-has-analytics-and-we-do-not-know-what-it-counts.md) | legacy-scout | done |
| P-406 | [Тексти message_*](P-406-thirty-four-texts-and-we-do-not-know-which-live.md) | legacy-scout | done |
| P-407 | [Порядок блоків цінника](P-407-the-price-table-blocks-ignore-the-order-the-manager-set.md) | porter | done |
| P-408 | [Стан каналів назовні](P-408-a-channel-without-a-key-is-silent-about-being-silent.md) | porter | done |
| P-409 | [Небезпечний down()](P-409-a-rollback-that-can-eat-data-in-silence.md) | porter | done |
| P-410 | [Походження бази легасі](P-410-we-measure-from-the-legacy-database-and-do-not-know-when-it-was-loaded.md) | porter | done |
| P-411 | [Калькулятор у браузері](P-411-the-calculator-counts-in-the-browser-and-nobody-has-seen-it.md) | porter | done |
| P-412 | [Довідник у браузері](P-412-the-nova-poshta-directory-only-comes-alive-in-a-browser.md) | porter | done |
| P-413 | [Порожні ретро](P-413-a-warning-that-fires-267-times-is-not-a-warning.md) | porter | done |
| P-414 | [Повтор в описі обходу](P-414-the-tour-index-repeats-one-line-dozens-of-times.md) | porter | done |
| P-415 | [Локаль браузера обходу](P-415-the-screenshots-lie-about-dates.md) | porter | done |
| P-416 | [Який годинник у адмінці](P-416-two-clocks-and-nobody-knows-which-one-the-manager-sees.md) | porter | done |
| P-417 | [Заголовок калькулятора](P-417-the-calculator-heading-was-swapped-and-nobody-wrote-it-down.md) | porter | done |
| P-418 | [Зниклий постачальник](P-418-a-supplier-legacy-no-longer-has-lives-on-in-ours.md) | porter | done |
| P-419 | [Заголовки адмінки](P-419-the-admin-headings-are-written-as-in-english.md) | porter | done |
| P-420 | [Обрізані стовпці видачі](P-420-the-issuance-screen-loses-columns-past-the-edge.md) | porter | done |
| P-421 | [Контакти в шапці](P-421-a-buyer-on-a-product-page-cannot-ask.md) | porter | done |
| P-422 | [Номер не доводить, чия історія](P-422-one-number-belongs-to-several-people.md) | legacy-scout | done |
| P-423 | [Акаунт покупця](P-423-nobody-can-sign-in-to-the-storefront.md) | porter | done |
| P-424 | [Кабінет покупця](P-424-the-client-cannot-see-when-to-bring-it-back.md) | porter | done |
| P-425 | [Замовлення увійшовшого клієнта](P-425-every-site-order-breeds-a-new-client.md) | porter | done |
| P-426 | [Привласнення історії за номером](P-426-last-year-s-renter-wants-their-history.md) | porter | done |
| P-427 | [Перезахоплення непідтвердженої пошти](P-427-an-old-link-outlives-the-recapture.md) | porter | done |
| P-428 | [Замовлення на чужий номер](P-428-an-order-on-someone-elses-number.md) | porter | done |
| P-429 | [Володіння лише через привласнення](P-429-the-first-order-still-locks-someone-elses-row.md) | porter | done |
| P-430 | [Привласнення без доказу](P-430-knowing-a-number-is-still-enough.md) | porter | done |
| P-431 | [Менеджер не має чим віддати](P-431-half-the-dispositions-lead-nowhere.md) | porter | done |
| P-432 | [Відмова без вороття](P-432-a-refusal-with-no-way-back.md) | porter | done |
| P-433 | [Вхід у шапці](P-433-the-cabinet-exists-with-no-way-to-reach-it.md) | porter | done |
| P-434 | [Провізорний номер у кабінеті](P-434-the-cabinet-promises-a-number-we-cannot-keep.md) | porter | done |
| P-435 | [Мова назви в замовленні](P-435-the-order-remembers-the-product-in-russian.md) | porter | done |
| P-436 | [Жоден лист ще не виходив назовні](P-436-no-letter-has-ever-left-the-machine.md) | porter | done |
| P-437 | [Розгортання не описане](P-437-nothing-says-how-this-gets-deployed.md) | porter | done |
| P-438 | [README описує інший проєкт](P-438-the-readme-describes-another-project.md) | porter | done |
| P-439 | [Невдале надсилання викриває адресу](P-439-a-failed-send-reveals-the-address.md) | porter | done |
| P-440 | [Обгортка листа не перекладена](P-440-the-letter-wrapper-is-not-translated.md) | porter | done |
| P-441 | [Сторож міграцій і продакшн](P-441-the-migration-guard-and-production.md) | porter | done |
| P-442 | [Довіра до проксі не налаштована](P-442-no-trust-in-the-proxy.md) | porter | done |
| P-443 | [Знімок продакшну застарів](P-443-the-production-snapshot-is-a-month-old.md) | legacy-scout | done |
| P-444 | [Резервних копій немає](P-444-nobody-will-back-us-up.md) | porter | done |
| P-445 | [Що лишилось від SEO продакшну](P-445-what-is-left-of-production-seo.md) | legacy-scout | done |
| P-446 | [Вигляд картки товару](P-446-the-product-card-cannot-be-looked-at.md) | porter | done |
| P-447 | [Купівля б/у у вітрині](P-447-the-storefront-cannot-sell.md) | porter | done |
| P-448 | [Картка соцмереж за продакшном](P-448-the-social-card-follows-production.md) | porter | done |
| P-449 | [Одночасні заявки падають](P-449-two-at-once-and-one-sees-an-error.md) | porter | done |
| P-450 | [Ціна оренди за згином](P-450-the-rental-price-sits-below-the-fold.md) | porter | done |
| P-451 | [Вітрина без меню каталогу](P-451-the-storefront-has-no-catalogue-menu.md) | porter | done |
| P-452 | [Лого, значки і кольори](P-452-the-storefront-does-not-look-like-the-shop.md) | porter | done |
| P-453 | [Пошук по вітрині](P-453-nothing-can-be-found-on-the-storefront.md) | porter | done |
| P-454 | [Правила дат оренди](P-454-the-rental-date-rules-were-never-ported.md) | porter | done |
| P-455 | [Дати не вводити двічі](P-455-the-dates-must-be-typed-again-for-every-product.md) | porter | done |
| P-456 | [Таблиця цін на головній](P-456-the-price-table-is-missing-from-the-home-page.md) | porter | done |
| P-457 | [Плавучий тест у збірці](P-457-the-green-suite-is-not-always-green.md) | porter | done |
| P-458 | [Хлібні крихти](P-458-the-visitor-cannot-see-where-he-is.md) | porter | done |
| P-459 | [Порядок блоків картки товару](P-459-the-product-page-is-a-third-specification-table.md) | porter | done |
| P-460 | [Фільтри по характеристиках](P-460-nothing-can-be-filtered-in-a-category.md) | porter | done |
| P-461 | [Прощення діри в livewire](P-461-a-waiver-that-could-outlive-its-reason.md) | porter | done |
| P-462 | [Категорія ремонту без зображення](P-462-the-repair-category-was-created-anew.md) | porter | done |
| P-463 | [Суцільний шлях замовлення](P-463-the-seam-between-the-two-halves.md) | porter | done |
| P-464 | [Застава не від тієї ціни](P-464-the-deposit-is-taken-from-the-wrong-price.md) | porter | done |
| P-465 | [Типографіка вітрини](P-465-the-typography-of-the-storefront.md) | porter | done |
| P-466 | [«Актуальна назва» майже скрізь](P-466-the-card-says-renamed-about-almost-every-line.md) | porter | done |
| P-467 | [Застава в плитці без суми](P-467-the-list-tile-does-not-say-how-much-money.md) | porter | done |
| P-468 | [Рядок замовлення без назви](P-468-the-line-has-no-name-that-legacy-still-holds.md) | porter | done |
| P-469 | [Вітрина пласка](P-469-the-storefront-separates-nothing.md) | porter | done |
| P-470 | [Розділ списком, не сіткою](P-470-a-category-is-a-list-of-rows.md) | porter | done |
| P-471 | [Застава російською з українськими документами](P-471-the-russian-page-asks-for-ukrainian-documents.md) | porter | done |
| P-472 | [Звʼязок рядка за артикулом](P-472-bind-the-line-by-its-sku.md) | porter | done |
| P-473 | [Зайві підкреслення](P-473-underlines-where-they-say-nothing.md) | porter | done |
| P-474 | [Інші три строки в рядку](P-474-the-row-shows-the-wrong-three-tiers.md) | porter | done |
| P-475 | [Фото в рядку завелика коробка](P-475-the-row-photo-sits-in-a-square-box.md) | porter | done |
| P-476 | [Креслення у лупі](P-476-the-drawing-already-opens.md) | porter | done |
| P-477 | [Застава трьома рядками](P-477-the-deposit-in-three-lines-with-sums.md) | porter | done |
| P-478 | [Застава на товарі, який не орендують](P-478-a-thing-that-is-sold-shows-a-deposit.md) | porter | done |
| P-479 | [Вкладки на картці товару](P-479-the-tabs-nobody-requires.md) | porter | done |
| P-480 | [Блок порівняння](P-480-the-comparison-block-stayed-named.md) | porter | done |
| P-481 | [Порожня кнопка завелика](P-481-an-empty-section-button-is-as-tall.md) | porter | done |
| P-482 | [Кошик бере неорендне](P-482-the-cart-takes-what-is-not-rented.md) | porter | done |
| P-483 | [Нове не продається](P-483-new-is-not-for-sale.md) | porter | done |
| P-484 | [Аналіз stocksync](P-484-porting-the-stock-sync.md) | — | done |
| P-485 | [Схема stocksync](P-485-the-schema-of-the-stock-sync.md) | porter | done |
| P-486 | [Читачі прайсів](P-486-reading-a-suppliers-price-list.md) | porter | done |
| P-487 | [Джерела прайсів](P-487-where-the-price-list-comes-from.md) | porter | done |
| P-488 | [Зіставлення прайсу](P-488-matching-a-price-row-to-our-variant.md) | porter | done |
| P-489 | [Пробний прогін](P-489-the-dry-run-and-its-report.md) | porter | done |
| P-490 | [Застосування stocksync](P-490-applying-the-sync-to-the-catalogue.md) | porter | done |
| P-491 | [Сторож міряє не кнопку](P-491-the-guard-measures-the-grid-cell.md) | porter | done |
| P-492 | [Одна застава](P-492-one-deposit-for-the-whole-shop.md) | porter | done |
| P-493 | [Кошик по продакшну](P-493-the-cart-follows-production.md) | porter | done |
| P-494 | [Оренда без вибору варіанта](P-494-renting-without-choosing-a-variant.md) | porter | done |
| P-495 | [Час тестів на екрані](P-495-the-measured-test-time-on-the-screen.md) | porter | done |
| P-496 | [Швидкість збірки](P-496-three-levers-on-the-suite.md) | porter | done |
| P-497 | [Дамп схеми](P-497-the-schema-dump-against-the-ddl-queue.md) | porter | done |
| P-498 | [Розклад за тривалістю](P-498-scheduling-the-suite-by-duration.md) | porter | done |
| P-499 | [Покинуті бази](P-499-the-leftover-databases.md) | porter | done |
| P-500 | [Ізоляція на розкладі](P-500-isolation-rests-on-the-schedule.md) | porter | done |
| P-501 | [Глава про оптимізацію](P-501-the-chapter-on-the-suite.md) | porter | done |
| P-502 | [Зміст сторінки](P-502-a-table-of-contents.md) | porter | done |
| P-503 | [Кеш таблиць](P-503-the-table-cache-of-the-test-server.md) | porter | done |
| P-504 | [Кеш таблиць на 4000](P-504-the-table-cache-goes-to-four-thousand.md) | porter | done |
| P-505 | [Дошка і правило 23](P-505-the-board-writes-while-one-card-is-unexplained.md) | porter | done |
| P-506 | [Примітка перевідкриття окремо](P-506-the-reopen-note-moves-into-a-field-of-its-own.md) | porter | done |
| P-507 | [Один перелік купівлі](P-507-one-list-of-variants-with-one-buy-button.md) | porter | done |
| P-508 | [Калькулятор як картка](P-508-the-rental-block-becomes-a-card.md) | porter | done |
| P-509 | [Відмова на зміну кількості](P-509-the-quantity-refusal-names-the-quantity.md) | porter | done |
| P-510 | [Денні звіти](P-510-the-daily-report-and-its-instrument.md) | porter | done |
| P-511 | [Журнал прогонів](P-511-the-run-log-names-the-test-that-fell.md) | porter | done |
| P-512 | [Залежності](P-512-the-library-we-already-use-is-declared.md) | porter | done |
| P-513 | [Читачі прайсів](P-513-three-hundred-and-seventy-seven-lines-the-suite-never-runs.md) | porter | done |
| P-514 | [Профілі постачальників](P-514-the-legacy-presets-move-in-without-their-passwords.md) | porter | done |
| P-515 | [Команди](P-515-one-word-one-meaning.md) | porter | done |
| P-516 | [Профілі постачальників](P-516-the-credentials-are-entered-where-the-refusal-points.md) | porter | done |
| P-517 | [Синхронізація залишків](P-517-the-run-leaves-a-trace-and-counts-what-landed.md) | porter | done |
| P-518 | [Прокат](P-518-the-rental-choice-comes-from-the-park.md) | porter | done |
| P-519 | [Сторінка товару](P-519-the-characteristics-live-in-the-tab.md) | porter | done |
| P-520 | [Профіль постачальника — уся форма](P-520-the-supplier-profile-is-ported-as-it-is.md) | porter | done |
| P-521 | [Опис решти екранів модуля складу](P-521-the-other-five-tabs-of-the-module.md) | legacy-scout | done |
| P-522 | [Слід воріт у журналі прогонів](P-522-the-gate-says-green-only-on-the-screen.md) | porter | done |
| P-523 | [Журнал змін доступів постачальника](P-523-changing-someone-elses-password-leaves-a-record.md) | porter | done |
| P-524 | [Опис модуля складу переміряти](P-524-the-stocksync-document-fell-behind.md) | legacy-scout | done |
| P-525 | [Спільний ключ оновлює всі варіанти](P-525-a-shared-key-updates-every-variant.md) | porter | done |
| P-526 | [Залишок постачальника не стирає магазинний](P-526-the-supplier-number-does-not-eat-the-shop.md) | porter | review |
| P-527 | [Звірка знає, що належить синхронізації](P-527-the-reconcile-knows-what-the-sync-owns.md) | porter | review |
| P-528 | [Стиль під воротами](P-528-the-style-comes-under-the-gate.md) | porter | done |
| P-529 | [Тест не пише у робоче дерево](P-529-the-daily-report-turns-up-mid-gate.md) | porter | done |
| P-530 | [Перевірка джерела відповідає вголос](P-530-the-source-check-answers-out-loud.md) | porter | done |
| P-531 | [Назви методів не їдуть у розмітці](P-531-the-method-names-wait-to-be-opened.md) | porter | done |
| P-532 | [Порт лишається в надрукованій адресі](P-532-a-printed-url-keeps-its-port.md) | porter | done |
| P-533 | [Дорожню карту переміряти](P-533-the-roadmap-is-measured-again.md) | legacy-scout | done |
| P-534 | [Прогони на екрані](P-534-the-runs-get-a-screen.md) | porter | done |
| P-535 | [Слід про доступи переживає профіль](P-535-the-trace-outlives-the-profile.md) | porter | review |
| P-536 | [Без дати повернення сторінку не залишають](P-536-without-a-return-date-you-stay.md) | porter | done |
| P-537 | [Блоки калькулятора не злипаються](P-537-the-calculator-blocks-do-not-stick.md) | porter | done |
| P-538 | [Одиниця парку називає свій варіант](P-538-a-unit-names-its-variant.md) | porter | review |
| P-539 | [Видно, у кого парк порожній](P-539-the-empty-park-is-visible.md) | porter | done |
| P-540 | [Мертвий розмір із рядка замовлення](P-540-the-dead-size-of-an-order-line.md) | porter | done |
| P-541 | [Вибір варіанта розрізняє варіанти](P-541-the-variant-select-tells-them-apart.md) | porter | done |
| P-542 | [Рядок замовлення каже, на що посилається](P-542-an-order-line-says-what-it-points-at.md) | porter | review |
| P-543 | [Побажання клієнта видно при видачі](P-543-the-wish-is-visible-at-issuance.md) | porter | review |
| P-544 | [Розмір із картки одиниці прибрати](P-544-the-size-note-goes.md) | porter | done |
| P-545 | [Єдиний варіант не треба вибирати](P-545-a-single-variant-selects-itself.md) | porter | done |
| P-546 | [Нуль зіставлень gorgany пояснено](P-546-the-gorgany-zero-explained.md) | ревізор | done |
| P-547 | [Видно, яким б/в бракує української](P-547-the-used-variants-without-ukrainian.md) | porter | done |
| P-548 | [Знак із чинного сайту](P-548-the-mark-of-the-live-site.md) | porter | done |
| P-549 | [Шапка каже умови прокату](P-549-the-header-says-the-terms.md) | porter | done |
| P-550 | [Текстові сторінки в адмінці](P-550-the-static-pages-in-the-admin.md) | porter | done |
| P-551 | [Правка одиниці лишає запис](P-551-editing-a-unit-leaves-a-record.md) | porter | done |
| P-552 | [Відставання дампа схеми](P-552-the-schema-dump-asks-for-its-update.md) | porter | done |
| P-553 | [Чужа робота видно до прогону](P-553-the-gate-says-early.md) | porter | done |
| P-554 | [Порядок шапки](P-554-the-order-of-the-header.md) | porter | done |
| P-555 | [Резерв і доведення відновленням](P-555-the-backup-proves-itself.md) | porter | review |
| P-556 | [Безіменний варіант не стає вибором](P-556-a-nameless-variant-is-no-answer.md) | porter | review |
| P-557 | [Посилання без риски](P-557-no-underlines-anywhere.md) | porter | done |
| P-558 | [Смуга розділів як на чинному](P-558-the-section-bar-as-on-the-live-site.md) | porter | done |
| P-559 | [Відсутній резерв каже про себе](P-559-a-missing-backup-says-so.md) | porter | review |
| P-560 | [Після «Показати» видно результат](P-560-after-show-you-see-the-result.md) | porter | done |
| P-561 | [Порівняння під списком](P-561-the-comparison-under-the-list.md) | porter | done |
| P-562 | [Таблиця цін на телефоні](P-562-the-price-table-on-a-phone.md) | porter | done |
| P-563 | [Кошик праворуч на телефоні](P-563-the-cart-right-on-a-phone.md) | porter | done |
| P-564 | [Ворота не стають на чужі бази](P-564-two-gates-one-prefix.md) | porter | done |
| P-565 | [Тестова база не на робочому сервері](P-565-no-test-database-on-the-working-server.md) | porter | done |
| P-566 | [Опис категорії й порівняння](P-566-the-description-and-the-comparison.md) | porter | скасовано |
| P-567 | [Шість давніх браузерних падінь](P-567-six-old-browser-failures.md) | porter | done |
| P-568 | [Стеля з'єднань тестової бази](P-568-the-connection-ceiling.md) | porter | done |
| P-569 | [Правила полів дат із легасі](P-569-the-return-before-the-pickup.md) | porter | done |
| P-570 | [Вибір лише з парку](P-570-the-choice-comes-only-from-the-park.md) | porter | done |
| P-571 | [Коментар тесту фільтрів](P-571-the-filter-comment-outlived-the-swap.md) | porter | done |
| P-572 | [Звіт резерву — ручний диск](P-572-the-daily-report-watches-the-manual-disk.md) | porter | review |
| P-573 | [Обраний варіант у замовленні](P-573-the-chosen-variant-is-visible-to-the-manager.md) | porter | review |
| P-574 | [«Що лишилось» лише до видачі](P-574-what-is-left-is-only-before-issuance.md) | porter | review |
| P-576 | [Смуга каталогу — риска й ширина](P-576-the-catalogue-bar-underline-and-width.md) | porter | скасовано |
| P-577 | [Застава в таблиці на телефоні](P-577-the-deposit-column-on-a-phone.md) | porter | done |
| P-578 | [Модалка порядку дат](P-578-the-wrong-date-order-modal.md) | porter | done |
| P-579 | [Безіменні варіанти видно](P-579-a-variant-nameless-in-any-language.md) | porter | done |
| P-580 | [Рамка й фон сторінки](P-580-the-page-frame-and-background-like-legacy.md) | porter | done |
| P-581 | [Смуга каталогу — кольори легасі](P-581-the-catalogue-bar-colours-of-legacy.md) | porter | done |
| P-582 | [Hover-підменю смуги](P-582-the-hover-submenu-of-the-catalogue-bar.md) | porter | done |
| P-583 | [Верхня смужка інфо-лінків](P-583-the-top-strip-of-info-links.md) | porter | done |
| P-584 | [Футер як легасі](P-584-the-footer-like-legacy.md) | porter | done |
| P-585 | [Розробка — акордеон і вкладений зміст](P-585-the-development-page-accordion-and-nested-contents.md) | porter | done |
| P-587 | [Журнал прогонів відстав](P-587-the-run-journal-export-goes-stale-in-silence.md) | porter | done |
| P-588 | [Диск резерву в документації](P-588-the-manual-backup-disk-has-no-page.md) | porter | done |
| P-586 | [Діаграма динаміки](P-586-the-dynamics-chart-on-the-development-page.md) | porter | done |
| P-589 | [Нижня панель вітрини](P-589-the-storefront-sticky-bottom-bar.md) | porter | done |
| P-590 | [Переглянуті товари](P-590-recently-viewed-products.md) | porter | done |
| P-591 | [Список вибраного](P-591-a-favourites-list-for-the-shopper.md) | porter | done |
| P-592 | [Порівняння товарів](P-592-comparing-products-side-by-side.md) | porter | done |
| P-593 | [Додавання лишає на сторінці](P-593-add-to-cart-stays-on-the-page-and-flies.md) | porter | done |
| P-594 | [Калькулятор підсвічує помилки](P-594-the-calculator-highlights-its-errors.md) | porter | done |
| P-595 | [Кнопка не затуляє назву](P-595-the-list-toggle-covers-the-product-name.md) | porter | done |
| P-596 | [Ціни рядками в порівнянні](P-596-prices-compare-as-rows.md) | porter | done |
| P-597 | [Набір інфо-сторінок в адмінці](P-597-the-info-pages-set-is-managed-in-the-admin.md) | porter | done |
| P-598 | [Мобільний каталог акордеоном](P-598-the-mobile-catalogue-is-an-accordion-like-legacy.md) | porter | done |
| P-599 | [Браузерна збірка червона](P-599-the-browser-suite-is-red-after-the-bottom-bar.md) | porter | done |
| P-600 | [Лінк у summary прибрати](P-600-the-catalogue-summary-holds-no-link.md) | porter | done |
| P-601 | [Мобільний кошик без скролу](P-601-the-mobile-cart-reads-without-a-sideways-scroll.md) | porter | done |
| P-602 | [Мобільний каталог угорі, один](P-602-the-mobile-catalogue-is-one-accordion-at-the-top.md) | porter | done |
| P-603 | [Вибірковий чекаут](P-603-the-cart-checks-out-only-the-ticked-lines.md) | porter | done |
| P-604 | [Поділитися кошиком](P-604-the-whole-cart-is-shared-by-a-link.md) | porter | done |
| P-605 | [Оформлення мінімалістичне](P-605-the-checkout-is-minimalist-on-the-phone.md) | porter | done |
| P-606 | [Кількість без перезавантаження](P-606-the-quantity-changes-without-a-reload.md) | porter | done |
| P-607 | [Рядок кошика читається](P-607-the-cart-line-reads-as-one-card.md) | porter | done |
| P-608 | [Заголовок не під смугою](P-608-the-page-heading-is-not-pinned-to-the-bar.md) | porter | done |
| P-609 | [Колещатко не зміщує крокер](P-609-the-spinner-does-not-shove-the-stepper.md) | porter | done |
| P-610 | [Прибрати підказку купівлі](P-610-the-buy-section-drops-its-hint.md) | porter | done |
| P-611 | [Іконка розшарення](P-611-the-share-button-shows-an-icon.md) | porter | done |
| P-612 | [Видалення без перезавантаження](P-612-removing-a-line-does-not-reload.md) | porter | done |
| P-613 | [Шапка упорядкована](P-613-the-header-messengers-become-icons.md) | porter | done |
| P-614 | [Кількість нових у купівлі](P-614-new-goods-buy-a-quantity.md) | porter | done |
| P-615 | [Розшарення: шторка і копія](P-615-share-opens-the-native-sheet-and-copy-really-copies.md) | porter | done |
| P-616 | [Розділити кількість і суму](P-616-the-bar-splits-count-from-sum.md) | porter | done |
| P-617 | [Месенджери у фірмових кольорах](P-617-messengers-in-brand-colours.md) | porter | done |
| P-618 | [Кошик у новому дизайні](P-618-the-cart-wears-the-new-design.md) | porter | скасовано |
| P-619 | [Головна у дизайні solar](P-619-the-home-page-wears-the-solar-design.md) | porter | done |
| P-620 | [Категорія: каркас solar](P-620-the-category-page-shell-in-solar.md) | porter | done |
| P-621 | [Фільтр категорії](P-621-the-category-filter.md) | porter | done |
| P-622 | [Категорія: товари й дії](P-622-category-products-tariffs-favourites-comparison.md) | porter | done |
| P-623 | [Товар: каркас і деталі](P-623-the-product-page-shell-gallery-details.md) | porter | done |
| P-624 | [Калькулятор прокату](P-624-the-rental-calculator.md) | porter | done |
| P-625 | [Товар: купівля й дії](P-625-buy-used-new-favourites-comparison.md) | porter | done |
| P-626 | [Кошик solar: каркас](P-626-the-solar-cart-shell.md) | porter | done |
| P-627 | [Кошик solar: адаптер](P-627-the-cart-adapter-select-share-undo.md) | porter | done |
| P-628 | [Кошик: редагування дат](P-628-inline-date-editing-in-the-cart.md) | porter | done |
| P-629 | [Головна під v3](P-629-home-to-v3.md) | porter | done |
| P-630 | [v3-каркас на інші сторінки](P-630-propagate-v3-chrome.md) | porter | done |
| P-631 | [Блог: featured-фото](P-631-blog-featured-image.md) | porter | done |
| P-632 | [Каталог: іконки в сайдбарі](P-632-catalogue-icons-in-the-sidebar.md) | porter | done |
| P-633 | [Каталог: випадаюче меню в шапці](P-633-catalogue-dropdown-nav.md) | porter | done |
| P-634 | [Головна: блок категорій](P-634-homepage-category-toggle.md) | porter | done |
| P-635 | [Вітрина: аудит стрілок](P-635-arrow-audit.md) | porter | done |
| P-636 | [Solar: фокус полів і маска дати](P-636-form-focus-and-date-overlap.md) | porter | done |
| P-637 | [Футер: фон-ландшафт](P-637-footer-landscape-background.md) | porter | done |
| P-638 | [Блог: редактор статей](P-638-blog-article-editor.md) | porter | done |
| P-639 | [Адмінка: компактні розкладки](P-639-admin-compact-layouts.md) | porter | done |
| P-640 | [Опис категорії на повну ширину](P-640-category-description-full-width.md) | porter | done |
| P-641 | [Зазор заголовок↔сітка (support)](P-641-support-heading-grid-gap.md) | porter | done |
| P-642 | [Авто-іконки категорій](P-642-auto-assign-category-icons.md) | porter | done |
| P-643 | [Своя іконка категорії (upload)](P-643-custom-category-icon-upload.md) | porter | done |
| P-644 | [Блог+інтро під товари](P-644-move-blog-and-intro-below-products.md) | porter | done |
| P-645 | [Патерни знімка: форма й жирне](P-645-snapshot-patterns-form-and-bold.md) | porter | review |
| P-646 | [Не дублювати значення варіанта](P-646-variant-value-duplicates-own-on-the-product-page.md) | porter | done |
| P-647 | [Поле дати: відступ тексту](P-647-storefront-date-field-label-touches-the-border.md) | porter | done |
| P-648 | [Крихти по верху рамки](P-648-the-trail-aligns-to-the-top-of-the-catalogue-frame.md) | porter | done |
| P-649 | [Блог: більші мініатюри](P-649-the-blog-thumbnails-are-bigger.md) | porter | done |
| P-650 | [Меню: більший шрифт](P-650-the-solar-catalogue-menu-font-is-bigger.md) | porter | done |
| P-651 | [Крихти: прибрати останню](P-651-the-last-breadcrumb-duplicates-the-h1.md) | porter | done |
| P-652 | [Характеристики: укр переклади](P-652-ukrainian-for-type-names-and-option-values.md) | porter | done |
| P-653 | [Блог: фото на всю ширину](P-653-blog-photo-full-width-of-the-block.md) | porter | done |
| P-654 | [Меню: лише повні назви](P-654-drop-category-short-names-full-names-in-menu.md) | porter | done |
| P-655 | [Вкладка «Комплектація»](P-655-komplektatsiya-tab-with-own-field.md) | porter | review |
| P-656 | [Постачальник: компактна форма](P-656-supplier-edit-compact-layout.md) | porter | review |
| P-657 | [CSS вітрини: кілька файлів](P-657-split-storefront-css-into-plain-files.md) | porter | review |
| P-658 | [Прогін: обнулені рядки з назвою](P-658-zeroed-run-rows-name-the-product.md) | porter | review |
| P-659 | [Прогін: обнулений рядок без номера](P-659-zeroed-row-number-dash.md) | porter | review |
| P-660 | [Завантажувач: CSRF при form-вході](P-660-fetcher-form-login-csrf.md) | porter | review |
| P-661 | [Наявність: режим за фразою](P-661-stock-phrase-marker-mode.md) | porter | review |
| P-662 | [Товар на базі наявного](P-662-clone-catalogue-product.md) | porter | review |
| P-663 | [Клон переносить тариф](P-663-clone-copies-tariff.md) | porter | review |
| P-664 | [Тариф із сусіднього товару](P-664-copy-tariff-from-product.md) | porter | review |
| P-665 | [Сходинки тарифу компактно](P-665-compact-tariff-tiers.md) | porter | review |
| P-666 | [«Клонувати» в каталозі](P-666-clone-action-in-catalogue-rename.md) | porter | review |
| P-667 | [Товар із рядка постачальника](P-667-create-product-from-unmatched-row.md) | porter | review |
| P-668 | [Додаткові категорії у формі товару](P-668-additional-categories-on-product-form.md) | porter | review |
| P-669 | [Оновлення вразливих залежностей](P-669-update-vulnerable-dependencies.md) | porter | review |
| P-670 | [Адмінка — назви українською](P-670-admin-labels-uk-first.md) | porter | review |
| P-671 | [Конфіг локалей](P-671-locale-set-config.md) | porter | review |
| P-672 | [Мова адмінки — вибір](P-672-admin-ui-language-switch.md) | porter | review |
| P-673 | [Підписи адмінки en/de](P-673-admin-labels-en-de.md) | porter | done |
| P-674 | [Редагування контенту de/en](P-674-content-editing-de-en.md) | porter | done |
| P-675 | [Що не перекладено de/en](P-675-untranslated-screen-de-en.md) | porter | done |
| P-676 | [Маршрути /de/ /en/](P-676-storefront-routes-de-en.md) | porter | done |
| P-677 | [SEO 4 мови](P-677-seo-four-languages.md) | porter | done |
| P-678 | [Переклад de/en — пілот](P-678-translate-de-en-pilot.md) | основна сесія | done |
| P-679 | [«Додаткові категорії» під «Категорія»](P-679-rename-and-reposition-extra-categories.md) | porter | done |
| P-680 | [i18n адмінки — решта рядків](P-680-admin-i18n-remaining-strings.md) | porter | done |
| P-681 | [Збагачення Tramp — джерело даних](P-681-tramp-enrich-source-research.md) | porter | done |
| P-682 | [Збагачення чернетки Tramp](P-682-tramp-enrich-draft-photos-attrs.md) | porter | done |
| P-683 | [i18n адмінки — залишки журналів і винятків](P-683-admin-i18n-journal-and-exception-leftovers.md) | porter | review |
| P-684 | [Пошук у прогоні постачальника](P-684-stocksync-run-rows-search.md) | porter | review |
| P-685 | [Денні числа завмерли](P-685-daily-numbers-stale.md) | porter | review |
| P-686 | [Мапінг характеристик постачальника](P-686-tramp-write-attributes.md) | porter | review |
| P-687 | [Унікальний опис товару постачальника](P-687-supplier-product-unique-description.md) | основна сесія | review |
| P-688 | [Характеристики постачальника у товар](P-688-supplier-attribute-values-into-product.md) | porter | todo |

## Порядок роботи

1. Планування: людина формулює мету, Claude готує варіанти й декомпозицію, людина обирає.
2. Постановка: картка заповнюється до кінця, включно з критеріями приймання.
3. Виконання: агент працює в межах картки.
4. Ревʼю: перевіряється структура й відповідність ADR, а не кожен рядок.
5. Ретро: правки в шаблон картки, `CLAUDE.md` або промпт агента.
