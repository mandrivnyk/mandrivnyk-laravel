<?php

namespace App\Modules\Orders\Filament;

use App\Enums\OrderCardWidth;
use Filament\Schemas\Components\Group;
use Illuminate\Support\Facades\Auth;

/**
 * P-242: wraps the blocks of an order form (create and edit) in the element that carries
 * the width class. Changes neither their fields nor their order.
 *
 * Narrow is the form as it always was (the blocks carry their own 48rem, P-150); full lifts
 * that cap, see `.adm-ord-form--full` in order-form.css. The class comes from a closure,
 * evaluated on every render of the form, so the answer to a button press carries the new
 * width; a class on the page layout would not (P-158).
 */
class OrderFormWidth
{
    /** @param  array<int, mixed>  $components */
    public static function group(array $components): Group
    {
        return Group::make($components)
            ->columnSpanFull()
            ->extraAttributes(fn (): array => [
                'class' => 'adm-ord-form adm-ord-form--'.(Auth::user()?->orderCardWidth() ?? OrderCardWidth::Narrow)->value,
            ]);
    }
}
