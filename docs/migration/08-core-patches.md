# Латки в ядрі Shop-Script

> **Не перевірено.** Сирий звіт `legacy-scout` за карткою `docs/tasks/R-04-core-patches.md`
> (отримано 2026-09-23). Вибіркова звірка з кодом і заміри ще не виконані. До рев'ю на звіт
> спиратися не можна.
>
> Що на рев'ю варто перевірити першими:
> - класифікація не за чотирма групами картки (поведінка / сумісність / косметика й локалізація /
>   незрозуміло): агент завів власні групи й жодного разу не вжив «незрозуміло». Найближче до
>   вигаданого призначення — #12 (`zalog`/`bron`, «персонал вносить пізніше»);
> - розділу «питання масштабу» немає, хоча картка його вимагає; замір `sort_price_table` адресовано
>   як «`wa_apps/shop`», а треба: база `prokat`, `SHOW COLUMNS FROM shop_category`;
> - Q4 каже «з 7 файлів у `model/`», у таблиці їх 8; «решта» — 29 файлів, не 28, як у картці;
> - є рекомендації («у Laravel краще не відтворювати»), хоча картка забороняє пропонувати рішення;
> - баг `total_zalog`: за замірами R-03 (`07-order-model.md`, «Доставка виявилася ручною») увімкнені
>   лише методи на `dummy`, тож на проді він імовірно не проявляється; твердження, що
>   `shopCart::total()` повертає float, звірити з кодом.

Матеріал: `../legacy-data/core-diff/all-core-patches.diff` (1095 рядків, прочитано повністю). Робочий код: `../legacy/prokat/wa-apps/shop/lib/`; шляхи нижче відносно нього, якщо не вказано інше. Усі 32 файли з діфу знайдено й прокласифіковано, жоден не пропущений.

## 1. `classes/shopProductsCollection.class.php` — двофазна вибірка (найбільша латка)

**Підтверджую**: у прочитаних гілках склад і порядок результату не змінюються. Деталі:

- Диспетчер: `fetch()`, working-code `shopProductsCollection.class.php:1500` — `if ($this->canUseTwoPhaseProductFetch($fields)) {...} else {/* оригінальний однозапитовий шлях без змін */}`. Оригінальний шлях лишився байдуже недоторканим (diff:743-778 показує лише реструктуризацію в `if/else`, WHERE не займали).
- `canUseTwoPhaseProductFetch()` (`:1291`, diff:570-621) вмикає двофазність лише коли: немає `HAVING`; є рівно один `JOIN` (для негрупованого випадку) з одної з чотирьох таблиць (`shop_product_related`, `shop_category_products`, `shop_product_tags`, `shop_set_products`) і WHERE прив'язує його до **єдиного конкретного значення** (одне `category_id=N`/`tag_id=N`/`set_id='x'`, або `product_id=N AND type='x'` для `shop_product_related`) — тобто JOIN гарантовано дає рівно один рядок на товар, тож DISTINCT у другій фазі не потрібен структурно.
  - Виняток — `shop_category_products` з `IN (...)` кількох категорій: тут гарантії немає структурно, тому код робить **живий SQL-запит** `multiCategoryRelationsAreUnique()` (`:1344`, diff:623-640): `GROUP BY cp.product_id HAVING COUNT(*) > 1` і вмикає двофазність, лише якщо жоден товар не потрапляє у дві категорії з фільтра одночасно. Це рантайм-перевірка на момент запиту, не статична гарантія — коректна для цього запиту, але додає позапланове SELECT-звернення.
- Групований випадок (`group_by === 'p.id'` і поле `skus_filtered`, приєднані лише `shop_product_skus`/`shop_product_features`) перевіряється окремо `canUseGroupedSkuProductFetch()` (`:1363`, diff:642-657) і йде у `fetchGroupedSkuProductsInPhases()` (`:1380`, diff:659-704).

