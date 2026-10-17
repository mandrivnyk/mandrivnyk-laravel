<?php

namespace App\Modules\Sites\Support;

/**
 * P-318: the old addresses of the blogs and where legacy sent them - the six rules of
 * `legacy/prokat/.htaccess` (lines 31-32, 48-49, 51-52), nine address forms. A NAMED list, compared
 * byte for byte (no case folding, no transliteration: P-310, P-317); the tail after the name is a
 * post slug and travels untouched, as `$2` does in the rules.
 *
 * The asymmetry is kept on purpose: the Russian blog lives at `/news/` WITHOUT a prefix, so
 * `/ru/news/...` goes to `/news/...` and the prefix disappears (P-313: not one of the 16 blog
 * addresses of the snapshot is under `/ru/`). The Ukrainian one is `/turistichniy-prokat-mandrivnyk/`.
 *
 * Each target is final: one hop. Registered before the general `/ua/{rest}` rule, which would strip
 * the prefix and land `/ua/news/` on the RUSSIAN blog (200, the wrong language).
 */
final class RetiredBlogAddresses
{
    private const UK = '/turistichniy-prokat-mandrivnyk/';

    private const RU = '/news/';

    /**
     * Old first segments that take a post slug after them: path without slashes => blog address.
     *
     * @var array<string, string>
     */
    private const WITH_POSTS = [
        // `^ua/(news|articles)/?$` and `^ua/(news|articles)/(.+)$`
        'ua/news' => self::UK,
        'ua/articles' => self::UK,
        // `^ru/(news|articles)(/.*)?$ -> /news$2`
        'ru/news' => self::RU,
        'ru/articles' => self::RU,
        // `^articles/?$` and `^articles/(.+)$`
        'articles' => self::RU,
    ];

    /**
     * Old addresses that take no slug: `^ru/turistichniy-prokat-mandrivnyk/?$ -> /news/`.
     *
     * @var array<string, string>
     */
    private const INDEX_ONLY = [
        'ru/turistichniy-prokat-mandrivnyk' => self::RU,
    ];

    /**
     * Final path (with the trailing slash) for an old address, or null. `$path` is the path as the
     * client sent it (still percent-encoded), so a slug passes through unchanged.
     */
    public static function targetOf(string $path): ?string
    {
        $path = trim($path, '/');

        if (isset(self::INDEX_ONLY[$path])) {
            return self::INDEX_ONLY[$path];
        }

        foreach (self::WITH_POSTS as $name => $blog) {
            if ($path === $name) {
                return $blog;
            }
            if (str_starts_with($path, $name.'/')) {
                return $blog.substr($path, strlen($name) + 1).'/';
            }
        }

        return null;
    }

    /** @return string a regular expression (no delimiters) for the route constraint */
    public static function pattern(): string
    {
        $names = array_map('preg_quote', array_keys(self::WITH_POSTS));

        return '(?:'.implode('|', $names).')(?:/.*)?|'.implode('|', array_map('preg_quote', array_keys(self::INDEX_ONLY)));
    }
}
