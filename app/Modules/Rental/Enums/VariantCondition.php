<?php

namespace App\Modules\Rental\Enums;

/**
 * docs/architecture/rental-schema.md, "Варіанти товару" (P-14, ADR 0021):
 * `catalogue_product_variants.condition`.
 *
 * Explicit field, not a parse of the variant's translated name at runtime:
 * the ETL sets it once via `LegacyUsedPricePolicy`, because the text is
 * hand-edited and disagrees between locales (the Denali 70 case in
 * rental-schema.md).
 */
enum VariantCondition: string
{
    case Used = 'used';
    case New = 'new';
}
