<?php

namespace App\Modules\Sites\Catalogue;

use App\Modules\Rental\Models\CatalogueTag;
use App\Modules\Rental\Models\CatalogueTagTranslation;
use App\Modules\Sites\Support\ContentLocale;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * P-344: which tag a tag address names and which products its page lists. Ports `shopFrontendTagAction`
 * and `shopProductsCollection::tagPrepare()`.
 *
 * **The address is the NAME, not a slug** (legacy `routing.php` lines 21, 74 and 131: `tag/<tag>/`, the
 * action looks the tag up with `shopTagModel::getByName()`). We have no slug column, and the name lives in
 * the translations, so a tag's address is its name in the language of the page: `/tag/<uk name>/`,
 * `/ru/tag/<ru name>/`. A tag with no Ukrainian name (1 of 74 on 2026-10-18) has the Russian name in the
 * Ukrainian address, because that is the name the Ukrainian page prints (owner's decision, P-356: a rule, not
 * an exception - no slug, no migration). Nothing is translated: the fallback shows the Russian name as it is.
 *
 * **Products:** the published ones (legacy `p.status = 1`) linked to the tag, by product id - the collection
 * has no order of its own and the tag page switches sorting off (`enable_sorting => false`).
 *
 * Not ported: legacy also finds a tag by its NUMERIC id (`/tag/5/`), a second address for one page that no
 * link of the site has ever printed. It answers 404 here.
 */
final class TagListing
{
    public function __construct(private readonly CatalogueTag $tag) {}

    /** The tag whose name in `$locale` is `$name`, as the column compares (case and accents ignored). */
    public static function find(string $locale, string $name): ?CatalogueTag
    {
        // P-676: a borrowing language (de, en) has no tag names of its own, and the NAME is the
        // address here - so its chain is walked, which means the Ukrainian name answers under
        // `/de/tag/<ukrainian name>/`. Without this the German tag page is the one storefront
        // address that 404s, which is what the sweep of AvailabilityStaysBehindTheBackendTest
        // found the hour de was declared.
        foreach (ContentLocale::chain($locale) as $candidate) {
            $own = CatalogueTagTranslation::query()
                ->with('tag.translations')
                ->where('locale', $candidate)
                ->where('name', $name)
                ->orderBy('id')
                ->first()?->tag;

            if ($own !== null) {
                return $own;
            }
        }

        if ($locale !== self::FALLBACK_FROM) {
            return null;
        }

        // P-356: the Ukrainian address of a tag that has no Ukrainian name is its Russian name. Only such a tag:
        // a Russian name of a tag that HAS a Ukrainian one is not an address under the Ukrainian page.
        foreach (CatalogueTagTranslation::query()->with('tag.translations')
            ->where('locale', self::FALLBACK_TO)->where('name', $name)->orderBy('id')->get() as $row) {
            if (! self::hasOwnName($row->tag)) {
                return $row->tag;
            }
        }

        return null;
    }

    private const FALLBACK_FROM = 'uk';

    private const FALLBACK_TO = 'ru';

    private static function hasOwnName(CatalogueTag $tag): bool
    {
        return $tag->translations->contains(fn ($row) => $row->locale === self::FALLBACK_FROM && trim((string) $row->name) !== '');
    }

    /**
     * @return array<string, string> language => name, for the languages the tag has a non-empty name in; the
     *                               Ukrainian one is the Russian name when there is no other (P-356)
     */
    public static function names(CatalogueTag $tag): array
    {
        $names = $tag->translations->filter(fn ($row) => trim((string) $row->name) !== '')
            ->mapWithKeys(fn ($row) => [$row->locale => $row->name])->all();
        if (! isset($names[self::FALLBACK_FROM]) && isset($names[self::FALLBACK_TO])) {
            $names[self::FALLBACK_FROM] = $names[self::FALLBACK_TO];
        }

        return $names;
    }

    /**
     * @return Collection<int, int> product ids, in listing order
     */
    public function productIds(): Collection
    {
        return DB::table('catalogue_product_tag as link')
            ->join('catalogue_products as product', 'product.id', '=', 'link.catalogue_product_id')
            ->where('link.catalogue_tag_id', $this->tag->id)
            ->where('product.is_published', true)
            ->orderBy('product.id')
            ->pluck('product.id')
            ->map(static fn ($id) => (int) $id);
    }
}
