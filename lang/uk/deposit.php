<?php

/**
 * P-471: the stored deposit strings are already Ukrainian, so there is nothing to translate.
 * P-492: `short` is the form the storefront PRINTS - measured: a tile's text box is 249 px and
 * "АБО закорд. паспорт (біом.) + 2 950 грн" is 239, while the full name needs 326, so a short
 * name is the condition of one text everywhere, not a matter of taste. A document with no short form
 * is printed by its full name: it is better long than missing.
 */
return [
    'names' => [],
    'short' => [
        'Водійські права' => 'вод. посв.',
        'Закордонний паспорт (біометричний)' => 'закорд. паспорт (біом.)',
    ],
];
