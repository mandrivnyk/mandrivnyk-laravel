<?php

namespace App\Support\Admin;

use Filament\Forms\Components\DatePicker;

/**
 * P-154, P-280: how every date field of the admin panel opens its calendar. ONE place for the whole panel.
 *
 * The date fields of this panel are the browser's own `<input type="date">`, and Chrome opens its
 * calendar only from the little icon at the right edge. `showPicker()` opens it from a click anywhere
 * on the field. The rule used to be a constant in the orders module, and the journal screen (and the
 * lost-demand screen before it) never heard of it: three screens, the same defect.
 *
 * Two doors, both ending here:
 *  - a Filament form field (`DatePicker::make()`): {@see self::registerDefaults()} is called from
 *    AppServiceProvider, so every picker built anywhere gets the handler;
 *  - a hand-written date input in a Blade view: `<x-admin.date-input>` in the panel, `<x-storefront.date-input>`
 *    on the storefront (P-340; it reads this constant, which is a string and not CSS, so the storefront
 *    depends on no admin styling). A raw `type="date"` anywhere else is red in DateInputRuleTest.
 *
 * P-154: the value must be an Alpine *expression* or an `if (...)` statement. Alpine compiles an
 * `x-on` value as `__self.result = <value>` unless it starts with `if (`/`let`/`const`, so the first
 * version, `try { ... } catch (e) {}`, was a SyntaxError at compile time: the handler never existed,
 * and the `catch` never ran. Checked in node against Alpine's own wrapper: the old value fails with
 * "Unexpected token 'try'", this one compiles.
 *
 * A browser without `showPicker` is left alone (icon only, no error). Anything else that
 * `showPicker()` throws is not swallowed: Alpine reports it in the console.
 */
final class DateInput
{
    public const OPEN_ON_CLICK = "if (typeof \$el.showPicker === 'function') { \$el.showPicker() }";

    /** @return array{'x-on:click': string} */
    public static function attributes(): array
    {
        return ['x-on:click' => self::OPEN_ON_CLICK];
    }

    public static function registerDefaults(): void
    {
        DatePicker::configureUsing(fn (DatePicker $picker) => $picker->extraInputAttributes(self::attributes()));
    }
}