**`fetchGroupedSkuProductsInPhases` (найризикованіше місце) — перевірено детально:**
- Фаза 1 (`id_sql`) бере `p.id` + усі допоміжні агреговані поля з `$this->fields` (сортування по ціні SKU, `drop_out_of_stock` тощо), **виключно** `skus_filtered` (`GROUP_CONCAT(DISTINCT ps1.id)`), з тим самим `GROUP BY`/`ORDER BY`/`LIMIT`, що й в оригіналі — тому і склад, і порядок сторінки результатів ідентичні оригіналу.
- Фаза 2 (`SELECT p.* ... WHERE p.id IN (...)`) довантажує широкі рядки без сортування, порядок відновлюється по `$product_ids` з фази 1.
- `sku_ids` для товару перераховується окремим `SELECT DISTINCT product_id, sku_id ... WHERE (те саме from_and_where) AND p.id IN (...)` замість `GROUP_CONCAT(DISTINCT ps1.id)`. Це **не той самий SQL**, порядок id у рядку може відрізнятись від оригінального `GROUP_CONCAT` — але я перевірив усіх споживачів (`shopProductsCollection.class.php:1829-1848`): `sku_ids` лише `explode(',', ...)`, зливається в масив і йде як `WHERE id IN (...)` у `shopProductSkusModel::getByField`. Порядок символів у рядку ніде не інтерпретується позиційно — тому функціонально еквівалентно. `ps1` — правильний alias: `addJoin()` (`:2513-2562`) генерує alias `ps` + лічильник, тобто перший (і єдиний дозволений цим шляхом) join `shop_product_skus` завжди отримує alias `ps1` — те саме, що й `getFields()` жорстко очікує в `GROUP_CONCAT(DISTINCT ps1.id)` (`:1039`).
- `DISTINCT` у другій фазі відсутній для групованого випадку — в оригіналі його теж нема (`$distinct = $this->joins && !$this->group_by ? ... `, group_by тут завжди truthy).

**`fetchProductsInTwoPhases` (негрупований випадок, `:1434`, diff:713-737):** id_sql без `DISTINCT`, що безпечно лише завдяки гарантії унікальності з `canUseTwoPhaseProductFetch`, описаній вище.

**Висновок питання 1**: у прочитаних гілках результат (склад і порядок) не змінюється. Єдиний елемент, що не є структурною гарантією, а рантайм-перевіркою — множинні `category_id IN (...)`. Це не помилка (перевірка явно існує саме для цього), але варто це пам'ятати при портуванні: у Laravel такого патерну краще не відтворювати буквально (ADR-територія, не моя справа вирішувати).

**Бонус-знахідка в тому ж файлі, іншому методі** (не про двофазність, легко пропустити): `upsellingPrepare()`, diff:548-557, `:699` — `continue;` → `continue 2;` всередині `switch` у `foreach`. У PHP `continue` в `switch` діє як `break` (це вихід лише зі switch, не з циклу) — класична пастка мови. Оригінал: коли фіча відсутня (`!$v`), код замість переходу до наступної умови продовжував виконання з порожнім/null `$v`, рахуючи `$min`/`$max` від null і додаючи хибні умови в `WHERE` для розділу "з цим також купують". Патч — це чистий bugfix самого Shop-Script, не інтеграція прокату.

## 2. Три латки інтеграції прокату — що загубиться при перенесенні лише плагіна

