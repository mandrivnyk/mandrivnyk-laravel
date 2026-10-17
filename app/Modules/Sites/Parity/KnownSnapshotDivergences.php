<?php

namespace App\Modules\Sites\Parity;

/**
 * P-322: the named list of divergences from the production snapshot that are known and cannot go away
 * by themselves. Measured 2026-10-17: 45 addresses; after the fresh dump of 2026-10-17 (P-324) - 10.
 *
 * Why they existed. The snapshot is from 2026-09-22, our database dump was from 2026-09-14: eight days of
 * production edits were in the snapshot and not in our data. This is not an "ignore these fields" rule: it
 * names **each address and each field** and says why, so a row can be deleted the day it stops being true -
 * and a row that stopped being true turns the comparison red (see {@see SnapshotParity::run()}), so the list
 * cannot rot.
 *
 * P-324: the fresh dump (2026-10-17) was loaded and re-imported, and the comparison named 35 of the 36
 * `REWRITTEN` rows as no longer holding (21 products, 14 categories); exactly those were removed, none by
 * hand. Nothing here is added "for the future", and our texts are not rewritten to match the snapshot.
 *
 * Two reasons, counted by {@see self::byReason()}:
 *
 * - {@see self::REWRITTEN} (1 address: `/ru/category/remont-turisticheskogo-snaryazheniya/`, `title` and
 *   `meta_description`) - production rewrote the text after the 2026-09-14 dump. The fresh dump carries the
 *   rewrite (shop_category 58), but this category is NOT imported: P-311 seeds it from
 *   `database/data/repair-category.json` with `legacy_id` NULL and never touches a row that exists, so the
 *   row keeps the text of the old dump. A re-import does not reach it; that is a decision of the owner.
 * - {@see self::BLOG_PARAMS_EMPTY} (9 addresses, the `hreflang` of blog posts) - the snapshot pairs a
 *   Russian post with its Ukrainian one. The link is in the data now: `blog_post_params` holds 42 rows in
 *   the dump of 2026-10-17 (`seo_hreflang_uk`, `seo_hreflang_ru`, written by
 *   `legacy/prokat/tools/seo/blog-winter-articles.sql`). But the importer does not carry the table and the
 *   storefront reads nothing from it (P-320 builds no pairs), so these pages still print no pair. The
 *   constant keeps its old name only so that the tests that name it stay unedited.
 */
final class KnownSnapshotDivergences
{
    public const REWRITTEN = 'production rewrote the text after the 2026-09-14 dump';

    public const BLOG_PARAMS_EMPTY = 'the hreflang link is in blog_post_params (42 rows in the 2026-10-17 dump), but the importer does not carry the table and the storefront does not read it yet';

    /** The day the rows were measured: every row is true as of it. */
    public const MEASURED = '2026-10-17';

    /**
     * Path (as the snapshot has it) => [the fields that differ, reason, fingerprint of our value]. The set of
     * fields is exact: a listed page is matched only by the same set, so one more field on it is an unexplained
     * mismatch. The fingerprint (P-323, {@see self::fingerprint()}) is exact too: our value changing to another
     * divergent one is unexplained as well.
     *
     * @return array<string, array{0: list<string>, 1: string, 2?: string}>
     */
    public static function all(): array
    {
        return [
            '/news/aktivnyy-turizm-v-ukraine-bezgranichnye-vozmozhnosti-dlya-priklyucheniy-v-gorakh/' => [['hreflang'], self::BLOG_PARAMS_EMPTY, 'f40badddf8464f67fe90dca6a6fe1405'],
            '/news/chto-delat-muzhchinam-kotorye-boyatsya-chto-im-vruchat-povestki-v-karpatakh-kogda-oni-poydut-v-pokhod-v-gory-/' => [['hreflang'], self::BLOG_PARAMS_EMPTY, 'f40badddf8464f67fe90dca6a6fe1405'],
            '/news/chto-vzyat-v-pokhod-v-karpaty-osenyu-polnyy-spisok-snaryazheniya/' => [['hreflang'], self::BLOG_PARAMS_EMPTY, 'f40badddf8464f67fe90dca6a6fe1405'],
            '/news/kak-podobrat-razmer-begovykh-lyzh-i-palok/' => [['hreflang'], self::BLOG_PARAMS_EMPTY, 'f40badddf8464f67fe90dca6a6fe1405'],
            '/news/snegostupy-i-koshki-dlya-zimnikh-pokhodov-v-karpatakh--arenda-snaryazheniya-v-ukraine/' => [['hreflang'], self::BLOG_PARAMS_EMPTY, 'f40badddf8464f67fe90dca6a6fe1405'],
            '/ru/category/remont-turisticheskogo-snaryazheniya/' => [['title', 'meta_description'], self::REWRITTEN, '2dfc3055fb613a13d3569886bacb266d'],
            '/turistichniy-prokat-mandrivnyk/aktivniy-turizm-v-ukran-pokhodi-v-gori-veloprogulyanki-ta-nsh-mozhlivost/' => [['hreflang'], self::BLOG_PARAMS_EMPTY, 'f40badddf8464f67fe90dca6a6fe1405'],
            '/turistichniy-prokat-mandrivnyk/shcho-vzyati-v-pokhd-u-karpati-voseni-2026--spisok-sporyadzhennya/' => [['hreflang'], self::BLOG_PARAMS_EMPTY, 'f40badddf8464f67fe90dca6a6fe1405'],
            '/turistichniy-prokat-mandrivnyk/snigostupi-ta-kishki-prokat-v-karpati-pohid-winter/' => [['hreflang'], self::BLOG_PARAMS_EMPTY, 'f40badddf8464f67fe90dca6a6fe1405'],
            '/turistichniy-prokat-mandrivnyk/yakshcho-cholovk-botsya-shcho-yomu-mozhut-vruchiti-povstku-koli-vn-virushit-u-pokhd-u-karpati-vazhlivo-priynyati-klka-zakhodv-oberezhnost-ta-planuvannya/' => [['hreflang'], self::BLOG_PARAMS_EMPTY, 'f40badddf8464f67fe90dca6a6fe1405'],
        ];
    }

    /**
     * P-323: the fingerprint of OUR value of the listed fields - md5 of their JSON, fields in alphabetical
     * order and the keys of a map (hreflang) in alphabetical order. A row that carries one holds only while
     * our text is still the very text it was measured on: another divergent text on a listed address has the
     * same set of fields and used to be swallowed; now it is unexplained. Print it with
     * `sites:snapshot:parity --list` (the `ours=` column) and paste it into the row.
     *
     * @param  array<string, mixed>  $ours  field => our value
     */
    public static function fingerprint(array $ours): string
    {
        $sort = function (mixed $value) use (&$sort): mixed {
            if (! is_array($value)) {
                return $value;
            }
            $value = array_map($sort, $value);
            if (! array_is_list($value)) {
                ksort($value);
            }

            return $value;
        };
        ksort($ours);

        return md5((string) json_encode($sort($ours), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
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
