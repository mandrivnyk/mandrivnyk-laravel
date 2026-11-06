<?php

return [
    'brand' => 'Mandrivnyk',
    // P-452: the alt of the mark in the header - production's own, word for word, on both languages (measured 2026-10-24).
    'brand_alt' => 'Mandrivnyk - Мандрівник Київ',
    'home' => [
        'title' => 'Туристичний прокат Mandrivnyk у Києві — оренда спорядження',
        'h1' => 'Туристичний прокат Mandrivnyk у Києві',
        'description' => 'Mandrivnyk — туристичний прокат у Києві з понад 10 роками досвіду. Перевірене спорядження, консультація, онлайн-бронювання та доставка по Україні.',
    ],
    // P-433: the header's way in and out.
    'account' => ['login' => 'Вхід', 'logout' => 'Вийти'],
    'menu' => ['home' => 'Головна'],
    // P-452, the owner's decision of 25.10: the switch says «укр» and «рус», and the room those two words free
    // goes to the search field. The LANGUAGE is unchanged - `lang` and `hreflang` stay uk and ru (P-445).
    'language' => ['uk' => 'укр', 'ru' => 'рус'],
    'category' => ['empty' => 'У цій категорії ще немає товарів.', 'currency' => 'грн'],
    // P-460: the filter of a category (a plain GET form; legacy's own words, `filter_lib` aside).
    'filter' => [
        'title' => 'Фільтр',
        'picked' => 'вибрано: :count',
        'apply' => 'Показати',
        'reset' => 'Скинути',
        'reset_all' => 'скиньте фільтр',
        'any' => 'Будь-яке',
        'yes' => 'Так',
        'no' => 'Ні',
        // P-621: сказано рано й чемно; вирішує все одно сервер.
        'from_above_to' => 'Значення «від» не може бути більшим за «до».',
        'from' => 'від',
        'to' => 'до',
        'none' => 'За вибраними параметрами нічого не знайдено. Послабте умови або',
        'units' => ['kg' => 'кг', 'g' => 'г', 'l' => 'л', 'm' => 'м', 'cm' => 'см'],
    ],
    // P-453: the search. The title, the heading and the line for nothing found are production's own, word for word (measured 2026-10-24).
    'search' => [
        'title' => ':query — Туристичний прокат Mandrivnyk у Києві — оренда спорядження',
        'title_empty' => 'Пошук — Туристичний прокат Mandrivnyk у Києві',
        'h1' => 'За запитом ":query"',
        'h1_empty' => 'Пошук',
        'ask' => 'Введіть слово, яке шукаєте: назву речі, бренд або категорію.',
        'none' => 'Не знайдено жодного товару.',
        'hint' => 'Спробуйте коротше слово або його початок, наприклад «намет» замість «двомісний намет Tramp», або перегляньте каталог.',
        'count' => 'Знайдено товарів: :count',
        'placeholder' => 'Пошук',
        'button' => 'Шукати',
        'label' => 'Пошук по сайту',
    ],
    // P-344: legacy's search.html says "No products were found." on a tag page with nothing to list.
    'tag' => ['empty' => 'Товарів не знайдено.'],
    'calculator' => [
        'title' => 'Калькулятор прокату',
        'subtitle' => 'Виберіть дати отримання та повернення',
        'from' => 'Отримати',
        'to' => 'Повернути',
        'quantity' => 'Кількість',
        'price' => 'Вартість прокату',
        'unit' => 'За одиницю',
        'days' => 'Оплачуваних днів',
        'weekend' => 'Вікенд: діє ціна за 2 доби.',
        'closed' => 'У ці дати ми не працюємо:',
        'closed_chosen' => 'Одна з обраних дат — неробоча.',
        // P-387: legacy's `message_past_corrected` (lib/config/messages.php, `pastCorrected`), word for word.
        'past_corrected' => 'Неможливо оформити оренду на минулі дати. Ми перенесли вибраний період на найближчі доступні дати.',
        // P-454: legacy's messages (lib/config/messages.php: `schedule`, `weekend`, `pastRejected`, `weekendDisabled`, `scheduleDisabled`), word for word with the weekend's days filled in (Fri -> Mon, 2 days: WeekendRule).
        'schedule_corrected' => 'Вибрана дата недоступна. Ми перенесли період на найближчі робочі дні.',
        'weekend_corrected' => 'Зверніть увагу: у вихідні спорядження можна орендувати щонайменше на 2 дні. Ми автоматично вибрали період із п’ятниці до понеділка за тарифом Weekend — ви сплачуєте лише за 2 дні.',
        'past_rejected' => 'Неможливо оформити оренду на минулі дати. Оберіть доступний майбутній період.',
        'weekend_rejected' => 'У вихідні спорядження можна орендувати щонайменше на 2 дні. Оберіть повний період акції Weekend.',
        'schedule_rejected' => 'Вибрана дата недоступна за графіком прокату. Оберіть інший робочий день.',
        // P-624: натискають лише там, де немає скрипта - зі скриптом відповідь уже прийшла (ADR 0033).
        'count' => 'Порахувати',
        'invalid' => 'Перевірте дати й кількість.',
        // P-569: legacy's `invalid` (prokat-v2.js:131, messages.php:10) - the ONE condition it was written for, a return before the pickup. Not the key above: that one is the 422 of a validator that judges the quantity and the date format too.
        'return_before_pickup' => 'Дата повернення не може бути раніше дати отримання.',
        // P-508: the stepper's two buttons speak to a screen reader, and the card's button says what it does.
        'less' => 'Менше',
        'more' => 'Більше',
        'submit' => 'Взяти в оренду',
        'failed' => 'Не вдалося розрахувати. Спробуйте ще раз.',
        'not_found' => 'Товар не знайдено.',
        // P-389: legacy's `buyTitle` and `buy` (lib/config/messages.php:16-17), word for word.
        'offer_title' => 'Можливо, вигідніше купити',
        'offer_text' => 'Вартість вибраного прокату зрівнялася з ціною цього вживаного спорядження. Ви можете придбати його й залишити собі.',
        'currency' => 'грн',
    ],
    // P-589: the sticky bar at the bottom of every storefront page - the three guest lists and the cart.
    // The cart's own word is `cart.link` above: one word, one place, so the header and the bar cannot disagree.
    'bar' => [
        'label' => 'Списки й кошик',
        'favourites' => 'Вибране',
        'compare' => 'Порівняння',
        'viewed' => 'Переглянуті',
        // The counter is a bare number on screen; a reader who hears it needs the noun with it.
        'count' => ':count у списку',
        'cart_count' => ':count у кошику',
    ],
    // P-590/591/592: the three lists a visitor keeps in his own browser. Each has a page; the word of each is the
    // bottom bar's word (sites.bar.*), because they are the same list.
    'lists' => [
        'remove' => 'Прибрати зі списку',
        'compare' => [
            'title' => 'Порівняння | Mandrivnyk',
            'description' => 'Порівняння характеристик обраного спорядження.',
            'h1' => 'Порівняння',
            'empty' => 'Щоб порівняти, позначте принаймні два товари.',
            'toggle' => 'До порівняння',
            'diff' => 'Лише різні',
            'no_rows' => 'У цих товарів ще немає характеристик, які можна порівняти.',
            'too_many' => 'Позначено :marked; поруч стоять найновіші :columns.',
        ],
        'favourites' => [
            'title' => 'Вибране | Mandrivnyk',
            'description' => 'Спорядження, яке ви позначили як вибране.',
            'h1' => 'Вибране',
            'empty' => 'У вибраному поки нічого немає.',
            'toggle' => 'У вибране',
        ],
        'viewed' => [
            'title' => 'Переглянуті | Mandrivnyk',
            'description' => 'Спорядження, яке ви нещодавно дивилися.',
            'h1' => 'Переглянуті',
            'empty' => 'Ви ще нічого не дивилися.',
        ],
    ],
    // P-619: головна в дизайні solar. Усе, що кит писав українською в шаблоні, живе тут (ADR 0005).
    'solar' => [
        'skip' => 'Перейти до вмісту',
        'information' => 'Інформація',
        'messengers' => 'Месенджери',
        'language' => 'Мова',
        'main_navigation' => 'Основна навігація',
        'rules' => 'Правила прокату',
        'delivery' => 'Доставка і оплата',
        'contacts' => 'Контакти',
        'privacy' => 'Політика конфіденційності',
        'catalogue' => 'Каталог',
        'menu' => 'Меню',
        'kits' => 'Готові комплекти',
        'sale' => 'Купити спорядження',
        'repair' => 'Ремонт спорядження',
        'about' => 'Прокат і продаж туристичного спорядження',
        'eyebrow' => 'Люди. Гори. Світанки.',
        'hero_title' => 'Прокат спорядження для твоєї наступної пригоди',
        // Місто тут НЕ називається: воно приходить із налаштувань крамниці у службову смугу (P-549), і
        // другий припис у прозі був би другим джерелом - рівно те, про що попереджає TownInProse.
        'hero_text' => 'Намети, спальники та рюкзаки напрокат. Самовивіз і доставка Новою Поштою по всій Україні.',
        // P-619: що на знімку героя - для того, хто його не бачить. Опис знімка, а не гасло: гасло вже
        // стоїть поруч текстом.
        'hero_photo' => 'Намет і мандрівник на гірському схилі на світанку',
        'hero_catalogue' => 'Обрати спорядження',
        'hero_kits' => 'Готові комплекти',
        'show' => 'Показати спорядження',
        'date_past' => 'Оберіть сьогоднішню або майбутню дату.',
        'date_backwards' => 'Дата повернення не може бути раніше дати отримання.',
        'categories' => 'Популярні категорії',
        'kits_heading' => 'Готові комплекти для походу',
        'look' => 'Переглянути →',
        'products' => 'Спорядження для ваших мандрівок',
        'whole_catalogue' => 'Увесь каталог →',
        'rent_for' => 'Оренда · за :days доби',
        'terms' => 'Умови',
        'choose_dates' => 'Обрати дати',
        'buy_used' => 'Купити б/в — :price',
        'buy' => 'Купити',
        'weekend' => 'Вікенд: з пʼятниці до понеділка — оплата за 2 доби.',
        'how' => 'Як працює прокат',
        'how_1' => 'Оберіть спорядження та дати',
        'how_2' => 'Узгодьте отримання',
        'how_3' => 'Поверніть після подорожі',
        'prices' => 'Ціни прокату',
        // P-619 (огляд власника 03.11): на головній ціни — смуга, а не вся таблиця; таблиця живе на сторінках категорій (P-307).
        'prices_strip' => 'Порівняйте тарифи: що довший період, то дешевша доба.',
        'prices_all' => 'Усі ціни',
        'date_from' => 'Дата отримання',
        'date_to' => 'Дата повернення',
        'articles' => 'Корисне перед походом',
        'catalogue_and_blog' => 'Каталог і блог',
        'catalogue_tree' => 'Дерево каталогу',
        'subcategories' => 'Підкатегорії',
        'choose' => 'Обрати спорядження',
        'fit' => 'Місткість',
        'fit_text' => 'Для соло-походу, пари, сімʼї або компанії.',
        'conditions' => 'Умови',
        'conditions_text' => 'Піший маршрут, автокемпінг чи зимова поїздка — різні вимоги до ваги й простору.',
        'booking' => 'Бронювання',
        'booking_text' => 'Пʼятниця–понеділок рахується як 2 доби; бронь — 30% вартості прокату.',
        'unfold_table' => 'Розкрити таблицю',
        'fold_table' => 'Згорнути таблицю',
        'how_to_choose' => 'Як обрати спорядження в прокат',
        'advice_1' => 'За кількістю людей',
        'advice_1_text' => 'Беріть із запасом, якщо всередині будуть рюкзаки або потрібен комфорт у негоду. Для кемпінгу важливіші простір і тамбур, для пішого походу — вага.',
        'advice_2' => 'За сезоном і маршрутом',
        'advice_2_text' => 'Перевірте прогноз, вітер, можливість опадів і місце ночівлі. Не плутайте легке похідне спорядження з просторим кемпінговим лише через кількість місць.',
        'advice_3' => 'Перед бронюванням',
        'advice_3_text' => 'Порівняйте ціну та заставу в картках, оберіть дати й забронюйте завчасно. Якщо вагаєтесь між моделями — спитайте в команди прокату.',
        'team' => 'Порада команди Mandrivnyk',
        'team_text' => 'Для першого походу важливіше мати сухе й зручне місце для ночівлі, ніж гнатися за мінімальною вагою. Підкажемо, що відповідає вашому маршруту.',
        'need_advice' => 'Потрібна порада?',
        // P-629: the words of SOLAR v3. They are the kit's own Ukrainian, which the owner approved with it;
        // the Russian beside them is this interface's translation, as every other line here.
        'always_in_touch' => 'Завжди на звʼязку',
        // P-629 (огляд 06.11): слова кита — запрошення в пошуку й позначка біля «Купити спорядження».
        // Поле СТАРОЇ шапки лишає своє «Пошук»: його розмітку міряє SearchTest, і воно з P-453.
        'search_placeholder' => 'Що беремо в подорож?',
        'sale_tag' => 'НОВЕ / Б/В',
        'footer_gear' => 'Ваша пригода',
        'footer_useful' => 'Корисно знати',
        'footer_in_touch' => 'Ми на звʼязку',
        'footer_faq' => 'Часті питання',
        'badge_rent' => 'Напрокат',
        'read' => 'Читати',
        'faq_all' => 'Усі запитання',
        'eyebrow_categories' => 'Усе для вашої подорожі',
        'eyebrow_kits' => 'Менше зборів. Більше вражень.',
        'eyebrow_products' => 'Беріть із собою',
        'eyebrow_how' => 'Простіше, ніж здається',
        'eyebrow_prices' => 'Плануйте бюджет заздалегідь',
        'eyebrow_faq' => 'Добре знати перед стартом',
        'eyebrow_journal' => 'Нотатки мандрівника',
        'benefit_1' => 'Перевірене спорядження',
        'benefit_1_text' => 'Готове до вашого маршруту',
        'benefit_2' => 'Оплата за дні прокату',
        'benefit_2_text' => 'Обирайте зручний термін',
        'benefit_3' => 'Доставка Новою поштою',
        // Місто тут НЕ називається: воно приходить із налаштувань крамниці у службову смугу (P-549).
        'benefit_3_text' => 'Або самовивіз за домовленістю',
        'benefit_4' => 'Допоможемо обрати',
        'benefit_4_text' => 'Під вашу подорож',
        'how_1_text' => 'Спорядження, дати та кількість — усе потрібне в одному кошику.',
        'how_2_text' => 'Узгодьте заявку й заберіть спорядження або отримайте Новою поштою.',
        'how_3_text' => 'Повертайтеся зі спогадами. Спорядження поверніть чистим і сухим.',
        'useful_links' => 'Корисні посилання',
    ],
    'cart' => [
        'title' => 'Кошик | Mandrivnyk',
        'h1' => 'Кошик',
        'link' => 'Кошик',
        'summary' => 'Кошик (:count) на суму :sum',
        // P-593: what the visitor is told when the thing went in and he STAYED on the page (ADR 0039). The
        // rental sentence is the owner's own wording of 02.11; the purchase has its own, because a thing bought
        // is not rented and «для оформлення оренди» would be a lie about it.
        'added_rental' => 'Спорядження додано в кошик для оформлення оренди.',
        'added_sale' => 'Товар додано в кошик.',
        'empty' => 'У кошику поки нічого немає.',
        'continue' => 'Продовжити вибір',
        'invalid' => 'Перевірте дати й кількість.',
        // P-509: changing the quantity of a line sends `line` and `quantity` only, so the refusal names the
        // quantity and nothing else. `invalid` above stays word for word: `add` still says it, and there the
        // dates are real fields of the request.
        'check_quantity' => 'Перевірте кількість.',
        // P-507: an id that is of no variant of this page - another product's, an unpublished one's, or none at all.
        // We know exactly one thing, so the sentence says exactly it: nothing about whether it will be, whether
        // there is a similar one, or whether it can be bought (P-482 walked that edge already).
        'no_such_piece' => 'Такої речі тут немає, тож у кошику нічого не змінилось.',
        // P-482: the dates and the quantity are not the cause here, and the thing not being let out is.
        'not_rentable' => 'Цю річ напрокат не здають, тож у кошику її немає. Менеджер підкаже, чи є щось подібне.',
        'item' => 'Товар',
        'period' => 'Період',
        // P-493: the three facts that used to be columns of the cart, now labels inside the item's cell.
        'line_days' => 'Кількість днів прокату',
        'pickup' => 'Берете',
        'hand_back' => 'Здаєте',
        // P-494: the one refusal of a rental line without the variant it needs.
        'variant_needed' => 'Оберіть варіант: у цього товару вони різні, і вгадувати за вас ми не будемо.',
        'to' => 'по',
        'days' => 'Оплачуваних днів',
        'weekend' => 'Вікенд: ціна за 2 доби.',
        'quantity' => 'Кількість',
        'unit' => 'За одиницю',
        'total' => 'Разом',
        'update' => 'Змінити',
        'remove' => 'Видалити',
        // P-618: заголовки й підсумки нового вигляду кошика.
        'positions' => 'Позицій',
        'deposit_apart' => 'Застава — окремо',
        'chosen' => 'Вибрано позицій',
        'payable' => 'Разом без застави',
        'nothing_chosen' => 'Товари не вибрані',
        // P-626 (кит solar-кошика, пункт 4): коротке слово про те, ЧИМ є рядок.
        'badge_rent' => 'Оренда',
        'badge_used' => 'Б/в',
        'badge_new' => 'Новий',
        // P-626, пункт 5: чому кількість не міняється.
        'only_one' => 'Єдиний екземпляр',
        'only_one_left' => 'Залишився один',
        'per_item' => '/ шт.',
        'per_item_period' => '/ шт. за період',
        'days' => ':count днів',
        'rent_heading' => 'Оренда',
        // P-601: what a reader hears on the two halves of the stepper, which show only a sign.
        'less' => 'Менше',
        // P-603: what a reader hears on a line's tick, which shows no words of its own.
        // P-606: коли зміна кількості не дійшла до сервера - число вертається, і це сказано вголос.
        'not_changed' => 'Кількість не змінилась — спробуйте ще раз.',
        // P-612: видалення не дійшло до сервера - рядок лишається на місці, і це сказано вголос.
        // P-627: рука на плечі замість вікна «ви впевнені».
        // P-628: дати оренди міняються просто в картці кошика.
        'change_dates' => 'Змінити дати',
        'apply_dates' => 'Застосувати',
        'removed' => 'Товар видалено.',
        'undo' => 'Повернути',
        'not_restored' => 'Це вже не повернути — рядок або повернули, або кошик змінився.',
        'not_removed' => 'Не вдалося видалити — спробуйте ще раз.',
        'take' => 'Оформити: :name',
        'take_all' => 'Вибрати все',
        'take_none' => 'Зняти все',
        // P-604: ділитися набором посиланням.
        'share' => 'Поділитися кошиком',
        'share_hint' => 'Скопіюйте посилання — хто його відкриє, той дістане цей самий набір.',
        // P-615: дія нативної шторки - окрема від заголовка «Поділитися кошиком», бо це кнопка, а не підпис.
        'share_now' => 'Надіслати',
        'share_title' => 'Кошик Mandrivnyk',
        'share_copy' => 'Скопіювати',
        'share_copied' => 'Скопійовано',
        'shared_title' => 'Спільний кошик | Mandrivnyk',
        'shared_h1' => 'Набір, яким з вами поділились',
        'shared_nothing' => 'У цьому посиланні немає нічого, що ми зараз видаємо.',
        'shared_merge' => 'Додати до мого кошика',
        'shared_replace' => 'Замінити мій кошик',
        'shared_mine' => 'Мій кошик',
        'shared_taken' => 'Набір із посилання у вашому кошику.',
        'shared_empty' => 'З того посилання нічого не вдалося додати: цих позицій уже немає.',
        'more' => 'Більше',
        'rent_total' => 'Разом оренда',
        'deposit_total' => 'Разом застава',
        'deposit_note' => 'Застава не входить у вартість оренди: її лишають і забирають назад.',
        'checkout' => 'Оформити заявку',
        'suggestions' => 'Також підходить',
        // P-507: one button buys both, so one word on it.
        'buy' => 'Купити',
        'sale_heading' => 'Купівля б/у',
        // P-614: залишок упав нижче за попрошену кількість - число зменшено, і про це сказано.
        'sale_trimmed' => 'Залишилось менше, ніж ви просили, тож кількість зменшено: :names.',
        'sale_price' => 'Ціна',
        'sale_total' => 'Разом купівля',
        'sale_taken' => 'Цю річ уже замовив хтось інший, тож у кошику її немає. Менеджер підкаже, чи є така сама.',
        'sale_heading_new' => 'Купівля нового',
        'sale_heading_mixed' => 'Купівля',
        'new_mark' => 'Нове',
        'new_variant' => 'Варіант',
        'new_taken' => 'Це нове зараз купити не можна, тож у кошику його немає. Менеджер підкаже, чи буде.',
    ],
    'checkout' => [
        'title' => 'Оформлення заявки | Mandrivnyk',
        'h1' => 'Оформлення заявки',
        'steps' => ['contacts' => 'Контакти', 'delivery' => 'Доставка', 'confirm' => 'Підтвердження'],
        'name' => 'Імʼя',
        'phone' => 'Телефон',
        'email' => 'Email (необовʼязково)',
        'next' => 'Далі',
        'back' => 'Назад',
        'to_cart' => 'Повернутися до кошика',
        'home' => 'На головну',
        'delivery_method' => 'Як отримати спорядження',
        'method' => ['pickup' => 'Самовивіз', 'nova_poshta' => 'Відділення Нової Пошти', 'address' => 'Адресна доставка'],
        'city' => 'Місто',
        'branch_name' => 'Відділення Нової Пошти',
        'branch_address' => 'Адреса відділення (необовʼязково)',
        'address' => 'Адреса',
        'pickup_place' => 'м. :town (самовивіз за домовленністю)',
        'pickup_info' => 'Заберіть спорядження в пункті самовивозу у вибраний робочий день.',
        'delivery_info' => 'Спорядження можна отримати за день до початку строку прокату, а після походу у вас буде ще один день, щоб відправити його назад.',
        'delivery_hint' => 'Заповніть поля обраного способу, решта не береться до уваги.',
        'np_ambiguous' => 'У списку є кілька позицій з однаковою назвою — нічого не обрано, текст залишено як є. Допишіть адресу відділення самі, менеджер уточнить телефоном.',
        'np_hint' => 'Для Нової Пошти почніть вводити місто й оберіть його зі списку, потім оберіть відділення. Якщо списку немає — впишіть місто й відділення самі, менеджер уточнить їх телефоном.',
        'payment' => 'Оплата',
        'payment_text' => 'Онлайн-оплати на сайті немає. Після заявки менеджер зателефонує вам і надішле реквізити для оплати.',
        'comment' => 'Коментар до заявки',
        'request_text' => 'Це заявка. Менеджер зателефонує вам, уточнить деталі й домовиться про подальші кроки.',
        'send' => 'Надіслати заявку',
        'errors' => [
            'required' => 'Заповніть це поле.',
            'phone' => 'Вкажіть телефон: не менше дев’яти цифр.',
            'email' => 'Перевірте адресу пошти.',
            'method' => 'Оберіть спосіб отримання.',
            'long' => 'Занадто довгий текст.',
        ],
        'success' => [
            'title' => 'Заявку прийнято | Mandrivnyk',
            'h1' => 'Дякуємо! Заявку прийнято',
            'text' => 'Менеджер зателефонує вам найближчим часом: уточнить деталі й надішле реквізити для оплати.',
        ],
        'error' => [
            'title' => 'Не вдалося надіслати заявку | Mandrivnyk',
            'h1' => 'Не вдалося надіслати заявку',
            'text' => 'Щось пішло не так. Спробуйте ще раз або зателефонуйте нам.',
        ],
    ],
    // P-492: ONE word for the deposit and one for "or", read by the storefront's deposit component and by
    // nothing else. `price_table.deposit` stays apart on purpose: it is a column header of a table of bare
    // numbers and carries the unit («, грн»), which is a different statement, not a copy of this word.
    'deposit' => ['label' => 'Застава', 'or' => 'АБО'],
    'card' => [
        'sale' => 'Ціна',
        'rent' => 'Ціна прокату, грн',
        'day' => 'за 1 день',
        // P-474, owner 25.10: the unit is spelled out - "за 5" beside "550 грн" read as five PIECES. The ranges are explicit, so the
        // form does not depend on the locale's plural rules; the mark for the weekend stays on the NUMBER (за 2* дні).
        'days' => '{1} за :count день|[2,4] за :count дні|[5,*] за :count днів',
        'kg' => 'кг',
        'weight' => 'Вага',
        'row_weekend' => 'за 2 дні (Weekend)',
        'row_five' => 'за 5 днів',
        'row_ten' => 'за 10 днів',
        'row_ask' => 'Вартість оренди уточнюйте за телефоном',
        'row_choose' => 'Обрати дати',
        'used' => 'Купити б/у',
    ],
    'product' => [
        // P-494: the choice on the rental card - the label and the empty option that makes it a question.
        'choose_variant' => 'Варіант',
        'choose_variant_empty' => 'Оберіть варіант',
        'guide' => 'Корисний гайд',
        'guide_ukrainian' => 'Матеріал українською мовою',
        'also_bought' => 'Із цим товаром також беруть напрокат',
        'see_also' => 'Рекомендуємо подивитись',
        'tags' => 'Мітки',
        'tariff' => 'Ціна прокату',
        'days' => '{1} за :count день|[2,4] за :count дні|[5,*] за :count днів',
        'next_day' => 'За кожен наступний день',
        'variant' => 'Варіант',
        // P-507: the legend of the ONE list of what can be bought, and the mark on a row that cannot be
        // chosen right now. The mark is its own key on purpose: `cart.new_taken` is a sentence about the CART.
        // P-459 (owner's return of 25.10): the three tabs of production's product page, handwritten, no library
        // and no script (radio + CSS). The reviews tab shows a COUNT and no form: the legacy has zero reviews
        // (shop_product_reviews empty, measured in P-445), and a form is moderation and spam - separate work.
        'tabs' => 'Вкладки товару',
        'tab_overview' => 'Огляд',
        'tab_specs' => 'Характеристики',
        'tab_reviews' => 'Відгуки (:count)',
        'attributes_none' => 'Характеристик для цієї речі ми ще не записали. Питайте за телефоном — підкажемо.',
        'reviews_none' => 'Відгуків поки немає. Запитати про цю річ можна за телефоном.',
        // The explanations block. Every sentence is QUOTED from our own approved copy - the landing kits
        // (lang/*/landings.php, P-404) and the delivery words of P-390 - and not written for this card.
        'why_pay' => 'Оплата лише за дні прокату',
        'why_pay_text' => 'У тарифі вказано вартість оренди на 1, 2, 3 і більше днів, тож кожна наступна доба коштує дешевше за попередню.',
        'why_pickup' => 'Самовивіз',
        'why_post' => 'Доставка Новою Поштою',
        'why_post_text' => 'Надішлемо Новою Поштою в будь-яке місто України. Після походу є ще один день, щоб відправити спорядження назад.',
        'why_faq' => 'Часті питання',
        'why_faq_link' => 'Усі відповіді',
        'buy_choice' => 'Що купити',
        'used_is_one' => 'Вживаний екземпляр — один, кількість стосується нового.',
        'not_for_sale' => 'Зараз купити не можна',
        'state_new' => 'Новий',
        'state_used' => 'Б/в',
        'article_short' => 'арт.',
        'type' => 'Тип товару',
        'variant_only' => 'лише для варіанта',
        'gallery_close' => 'Закрити',
        'gallery_prev' => 'Попереднє фото',
        'gallery_next' => 'Наступне фото',
    ],
    'price_table' => [
        'title' => 'Ціни оренди спорядження у Києві',
        'description' => 'Актуальна вартість прокату на 1–7 днів. Для довшого терміну дивіться картку спорядження.',
        'name' => 'Найменування',
        'deposit' => 'Застава, грн',
        'days' => ['за 1 день, грн', 'за 2 доби*', 'за 3 доби', 'за 4 доби', 'за 5 діб', 'за 6 діб', 'за 7 діб'],
        'expand' => 'Розкрити таблицю',
        'collapse' => 'Згорнути таблицю',
        'weekend_note' => '* Вікенд: отримання у п’ятницю та повернення у понеділок рахується як 2 доби.',
        'corporate_note' => 'Для групового та корпоративного прокату зверніться до нас — підготуємо індивідуальну пропозицію.',
        'summary' => 'Прокат туристичного спорядження',
    ],
    // P-320: the blog index. Title and description are the route settings of legacy's `wa-config/routing.php`.
    'blog' => [
        'title' => 'Блог Mandrivnyk — походи, маршрути та спорядження',
        'description' => 'Поради для походів у Карпати, вибір наметів, спальників і спорядження, маршрути та оренда туристичного спорядження у Києві від Mandrivnyk.',
        'h1' => 'Блог',
        'continue' => 'Читати далі →',
    ],
    // P-584: the footer, as the live site writes it - two columns and the line under them. The copyright and the
    // line of cities are legacy's own wording, copied from the live page on 2026-11-01 (the Russian one really is
    // mostly Ukrainian there: see the card, it is not a typo of ours).
    'footer' => [
        'pages' => 'Сторінки',
        'contacts' => 'Контакти',
        'reviews' => 'Відгуки про нас у Google',
        'copyright' => '© :year Mandrivnyk - Мандрівник Київ - Оренда туристичного спорядження Київ, Львів, Україна :',
        'seo' => 'Оренда/прокат туристичного спорядження Київ, Львів, Івано-Франківськ, Чернівці, Вінниця, Рівне, Одеса, Житомир. Доставка поштою.',
        'developer' => 'Розробка Rudenko',
    ],
    'not_found' => ['title' => 'Сторінку не знайдено | Mandrivnyk', 'h1' => 'Сторінку не знайдено'],
    // P-451: the way round the shop on every page.
    'nav' => ['catalogue' => 'Каталог', 'blog' => 'Блог', 'all_posts' => 'Усі записи', 'more' => 'Ще', 'more_label' => 'Інші розділи', 'trail' => 'Ви тут', 'up' => 'На рівень вище', 'bar' => 'Розділи каталогу', 'info' => 'Інформація', 'unfold' => 'Показати підрозділи: :name'],
];
