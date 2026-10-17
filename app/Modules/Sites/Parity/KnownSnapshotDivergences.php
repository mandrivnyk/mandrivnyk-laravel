<?php

namespace App\Modules\Sites\Parity;

/**
 * P-322: the named list of divergences from the production snapshot that are known and cannot go away
 * by themselves. Measured 2026-10-17: 45 addresses.
 *
 * Why they exist. The snapshot is from 2026-09-22, our database dump from 2026-09-14, and there is no
 * fresher dump: eight days of production edits are in the snapshot and not in our data. This is not an
 * "ignore these fields" rule: it names **each address and each field** and says why, so a row can be
 * deleted the day it stops being true - and a row that stopped being true turns the comparison red
 * (see {@see SnapshotParity::run()}), so the list cannot rot.
 *
 * Nothing here is added "for the future", and our texts are not rewritten to match the snapshot: they
 * are the dump's honest data, and the snapshot being newer is a fact, not a defect.
 *
 * Two reasons, counted by {@see self::byReason()}:
 *
 * - {@see self::REWRITTEN} (36 addresses: 21 products, 15 categories; `title` and `meta_description`) -
 *   production rewrote the text after the dump (a hyphen, a space before "л", a brand added, words
 *   moved). 34 of the 36 pages print our data verbatim (their `h1` is inside our `title`). Goes away
 *   with a fresh dump and a re-import.
 * - {@see self::BLOG_PARAMS_EMPTY} (9 addresses, the `hreflang` of blog posts) - the snapshot pairs a
 *   Russian post with its Ukrainian one. The link is **recoverable**:
 *   `legacy/prokat/tools/seo/blog-winter-articles.sql` writes it into `blog_post_params` (keys
 *   `seo_hreflang_uk`, `seo_hreflang_ru`); the table is in our dump and holds **zero rows**, because the
 *   file was run on production after 2026-09-14. A fresh dump brings the link back; until then P-320
 *   builds no pairs, rightly for the data we have.
 */
final class KnownSnapshotDivergences
{
    public const REWRITTEN = 'production rewrote the text after the 2026-09-14 dump';

    public const BLOG_PARAMS_EMPTY = 'blog_post_params has zero rows in the 2026-09-14 dump; the hreflang link is recoverable from a fresh dump';

    /** The day the rows were measured: every row is true as of it. */
    public const MEASURED = '2026-10-17';

