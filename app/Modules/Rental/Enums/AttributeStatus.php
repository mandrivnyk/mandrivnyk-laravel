<?php

namespace App\Modules\Rental\Enums;

/**
 * docs/tasks/P-31-attribute-schema.md, "Таблиці": `catalogue_attributes.status`.
 *
 * The task card names the column but does not enumerate its values (same
 * situation `rental_products.status` was in — see that migration's
 * docblock). Legacy's `shop_feature.status` is
 * `enum('public','hidden','private') NOT NULL DEFAULT 'public'`
 * (`legacy/prokat/wa-apps/shop/lib/config/db.php`) — read from the DDL per
 * CLAUDE.md's "read the DDL first" rule, not invented. Reused verbatim
 * because nothing in ADR 0022 or the card calls for changing what the
 * status *means*, only how the schema stores it (string column, PHP-enum
 * cast, not a DB `ENUM` — same treatment as `locations.role` and
 * `catalogue_product_variants.condition`).
 */
enum AttributeStatus: string
{
    case Public = 'public';
    case Hidden = 'hidden';
    case Private = 'private';
}
