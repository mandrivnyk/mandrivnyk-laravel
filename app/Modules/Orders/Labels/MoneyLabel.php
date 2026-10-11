<?php

namespace App\Modules\Orders\Labels;

use App\Modules\Orders\Filament\OrderCardPresenter;

/**
 * P-226: the whole-hryvnia sentence form of an amount, moved out of the screen
 * presenter so that actions (which write it into journals) do not depend on
 * Filament. {@see OrderCardPresenter::money()} calls it.
 */
final class MoneyLabel
{
    /** Whole hryvnias only: display rounding, the stored decimal(15,4) is untouched. */
    public static function whole(null|string|float $amount): ?string
    {
        return $amount === null ? null : number_format((float) $amount, 0, ',', ' ').' грн';
    }
}