    /**
     * Path (as the snapshot has it) => [the fields that differ, reason]. The set of fields is exact: a
     * listed page is matched only by the same set, so one more field on it is an unexplained mismatch.
     *
     * @return array<string, array{0: list<string>, 1: string}>
     */
    public static function all(): array
    {
        return [
            '/category/arenda-zimnego-spalnika-Kiev/' => [['title', 'meta_description'], self::REWRITTEN],
            '/category/prokat-arenda-palatok-kiev/' => [['title', 'meta_description'], self::REWRITTEN],
            '/category/prokat-arenda-spalnikov-kiev/' => [['title', 'meta_description'], self::REWRITTEN],
            '/category/prokat-begovykh-lyzh-Kiev/' => [['title', 'meta_description'], self::REWRITTEN],
            '/category/prokat-koshek-Kiev/' => [['title', 'meta_description'], self::REWRITTEN],
            '/category/prokat-snegostupov-kiev/' => [['title', 'meta_description'], self::REWRITTEN],
            '/category/prokat-zimnikh-palatok-Kiev/' => [['title', 'meta_description'], self::REWRITTEN],
            '/news/aktivnyy-turizm-v-ukraine-bezgranichnye-vozmozhnosti-dlya-priklyucheniy-v-gorakh/' => [['hreflang'], self::BLOG_PARAMS_EMPTY],
            '/news/chto-delat-muzhchinam-kotorye-boyatsya-chto-im-vruchat-povestki-v-karpatakh-kogda-oni-poydut-v-pokhod-v-gory-/' => [['hreflang'], self::BLOG_PARAMS_EMPTY],
            '/news/chto-vzyat-v-pokhod-v-karpaty-osenyu-polnyy-spisok-snaryazheniya/' => [['hreflang'], self::BLOG_PARAMS_EMPTY],
            '/news/kak-podobrat-razmer-begovykh-lyzh-i-palok/' => [['hreflang'], self::BLOG_PARAMS_EMPTY],
            '/news/snegostupy-i-koshki-dlya-zimnikh-pokhodov-v-karpatakh--arenda-snaryazheniya-v-ukraine/' => [['hreflang'], self::BLOG_PARAMS_EMPTY],
            '/product/chaynik-fire-maple-fmc-t2-na-prokat-/' => [['title', 'meta_description'], self::REWRITTEN],
            '/product/chaynik-fire-maple-fmc-t3-na-prokat/' => [['title', 'meta_description'], self::REWRITTEN],
            '/product/maska-bolle-shiny-black-clear/' => [['title', 'meta_description'], self::REWRITTEN],
            '/product/poncho-prokat-BlueField-raincoat/' => [['title', 'meta_description'], self::REWRITTEN],
            '/product/prokat-germomeshka-mandrivnyk-hermobag-100/' => [['title', 'meta_description'], self::REWRITTEN],
            '/product/prokat-germomeshka-mandrivnyk-hermobag-65/' => [['title', 'meta_description'], self::REWRITTEN],
            '/product/prokat-germomeshka-mandrivnyk-hermobag-75/' => [['title', 'meta_description'], self::REWRITTEN],
            '/product/prokat-mandrivnyk-lopatka/' => [['title', 'meta_description'], self::REWRITTEN],
            '/product/prokat-rjukzaka-terra-incognita-Concept-Pro-Lite-60/' => [['title', 'meta_description'], self::REWRITTEN],
            '/product/prokat-rjukzaka-turisticheskogo-terra-incognita-mountain-65/' => [['title', 'meta_description'], self::REWRITTEN],
            '/product/prokat-rukzaka-travel-extreme-bison-100/' => [['title', 'meta_description'], self::REWRITTEN],
            '/product/prokat-shatra-sol-mosquito-lux/' => [['title', 'meta_description'], self::REWRITTEN],
            '/product/prokat-spalynika-pharaon-300/' => [['title', 'meta_description'], self::REWRITTEN],
            '/product/prokat-stola-progarden-adige/' => [['title', 'meta_description'], self::REWRITTEN],
            '/product/prokat-stulev-totem-stul-rybaka-1/' => [['title', 'meta_description'], self::REWRITTEN],
            '/product/prokat-veloryukzaka-Travel-Extreme-Velobaul-70-Litrov/' => [['title', 'meta_description'], self::REWRITTEN],
            '/product/prokat-veloryukzaka-mandrivnyk-bike-65l/' => [['title', 'meta_description'], self::REWRITTEN],
            '/product/rjukzak-na-prokat-commandor-Neve-Tornado-50/' => [['title', 'meta_description'], self::REWRITTEN],
            '/product/rjukzak-naprokat-commandor-neve-caravan-90/' => [['title', 'meta_description'], self::REWRITTEN],
            '/product/ryukzak-na-prokat-tramp-sigurd-60-plus-10-litrov/' => [['title', 'meta_description'], self::REWRITTEN],
            '/product/spalnik-na-prokat-Alaska-450/' => [['title', 'meta_description'], self::REWRITTEN],
            '/ru/category/arenda-zimnego-spalnika-Kiev/' => [['title', 'meta_description'], self::REWRITTEN],
            '/ru/category/prokat-arenda-spalnikov-kiev/' => [['title', 'meta_description'], self::REWRITTEN],
            '/ru/category/prokat-begovykh-lyzh-Kiev/' => [['title', 'meta_description'], self::REWRITTEN],
            '/ru/category/prokat-koshek-Kiev/' => [['title', 'meta_description'], self::REWRITTEN],
            '/ru/category/prokat-snegostupov-kiev/' => [['title', 'meta_description'], self::REWRITTEN],
            '/ru/category/prokat-trekkingovye-palki/' => [['title', 'meta_description'], self::REWRITTEN],
            '/ru/category/prokat-zimnikh-palatok-Kiev/' => [['title', 'meta_description'], self::REWRITTEN],
            '/ru/category/remont-turisticheskogo-snaryazheniya/' => [['title', 'meta_description'], self::REWRITTEN],
            '/turistichniy-prokat-mandrivnyk/aktivniy-turizm-v-ukran-pokhodi-v-gori-veloprogulyanki-ta-nsh-mozhlivost/' => [['hreflang'], self::BLOG_PARAMS_EMPTY],
            '/turistichniy-prokat-mandrivnyk/shcho-vzyati-v-pokhd-u-karpati-voseni-2026--spisok-sporyadzhennya/' => [['hreflang'], self::BLOG_PARAMS_EMPTY],
            '/turistichniy-prokat-mandrivnyk/snigostupi-ta-kishki-prokat-v-karpati-pohid-winter/' => [['hreflang'], self::BLOG_PARAMS_EMPTY],
            '/turistichniy-prokat-mandrivnyk/yakshcho-cholovk-botsya-shcho-yomu-mozhut-vruchiti-povstku-koli-vn-virushit-u-pokhd-u-karpati-vazhlivo-priynyati-klka-zakhodv-oberezhnost-ta-planuvannya/' => [['hreflang'], self::BLOG_PARAMS_EMPTY],
        ];
    }

    /** @return array<string, int> reason => number of addresses */
    public static function byReason(): array
    {
        $count = [];
        foreach (self::all() as [, $reason]) {
            $count[$reason] = ($count[$reason] ?? 0) + 1;
        }
        ksort($count);

        return $count;
    }
}
