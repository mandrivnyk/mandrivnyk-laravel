<?php

namespace App\Modules\Sites\Catalogue;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * P-453: which published products a word of the visitor names. Production's `/search/` has no counterpart in the
 * tree we port (it is the Webasyst word index, `shop_search_index`, 48 260 rows; measured 2026-10-24), so this is a
 * decision of ours, not a port, and it is written down here so the next reader does not have to guess.
 *
 * **Fields:** the product's `name` (the page's rental name) and `item_name` (the thing itself, P-448); then, below the
 * name hits, the names of the product's tags and of its categories (the one it sits in and those it is listed in).
 * NOT searched: the product's summary and description (a text about a tent says "tent" of half the catalogue's other
 * things), the characteristics, the seo fields. Production's index reads all of them, which is why its count is larger.
 *
 * **Words:** the query is cut into words by whitespace (at most {@see self::MAX_WORDS}, the first
 * {@see self::MAX_LENGTH} characters); every word must be found, each in any of the fields, as a part of a word
 * ("namet" is found in "namety" and "namet" alike; "namety" is not found in "namet": no stemming). The column's collation
 * ignores case and accents.
 *
 * **Languages:** the text searched is the one the page prints: the row of the page's language, and, for a product (or
 * tag, or category) that has no row with a name in that language, the other language's row - the same fallback the card
 * and the page of the product apply. A Ukrainian query therefore does not lose a product that only has Russian
 * text, and a Ukrainian word is NOT looked for in the Russian text of a product that has a Ukrainian one (it would
 * find "palatka" under "namet" for nothing). A product with both languages is found by the page's language only.
 *
 * **Safety:** nothing of the query is put into the SQL text; every word is a bound value, and `%`, `_` and the escape
 * character in it are escaped, so a person's "%" is a percent sign and not "anything".
 */
final class ProductSearch
{
    public const MAX_WORDS = 6;

    public const MAX_LENGTH = 100;

    /** The escape character of LIKE; not the backslash, which MariaDB reads differently under some modes. */
    private const ESCAPE = '|';

    /** @return list<string> the words of the query, as the search will use them */
    public static function words(string $query): array
    {
        $query = mb_substr(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $query) ?? '', 0, self::MAX_LENGTH);
        $words = preg_split('/\s+/u', trim($query), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_slice(array_values(array_unique($words)), 0, self::MAX_WORDS);
    }

    /**
     * @param  list<string>  $words
     * @return Collection<int, int> product ids: those that name the words in a name first, then the rest; each by id
     */
    public static function ids(array $words, string $locale): Collection
    {
        if ($words === []) {
            return collect();
        }

        $byName = self::matching($words, $locale, false);
        $everywhere = self::matching($words, $locale, true);

        return $byName->merge($everywhere->diff($byName))->values();
    }

    /** @return Collection<int, int> */
    private static function matching(array $words, string $locale, bool $withTagsAndCategories): Collection
    {
        $query = DB::table('catalogue_products as p')->where('p.is_published', true)->orderBy('p.id');

        foreach ($words as $word) {
            $like = '%'.str_replace([self::ESCAPE, '%', '_'], [self::ESCAPE.self::ESCAPE, self::ESCAPE.'%', self::ESCAPE.'_'], $word).'%';
            $escape = "escape '".self::ESCAPE."'";

            $name = "exists (select 1 from catalogue_product_translations t where t.catalogue_product_id = p.id"
                ." and (t.locale = ? or not exists (select 1 from catalogue_product_translations o where o.catalogue_product_id = t.catalogue_product_id and o.locale = ? and o.name <> ''))"
                ." and (t.name like ? {$escape} or t.item_name like ? {$escape}))";
            $bindings = [$locale, $locale, $like, $like];
            $clause = $name;

            if ($withTagsAndCategories) {
                $tag = "exists (select 1 from catalogue_product_tag l join catalogue_tag_translations t on t.catalogue_tag_id = l.catalogue_tag_id where l.catalogue_product_id = p.id"
                    ." and (t.locale = ? or not exists (select 1 from catalogue_tag_translations o where o.catalogue_tag_id = t.catalogue_tag_id and o.locale = ? and o.name <> ''))"
                    ." and t.name like ? {$escape})";
                $category = "exists (select 1 from catalogue_category_translations t where (t.catalogue_category_id = p.catalogue_category_id"
                    ." or t.catalogue_category_id in (select c.catalogue_category_id from catalogue_category_product c where c.catalogue_product_id = p.id))"
                    ." and (t.locale = ? or not exists (select 1 from catalogue_category_translations o where o.catalogue_category_id = t.catalogue_category_id and o.locale = ? and o.name <> ''))"
                    ." and t.name like ? {$escape})";
                $clause = "({$name} or {$tag} or {$category})";
                array_push($bindings, $locale, $locale, $like, $locale, $locale, $like);
            }

            $query->whereRaw($clause, $bindings);
        }

        return $query->pluck('p.id')->map(static fn ($id) => (int) $id);
    }
}
