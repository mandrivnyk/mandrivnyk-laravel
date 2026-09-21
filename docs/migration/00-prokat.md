# Легасі: сайт прокату

Джерело коду: `../legacy/prokat` (копія з ПК, HEAD `c8b32a23`). Джерело даних:
`../legacy-data/dumps/prokat.sql`, продакшн-дамп із Mirohost.

## Платформа

Webasyst і Shop-Script, шаблони Smarty, PHP 7.4, MariaDB 11.8 у продакшні.
База: 149 таблиць, переважно MyISAM, колація `utf8mb3_uca1400_ai_ci`.

## Маршрути після step 17

| URL | Застосунок | Мова |
|---|---|---|
| `*` | shop | uk |
| `ru/*` | shop | ru |
| `turistichniy-prokat-mandrivnyk/*` | blog | uk |
| `news/*`, `articles/*` | blog | ru |

## Власний код

| Модуль | Приблизно LOC | Призначення |
|---|---:|---|
| плагін `prokat` 2.0.38 | 6 800 | ядро прокату |
| плагін `stocksync` 1.96.22 | 17 500 | звірка складу з фідами постачальників |
| плагін `schemajsonld` 1.1.0 | 1 050 | JSON-LD |
| тема `supreme` | 60 шаблонів | вітрина, SEO-лендінги, UI прокату |

## Модель прокату

- `shop_prokat` — налаштування товару: `enabled`, опис, `deposit_price`, `minimum_rental_days_override`,
  `weekend_mode`, `maximum_quantity`, `buffer_days`, `price_1`…`price_14`, `price_next`.
- `shop_prokat_cart` і `shop_prokat_order_items` — рядки з `date_from`, `date_to`, `total_days`,
  `weekend`, `rental_price`, `deposit_price`, `quantity`, `snapshot`.
- Допоміжні: `shop_prokat_analytics_event`, `shop_prokat_exchange_rate`, `shop_prokat_historical_summary`.

## Ціна за одиницю (`shopProkatPricing::unitPrice`)

1. `days = max(1, days)`.
2. Якщо `weekend` — ціна `price_2`.
3. Якщо `days <= 14` — ціна `price_{days}`.
4. Інакше `price_14 + (days - 14) * price_next`.
5. Округлення до 4 знаків; сума = ціна × `max(0, quantity)`.

## Залишки — заглушка, а не інвентар

Склади «В магазине» і «Склад» у базі прокату заповнені формально. У «В магазине» 1 214 рядків
із нулем і лише 13 додатних, серед них 10 000 на снігоступах Tramp Wide і 976 на TSL 325;
на «Складі» 132 рядки більші за 50 при максимумі рівно 100. Це не інвентар, а спосіб не дати
Shop-Script заблокувати кошик — той самий прийом, що й `buffer_days = 0` нижче. При ETL ці
числа не переносяться: облік прокату будується на одиницях парку (ADR 0011).

## Доступність (`shopProkatAvailability`)

- Перевірка вмикається лише коли `buffer_days >= 1`. **У базі `buffer_days = 0` у всіх 201
  конфігурації, зокрема у всіх 186 увімкнених**, тож на продакшні вона не спрацьовує жодного
  разу й жодна зайнята дата не потрапляє на вітрину. Це відповідає політиці з ADR 0010, але
  тримається на значенні поля в адмінці, а не на межі системи.
- Беруться рядки `shop_prokat_order_items` цього товару з `date_to >= сьогодні - buffer_days`,
  де статус замовлення не `deleted` і не `refunded`.
- Кожна бронь розширюється на `buffer_days` в обидва боки; перетин із запитаним періодом — відмова.
- Заблоковані дати календаря: глобальні `blocked_dates` плюс дати бронювань із буфером.

## Інше

Хуки: `backend_product`, `product_save`, `frontend_products`, `frontend_product`, `frontend_cart`,
`frontend_checkout`, `cart_delete`, `order_action.create`, `backend_order`.
Фронтенд-маршрути: `prokat/add`, `prokat/calculate`, `prokat/nova-poshta`.
Тести плагіна: `wa-apps/shop/plugins/prokat/tests/run.php`, близько 820 рядків — першоджерело кейсів.

## Обсяги даних (дамп 2026-09-19)

489 товарів, 1 411 SKU, 201 налаштування прокату (186 увімкнено), 118 категорій,
2 047 замовлень (найновіше 2026-09-08), 4 396 рядків прокату в замовленнях, 1 998 контактів,
2 439 перекладів `mylang`, 75 751 запис `stocksync` від 6 постачальників.

## Ризики

- Часовий пояс: легасі рахує «сьогодні» через `date()`, новий образ працює в UTC. Задати Europe/Kyiv і покрити тестами межу доби.
- Колація ігнорує діакритику: перевірки кирилиці робити бінарним порівнянням.
- Файли мають змішані CRLF і LF.
