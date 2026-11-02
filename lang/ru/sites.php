<?php

return [
    'brand' => 'Mandrivnyk',
    // P-452: the alt of the mark in the header - production's own, word for word, on both languages (measured 2026-10-24).
    'brand_alt' => 'Mandrivnyk - Мандрівник Київ',
    'home' => [
        'title' => 'Туристический прокат Mandrivnyk в Киеве — аренда снаряжения',
        'h1' => 'Туристический прокат Mandrivnyk в Киеве',
        'description' => 'Mandrivnyk — туристический прокат в Киеве с опытом более 10 лет. Проверенное снаряжение, консультация, онлайн-бронирование и доставка по Украине.',
    ],
    // P-433: the header's way in and out.
    'account' => ['login' => 'Вход', 'logout' => 'Выйти'],
    'menu' => ['home' => 'Главная'],
    // P-452, the owner's decision of 25.10: the switch says «укр» and «рус», and the room those two words free
    // goes to the search field. The LANGUAGE is unchanged - `lang` and `hreflang` stay uk and ru (P-445).
    'language' => ['uk' => 'укр', 'ru' => 'рус'],
    'category' => ['empty' => 'В этой категории пока нет товаров.', 'currency' => 'грн'],
    // P-460: the filter of a category (a plain GET form; legacy's own words, `filter_lib` aside).
    'filter' => [
        'title' => 'Фильтр',
        'picked' => 'выбрано: :count',
        'apply' => 'Показать',
        'reset' => 'Сбросить',
        'reset_all' => 'сбросьте фильтр',
        'any' => 'Любое',
        'yes' => 'Да',
        'no' => 'Нет',
        'from' => 'от',
        'to' => 'до',
        'none' => 'По выбранным параметрам ничего не найдено. Ослабьте условия или',
        'units' => ['kg' => 'кг', 'g' => 'г', 'l' => 'л', 'm' => 'м', 'cm' => 'см'],
    ],
    // P-453: the search. The title, the heading and the line for nothing found are production's own, word for word (measured 2026-10-24).
    'search' => [
        'title' => ':query — Туристический прокат Mandrivnyk в Киеве — аренда снаряжения',
        'title_empty' => 'Поиск — Туристический прокат Mandrivnyk в Киеве',
        'h1' => 'По запросу ":query"',
        'h1_empty' => 'Поиск',
        'ask' => 'Введите слово, которое ищете: название вещи, бренд или категорию.',
        'none' => 'Не найдено ни одного товара.',
        'hint' => 'Попробуйте слово покороче или его начало, например «палатка» вместо «двухместная палатка Tramp», или посмотрите каталог.',
        'count' => 'Найдено товаров: :count',
        'placeholder' => 'Поиск',
        'button' => 'Искать',
        'label' => 'Поиск по сайту',
    ],
    // P-344: legacy's search.html says "No products were found." on a tag page with nothing to list.
    'tag' => ['empty' => 'Товаров не найдено.'],
    'calculator' => [
        'title' => 'Калькулятор аренды',
        'subtitle' => 'Выберите даты получения и возврата',
        'from' => 'Получить',
        'to' => 'Вернуть',
        'quantity' => 'Количество',
        'price' => 'Стоимость проката',
        'unit' => 'За единицу',
        'days' => 'Оплачиваемых дней',
        'weekend' => 'Уикенд: действует цена за 2 суток.',
        'closed' => 'В эти даты мы не работаем:',
        'closed_chosen' => 'Одна из выбранных дат — нерабочая.',
        // P-387: legacy's `message_past_corrected` (lib/config/messages.php, `pastCorrected`), word for word.
        'past_corrected' => 'Нельзя оформить аренду на прошедшие даты. Мы перенесли выбранный период на ближайшие доступные даты.',
        // P-454: legacy's messages (lib/config/messages.php: `schedule`, `weekend`, `pastRejected`, `weekendDisabled`, `scheduleDisabled`), word for word with the weekend's days filled in (Fri -> Mon, 2 days: WeekendRule).
        'schedule_corrected' => 'Выбранная дата недоступна. Мы перенесли период на ближайшие рабочие дни.',
        'weekend_corrected' => 'Обратите внимание: в выходные снаряжение можно арендовать минимум на 2 дня. Мы автоматически выбрали период с пятницы по понедельник по тарифу Weekend — вы платите только за 2 дня.',
        'past_rejected' => 'Нельзя оформить аренду на прошедшие даты. Выберите доступный будущий период.',
        'weekend_rejected' => 'В выходные снаряжение можно арендовать минимум на 2 дня. Выберите полный период акции Weekend.',
        'schedule_rejected' => 'Выбранная дата недоступна по графику проката. Выберите другой рабочий день.',
        'invalid' => 'Проверьте даты и количество.',
        // P-569: legacy's `invalid` (messages.php:10, ru), the one condition it was written for.
        'return_before_pickup' => 'Дата возврата не может быть раньше даты получения.',
        // P-508: the stepper's two buttons speak to a screen reader, and the card's button says what it does.
        'less' => 'Меньше',
        'more' => 'Больше',
        'submit' => 'Взять в аренду',
        'failed' => 'Не удалось рассчитать. Попробуйте ещё раз.',
        'not_found' => 'Товар не найден.',
        // P-389: legacy's `buyTitle` and `buy` (lib/config/messages.php:16-17), word for word.
        'offer_title' => 'Возможно, выгоднее купить',
        'offer_text' => 'Стоимость выбранного проката сравнялась с ценой этого б/у снаряжения. Вы можете купить его и оставить себе.',
        'currency' => 'грн',
    ],
    // P-589: the sticky bar at the bottom of every storefront page - the three guest lists and the cart.
    'bar' => [
        'label' => 'Списки и корзина',
        'favourites' => 'Избранное',
        'compare' => 'Сравнение',
        'viewed' => 'Просмотренные',
        'count' => ':count в списке',
        'cart_count' => ':count в корзине',
    ],
    // P-590/591/592: see the Ukrainian file.
    'lists' => [
        'remove' => 'Убрать из списка',
        'viewed' => [
            'title' => 'Просмотренные | Mandrivnyk',
            'description' => 'Снаряжение, которое вы недавно смотрели.',
            'h1' => 'Просмотренные',
            'empty' => 'Вы ещё ничего не смотрели.',
        ],
    ],
    'cart' => [
        'title' => 'Корзина | Mandrivnyk',
        'h1' => 'Корзина',
        'link' => 'Корзина',
        'summary' => 'Корзина (:count) на сумму :sum',
        // P-593: see the Ukrainian file.
        'added_rental' => 'Снаряжение добавлено в корзину для оформления аренды.',
        'added_sale' => 'Товар добавлен в корзину.',
        'empty' => 'В корзине пока ничего нет.',
        'continue' => 'Продолжить выбор',
        'invalid' => 'Проверьте даты и количество.',
        // P-509: changing the quantity of a line sends `line` and `quantity` only, so the refusal names the
        // quantity and nothing else. `invalid` above stays word for word: `add` still says it, and there the
        // dates are real fields of the request.
        'check_quantity' => 'Проверьте количество.',
        'no_such_piece' => 'Такой вещи здесь нет, поэтому в корзине ничего не изменилось.',
        // P-482: the dates and the quantity are not the cause here, and the thing not being let out is.
        'not_rentable' => 'Эту вещь напрокат не сдают, поэтому в корзине её нет. Менеджер подскажет, есть ли что-то похожее.',
        'item' => 'Товар',
        'period' => 'Период',
        // P-493: the three facts that used to be columns of the cart, now labels inside the item's cell.
        'line_days' => 'Количество дней проката',
        'pickup' => 'Берёте',
        'hand_back' => 'Сдаёте',
        // P-494: the one refusal of a rental line without the variant it needs.
        'variant_needed' => 'Выберите вариант: у этого товара они разные, и угадывать за вас мы не будем.',
        'to' => 'по',
        'days' => 'Оплачиваемых дней',
        'weekend' => 'Уикенд: цена за 2 суток.',
        'quantity' => 'Количество',
        'unit' => 'За единицу',
        'total' => 'Итого',
        'update' => 'Изменить',
        'remove' => 'Удалить',
        'rent_total' => 'Итого аренда',
        'deposit_total' => 'Итого залог',
        'deposit_note' => 'Залог не входит в стоимость аренды: его оставляют и забирают обратно.',
        'checkout' => 'Оформить заявку',
        'suggestions' => 'Также подойдёт',
        'buy' => 'Купить',
        'sale_heading' => 'Покупка б/у',
        'sale_price' => 'Цена',
        'sale_total' => 'Итого покупка',
        'sale_taken' => 'Эту вещь уже заказал кто-то другой, поэтому в корзине её нет. Менеджер подскажет, есть ли такая же.',
        'sale_heading_new' => 'Покупка нового',
        'sale_heading_mixed' => 'Покупка',
        'sale_note_new' => 'Новое покупают без дат и залога: менеджер позвонит, подтвердит наличие и договорится об оплате и получении.',
        'sale_note_mixed' => 'Покупают без дат и залога: менеджер позвонит, подтвердит наличие и договорится об оплате и получении.',
        'new_mark' => 'Новое',
        'new_variant' => 'Вариант',
        'new_taken' => 'Это новое сейчас купить нельзя, поэтому в корзине его нет. Менеджер подскажет, будет ли.',
        'sale_note' => 'Б/у вещь покупают без дат и залога: менеджер позвонит, подтвердит и договорится об оплате и получении.',
    ],
    'checkout' => [
        'title' => 'Оформление заявки | Mandrivnyk',
        'h1' => 'Оформление заявки',
        'steps' => ['contacts' => 'Контакты', 'delivery' => 'Доставка', 'confirm' => 'Подтверждение'],
        'name' => 'Имя',
        'phone' => 'Телефон',
        'email' => 'Email (необязательно)',
        'next' => 'Далее',
        'back' => 'Назад',
        'to_cart' => 'Вернуться в корзину',
        'home' => 'На главную',
        'delivery_method' => 'Как получить снаряжение',
        'method' => ['pickup' => 'Самовывоз', 'nova_poshta' => 'Отделение Новой Почты', 'address' => 'Адресная доставка'],
        'city' => 'Город',
        'branch_name' => 'Отделение Новой Почты',
        'branch_address' => 'Адрес отделения (необязательно)',
        'address' => 'Адрес',
        'pickup_place' => 'г. :town (самовывоз по договоренности)',
        'pickup_info' => 'Заберите снаряжение в пункте самовывоза в выбранный рабочий день.',
        'delivery_info' => 'Снаряжение можно получить за день до начала срока проката, а после похода у вас будет ещё один день, чтобы отправить его обратно.',
        'delivery_hint' => 'Заполните поля выбранного способа, остальные не учитываются.',
        'np_ambiguous' => 'В списке несколько позиций с одинаковым названием — ничего не выбрано, текст оставлен как есть. Допишите адрес отделения сами, менеджер уточнит по телефону.',
        'np_hint' => 'Для Новой Почты начните вводить город и выберите его из списка, затем выберите отделение. Если списка нет — впишите город и отделение сами, менеджер уточнит их по телефону.',
        'payment' => 'Оплата',
        'payment_text' => 'Онлайн-оплаты на сайте нет. После заявки менеджер позвонит вам и пришлёт реквизиты для оплаты.',
        'comment' => 'Комментарий к заявке',
        'request_text' => 'Это заявка. Менеджер позвонит вам, уточнит детали и договорится о дальнейших шагах.',
        'send' => 'Отправить заявку',
        'errors' => [
            'required' => 'Заполните это поле.',
            'phone' => 'Укажите телефон: не меньше девяти цифр.',
            'email' => 'Проверьте адрес почты.',
            'method' => 'Выберите способ получения.',
            'long' => 'Слишком длинный текст.',
        ],
        'success' => [
            'title' => 'Заявка принята | Mandrivnyk',
            'h1' => 'Спасибо! Заявка принята',
            'text' => 'Менеджер позвонит вам в ближайшее время: уточнит детали и пришлёт реквизиты для оплаты.',
        ],
        'error' => [
            'title' => 'Не удалось отправить заявку | Mandrivnyk',
            'h1' => 'Не удалось отправить заявку',
            'text' => 'Что-то пошло не так. Попробуйте ещё раз или позвоните нам.',
        ],
    ],
    // P-492: ONE word for the deposit and one for "or", read by the storefront's deposit component and by
    // nothing else. `price_table.deposit` stays apart on purpose: it is a column header of a table of bare
    // numbers and carries the unit («, грн»), which is a different statement, not a copy of this word.
    'deposit' => ['label' => 'Залог', 'or' => 'ИЛИ'],
    'card' => [
        'sale' => 'Цена',
        'rent' => 'Цена проката, грн',
        'day' => 'за 1 день',
        // P-474, owner 25.10: the unit is spelled out - "за 5" beside "550 грн" read as five PIECES.
        'days' => '{1} за :count день|[2,4] за :count дня|[5,*] за :count дней',
        'kg' => 'кг',
        'weight' => 'Вес',
        'row_weekend' => 'за 2 дня (Weekend)',
        'row_five' => 'за 5 дней',
        'row_ten' => 'за 10 дней',
        'row_ask' => 'Стоимость аренды уточняйте по телефону',
        'row_choose' => 'Выбрать даты',
        'used' => 'Купить б/у',
    ],
    'product' => [
        // P-494: the choice on the rental card - the label and the empty option that makes it a question.
        'choose_variant' => 'Вариант',
        'choose_variant_empty' => 'Выберите вариант',
        'guide' => 'Полезный гайд',
        'guide_ukrainian' => 'Материал на украинском языке',
        'also_bought' => 'С этим товаром также берут напрокат',
        'see_also' => 'Рекомендуем посмотреть',
        'tags' => 'Метки',
        'tariff' => 'Цена проката',
        'days' => '{1} за :count день|[2,4] за :count дня|[5,*] за :count дней',
        'next_day' => 'За каждый следующий день',
        'variant' => 'Вариант',
        // P-507: the legend of the ONE list of what can be bought, and the mark on a row that cannot be
        // chosen right now. The mark is its own key on purpose: `cart.new_taken` is a sentence about the CART.
        // P-459 (owner's return of 25.10): the three tabs of production's product page, handwritten, no library
        // and no script (radio + CSS). The reviews tab shows a COUNT and no form: the legacy has zero reviews
        // (shop_product_reviews empty, measured in P-445), and a form is moderation and spam - separate work.
        'tabs' => 'Закладки товара',
        'tab_overview' => 'Обзор',
        'tab_specs' => 'Характеристики',
        'tab_reviews' => 'Отзывы (:count)',
        'attributes_none' => 'Характеристики для этой вещи мы ещё не записали. Спросите по телефону — подскажем.',
        'reviews_none' => 'Отзывов пока нет. Спросить об этой вещи можно по телефону.',
        // The explanations block. Every sentence is QUOTED from our own approved copy - the landing kits
        // (lang/*/landings.php, P-404) and the delivery words of P-390 - and not written for this card.
        'why_pay' => 'Оплата только за дни проката',
        'why_pay_text' => 'В тарифе указана стоимость аренды на 1, 2, 3 и больше дней, поэтому каждые следующие сутки дешевле предыдущих.',
        'why_pickup' => 'Самовывоз',
        'why_post' => 'Доставка Новой Почтой',
        'why_post_text' => 'Отправим Новой Почтой в любой город Украины. После похода есть ещё один день, чтобы отправить снаряжение обратно.',
        'why_faq' => 'Частые вопросы',
        'why_faq_link' => 'Все ответы',
        'buy_choice' => 'Что купить',
        'not_for_sale' => 'Сейчас купить нельзя',
        'state_new' => 'Новый',
        'state_used' => 'Б/у',
        'article_short' => 'арт.',
        'type' => 'Тип товара',
        'variant_only' => 'только для варианта',
        'gallery_close' => 'Закрыть',
        'gallery_prev' => 'Предыдущее фото',
        'gallery_next' => 'Следующее фото',
    ],
    'price_table' => [
        'title' => 'Цены аренды снаряжения в Киеве',
        'description' => 'Актуальная стоимость проката на 1–7 дней. Для более длительного срока смотрите карточку снаряжения.',
        'name' => 'Наименование',
        'deposit' => 'Залог, грн',
        'days' => ['за 1 день, грн', 'за 2 дня*', 'за 3 дня', 'за 4 дня', 'за 5 дней', 'за 6 дней', 'за 7 дней'],
        'expand' => 'Развернуть таблицу',
        'collapse' => 'Свернуть таблицу',
        'weekend_note' => '* Уикенд: получение в пятницу и возврат в понедельник считаются как 2 суток.',
        'corporate_note' => 'Для группового и корпоративного проката свяжитесь с нами — подготовим индивидуальное предложение.',
        'summary' => 'Прокат туристического снаряжения',
    ],
    // P-320: the blog index. Title and description are the route settings of legacy's `wa-config/routing.php`.
    'blog' => [
        'title' => 'Блог Mandrivnyk — походы, маршруты и снаряжение',
        'description' => 'Советы для походов в Карпаты, выбор палаток, спальников и снаряжения, маршруты и аренда туристического снаряжения в Киеве от Mandrivnyk.',
        'h1' => 'Блог',
        'continue' => 'Читать далее →',
    ],
    // P-584: the footer, as the live site writes it - two columns and the line under them. The copyright and the
    // line of cities are legacy's own wording, copied from the live page on 2026-11-01 (the Russian one really is
    // mostly Ukrainian there: see the card, it is not a typo of ours).
    'footer' => [
        'pages' => 'Страницы',
        'contacts' => 'Контакты',
        'reviews' => 'Отзывы о нас в Google',
        'copyright' => '© :year Mandrivnyk - Мандривник Киев - Аренда туристического снаряжения в Киеве, Львов, Украина :',
        'seo' => 'Аренда / прокат туристичного спорядження Київ, Львів, Івано-Франківськ, Чернівці, Вінниця, Ровно, Одеса, Житомир. Доставка новою поштою.',
        'developer' => 'Разработка Rudenko',
    ],
    'not_found' => ['title' => 'Страница не найдена | Mandrivnyk', 'h1' => 'Страница не найдена'],
    // P-451: the way round the shop on every page.
    'nav' => ['catalogue' => 'Каталог', 'blog' => 'Блог', 'all_posts' => 'Все записи', 'more' => 'Ещё', 'more_label' => 'Другие разделы', 'trail' => 'Вы здесь', 'up' => 'На уровень выше', 'bar' => 'Разделы каталога', 'info' => 'Информация'],
];
