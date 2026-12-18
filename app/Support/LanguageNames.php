<?php

namespace App\Support;

/**
 * P-674 (ADR 0041): what each language calls itself, and the ordered sets the admin builds from.
 *
 * The names are ENDONYMS - «Українська», «Русский», «Deutsch», «English» - the convention P-672 set for
 * the language switch: a person looking for his own language finds it by the word he already knows,
 * whatever language the panel happens to be in. The alternative, naming each language in the language
 * of the panel, makes «Німецька / German / Deutsch» three different words for one tab.
 *
 * The ORDER is the config's, not this file's: `locales.content` and `locales.admin` (P-671) decide which
 * languages exist and in what order they are shown. This class only knows what to call them, and knows
 * it in one place - until P-674 the two spellings of Russian («Русский» on the catalogue tabs,
 * «Російська» on the pages screen) sat in two files and nobody could see them side by side.
 */
final class LanguageNames
{
    /** @var array<string, string> */
    public const NAMES = [
        'uk' => 'Українська',
        'ru' => 'Русский',
        'de' => 'Deutsch',
        'en' => 'English',
    ];

    /**
     * The languages the CONTENT is kept in, in the order of `config('locales.content')`.
     *
     * @return array<string, string> locale => endonym
     */
    public static function content(): array
    {
        return self::named((array) config('locales.content', []));
    }

    /**
     * The languages the PANEL can be shown in, in the order of `config('locales.admin')`.
     *
     * @return array<string, string> locale => endonym
     */
    public static function admin(): array
    {
        return self::named((array) config('locales.admin', []));
    }

    /**
     * @param  array<int, string>  $locales
     * @return array<string, string>
     */
    private static function named(array $locales): array
    {
        $named = [];

        foreach ($locales as $locale) {
            $code = (string) $locale;
            // A locale with no name here is still shown - by its code, which is ugly on purpose: it is
            // a language somebody added to the config and forgot to name, and silence would hide it.
            $named[$code] = self::NAMES[$code] ?? $code;
        }

        return $named;
    }
}
