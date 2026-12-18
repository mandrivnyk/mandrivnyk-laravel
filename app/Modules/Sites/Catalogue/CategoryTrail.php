<?php

namespace App\Modules\Sites\Catalogue;

use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Sites\Support\ContentLocale;
use App\Modules\Sites\Support\StorefrontUrl;

/**
 * P-315: the chain of categories above a page, root first - the middle of its breadcrumbs.
 *
 * A category page lists its ancestors; a product page lists its canonical category (ADR 0016) and
 * the ancestors of that. Names are in the page's language, with the other language as the fallback
 * and the slug as the last resort, like every name on the storefront. The depth cap guards against a
 * parent cycle, which the data never has.
 */
final class CategoryTrail
{
    /**
     * @return list<array{name: string, url: string}> the url is a path
     */
    public static function of(CatalogueCategory $category, string $locale, bool $includingItself): array
    {
        $trail = [];
        $node = $includingItself ? $category : self::parent($category);

        for ($depth = 0; $node !== null && $depth < 20; $depth++) {
            $translations = $node->translations;
            $trail[] = [
                'name' => (string) (ContentLocale::row($translations, $locale)?->name ?? $node->slug),
                'url' => StorefrontUrl::catalogue($locale, 'category', $node->slug),
            ];
            $node = self::parent($node);
        }

        return array_reverse($trail);
    }

    private static function parent(CatalogueCategory $category): ?CatalogueCategory
    {
        return $category->parent_id === null
            ? null
            : CatalogueCategory::query()->with('translations')->find($category->parent_id);
    }
}
