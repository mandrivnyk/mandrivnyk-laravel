<?php

namespace App\Enums;

use App\Modules\Orders\Filament\Resources\Orders\Pages\ViewOrder;
use Filament\Support\Enums\Width;

/**
 * P-158: how wide the order card is drawn for one user. Stored as a plain
 * varchar(16) in `users.order_card_width` (no DB enum, CLAUDE.md).
 *
 * This is a named value, not a drawer of "preferences": one column, one meaning,
 * one reader ({@see ViewOrder}).
 * A second remembered thing gets its own column and its own name (P-159).
 */
enum OrderCardWidth: string
{
    /** A column that reads on a wide monitor without a fortnight of empty space. */
    case Narrow = 'narrow';

    /** The panel's own width (AdminPanelProvider, P-77). */
    case Full = 'full';

    public function contentWidth(): Width
    {
        return match ($this) {
            self::Narrow => Width::FiveExtraLarge,
            self::Full => Width::Full,
        };
    }

    public function other(): self
    {
        return match ($this) {
            self::Narrow => self::Full,
            self::Full => self::Narrow,
        };
    }

    public function switchLabel(): string
    {
        return match ($this) {
            self::Narrow => 'На всю ширину',
            self::Full => 'Вузько',
        };
    }
}
