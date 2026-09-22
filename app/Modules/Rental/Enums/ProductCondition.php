<?php

namespace App\Modules\Rental\Enums;

/**
 * docs/architecture/rental-schema.md, "Каталог": `rental_products.condition`.
 */
enum ProductCondition: string
{
    case New = 'new';
    case Used = 'used';
}
