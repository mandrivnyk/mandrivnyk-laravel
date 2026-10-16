<?php

namespace App\Enums;

/**
 * P-289: how the "Позиції" block of the order card is drawn for one user: as a table (what the card always had) or as
 * tiles. Stored as a plain varchar(16) in `users.order_items_layout` (no DB enum, CLAUDE.md). One column, one meaning,
 * one writer ({@see \App\Modules\Orders\Filament\Resources\Orders\Pages\ViewOrder}). The list of orders does not read it:
 * it always draws the table.
 */
enum OrderItemsLayout: string
{
    case Table = 'table';
    case Tiles = 'tiles';

    public function other(): self
    {
        return match ($this) {
            self::Table => self::Tiles,
            self::Tiles => self::Table,
        };
    }

    /** The label of the header button: it names what the press switches TO. */
    public function switchLabel(): string
    {
        return match ($this) {
            self::Table => 'Позиції плиткою',
            self::Tiles => 'Позиції таблицею',
        };
    }
}
