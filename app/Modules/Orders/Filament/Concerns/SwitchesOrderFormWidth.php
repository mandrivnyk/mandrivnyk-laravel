<?php

namespace App\Modules\Orders\Filament\Concerns;

use Filament\Actions\Action;
use Illuminate\Support\Facades\Auth;

/**
 * P-242: the width switch of the order forms (create and edit). It is the same button as
 * the card's (P-158) and writes the same `users.order_card_width`: a person thinks "this
 * screen is wide", not "the form is wide and the card narrow".
 *
 * The width class is drawn by the form itself ({@see OrderFormWidth::group()}), not by the page
 * layout: the layout is rendered only on a full page load, so a class set there never
 * changes on a button press. The class comes from a closure, evaluated on every render of
 * the form, so the answer to the press already carries the new width.
 */
trait SwitchesOrderFormWidth
{
    protected function getHeaderActions(): array
    {
        return [$this->widthAction()];
    }

    private function widthAction(): Action
    {
        return Action::make('formWidth')
            ->label(fn (): string => Auth::user()->orderCardWidth()->switchLabel())
            ->color('gray')
            ->action(function (): void {
                $user = Auth::user();
                $user->order_card_width = $user->orderCardWidth()->other();
                $user->save();
            });
    }
}
