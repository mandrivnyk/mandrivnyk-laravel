<?php

namespace App\Modules\Sites\Support;

/**
 * P-676 (ADR 0041): which language a storefront page READS its text in, which is not the same
 * question as which language the URL says.
 *
 * Two kinds of served language live here, and keeping them apart is the whole of this class:
 *
 *  - a language with its OWN pages - uk and ru - reads its own rows and nothing else. ADR 0009
 *    says a text in the wrong language is worse than none, and the 473 live addresses of those
 *    two must not move by a byte;
 *  - a language that BORROWS - de and en, by the owner's decision of 18.12 - reads its own row
 *    where there is one and the default language's where there is none. Its address answers 200
 *    with Ukrainian text rather than 404 with nothing, because an address that exists and says
 *    nothing is worse for a visitor than one that answers in a language he did not ask for.
 *
 * The second is an exception to ADR 0009 and is named as one: it is scoped to the languages in
 * `config('locales.borrow_default')` and it ends by itself when those languages have their own
 * texts (P-678), without a line of code changing.
 *
 * What borrows does NOT mean: being advertised. `withOwnPages()` is what hreflang, the language
 * switcher and the sitemap list, and a borrowing language is not in it - telling an index that
 * `/de/` is the German version of a page while it serves Ukrainian would be a lie told in
 * machine-readable form. P-677 decides what, if anything, those languages advertise.
 */
final class ContentLocale
{
    public static function default(): string
    {
        return (string) config('locales.default');
    }

    /** @return list<string> every language the storefront answers in, with its prefix */
    public static function served(): array
    {
        return array_keys((array) config('sites.locales'));
    }

    /** @return list<string> the languages that are advertised: hreflang, the switcher, the sitemap */
    public static function withOwnPages(): array
    {
        return array_values(array_filter(self::served(), fn (string $l) => ! self::borrows($l)));
    }

    public static function borrows(string $locale): bool
    {
        return in_array($locale, (array) config('locales.borrow_default', []), true)
            && $locale !== self::default();
    }

    /**
     * The languages a text is looked for in, in order: the one asked for, then the default if this
     * language borrows. Nothing else - a German page never falls through to Russian.
     *
     * @return list<string>
     */
    public static function chain(?string $locale = null): array
    {
        $locale ??= app()->getLocale();

        return self::borrows($locale) ? [$locale, self::default()] : [$locale];
    }

    /**
     * P-677: the languages THIS page is advertised in - its hreflang set and its entries in the
     * sitemap. Not a property of the site but of the record, which is the whole point of the card:
     * `/de/product/alfa/` is a German page when there is a German name for it and a Ukrainian page
     * wearing a German address when there is not, and an index must be told which.
     *
     * The languages with pages of their own are always in it. That is not an oversight: the guard
     * `rental:catalogue:language-guard` fails on an ACTIVE record missing a name in one of them, so
     * «always» and «where there is a real translation» are the same set there - and writing it this
     * way keeps the 473 live addresses of uk and ru byte for byte, whatever the data does.
     *
     * @param  iterable<object>|null  $translations
     * @return list<string>
     */
    public static function advertisedIn(?iterable $translations): array
    {
        $named = [];
        foreach ($translations ?? [] as $row) {
            if (trim((string) ($row->name ?? '')) !== '') {
                $named[(string) ($row->locale ?? '')] = true;
            }
        }

        return array_values(array_filter(
            self::served(),
            fn (string $locale) => ! self::borrows($locale) || isset($named[$locale]),
        ));
    }

    /**
     * The translation row a page reads, for texts that must exist - a name, a title.
     *
     * The last resort (any row at all) is what the storefront already did before this card, spelled
     * `?? $translations->first()` in eight places: a product with only a Russian name shows that
     * name on the Ukrainian page rather than its slug. It stays, and is now in ONE place, and is
     * ordered - `config('locales.content')`, not the order rows happen to have been inserted in.
     * Without the ordering a German row written today could become the fallback of a Russian page
     * tomorrow, which no one asked for and nothing would have reported.
     *
     * @param  iterable<object>|null  $translations
     */
    public static function row(?iterable $translations, ?string $locale = null): ?object
    {
        $byLocale = [];
        foreach ($translations ?? [] as $row) {
            $key = (string) ($row->locale ?? '');
            $byLocale[$key] ??= $row;
        }

        foreach ([...self::chain($locale), ...(array) config('locales.content', [])] as $candidate) {
            if (isset($byLocale[$candidate])) {
                return $byLocale[$candidate];
            }
        }

        return reset($byLocale) ?: null;
    }

    /**
     * A text that may legitimately be absent - a summary, a description, the kit. Only the chain:
     * a Ukrainian page with no Ukrainian description prints nothing, exactly as before, while a
     * German one falls back to the Ukrainian text.
     *
     * Blank counts as absent: a row whose `description` is `''` is the same gap as no row
     * (LanguageReadiness counts it so too).
     *
     * @param  iterable<object>|null  $translations
     */
    public static function text(?iterable $translations, string $field, ?string $locale = null): ?string
    {
        $byLocale = [];
        foreach ($translations ?? [] as $row) {
            $byLocale[(string) ($row->locale ?? '')] ??= $row;
        }

        foreach (self::chain($locale) as $candidate) {
            $value = trim((string) ($byLocale[$candidate]->{$field} ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }
}
