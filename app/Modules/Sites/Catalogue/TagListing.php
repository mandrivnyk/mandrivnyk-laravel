<?php

namespace App\Modules\Sites\Catalogue;

use App\Modules\Rental\Models\CatalogueTag;
use App\Modules\Rental\Models\CatalogueTagTranslation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * P-344: which tag a tag address names and which products its page lists. Ports `shopFrontendTagAction`
 * and `shopProductsCollection::tagPrepare()`.
 *
 * **The address is the NAME, not a slug** (legacy `routing.php` lines 21, 74 and 131: `tag/<tag>/`, the
 * action looks the tag up with `shopTagModel::getByName()`). We have no slug column, and the name lives in
 * the translations, so a tag's address is its name in the language of the page: `/tag/<uk name>/`,
 * `/ru/tag/<ru name>/`. A tag with no name in a language has no address in it (1 of 74 on 2026-10-18).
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
        return CatalogueTagTranslation::query()
            ->with('tag.translations')
            ->where('locale', $locale)
            ->where('name', $name)
            ->orderBy('id')
            ->first()?->tag;
    }

    /**
     * @return array<string, string> language => name, for the languages the tag has a non-empty name in
     */
    public static function names(CatalogueTag $tag): array
    {
        return $tag->translations->filter(fn ($row) => trim((string) $row->name) !== '')
            ->mapWithKeys(fn ($row) => [$row->locale => $row->name])->all();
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
