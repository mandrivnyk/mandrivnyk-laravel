<?php

/**
 * P-326: the texts of the home page, Russian. The three scenario cards are those of the theme's
 * `home.html`, the headings those of the theme's settings and translations (`theme.xml`). No `faq`: see
 * `lang/uk/home.php` - production prints the FAQ in Ukrainian only.
 */
return [
    'intents_label' => 'Сценарии аренды',
    'intents' => [
        'hike' => ['Комплекты для похода', 'Палатка, спальник, коврик, рюкзак и кухня: готовые наборы на 1, 2 и 4 человека с ценами.'],
        'terms' => ['На выходные и 3–7 дней', 'Акция Weekend и цены на любой срок — чем дольше, тем дешевле сутки.'],
        'groups' => ['Для групп', 'Школьные походы, турклубы и корпоративы: специальные цены от 10 человек.'],
    ],
    'popular' => 'Популярные категории',
    'services' => [
        'rules' => ['title' => 'Правила проката', 'body' => 'Целое, чистое, сухое'],
        'payment' => ['title' => 'Способы оплаты', 'body' => 'Наличкой, на карту'],
        'faq' => [
            'title' => 'Частые вопросы',
            'body' => 'Как работает прокат? Какие способы оплаты? Правила возврата?',
            'body2' => 'Все ответы',
        ],
    ],
    'collections' => [
        'bestsellers' => 'Хиты проката',
        'promo' => 'Лучшие предложения пункта проката туристического снаряжения Киев',
    ],
];
