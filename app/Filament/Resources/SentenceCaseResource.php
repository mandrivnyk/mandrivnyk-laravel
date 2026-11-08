<?php

namespace App\Filament\Resources;

use Filament\Resources\Resource;
use Illuminate\Support\Str;

/**
 * P-419: the base of every admin resource.
 *
 * Filament builds the page heading, the breadcrumb and (unless a navigation
 * label is given) the menu entry from Str::ucwords() of the model label,
 * because HasLabels::$hasTitleCaseModelLabel is true. That is English
 * capitalisation: "Видача Й Повернення", "Парк Одиниць". Ukrainian wants a
 * capital only where the language asks for one, so the switch is turned off
 * here, once, and the labels each resource declares are shown as written.
 *
 * Consequence for the labels: $modelLabel is substituted into "Змінити :label",
 * "Перегляд :label" and "Створити :label" (HasLabels::getTitleCaseModelLabel,
 * read by the record pages), so it stands in the accusative, in lower case
 * ("користувача", "локацію"). $pluralModelLabel opens a sentence in the list
 * heading and the breadcrumb (getTitleCasePluralModelLabel), so only its first
 * letter is raised. Filament has no panel-wide switch in this version, hence a base class.
 */
abstract class SentenceCaseResource extends Resource
{
    /**
     * THE LAYOUT OF AN ADMIN FORM - P-639, the owner's rule of 08.11, read before writing a new screen.
     *
     * He found it on the blog editor (P-638): four short sections went down the left and two tall ones down
     * the right, so the left column ran out and left a hole the height of an article's body. Three lines:
     *
     *   1. A HEAVY block - a rich editor, a long text, a table, a repeater - takes the FULL width
     *      (`->columnSpanFull()`). It is not a column; it is a row of its own.
     *   2. SHORT blocks pair up (`->columnSpan(1)`), so the grid fills instead of running out on one side.
     *   3. A TALL block FOLDS (`->collapsible()`), so a long form can be put away. The measure in use is
     *      600 px: above that a section no longer fits beside the rest of the page.
     *
     * None of the three can be read off this file: how tall a section comes out is the grid's answer at the
     * width of the window. So the rule is MEASURED, in `tests/Browser/AdminFormsAreCompactTest.php`, which
     * opens the screens and asks for the gap under the shorter column and for the class `fi-collapsible` on
     * anything over 600 px. A new screen is added to the list there; that is how the rule stays true rather
     * than remembered.
     */
    public const LAYOUT_RULE = 'P-639: heavy blocks full width, short blocks paired, tall blocks collapsible';

    protected static bool $hasTitleCaseModelLabel = false;

    public static function getTitleCasePluralModelLabel(): string
    {
        return Str::ucfirst(static::getPluralModelLabel());
    }
}