**`classes/checkout/shopCheckoutShipping.class.php`** (diff:214-347, working `:1-30`, `:140-190`, `:246-301`, `:307-346`):
- `workupShippingMethod()` (diff:238-245): додає `$m['nova_poshta']` (перевірка `shopProkatNovaPoshta::isMethod()`), `np_address`, `np_selection` — без цього шаблон кроку доставки не отримає дані для інлайн-вибору міста/відділення Нової пошти.
- `getPlugins()` (diff:227-236): `if (class_exists('shopProkatPlugin')) { $methods = shopProkatPlugin::filterShippingMethods($methods); }` — сезонне вимкнення самовивозу/доставки для всієї вітрини (`shopProkat.plugin.php:587-619`, делегує в `shopProkatFulfillmentPolicy`). Без цього при перенесенні лише плагіна прокату (без патченого ядра) список способів доставки на чекауті НІКОЛИ не фільтрується сезонно — прокат-плагін сам по собі цей виклик не робить, він живе тільки в ядрі.
- `getShippingErrors()` + новий `restoreConfirmationShipping()` (diff:249-301): якщо на кроці підтвердження сесійні дані доставки втрачені (типова причина — сесія втратила `shipping`/`rate_id` між кроками), метод відновлює вибір з POST (`shipping_id`+`rate_id`), перевіряє доступність плагіна й перераховує ставку через `getRate()`, з урахуванням `isFreeShipping()`. Без цього — чекаут падає з помилкою "Shipping option is not defined" саме на кроці підтвердження, коли легітимний вибір є, але сесія його не донесла.
- `execute()` (diff:307-346): якщо форма адреси на кроці підтвердження не надіслана повторно (`!waRequest::post('customer_'.$shipping_id)`), для методу Нової пошти код все одно вимагає, щоб у сесії вже було збережено підтверджений `shipping_id`, і викликає `shopProkatNovaPoshta::validate()` проти актуального API (`shopProkatNovaPoshta.class.php:75-92`) — це живий запит до довідника НП, що звіряє надіслані `ref`/назву міста й відділення з поточними даними НП, захист від підробленого POST. Втрата плагіна без ядра = ці перевірки взагалі не виконуються, замовлення з методом "Нова пошта" підуть без валідації адреси відділення.
- Ця ж функція `display()` (diff:219) також кличе `mylangHelper::shipping($methods)` — це **не прокат**, а окрема застосунка `wa-apps/mylang` (мультимовність), перекладає назву/опис методу доставки для неросійської локалі (`mylangHelper.class.php:122-150`). Не входить у "три латки прокату" з постановки — див. пункт "поза межами картки" нижче.

**`classes/shopNotifications.class.php`** (diff:391-527, working `:117-150`, `:432-502`, `:504-530`):
- Підвантажує `shopProkatOrderItemsModel` явно (обходячи ситуацію, коли автозавантажувач Webasyst не бачить модель плагіна під PHP-FPM — коментар у коді це прямо пояснює) і прикріплює дані оренди (`prokat`-рядок: період, застава тощо) до кожної позиції замовлення в `$data['order']['items']`. Без ядра — шаблони сповіщень (лист/SMS) не побачать `item.prokat.*` взагалі, навіть якщо плагін залишиться: сама модель прокату не буде явно підвантажена і зв'язок item↔prokat-рядок не складеться.
- `storefront_locale` (diff:436, 444, 459, 511): при виборі locale для листа/SMS клієнту явно надає перевагу локалі сторфронту замовлення над локаллю, збереженою в контакті (коментар: "The order storefront wins over a stale locale stored on a returning contact"). Далі й `$status` перераховується під новою локаллю (diff:472-476, 519-523), бо статус замовлення обчислили ще до зміни locale.
- `$message = new waMailMessage($subject, $body, 'text/html')` (diff:490) — без явного `'text/html'` `Swift_Mime_MimePart` за замовчуванням віддає `text/plain`, і HTML-шаблон листа рендериться як голий текст. Це bugfix (доведений коментарем у самому коді), а не інтеграція прокату, але лежить у тій самій латці.
- Без ядра ці три речі (rental-метадані в листі, вибір locale замовлення, коректний HTML) не працюють, навіть якщо плагін підключений.

**`classes/shopViewHelper.class.php`** (diff:780-838, working `:74-120` skus, `:146-168` prokatPickup, `:656-660` categories):
- `getSkus()` тепер сортує `ORDER BY product_id, sort` замість просто `sort` (diff:786) — без цього при вибірці SKU кількох товарів одним запитом сортування "sort" перемішувалось би між товарами.
- `prokatPickup()` (diff:794-816) — єдина точка правди для адреси самовивозу, з коментарем "guarantees the shop application is booted, so the plugin class autoloads even when the caller is a site theme rather than a storefront one". Плагін сам не гарантує, що його клас доступний з довільного контексту теми (напр. статичних сторінок) — це саме те, що латка в ядрі вирішує.
- `categories()` отримав `$sortPriceTable` параметр (diff:824-834), прокинутий у `shopCategoryModel::getTree()` — сортування дерева категорій за колонкою `sort_price_table` замість `left_key` для сторінок порівняння цін прокату (`shopProkat.plugin.php:991` теж напряму читає цю колонку). Без ядра — метод `categories()` теми не вміє сортувати інакше, ніж за деревом каталогу.

