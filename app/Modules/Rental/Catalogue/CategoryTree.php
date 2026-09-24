<?php

namespace App\Modules\Rental\Catalogue;

use App\Modules\Rental\Models\CatalogueCategory;
use Illuminate\Support\Facades\DB;

/**
 * The category tree for the rental catalogue admin screen
 * (docs/tasks/P-06-rental-catalogue-page.md). Kept in one place, under the
 * Rental module rather than shared app-wide, because the store catalogue
 * this could theoretically also serve does not exist yet (card's "Межі":
 * "не вигадуй абстракцію під модуль, якого ще немає").
 *
 * Exactly two queries for the whole tree, independent of how many
 * categories or pivot rows exist:
 *
 * 1. every category with its translations (`with('translations')`);
 * 2. every `catalogue_category_product` pair, unaggregated.
 *
 * Both counters per node are folded out of these two datasets in PHP:
 * "own" is the number of pivot rows for that exact category (a plain count
 * — the pivot's unique(product, category) means no dedup is needed there),
 * "with descendants" is the number of *distinct* products across the
 * subtree. The distinction matters because a product can lie in several
 * categories at once (ADR 0016): summing child counts the way the legacy
 * admin did would double-count a product that appears in two sibling
 * subcategories. See CategoryTreeTest for the case that pins this down.
 */
final class CategoryTree
{
    /**
     * @return list<CategoryNode> root nodes, ordered by `sort` then `id`
     */
    public static function build(): array
    {
        $categories = CatalogueCategory::query()
            ->with('translations')
            ->orderBy('sort')
            ->orderBy('id')
            ->get();

        $pairs = DB::table('catalogue_category_product')
            ->select('catalogue_category_id', 'catalogue_product_id')
            ->get();

        /** @var array<int, array<int, true>> $productIdsByCategory */
        $productIdsByCategory = [];

        foreach ($pairs as $pair) {
            $productIdsByCategory[$pair->catalogue_category_id][$pair->catalogue_product_id] = true;
        }

        /** @var array<int, list<CatalogueCategory>> $childrenByParent */
        $childrenByParent = [];

        foreach ($categories as $category) {
            $childrenByParent[$category->parent_id ?? 0][] = $category;
        }

        $buildNode = function (CatalogueCategory $category) use (&$buildNode, &$childrenByParent, $productIdsByCategory): array {
            $subtreeProductIds = $productIdsByCategory[$category->id] ?? [];
            $children = [];

            foreach ($childrenByParent[$category->id] ?? [] as $childCategory) {
                [$childNode, $childProductIds] = $buildNode($childCategory);
                $children[] = $childNode;
                // Union by key (product id), not concatenation: this is
                // exactly where a product shared by two subcategories stops
                // being counted twice.
                $subtreeProductIds += $childProductIds;
            }

            $ownCount = count($productIdsByCategory[$category->id] ?? []);

            return [
                new CategoryNode($category, $ownCount, count($subtreeProductIds), $children),
                $subtreeProductIds,
            ];
        };

        $roots = [];

        foreach ($childrenByParent[0] ?? [] as $rootCategory) {
            [$node] = $buildNode($rootCategory);
            $roots[] = $node;
        }

        return $roots;
    }

    /**
     * @param  list<CategoryNode>  $roots
     */
    public static function find(array $roots, int $categoryId): ?CategoryNode
    {
        foreach ($roots as $root) {
            if ($found = $root->find($categoryId)) {
                return $found;
            }
        }

        return null;
    }

    /**
     * docs/tasks/P-11-catalogue-polish.md, item 1: category ids from a root
     * down to `$categoryId`, or `[]` if it is not in the tree. Pure PHP over
     * the already-built `$roots` — see `CategoryNode::pathIdsTo()`.
     *
     * @param  list<CategoryNode>  $roots
     * @return list<int>
     */
    public static function pathIds(array $roots, int $categoryId): array
    {
        foreach ($roots as $root) {
            if ($path = $root->pathIdsTo($categoryId)) {
                return $path;
            }
        }

        return [];
    }
}
