<?php

/*
 * P-376: the letters to the buyer. The content of legacy's two letters (what was ordered, for which dates,
 * where it goes, what happens next), not their markup. No number of the order (it is provisional until the
 * cutover, P-217, P-342), nothing about the park (ADR 0010).
 */
return [
    'greeting' => 'Вітаємо, :name!',
    'created' => [
        'subject' => 'Ми отримали вашу заявку',
        'intro' => 'Дякуємо! Ми отримали вашу заявку на оренду спорядження.',
        'next' => 'Менеджер зателефонує вам найближчим часом, уточнить деталі й надішле реквізити для оплати.',
    ],
    'taken' => [
        'subject' => 'Вашу заявку взято в роботу',
        'intro' => 'Менеджер взяв вашу заявку в роботу.',
        'next' => 'Якщо потрібно щось уточнити, він зателефонує вам.',
    ],
    'lines' => 'Що ви замовили',
    'line' => ':name, :quantity шт., :span',
    'sale' => 'купівля',
    'delivery_heading' => 'Як отримати',
    'delivery' => [
        'pickup' => 'Самовивіз',
        'nova_poshta' => 'Відділення Нової Пошти',
        'address' => 'Адресна доставка',
    ],
    'signature' => 'Mandrivnyk, туристичний прокат у Києві',
];
