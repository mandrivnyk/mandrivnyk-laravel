# Латки в ядрі Shop-Script

Дослідження виконав `legacy-scout` за карткою `docs/tasks/R-04-core-patches.md`; звірено власником
2026-09-23, правки рев'ю внесено. Матеріал — `../legacy-data/core-diff/all-core-patches.diff`
(1095 рядків, порівняння з еталоном Shop-Script 7.5.1). Шляхи нижче відносно
`../legacy/prokat/wa-apps/shop/lib/`, якщо не вказано інше.

Діф зачіпає 32 файли, **змістовно змінено 31**: `actions/product/shopProduct.action.php` відрізняється
лише двома порожніми рядками (#8 у таблиці).

Класифікація — за чотирма групами картки: **поведінка**, яку треба відтворити; **сумісність**
із PHP 7.4 чи середовищем; **косметика й локалізація**; **незрозуміло**. Де призначення не видно
з коду, так і написано: правдоподібна реконструкція гірша за чесне «не зрозуміло».

## 1. `classes/shopProductsCollection.class.php` — двофазна вибірка (найбільша латка)

**Підтверджено**: у прочитаних гілках склад і порядок результату не змінюються.

- Диспетчер: `fetch()`, `shopProductsCollection.class.php:1500` — `if ($this->canUseTwoPhaseProductFetch($fields)) {...} else {/* оригінальний однозапитовий шлях */}`. Оригінальний шлях лишився недоторканим (diff:743-778 — лише реструктуризація в `if/else`, `WHERE` не змінено).
- `canUseTwoPhaseProductFetch()` (`:1291`, diff:570-621) вмикає двофазність лише коли: немає `HAVING`; є рівно один `JOIN` (для негрупованого випадку) з однієї з чотирьох таблиць (`shop_product_related`, `shop_category_products`, `shop_product_tags`, `shop_set_products`) і `WHERE` прив'язує його до **єдиного конкретного значення** (одне `category_id=N`/`tag_id=N`/`set_id='x'`, або `product_id=N AND type='x'` для `shop_product_related`) — тобто JOIN гарантовано дає рівно один рядок на товар, і `DISTINCT` у другій фазі структурно не потрібен.
  - Виняток — `shop_category_products` з `IN (...)` кількох категорій: структурної гарантії немає, тому код робить **живий SQL-запит** `multiCategoryRelationsAreUnique()` (`:1344`, diff:623-640): `GROUP BY cp.product_id HAVING COUNT(*) > 1` і вмикає двофазність, лише якщо жоден товар не потрапляє у дві категорії з фільтра одночасно. Це перевірка під час запиту, не статична гарантія — коректна, але додає ще один `SELECT`.
- Групований випадок (`group_by === 'p.id'` і поле `skus_filtered`, приєднані лише `shop_product_skus`/`shop_product_features`) перевіряється окремо `canUseGroupedSkuProductFetch()` (`:1363`, diff:642-657) і йде у `fetchGroupedSkuProductsInPhases()` (`:1380`, diff:659-704).

**`fetchGroupedSkuProductsInPhases` (найризикованіше місце):**
- Фаза 1 (`id_sql`) бере `p.id` + усі допоміжні агреговані поля з `$this->fields` (сортування за ціною SKU, `drop_out_of_stock` тощо), **крім** `skus_filtered` (`GROUP_CONCAT(DISTINCT ps1.id)`), з тим самим `GROUP BY`/`ORDER BY`/`LIMIT`, що й в оригіналі — тому і склад, і порядок сторінки результатів ідентичні оригіналу.
- Фаза 2 (`SELECT p.* ... WHERE p.id IN (...)`) довантажує широкі рядки без сортування; порядок відновлюється за `$product_ids` з фази 1.
- `sku_ids` для товару перераховується окремим `SELECT DISTINCT product_id, sku_id ... WHERE (те саме from_and_where) AND p.id IN (...)` замість `GROUP_CONCAT(DISTINCT ps1.id)`. Це **не той самий SQL**, порядок id у рядку може відрізнятися від оригінального `GROUP_CONCAT`, але всі споживачі (`shopProductsCollection.class.php:1829-1848`) лише роблять `explode(',', ...)`, зливають у масив і передають як `WHERE id IN (...)` у `shopProductSkusModel::getByField`. Позиційно порядок ніде не інтерпретується — функціонально еквівалентно. `ps1` — правильний alias: `addJoin()` (`:2513-2562`) генерує alias `ps` + лічильник, тож перший (і єдиний дозволений цим шляхом) join `shop_product_skus` завжди отримує `ps1` — те саме, що `getFields()` очікує в `GROUP_CONCAT(DISTINCT ps1.id)` (`:1039`).
- `DISTINCT` у другій фазі відсутній для групованого випадку — в оригіналі його теж немає (`$distinct = $this->joins && !$this->group_by ? ...`, `group_by` тут завжди truthy).

**`fetchProductsInTwoPhases` (негрупований випадок, `:1434`, diff:713-737):** `id_sql` без `DISTINCT`, що безпечно лише завдяки гарантії унікальності з `canUseTwoPhaseProductFetch`, описаній вище.

**Висновок питання 1**: у прочитаних гілках результат (склад і порядок) не змінюється. Єдиний елемент, що тримається не на структурі, а на перевірці під час запиту, — множинні `category_id IN (...)`.

**Окрема знахідка в тому ж файлі** (не про двофазність): `upsellingPrepare()`, diff:548-557, `:699` — `continue;` → `continue 2;` всередині `switch` у `foreach`. У PHP `continue` у `switch` діє як `break`, тож в оригіналі за відсутньої фічі (`!$v`) код продовжував виконання з порожнім `$v`, рахуючи `$min`/`$max` від null і додаючи хибні умови в `WHERE` для блоку «з цим також купують». Це виправлення бага самого Shop-Script, не інтеграція прокату.

## 2. Три латки інтеграції прокату — що загубиться при перенесенні лише плагіна

**`classes/checkout/shopCheckoutShipping.class.php`** (diff:214-347, код `:1-30`, `:140-190`, `:246-301`, `:307-346`):
- `workupShippingMethod()` (diff:238-245): додає `$m['nova_poshta']` (перевірка `shopProkatNovaPoshta::isMethod()`), `np_address`, `np_selection` — без цього шаблон кроку доставки не отримає даних для вибору міста й відділення Нової Пошти.
- `getPlugins()` (diff:227-236): `if (class_exists('shopProkatPlugin')) { $methods = shopProkatPlugin::filterShippingMethods($methods); }` — сезонне вимкнення самовивозу/доставки для всієї вітрини (`shopProkat.plugin.php:587-619`, делегує в `shopProkatFulfillmentPolicy`). Плагін сам цього виклику не робить, він живе лише в ядрі: без латки список способів доставки ніколи не фільтрується.
- `getShippingErrors()` + новий `restoreConfirmationShipping()` (diff:249-301): якщо на кроці підтвердження сесійні дані доставки втрачені (`shipping`/`rate_id`), метод відновлює вибір із POST (`shipping_id`+`rate_id`), перевіряє доступність плагіна й перераховує ставку через `getRate()` з урахуванням `isFreeShipping()`. Без цього чекаут падає з «Shipping option is not defined» на кроці підтвердження, хоча вибір зроблено.
- `execute()` (diff:307-346): якщо форму адреси на кроці підтвердження не надіслано повторно (`!waRequest::post('customer_'.$shipping_id)`), для методу Нової Пошти код однаково вимагає збереженого в сесії підтвердженого `shipping_id` і викликає `shopProkatNovaPoshta::validate()` (`shopProkatNovaPoshta.class.php:75-92`) — живий запит до довідника НП, що звіряє надіслані `ref`/назви міста й відділення. Без латки ця перевірка не виконується.
- `display()` (diff:219) також викликає `mylangHelper::shipping($methods)` — це **не прокат**, а окремий застосунок `wa-apps/mylang` (мультимовність), що перекладає назву/опис методу доставки (`mylangHelper.class.php:122-150`). Див. «Поза межами картки».

**`classes/shopNotifications.class.php`** (diff:391-527, код `:117-150`, `:432-502`, `:504-530`):
- Явно підвантажує `shopProkatOrderItemsModel` (коментар у коді пояснює: автозавантажувач Webasyst не бачить модель плагіна під PHP-FPM) і прикріплює дані оренди (період, застава тощо) до кожної позиції в `$data['order']['items']`. Без латки шаблони листів і SMS не бачать `item.prokat.*`.
- `storefront_locale` (diff:436, 444, 459, 511): для листа/SMS клієнту перевага надається локалі вітрини замовлення, а не збереженій у контакті (коментар: «The order storefront wins over a stale locale stored on a returning contact»). `$status` перераховується під новою локаллю (diff:472-476, 519-523).
- `new waMailMessage($subject, $body, 'text/html')` (diff:490) — без явного `'text/html'` `Swift_Mime_MimePart` віддає `text/plain`, і HTML-лист приходить голим текстом. Виправлення бага (доведене коментарем у коді), не інтеграція прокату, але в тій самій латці.

**`classes/shopViewHelper.class.php`** (diff:780-838, код `:74-120`, `:146-168`, `:656-673`):
- `getSkus()` сортує `ORDER BY product_id, sort` замість `sort` (diff:786) — без цього при вибірці SKU кількох товарів одним запитом порядок перемішується між товарами.
- `prokatPickup()` (diff:794-816) — єдина точка правди для адреси самовивозу; коментар: «guarantees the shop application is booted, so the plugin class autoloads even when the caller is a site theme rather than a storefront one». Без латки тема поза вітриною магазину (напр. статичні сторінки) не дістане адреси.
- `categories()` отримав параметр `$sortPriceTable` (diff:824-834), прокинутий у `shopCategoryModel::getTree()`. Єдиний виклик із цим прапорцем — тема: `wa-data/public/shop/themes/supreme/home.html:132` (`$wa->shop->categories(0, null, false, true, null, true)`). Без латки список категорій на головній втрачає свій порядок (див. #27).

## 3–7. Класифікація файлів

| # | Файл (diff-рядки) | Група | Суть |
|---|---|---|---|
|1|`actions/coupons/shopCouponsEditor.action.php` (diff:1-10)|сумісність|`$alphabet{…}`→`$alphabet[…]`|
|2|`actions/frontend/shopFrontendCart.action.php` (diff:12-19)|косметика|додано перенос рядка в кінці файлу|
|3|`actions/frontend/shopFrontendCartAdd.controller.php` (diff:21-28)|косметика|те саме|
|4|`actions/frontend/shopFrontendCartDelete.controller.php` (diff:30-37)|косметика|те саме|
|5|`actions/frontend/shopFrontendProduct.action.php` (diff:39-97)|**поведінка**|сторінка товару ховає SKU з `available=0` або `count<=0` (`count===null` — необмежено, лишається); значення фіч звужуються до представлених видимими SKU; якщо поточний вибір приховано — перевибір `sku_id`, ціни й зображення. Не прив'язано до налаштувань прокату — діє на весь каталог. Без латки клієнт бачить і може обрати недоступні варіанти.|
|6|`actions/frontend/shopFrontendShipping.controller.php` (diff:99-111)|**незрозуміло**|звертання до `total_zalog`, якого `shopCart::total()` не повертає; яку поведінку задумували — з коду не видно. Див. «Схоже на баг».|
|7|`actions/frontend/shopFrontendTag.action.php` (diff:112-135)|**поведінка** (SEO)|title/meta description сторінки тегу під бренд Mandrivnyk («оренда у Києві»/«аренда в Киеве») двома мовами + номер сторінки пагінації; раніше — загальний `getStoreName()`. Без латки змінюються заголовки й описи сторінок тегів у видачі.|
|8|`actions/product/shopProduct.action.php` (diff:137-146)|порожня різниця|два порожні рядки, логіки немає; до 31 змістовної зміни не входить|
|9|`actions/settings/stock/shopSettingsSaveStock.controller.php` (diff:148-158)|сумісність|`$id{0}`→`$id[0]`|
|10|`actions/settings/taxes/shopSettingsTaxes.action.php` (diff:159-172)|сумісність|`{0}`→`[0]`, ×4|
|11|`classes/checkout/shopCheckoutConfirmation.class.php` (diff:174-201)|**поведінка** + сумісність|`mylangHelper::shipping()` перекладає назву й опис методу доставки на кроці підтвердження (поведінка, mylang); `(float)$order['shipping']` у підсумку — приведення типу (сумісність)|
|12|`classes/checkout/shopCheckoutContactinfo.class.php` (diff:202-212)|**поведінка**; походження — незрозуміло|`unset` полів контакту `zalog` і `bron` у формі чекауту: клієнт їх не бачить. Поля читає плагін `cashmemoir` для друку квитанції (`shopCashmemoirPluginPrintformDisplay.action.php:146`). Хто і коли їх заповнює, з коду не видно.|
|13|`classes/checkout/shopCheckoutShipping.class.php` (diff:214-347)|**поведінка**|інтеграція прокату, п. 2|
|14|`classes/search/shopStemmerEN.class.php` (diff:348-369)|сумісність|`{0}`/`{1}`/`{2}`→`[0]`/`[1]`/`[2]` у стемері Портера|
|15|`classes/shopHelper.class.php` (diff:372-389)|сумісність (виправлення ядра)|gravatar: `file_exists()` перевіряв URL, тепер — шлях у файловій системі; видно з коду|
|16|`classes/shopNotifications.class.php` (diff:391-527)|**поведінка**|інтеграція прокату, п. 2|
|17|`classes/shopOrder.class.php` (diff:528-547)|сумісність|`$k{0}`→`$k[0]` ×2|
|18|`classes/shopProductsCollection.class.php` (diff:548-778)|сумісність (продуктивність MariaDB) + **поведінка**|двофазна вибірка — п. 1, результат не змінює; `continue 2` в `upsellingPrepare()` — виправлення коректності, без нього блок «з цим також купують» отримує хибні умови|
|19|`classes/shopViewHelper.class.php` (diff:780-838)|**поведінка**|інтеграція прокату, п. 2|
|20|`config/data/promos.php` (diff:839-866)|косметика й локалізація|тексти промо-банерів|
|21|`config/hints/ru_RU.php` (diff:868-881)|косметика й локалізація|підказки адмінки для полів `product_prokat`/`product_prokat_package`|
|22|`config/site.php` (diff:883-892)|**незрозуміло**|ключ підказок редактора теми `'product.html'` → `'produc1t.html'`. Одруківка чи навмисне вимкнення підказок для шаблону — з коду не видно. На вітрину не впливає.|
|23|`layouts/shopFrontend.layout.php` (diff:894-901)|**поведінка** (mylang)|`currentLocale` = `mylangViewHelper::getCurrentLocaleForUrl()` у всі шаблони вітрини (`mylangViewHelper.class.php:177-179`)|
|24|`model/shopAbtestVariants.model.php` (diff:904-913)|сумісність|`$prev_code{$i}`→`[$i]`|
|25|`model/shopApiCourier.model.php` (diff:915-924)|сумісність|`$alphabet{…}`→`[…]`|
|26|`model/shopCartItems.model.php` (diff:926-935)|сумісність|`$check_count{0}`→`[0]`|
|27|`model/shopCategory.model.php` (diff:937-998)|**поведінка**|див. нижче|
|28|`model/shopCategoryProducts.model.php` (diff:1000-1037)|сумісність (продуктивність MariaDB)|`getByProductTwoPhase()`: id за `ORDER BY c.left_key`, потім широкі рядки за PK; коментар у коді — уникнути тимчасової таблиці на диску. Результат ідентичний одному запиту.|
|29|`model/shopOrder.model.php` (diff:1042-1050)|сумісність|alias `offset` узято в лапки: `COUNT(id) as \`offset\``; `fetchField('offset')` той самий. Лапки потрібні лише при конфлікті з ключовим словом; у якій саме версії СУБД — з коду не видно.|
|30|`model/shopProduct.model.php` (diff:1053-1069)|сумісність (продуктивність MariaDB)|викликає `getByProductTwoPhase()` замість прямого SQL; той самий набір категорій|
|31|`model/shopType.model.php` (diff:1074-1082)|сумісність|`$inc{0}`→`[0]`|
|32|`workflow/shopWorkflowCreateAction.class.php` (diff:1085-1094)|сумісність|`$stock_id{0}`→`[0]`|

Латки «сумісність» #1, 9, 10, 14, 17, 24, 25, 26, 31, 32 перевірено по діфу вдруге: кожна — лише заміна
доступу до символу рядка `{n}` на `[n]` без жодної іншої зміни. Синтаксис `{n}` застарілий у PHP 7.4
й прибраний у PHP 8.0, тож призначення видно з самої латки; у «незрозуміло» жодну не переведено.

Підсумок за групами (31 змістовний файл): поведінка — 10 (#5, 7, 11, 12, 13, 16, 18, 19, 23, 27; #18
частково), сумісність — 16, косметика й локалізація — 5, незрозуміло — 2 (#6, 22) плюс походження полів у #12.
Файли зі змішаним змістом (#11, 18) пораховано в обох групах.

### #27 `model/shopCategory.model.php` — що зламається без латки

Латка робить дві речі:

- **Сортування за `sort_price_table`.** Властивість `protected $sortPriceTable = 'sort_price_table'` і параметр `getTree(..., bool $sortPriceTable = false)`: з прапорцем дерево сортується за `sort_price_table` замість `left_key`. Прапорець передає `shopViewHelper::categories()` (#19), а його — тема на головній (`supreme/home.html:132`). **Без латки** список категорій на головній сторінці йде в порядку дерева каталогу, а не в заданому вручну. Таблиця цін прокату (`shopProkat.plugin.php:991`, `ORDER BY sort_price_table`) читає колонку власним запитом і від латки не залежить — але залежить від самої колонки, якої немає в жодному `install.php`/`db.php` (див. «Питання масштабу»).
- **Кеш повного дерева категорій на вітрині.** `getFullTree()` у фронтенді кладе результат у кеш застосунку під ключем `full_tree_<md5(fields|static_only)>`, група `categories`, TTL 3600 с. Група скидається в `clearCache()` (`model/shopCategory.model.php:194-195`). **Без латки** результат той самий, але кожен виклик іде в базу; функціонально нічого не ламається, втрачається лише навантаження. З латкою зміна категорії без виклику `clearCache()` видна на вітрині із затримкою до години; чи всі шляхи зміни його викликають — не перевірялось.

### Відповіді на питання картки

- **Q4 (моделі).** Із 8 файлів у `model/` жоден не змінює того, *що* зберігається. П'ять — сумісність синтаксису (#24, 25, 26, 29, 31). Два змінюють лише спосіб читання без впливу на результат (#28, 30). Один змінює поведінку читання (#27): сортування за недокументованою колонкою `shop_category.sort_price_table` і кеш дерева на вітрині.
- **Q5 (SEO).** #7 — title/meta сторінок тегів. Опосередковано #27 і #19: порядок категорій на головній (порядок посилань, не URL). Змін канонічних адрес чи розмітки серед 32 файлів немає.
- **Q6 (дублюється плагінами).** Нічого: ядро й плагін доповнюють одне одного (плагін надає `shopProkatPlugin`/`shopProkatNovaPoshta`/`shopProkatFulfillmentPolicy`, ядро — точки виклику). Випадків, де обидва роблять те саме, не знайдено.
- **Q7 (одноразове й довгострокове).**
  - **Обходить обмеження саме Shop-Script/MariaDB, у новій системі не потрібне:** двофазна вибірка (#18, 28, 30); 10 латок синтаксису PHP (#1, 9, 10, 14, 17, 24, 25, 26, 31, 32); #29 (alias `offset`); #15 (gravatar).
  - **Кодує поведінку, що має жити далі:** #5 (приховування недоступних SKU), #7 (SEO-тексти тегів), #11, 13, 16, 19, 23 (інтеграція прокату й mylang), #12 (поля `zalog`/`bron` приховані від клієнта), #18 (`continue 2` — якщо upselling переноситься), #21 (підказки прокату), #27 (сортування за `sort_price_table`; кеш — рішення нової системи).
  - **Незрозуміло, потребує рішення людини:** #6, #22.
  - Косметика (#2, 3, 4), порожня різниця (#8) і контент (#20) окремого рішення не потребують.

## Схоже на баг (з перевіркою на ознаки наміру)

**1. `actions/frontend/shopFrontendShipping.controller.php:8-10`** (diff:99-108) — **баг у коді, у продакшні сплячий.**
```php
$total_data = $cart->total();
$total_zalog = $total_data['total_zalog'];
$total = $total_data['total'];
```
`shopCart::total()` (`classes/shopCart.class.php:74-96`, у латки не входить) повертає `(float)`, а не масив — перевірено. Звертання до елемента масиву на float у PHP 7.4 дає `Warning: Trying to access array offset on value of type double` і `NULL`, без фатальної помилки. Отже `$total_zalog = null` і **`$total = null`**, а це значення йде в `getRates($shipping_id, $items, $address, $total)` і в `$params['total_price']`: розрахунок ставок доставки отримує `null` замість суми кошика.
- Ознаки наміру: налаштування, поля чи прапорця `zalog`/`total_zalog` немає ні в `settings.php` прокату, ні в схемі. Тест `prokat/tests/run.php:807-822` явно перевіряє відсутність `totalZalog` у списку файлів старої реалізації (включно з `shopCart.class.php`), але `shopFrontendShipping.controller.php` у цей список не входить — залишок не спійманий.
- **Чому сплячий** (заміри, `07-order-model.md`, «Доставка виявилася ручною»): усі 38 рядків `shop_plugin_settings` належать вимкненим плагінам (`novaposhta2` — 35, `pickup` — 3); увімкнені методи на `dummy` налаштувань не мають і ставок із суми не рахують. Баг оживе, щойно ввімкнуть справжній плагін доставки.

**2. `config/site.php:199`** (diff:889) — `'produc1t.html'` замість `'product.html'` у підказках редактора теми. Наслідок: підказки змінних `$product.*` для шаблону `product.html` в адмінці не показуються; на вітрину не впливає. Налаштування, коментаря чи тесту, що пояснював би зміну, немає; одруківка це чи навмисне вимкнення — не зрозуміло (#22).

**3. `classes/shopProductsCollection.class.php:699`, `upsellingPrepare()`** — описано в п. 1: латка виправляє баг самого Shop-Script (`continue` у `switch` діє як `break`). Переносити треба виправлену поведінку.

## Питання масштабу (потребують заміру)

База `prokat` у сервісі `legacy-db`; у звіт — лише агрегати.

| Питання | Таблиця.колонка / запит |
|---|---|
| Чи існує колонка `sort_price_table` і чи заповнена | `SHOW COLUMNS FROM shop_category LIKE 'sort_price_table'`; `SELECT COUNT(*), COUNT(DISTINCT sort_price_table) FROM shop_category` |
| Скільки SKU ховає #5 на сторінці товару | `shop_product_skus.available`, `.count`: `COUNT(*) WHERE available = 0 OR count <= 0` |
| Скільки контактів мають поля `zalog`/`bron` (#12) | `wa_contact_data.field IN ('zalog','bron')`, `COUNT(DISTINCT contact_id)` за полем |
| Як часто спрацьовує перевірка `multiCategoryRelationsAreUnique` (п. 1): товари в кількох категоріях | `shop_category_products.product_id`: кількість товарів із `COUNT(*) > 1` |

## Поза межами картки — для власника

1. **Окремий застосунок `wa-apps/mylang`** (мультимовність) не згаданий ні в постановці, ні в `00-prokat.md`. Його `mylangHelper`/`mylangViewHelper` викликаються з латок ядра: `classes/checkout/shopCheckoutShipping.class.php:14`, `classes/checkout/shopCheckoutConfirmation.class.php` (diff:180-188), `layouts/shopFrontend.layout.php:33`; плагін прокату також викликає `mylangViewHelper::categories()` (`shopProkat.plugin.php:992`). Чи потрібна окрема картка на розбір — рішення власника.
2. **`shop_category.sort_price_table`** — колонка без міграції в жодному `install.php`/`db.php`, знайдена лише через використання в коді (`model/shopCategory.model.php:15`, `shopProkat.plugin.php:991`). Її наявність і походження треба з'ясувати до ETL `shop_category` (замір — у таблиці вище).