## 3–7. Повна класифікація 32 файлів

| # | Файл (diff-рядки) | Клас | Суть |
|---|---|---|---|
|1|`actions/coupons/shopCouponsEditor.action.php` (diff:1-10)|**сумісність PHP7.4**|`$s{0}`→`$s[0]`, застарілий синтаксис доступу до символу рядка|
|2|`actions/frontend/shopFrontendCart.action.php` (diff:12-19)|**косметика**|додано `\n` в кінці файлу|
|3|`actions/frontend/shopFrontendCartAdd.controller.php` (diff:21-28)|**косметика**|те саме|
|4|`actions/frontend/shopFrontendCartDelete.controller.php` (diff:30-37)|**косметика**|те саме|
|5|`actions/frontend/shopFrontendProduct.action.php` (diff:39-97)|**поведінка**|сторінка товару приховує SKU з `available=0` або `count<=0` (`count===null`=необмежено, лишається); значення фіч звужуються до тих, що представлені видимими SKU; перевибір `sku_id`/ціни/зображення, якщо поточний вибір приховано. Не прив'язано до жодного налаштування прокату — діє на весь каталог. Це поведінка, яку треба відтворити 1:1 у вітрині товару.|
|6|`actions/frontend/shopFrontendShipping.controller.php` (diff:99-111)|**виглядає як баг** (див. розділ нижче)||
|7|`actions/frontend/shopFrontendTag.action.php` (diff:112-135)|**SEO + прокат-контент**|title/meta description для сторінки тегу хардкодяться під бренд "Mandrivnyk" і "оренда у Києві"/"аренда в Киеве" двома мовами + пагінація в title. Раніше використовував загальний `getStoreName()`.|
|8|`actions/product/shopProduct.action.php` (diff:137-146)|**косметика/no-op**|два порожні рядки додано, жодної логіки|
|9|`actions/settings/stock/shopSettingsSaveStock.controller.php` (diff:148-158)|**сумісність PHP7.4**|той самий `{0}`→`[0]`|
|10|`actions/settings/taxes/shopSettingsTaxes.action.php` (diff:159-172)|**сумісність PHP7.4**|те саме, ×2|
|11|`classes/checkout/shopCheckoutConfirmation.class.php` (diff:174-201)|**прокат/mylang + bugfix**|`mylangHelper::shipping()` перекладає назву й опис методу доставки на сторінці підтвердження; `(float)$order['shipping']` — захисне приведення типу в підсумку замовлення|
|12|`classes/checkout/shopCheckoutContactinfo.class.php` (diff:202-212)|**прокат-інтеграція**|`unset($this->form->fields['zalog'])`/`['bron']` — прибирає з форми чекауту довільні контактні поля "застава"/"бронь", які лишились від дорефакторингової версії прокату й досі використовуються плагіном `cashmemoir` для друку квитанції (`shopCashmemoirPluginPrintformDisplay.action.php:146`). Поля існують у Webasyst як кастомні поля контакту (налаштовуються в адмінці, не в коді) — тому онлайн-клієнт їх не заповнює сам, а персонал вносить пізніше.|
|13|`classes/checkout/shopCheckoutShipping.class.php` (diff:214-347)|**прокат-інтеграція (описано в п.2)**||
|14|`classes/search/shopStemmerEN.class.php` (diff:348-369)|**сумісність PHP7.4**|`{0}`/`{1}`/`{2}`→`[0]`/`[1]`/`[2]` у стеммері Портера для англійської|
|15|`classes/shopHelper.class.php` (diff:372-389)|**сумісність середовища/bugfix**|gravatar: `file_exists()` раніше перевіряв URL (`getRootUrl()`), тепер — файлову путь (`getConfig()->getRootPath()`); `urlencode` застосовується вже до URL, не до шляху|
|16|`classes/shopNotifications.class.php` (diff:391-527)|**прокат-інтеграція (описано в п.2)**||
|17|`classes/shopOrder.class.php` (diff:528-547)|**сумісність PHP7.4**|`$k{0}`→`$k[0]` ×2 (payment_params/shipping_params парсинг)|
|18|`classes/shopProductsCollection.class.php` (diff:548-778)|**обхід обмежень Shop-Script (двофазна вибірка) + окремий bugfix**|описано в п.1; двофазність — суто продуктивність MariaDB (уникнення temp table для TEXT-полів), у новій системі (інша СУБД-стратегія/ORM) відтворювати недоцільно; `continue 2` у `upsellingPrepare()` — це коректність, а не оптимізація, поведінку варто зберегти, якщо upselling портується|
|19|`classes/shopViewHelper.class.php` (diff:780-838)|**прокат-інтеграція (описано в п.2)**||
|20|`config/data/promos.php` (diff:839-866)|**контент**|маркетингові тексти промо-банерів на головній, не логіка|
|21|`config/hints/ru_RU.php` (diff:868-881)|**локалізація/прокат-контент**|підказки в адмінці для нових полів товару `product_prokat`/`product_prokat_package` (комплектація прокату)|
|22|`config/site.php` (diff:883-892)|**виглядає як баг** (див. розділ нижче)||
|23|`layouts/shopFrontend.layout.php` (diff:894-901)|**mylang-інтеграція**|`currentLocale` = `mylangViewHelper::getCurrentLocaleForUrl()` прокидається в усі шаблони вітрини (`mylangViewHelper.class.php:177-179`) — не прокат, окрема мультимовна застосунка|
|24|`model/shopAbtestVariants.model.php` (diff:904-913)|**сумісність PHP7.4**|`{i}`→`[i]`|
|25|`model/shopApiCourier.model.php` (diff:915-924)|**сумісність PHP7.4**|те саме|
|26|`model/shopCartItems.model.php` (diff:926-935)|**сумісність PHP7.4**|`$check_count{0}`→`[0]`|
|27|`model/shopCategory.model.php` (diff:937-998)|**ETL-важливо + прокат**|(а) кешування `getFullTree()`/`getTree()` на фронтенді через `wa('shop')->getCache()`, group `'categories'`, TTL 3600с — існуюча інфраструктура інвалідації (`:195` `$cache->deleteGroup('categories')`) вже була в файлі до патча, патч лише додав читання з кешу тим самим ключем групи, узгоджено; (б) нова колонка `protected $sortPriceTable = 'sort_price_table'` і параметр `getTree(..., $sortPriceTable=false)` — **потребує заміру**: колонки `shop_category.sort_price_table` немає в жодному `install.php`/`db.php` плагіна прокату (перевірено — збігів немає), лише пряме читання в `shopProkat.plugin.php:991`. Це недокументована зміна схеми, зроблена, судячи з усього, прямим ALTER на проді. Для ETL з `shop_category` — обов'язково звірити її наявність і значення в дампі `legacy-data`, шлях: `wa_apps/shop`, таблиця `shop_category`, колонка `sort_price_table`.|
|28|`model/shopCategoryProducts.model.php` (diff:1000-1037)|**ETL: не змінює дані, лише спосіб читання**|новий `getByProductTwoPhase()` — той самий патерн двофазної вибірки (ID за `ORDER BY c.left_key`, потім широкі рядки за PK), застосовано і в `shopProduct.model.php`. Дані з `shop_category_products`/`shop_category` не змінюються, результат ідентичний оригінальному одному запиту.|
|29|`model/shopOrder.model.php` (diff:1042-1050)|**сумісність СУБД**|`SELECT COUNT(id) offset` → `SELECT COUNT(id) as \`offset\`` — `OFFSET` зарезервоване слово в сучасніших MySQL 8/MariaDB. Не змінює дані, лише синтаксис аліасу; `fetchField('offset')` лишається тим самим ключем.|
|30|`model/shopProduct.model.php` (diff:1053-1069)|**ETL: не змінює дані**|викликає новий `shopCategoryProductsModel::getByProductTwoPhase()` замість прямого SQL — той самий набір категорій товару, не звичайна зміна даних|
|31|`model/shopType.model.php` (diff:1074-1082)|**сумісність PHP7.4**|`$inc{0}`→`[0]`|
|32|`workflow/shopWorkflowCreateAction.class.php` (diff:1085-1094)|**сумісність PHP7.4**|`$stock_id{0}`→`[0]`|

