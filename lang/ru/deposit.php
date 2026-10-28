<?php

use App\Modules\Sites\Catalogue\DepositNames;

/**
 * P-471: the shop stores the accepted documents and the forms of the deposit in ONE language (Ukrainian),
 * and an order copies them as a snapshot. This is the Russian reading of those stored strings, keyed by
 * the stored text itself (not by a code): the cabinet translates a saved line, so the line is the key.
 * A text that is not here is printed as stored ({@see DepositNames}).
 */
return [
    'names' => [
        'Водійські права' => 'Водительские права',
        'Закордонний паспорт (біометричний)' => 'Загранпаспорт (биометрический)',
        'Готівка' => 'Наличные',
        'Переказ на рахунок' => 'Перевод на счёт',
    ],
    // P-492: the short form the storefront prints, keyed by the STORED string like the names above.
    'short' => [
        'Водійські права' => 'вод. права',
        'Закордонний паспорт (біометричний)' => 'загр. паспорт (биом.)',
    ],
];
