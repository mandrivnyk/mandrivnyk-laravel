<?php

namespace App\Modules\Sites\Parity;

/**
 * P-323: the named lists behind the three counters of the parity run that were bare numbers.
 * P-322 turned the divergences into a list that turns red both ways ({@see KnownSnapshotDivergences});
 * the same is done here for the others, because a number nobody is bound to quietly becomes another
 * number - a fourth unanswered address would only make "3" into "4".
 *
 * Three lists, each judged by {@see SnapshotParity::run()}: an address that is not in the list is
 * unexplained and fails the run, and a row whose address stopped being so fails it too, or the list
 * would rot. Measured 2026-10-17 (after the fresh dump, P-324): 454 addresses in the snapshot, none
 * unanswered, none extra - so the first two lists are empty. They are empty on purpose: a row
 * "for the future" is exactly the unfalsifiable thing this card removes. When an address lands here
 * the row says the address, the reason and the day it was measured.
 *
 * The third list is not of addresses but of classes of the pages that are answered with 200 and whose
 * title, description and JSON-LD types are NOT compared. The count of each class is pinned, and the
 * command prints every address by name, so "33" can always be unfolded into 33 lines.
 */
final class KnownAddressGaps
{
    /** The day the lists were measured: every row is true as of it. */
    public const MEASURED = '2026-10-17';

    public const CLASS_HOME = 'home';

    public const CLASS_BLOG = 'blog';

    public const CLASS_STATIC = 'static';

    /**
     * Paths the storefront answers 404 where production answered 200/301 => [reason, date measured].
     * Empty on 2026-10-17: the three that stood here (two posts of `/turistichniy-prokat-mandrivnyk/`
     * and one of `/news/`, created on production after the dump of 2026-09-14, P-320) came with the
     * dump of 2026-10-17 (P-324) and are answered now. Not copied back as rows: they are not true.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function unanswered(): array
    {
        return [];
    }

    /**
     * Paths the storefront serves and the snapshot lacks => [reason, date measured]. Empty on
     * 2026-10-17: the one that stood here (a blog post created after the dump, P-320) is in the
     * snapshot's own list now.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function extra(): array
    {
        return [];
    }

    /**
     * Class of the 200 pages that title, description and JSON-LD types are not compared on => [how many
     * addresses, reason, date measured]. Chosen consciously (P-323): the comparison is NOT extended to
     * them; the zone is named instead. Measured 2026-10-17 by asking for the text on every page:
     * the home page and the sixteen blog addresses agree with the snapshot on title and description, the
     * fifteen static pages do not (title and description of the page itself are not in our data yet,
     * P-314). So extending the text to home and blog would cost nothing and extending it to the static
     * pages would put fifteen rows in {@see KnownSnapshotDivergences}; that is the owner's call, not
     * one made inside a card about counters. P-346: the static pages came across (their title and description are the
     * page's own or the plugin's `page` mask) and are compared now, so the class `static` has no row here; the
     * command names them to {@see SnapshotParity::run()} from our data. Their JSON-LD types are still not compared.
     * P-347: home (2) and blog (16) came across too - the command asks for them (`homeAndBlog`), so this list is empty
     * and a page of either class that is not compared fails the run as drift. The constants stay: `blindClass()` still names them.
     *
     * @return array<string, array{0: int, 1: string, 2: string}>
     */
    public static function notCompared(): array
    {
        return [];
    }

    /**
     * P-347: the same for the JSON-LD types, which are NOT the same set as the text. P-360: the static pages (13 with the
     * eight types of the shop's block, the two FAQ pages with eleven) print theirs and are compared, so the class `static`
     * has no row. The blog posts are the one class left: 14 of the 16 blog addresses carry BlogPosting, Organization, Person
     * and WebPage in the snapshot, and our post prints BlogPosting, Organization and WebPage but NO Person - the author's name
     * is not in our data (`author_name` is empty for all 14, legacy takes it from the contact the post belongs to), and a
     * name is not made up. Bringing the posts in before the name is would turn the run red on fourteen addresses; the verdict
     * on each run says how many print types and how many agree. The two blog indexes have none on either side and ARE compared.
     * A class here that is dropped from the list while its pages are still not compared is drift, and fails the run.
     *
     * @return array<string, array{0: int, 1: string, 2: string}>
     */
    public static function typesNotCompared(): array
    {
        return [
            self::CLASS_BLOG => [14, 'the posts print BlogPosting, Organization and WebPage but not Person: the author name is not in our data (P-360); the verdict is measured on every run, not written here', '2026-10-18'],
        ];
    }
}
