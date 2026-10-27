<?php

namespace App\Modules\Suppliers\Profile;

/**
 * P-520: "Глобальний словник кольорів" - the legacy's `shopStocksyncSupplierPolicy::globalColorAliases()`,
 * word for word. It is a CODE constant there, not a table: the basic synonyms that apply to EVERY supplier
 * before any profile's or brand's own `color_aliases` (which only add to this list - the same key in a
 * profile does not override the global one). The legacy parses variant names with the same array; that
 * parsing is not ported yet, so for now this is what the modal of the profile form shows.
 */
class ColorDictionary
{
    /** @return array<string, string> alias => canonical colour token */
    public static function aliases(): array
    {
        return [
            'черно' => 'black', 'чорно' => 'black', 'черный' => 'black', 'чорний' => 'black',
            'синий' => 'blue', 'синій' => 'blue', 'голубой' => 'blue', 'голубий' => 'blue',
            'красно' => 'red', 'червоно' => 'red', 'красный' => 'red', 'червоний' => 'red',
            'зелено' => 'green', 'зеленый' => 'green', 'зелений' => 'green',
            'салатовый' => 'lime', 'салатовий' => 'lime', 'лайм' => 'lime',
            'biege' => 'beige', 'beige' => 'beige',
            'белый' => 'white', 'білий' => 'white',
            'серый' => 'gray', 'сірий' => 'gray', 'grey' => 'gray',
            'коричневый' => 'brown', 'коричневий' => 'brown',
            'хаки' => 'khaki',
        ];
    }

    /** The mode the legacy's modal names as the default one ("Режим сторони L/R за замовчуванням"). */
    public static function defaultSideMode(): string
    {
        return SupplierProfileForm::SHORT_SIDE_SLEEPING_BAGS;
    }
}
