<?php

namespace App\Modules\Sites\Support;

/**
 * P-345: the tag and brand archives that production sends to a category with a 301 - the two maps of
 * `legacy/prokat/wa-apps/shop/plugins/prokat/lib/classes/shopProkatLegacyRedirect.class.php`
 * (`$tags`, 25 entries; `$brands`, 7 entries), reached from the plugin's `frontend_search` handler
 * (`shopProkat.plugin.php`, `frontendSearchRedirect()`). The comment there: "maps hold only URLs
 * with real clicks in Search Console (2025-05 ... 2026-09)". R-08 point 20 counted them; it did not
 * name the file, and a search of `.htaccess` finds none (P-345).
 *
 * **Named lists, keyed by what the address can really be.** Legacy keys its maps by a NORMALISED name
 * (lower case, every run of non-letters one space) but reaches the handler only when the archive
 * EXISTS: a tag is looked up with `WHERE name LIKE '<name>'`, a brand by `getValueId()`, both
 * case-insensitive, punctuation-sensitive, and a miss is a 404 before the handler runs. So the
 * observable rule is "the address names a real tag / brand value, ignoring case". The lists below
 * therefore hold the REAL names (measured in the legacy dump on 2026-10-18: all 25 tags exist, each
 * with at least one published product; the 7 brand names are the stems of 8 existing values), and
 * the comparison folds case only. Nothing else is folded: `сумка холодильник на прокат` with a
 * space does not name the tag `сумка-холодильник на прокат`, and legacy answers 404 to it.
 *
 * One thing is decoded the way Webasyst decodes a route parameter: `+` is a space (the legacy test
 * and the links of the old pages write tags as `лыжи+беговые+на+прокат`).
 *
 * Differences from legacy: the accent-blindness of the `ai_ci` collation is not emulated (it never
 * matters for these Cyrillic and Latin names); and a category that is not active makes the address
 * fall through (legacy: `categoryUrl()` returns null and the archive renders): to the tag page of P-344,
 * or a 404 for a brand.
 */
final class RetiredTagAddresses
{
    /** @var array<string, string> real tag name => category slug */
    private const TAGS = [
        'лыжи беговые на прокат' => 'prokat-begovykh-lyzh-Kiev',
        'покат беговых лыж в Киеве' => 'prokat-begovykh-lyzh-Kiev',
        'аренда беговых лыж' => 'prokat-begovykh-lyzh-Kiev',
        'снаряжение для альпинизма на прокат' => 'prokat-alpinistskogo-snaryazheniya-Kiev',
        'прокат снаряжения для альпинизма' => 'prokat-alpinistskogo-snaryazheniya-Kiev',
        'казанок на прокат' => 'prokat-kotelkov-Kiev',
        'тент туристический' => 'prokat-tentov-Kiev',
        'тент от дождя' => 'prokat-tentov-Kiev',
        'прокат тентов Киев' => 'prokat-tentov-Kiev',
        'кошки для альпинизма на прокат' => 'prokat-koshek-Kiev',
        'аренда кошек Киев' => 'prokat-koshek-Kiev',
        'прокат легкой палатки Киев' => 'prokat-arenda-palatok-kiev',
        'палатки Tramp' => 'prokat-arenda-palatok-kiev',
        'прокат каремата Киев' => 'arenda-prokat-kovrikov-kiev',
        'прокат ковриков туристических' => 'arenda-prokat-kovrikov-kiev',
        'сумка-холодильник на прокат' => 'prokat-termosumok-kiev',
        'прокат мангала Киев' => 'prokat-mangala-s-shampurami',
        'прокат каски для альпинизма' => 'prokat-shlemov-kasok',
        'рюкзаки Osprey на прокат' => 'arenda-prokat-ryukzakov-kiev',
        'рюкзак Osprey прокат' => 'arenda-prokat-ryukzakov-kiev',
        'зимний спальник на прокат' => 'arenda-zimnego-spalnika-Kiev',
        'рюкзак для переноски детей прокат' => 'ryukzaki-na-prokat-dlya-perenoski-detey',
        'прокат палаток и спальных мешков' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'прокат гамаш туристических' => 'prokat-bakhil',
        'рюкзак велоштаны на прокат' => 'prokat-veloryukzakov-kiev',
    ];

    /**
     * The values of the brand feature (feature 2 of the legacy dump) whose name, cut at the first
     * bracket, is a key of legacy's `$brands`: 7 names, 8 values (`Osprey` exists with and without
     * a country).
     *
     * @var array<string, string> real brand value => category slug
     */
    private const BRANDS = [
        'FJORD NANSEN (Польша)' => 'prokat-arenda-palatok-kiev',
        'Osprey' => 'arenda-prokat-ryukzakov-kiev',
        'Osprey (США)' => 'arenda-prokat-ryukzakov-kiev',
        'Turbat (Украина)' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'Terra Incognita (Украина)' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'Alprine Pro (Чехия)' => 'prokat-gornolyzhnogo-snaryazheniya-Kiev',
        'Mandrivnyk' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'Tramp (Украина)' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
    ];

    /** Category slug for a tag address segment (already percent-decoded), or null. */
    public static function tagTarget(string $name): ?string
    {
        return self::lookup(self::TAGS, $name);
    }

    /** Category slug for a brand address segment (already percent-decoded), or null. */
    public static function brandTarget(string $name): ?string
    {
        return self::lookup(self::BRANDS, $name);
    }

    /** @return list<string> */
    public static function tagNames(): array
    {
        return array_keys(self::TAGS);
    }

    /** @return list<string> */
    public static function brandNames(): array
    {
        return array_keys(self::BRANDS);
    }

    /** @param array<string, string> $list */
    private static function lookup(array $list, string $name): ?string
    {
        $wanted = mb_strtolower(str_replace('+', ' ', $name), 'UTF-8');
        foreach ($list as $real => $slug) {
            if (mb_strtolower($real, 'UTF-8') === $wanted) {
                return $slug;
            }
        }

        return null;
    }
}
