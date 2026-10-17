<?php

namespace App\Modules\Sites\Support;

/**
 * P-317: the old addresses of the static pages and where legacy sent them. A NAMED list, copied
 * from `legacy/prokat/.htaccess` lines 24-44 (the 14 rules of the static pages, 21 addresses):
 * never a normalisation of slugs, because case and spelling are significant (P-310 - folding the
 * slugs would break 50 live addresses). Keys are compared byte for byte, without the slashes at
 * the ends; any other spelling is not here and stays a 404.
 *
 * Each target is final: one hop, as in legacy, where these rules stand before the general
 * `^ua/(.+)$ -> /$1` and the comment says "go straight to their final address".
 *
 * NOT here, on purpose: the blog rules (P-318) and the landing rules (P-321). `ua` alone is here
 * only so that `/ua` goes to `/` in one hop and not through the trailing slash first.
 */
final class RetiredPageAddresses
{
    /** @var array<string, string> old path without slashes => final path */
    private const MAP = [
        // `^ua/?$ -> /`
        'ua' => '/',
        // `/ua/<Russian slug>/` -> the Ukrainian page
        'ua/sposoby-oplaty' => '/dostavka-ta-oplata/',
        'ua/dostavka-i-oplata' => '/dostavka-ta-oplata/',
        'ua/garantiya' => '/garantya/',
        'ua/pravila-prokata-i-kompensatsiya' => '/pravila-prokatu-ta-kompensatsya/',
        'ua/snaryazhenie-dlya-turizma-bu' => '/sporyadzhennya-dlya-turizmu-bv/',
        'ua/contact' => '/kontakti/',
        'ua/o-nas' => '/pro-nas/',
        // `/<Russian slug>/` at the root -> the Russian page under /ru/
        'sposoby-oplaty' => '/ru/dostavka-i-oplata/',
        'dostavka-i-oplata' => '/ru/dostavka-i-oplata/',
        'contact' => '/ru/contact/',
        'o-nas' => '/ru/o-nas/',
        'garantiya' => '/ru/garantiya/',
        'pravila-prokata-i-kompensatsiya' => '/ru/pravila-prokata-i-kompensatsiya/',
        'snaryazhenie-dlya-turizma-bu' => '/ru/snaryazhenie-dlya-turizma-bu/',
        // `/ru/<Ukrainian slug>/` -> the Russian slug
        'ru/sposoby-oplaty' => '/ru/dostavka-i-oplata/',
        'ru/dostavka-ta-oplata' => '/ru/dostavka-i-oplata/',
        'ru/garantya' => '/ru/garantiya/',
        'ru/pravila-prokatu-ta-kompensatsya' => '/ru/pravila-prokata-i-kompensatsiya/',
        'ru/sporyadzhennya-dlya-turizmu-bv' => '/ru/snaryazhenie-dlya-turizma-bu/',
        'ru/kontakti' => '/ru/contact/',
        'ru/pro-nas' => '/ru/o-nas/',
    ];

    /** Final path for an old address (slashes at the ends ignored, nothing else), or null. */
    public static function targetOf(string $path): ?string
    {
        return self::MAP[trim($path, '/')] ?? null;
    }

    /** @return list<string> the old paths without slashes, for the route constraint */
    public static function paths(): array
    {
        return array_map('strval', array_keys(self::MAP));
    }
}