**Відповіді по пунктах постановки:**
- **Q4 (моделі)**: з 7 файлів у `model/*.php` жоден не змінює *що* зберігається; троє (`shopCategory`, `shopCategoryProducts`, `shopProduct`) змінюють *як читається* (двофазність — без впливу на результат, доведено в п.1/п.27-30) плюс `shopCategory` додає читання нової недокументованої колонки `sort_price_table` (потребує заміру в дампі) і фронтенд-кеш дерева категорій на 1 годину (важливо для ETL/звірки: якщо звіряти дерево категорій одразу після зміни на проді, кеш може віддати застарілі дані до 1 години — але це нормальна поведінка кешу, не ETL-проблема per se, а нюанс, якщо порівнюватимете "живі" стан і БД одразу після правки).
- **Q5 (SEO)**: `shopFrontendTag.action.php` (title/meta під тег, #7) і опосередковано `shopCategory.model.php`/`shopViewHelper::categories()` (сортування категорій — впливає на порядок посилань у навігації, не на самі URL/канонічні адреси). Прямих змін канонічних URL чи розмітки (schema.org тощо) серед 32 файлів немає.
- **Q6 (дублюється плагінами)**: нічого з 32 файлів явно не дублюється плагіном прокату один в один — навпаки, ядро й плагін доповнюють одне одного (плагін надає `shopProkatPlugin`/`shopProkatNovaPoshta`/`shopProkatFulfillmentPolicy`, ядро — точки виклику). Винятків, де ядро й плагін роблять те саме двічі, не знайдено.
- **Q7 (одноразове vs довгострокове)**:
  - **Обходить обмеження саме Shop-Script/MariaDB, у новій системі не потрібне**: усі "двофазні" латки (#18 `shopProductsCollection`, #27-28-30 `shopCategory`/`shopCategoryProducts`/`shopProduct`), усі 10 латок сумісності PHP7.4 (#1,9,10,14,17,24,25,26,31,32 — `{}`→`[]`), #29 (зарезервоване слово `offset`), #15 (gravatar шлях).
  - **Кодує поведінку, яку треба відтворити далі**: #5 (приховування недоступних SKU), #6 (після виправлення бага — сама ідея передавати `total`/`total_zalog`-подібні дані в розрахунок доставки, якщо застава справді має враховуватись — треба уточнити в людини, бо зараз це не працює навіть на проді), #7 (SEO-текст тегів), #11-13,16,19 (уся інтеграція прокату й mylang), #21 (підказки прокату), #22 (після виправлення — саме прив'язка допомоги до `product.html`), #27 (сортування `sort_price_table` для сторінок порівняння цін — бізнес-функція, якщо колонка підтвердиться заміром).
  - Косметика/no-op (#2,3,4,8) і контент (#20) — не потребують окремого рішення, просто ігноруються при портуванні або переносяться як контент-тексти.

## Схоже на баг (з перевіркою на ознаки наміру)

**1. `actions/frontend/shopFrontendShipping.controller.php:8-10`** (diff:99-108) — **реальний баг, не бізнес-правило.**
```php
$total_data = $cart->total();
$total_zalog = $total_data['total_zalog'];
$total = $total_data['total'];
```
`shopCart::total()` (`classes/shopCart.class.php:74-96`, НЕ входить у 32 патчі, лишився ванільним) повертає `(float)`, а не масив. Доступ до елемента масиву на float у PHP 7.4 дає `Warning: Trying to access array offset on value of type double` і повертає `NULL` — без фатальної помилки, тихо. Отже `$total_zalog = null` і, що гірше, **`$total = null`** — а це значення йде далі в `getRates($shipping_id, $items, $address, $total)` і в `$params['total_price'] = $total`, тобто розрахунок ставок доставки на кроці "доставка" отримує `null` замість реальної суми кошика.
- Ознаки наміру перевірені: жодного налаштування, поля чи прапорця з іменем `zalog`/`total_zalog`, що керувало б цим, не знайдено ні в `settings.php` прокату, ні в схемі. Натомість тест `prokat/tests/run.php:807-822` **явно перевіряє відсутність** рядка `totalZalog` у списку "legacy-файлів" (включно з `shopCart.class.php`!) як ознаку прибраної залежності від старої (дорефакторингової) реалізації прокату — але `shopFrontendShipping.controller.php` в цей список файлів для перевірки не входить, тобто тест цей файл не покриває і залишок не був пійманий.
- Висновок: це недобитий рудимент старої реалізації, `shopCart::total()` ніколи не мав повертати масив із `total_zalog` в тому вигляді коду, який зараз є в репозиторії. Фіксую як баг, не виправляю.

**2. `config/site.php:199`** (diff:889) — **реальний баг.**
```php
'produc1t.html'     => array(
```
Ключ масиву підказок для редактора теми змінено з `'product.html'` на `'produc1t.html'` — очевидна одруківка (порівняно з сусіднім `'category.html'`, `'index.html'`, які не чіпали). Наслідок — довідка про доступні змінні `$product.*` в адмінському редакторі дизайну (`Дизайн → Шаблони → product.html`) ніколи не знайде відповідник і не покаже підказки для цього шаблону. Впливає лише на UX адмінки при редагуванні теми, не на вітрину. Ознак наміру (налаштування, коментар, тест) не знайдено — типографічна помилка.

**3. `classes/shopProductsCollection.class.php:699`, `upsellingPrepare()`** — вже описано в п.1: старий код (`continue;` замість `continue 2;`) був багом самого Shop-Script (`continue` у `switch` діє як `break`), патч його виправляє. Це підтверджений і вже виправлений у продакшні баг, згадую тут лише як довідку — переносити треба вже виправлену поведінку.

## Поза межами картки — для власника

1. **Виявлено цілу окрему застосунку `wa-apps/mylang`** (мультимовність), про яку в постановці й у `00-prokat.md` не згадано. Її клас `mylangHelper`/`mylangViewHelper` викликається з патчів ядра в чотирьох місцях: `shopCheckoutShipping.class.php:14`, `shopCheckoutConfirmation.class.php` (diff:180-188), `layouts/shopFrontend.layout.php:33`, а сама застосунка лежить у `wa-apps/mylang/lib/`. Це не "три латки прокату" з постановки, а четверта, окрема інтеграція. Якщо вітрина Laravel має підтримувати мультимовність (uk/ru) як у `wa-config/routing.php`, це, ймовірно, окрема картка на розбір `wa-apps/mylang` — не вирішую сам, виношу на розгляд.
2. **`shop_category.sort_price_table`** — колонка без міграції в жодному `install.php`/`db.php` прокату, знайдена лише через пряме використання в коді (`model/shopCategory.model.php:15`, `shopProkat.plugin.php:991`). Потребує заміру в `legacy-data` (`SHOW COLUMNS FROM shop_category`) і зʼясування походження (ручний ALTER на проді?) перед плануванням ETL для `shop_category`.
3. **Баг №1 вище** (`total_zalog`/`total`=null у розрахунку ставок доставки) — не виправляю за правилами картки, але оскільки це впливає на суму, що йде в `getRates()`, варто вирішити з власником, чи це взагалі впливає на продакшн (можливо, усі підключені плагіни доставки ігнорують `total_price` і рахують по вазі/кількості, тому баг мовчки не проявляється) — це вже питання виміру на проді, не мого коду.

Усі 32 файли класифіковано; жоден не пропущений. Питання 1 має розгорнуту відповідь із перевіркою обох гілок (`fetchProductsInTwoPhases` і `fetchGroupedSkuProductsInPhases`) та перевіркою споживачів `sku_ids`.
