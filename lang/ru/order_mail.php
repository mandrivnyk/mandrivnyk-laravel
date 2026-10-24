<?php

/*
 * P-376: the letters to the buyer, in Russian. The same content as lang/uk/order_mail.php, keys for keys.
 */
return [
    'greeting' => 'Здравствуйте, :name!',
    'created' => [
        'subject' => 'Мы получили вашу заявку',
        'intro' => 'Спасибо! Мы получили вашу заявку на аренду снаряжения.',
        'next' => 'Менеджер позвонит вам в ближайшее время, уточнит детали и отправит реквизиты для оплаты.',
    ],
    'taken' => [
        'subject' => 'Вашу заявку взяли в работу',
        'intro' => 'Менеджер взял вашу заявку в работу.',
        'next' => 'Если нужно что-то уточнить, он позвонит вам.',
    ],
    'lines' => 'Что вы заказали',
    'line' => ':name, :quantity шт., :span',
    'sale' => 'покупка',
    'delivery_heading' => 'Как получить',
    'delivery' => [
        'pickup' => 'Самовывоз',
        'nova_poshta' => 'Отделение Новой Почты',
        'address' => 'Адресная доставка',
    ],
    'signature' => 'Mandrivnyk, туристический прокат в Киеве',
];
