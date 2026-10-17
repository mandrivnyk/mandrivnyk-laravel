<?php

namespace App\Modules\Sites\Support;

/**
 * P-319: the old addresses of the three intent landings and where legacy sent them - the four rules
 * of `legacy/prokat/.htaccess` (line 36 and lines 45-47), six source addresses. Two KINDS of rule,
 * kept apart on purpose, each a NAMED list compared byte for byte (P-310, P-317, P-318):
 *
 * 1. {@see self::ROOT_RUSSIAN}: a Russian slug at the root moved under `/ru/`. The address is the
 *    same, only the prefix is added (`^(a|b|c)/?$ -> /ru/$1/`).
 * 2. {@see self::UKRAINIAN_UNDER_RU}: a Ukrainian slug typed under `/ru/` leads to the RUSSIAN slug
 *    of the same page. The LANGUAGE is corrected, not the prefix. The slugs cannot be derived from
 *    each other (`sporyadzhennya` against `snaryazheniya`, `vykhidni` against `vykhodnye`), so the
 *    pairs are typed from the .htaccess.
 *
 * Each target is final: one hop. The targets are the landings of P-321 (config `sites.landings`).
 */
final class RetiredLandingAddresses
{
    /**
     * Kind 1: Russian slugs at the root. Slug => nothing else; the target is `/ru/<slug>/`.
     *
     * @var list<string>
     */
    private const ROOT_RUSSIAN = [
        'prokat-snaryazheniya-dlya-pokhoda',
        'prokat-na-vykhodnye',
        'prokat-snaryazheniya-dlya-grupp',
    ];

    /**
     * Kind 2: Ukrainian slug under `/ru/` => the Russian slug of the same page.
     *
     * @var array<string, string>
     */
    private const UKRAINIAN_UNDER_RU = [
        'ru/prokat-sporyadzhennya-dlya-pokhodu' => 'prokat-snaryazheniya-dlya-pokhoda',
        'ru/prokat-na-vykhidni' => 'prokat-na-vykhodnye',
        'ru/prokat-sporyadzhennya-dlya-grup' => 'prokat-snaryazheniya-dlya-grupp',
    ];

    /** Final path (with the trailing slash) for an old address, or null. */
    public static function targetOf(string $path): ?string
    {
        $path = trim($path, '/');

        if (in_array($path, self::ROOT_RUSSIAN, true)) {
            return '/ru/'.$path.'/';
        }

        if (isset(self::UKRAINIAN_UNDER_RU[$path])) {
            return '/ru/'.self::UKRAINIAN_UNDER_RU[$path].'/';
        }

        return null;
    }

    /** @return string a regular expression (no delimiters) for the route constraint */
    public static function pattern(): string
    {
        return implode('|', array_map('preg_quote', [...self::ROOT_RUSSIAN, ...array_keys(self::UKRAINIAN_UNDER_RU)]));
    }
}
