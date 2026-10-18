<?php

namespace App\Support;

use Filament\Forms\Components\DatePicker;

/**
 * P-154, P-280, P-340, P-348: how every date field of the project opens its calendar from a click anywhere in
 * the field. ONE place for the admin panel AND the storefront.
 *
 * The date fields are the browser's own `<input type="date">`, and Chrome opens its calendar only from the
 * little icon at the right edge. `showPicker()` opens it from a click anywhere on the field. The rule used
 * to be a constant in the orders module, and the journal screen (and the lost-demand screen before it) never
 * heard of it: three screens, the same defect.
 *
 * Two runtimes, and the rule is written differently in each. THE TWO ARE NOT TEXTUALLY LINKED:
 *  - the admin panel runs Alpine. A Filament form field (`DatePicker::make()`) gets {@see self::OPEN_ON_CLICK}
 *    from {@see self::registerDefaults()} (called from AppServiceProvider), and a hand-written input uses
 *    `<x-admin.date-input>`, which merges {@see self::attributes()};
 *  - the storefront loads NO Alpine (ADR 0005, ADR 0033), so an `x-on:click` there would never run, and
 *    OPEN_ON_CLICK, an Alpine expression over `$el`, is not valid plain JS anyway. `<x-storefront.date-input>`
 *    prints only `data-date-input`, and a plain listener in `public/js/calculator.js` calls `showPicker()`
 *    on a click on such an element.
 * The only atom the two share is the word `showPicker`; the link is by BEHAVIOUR. DateInputRuleTest guards
 * both ends of the storefront contract (the listener in public/js, the attribute the component prints),
 * and a raw `type="date"` anywhere else is red there.
 *
 * P-154: the Alpine value must be an Alpine *expression* or an `if (...)` statement. Alpine compiles an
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
