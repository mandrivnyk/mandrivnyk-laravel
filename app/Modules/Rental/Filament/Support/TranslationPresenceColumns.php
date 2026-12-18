<?php

namespace App\Modules\Rental\Filament\Support;

use App\Modules\Rental\Catalogue\LanguageReadiness;
use App\Modules\Sites\Support\ContentLocale;
use App\Support\LanguageNames;
use Filament\Tables\Columns\IconColumn;
use Illuminate\Database\Eloquent\Model;

/**
 * P-675: a tick per language of `config('locales.content')` - has this record a translation row
 * in it. One column stood here before, `has_uk_translation` (P-225), written out twice in two
 * lists; with four languages that would have been eight columns written out by hand.
 *
 * Why a column and not only the readiness badge: the badge says what is WRONG, and a missing
 * German name is not wrong yet - it is work not done. A tick says the same thing without calling
 * it a fault, and it sorts and filters, which is what somebody dividing up P-678 needs.
 *
 * The languages the storefront does not serve yet come hidden: the catalogue list is already wide
 * (its own browser test watches that), and two more ticks by default would push the price off the
 * screen to say «no» 302 times. They are one click away under «Стовпці».
 *
 * The name of the Ukrainian column stays `has_uk_translation` - the shape the filters and the two
 * tests that name it already use.
 *
 * Both lists must eager-load `translations`, else this costs a query per row.
 */
final class TranslationPresenceColumns
{
    public static function name(string $locale): string
    {
        return 'has_'.$locale.'_translation';
    }

    /** @return list<IconColumn> */
    public static function make(): array
    {
        // The ones shown by default are the languages with pages of their own; a borrowing language
        // (P-676) is served but shows the default language's text, so its tick is work-in-progress
        // information and lives under «Стовпці».
        $onScreen = ContentLocale::withOwnPages();

        return array_values(array_map(
            fn (string $locale) => IconColumn::make(self::name($locale))
                ->label(mb_strtoupper($locale))
                ->tooltip(LanguageNames::content()[$locale] ?? $locale)
                ->state(fn (Model $record) => (bool) $record->translations->firstWhere('locale', $locale))
                ->boolean()
                ->toggleable(isToggledHiddenByDefault: ! in_array($locale, $onScreen, true)),
            LanguageReadiness::locales(),
        ));
    }
}
