<?php

namespace App\Modules\Orders\Enums;

use App\Modules\Rental\Enums\VariantCondition;

/**
 * P-542: what `order_items.catalogue_product_variant_id` MEANS on a line. One column held two different things:
 *
 *  - {@see self::Wish}  - the visitor picked a NEW variant (a colour, a size). Under ADR 0010 and the owner's
 *    decision of 2026-10-28 that is a wish the manager confirms by phone; the booking keeps the product.
 *  - {@see self::Piece} - the link names the very thing that is handed over or sold: a used row, or any variant on
 *    a sale line.
 *
 * A line with no variant has no role (null). The role is STORED, not derived at read time: a later change of the
 * variant's `condition` must not rewrite what an old line meant. It is decided here, in one place, by every
 * writer (the order action and the legacy import), and the migration that added the column used the same rule in
 * SQL.
 *
 * Measured on dev 2026-10-28: 3 960 lines - 3 656 on a used variant (3 611 rentals), 16 on a new one (8 rentals,
 * 8 sales), 288 without a variant.
 */
enum OrderItemVariantRole: string
{
    case Wish = 'wish';
    case Piece = 'piece';

    public static function for(OrderItemKind $kind, VariantCondition $condition): self
    {
        return $kind === OrderItemKind::Rental && $condition === VariantCondition::New ? self::Wish : self::Piece;
    }

    /**
     * P-573: the word the screens put before the variant's label, decided here so that the order card and the issue
     * form cannot word the same fact differently. A wish is something the manager confirms by phone (the owner's
     * decision of 28.10); a piece is simply the thing that was chosen.
     */
    public function noun(): string
    {
        return match ($this) {
            self::Wish => 'Побажання клієнта',
            self::Piece => 'Обрано',
        };
    }
}
