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
    protected static bool $hasTitleCaseModelLabel = false;

    public static function getTitleCasePluralModelLabel(): string
    {
        return Str::ucfirst(static::getPluralModelLabel());
    }
}
