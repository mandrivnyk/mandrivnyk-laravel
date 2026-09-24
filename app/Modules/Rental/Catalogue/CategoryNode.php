<?php

namespace App\Modules\Rental\Catalogue;

use App\Modules\Rental\Models\CatalogueCategory;

/**
 * One node of the tree built by `CategoryTree::build()` (P-06). Plain data:
 * no Filament dependency here, so a future consumer of the same tree shape
 * (docs/tasks/P-06-rental-catalogue-page.md, "Запити") does not have to pull
 * in the admin layer.
 */
final class CategoryNode
{
    /**
     * @param  list<CategoryNode>  $children
     */
    public function __construct(
        public readonly CatalogueCategory $category,
        public readonly int $ownCount,
        public readonly int $subtreeCount,
        public readonly array $children,
    ) {}

    /**
     * This node's category id plus every descendant's, depth-first. Used to
     * filter the product list when "включно з підкатегоріями" is on — the
     * card explicitly keeps this a `parent_id` walk, not a nested-set range,
     * since the schema does not fix the depth.
     *
     * @return list<int>
     */
    public function categoryIdsInSubtree(): array
    {
        $ids = [$this->category->id];

        foreach ($this->children as $child) {
            array_push($ids, ...$child->categoryIdsInSubtree());
        }

        return $ids;
    }

    /**
     * Depth-first search for a node by category id, starting at this node.
     */
    public function find(int $categoryId): ?self
    {
        if ($this->category->id === $categoryId) {
            return $this;
        }

        foreach ($this->children as $child) {
            if ($found = $child->find($categoryId)) {
                return $found;
            }
        }

        return null;
    }

    /**
     * docs/tasks/P-11-catalogue-polish.md, item 1: the category ids on the
     * path from this node down to `$categoryId` (both ends included), or
     * `null` if `$categoryId` is not in this node's subtree. Walks the tree
     * already built by `CategoryTree::build()` — no query of its own — so
     * computing "which nodes to expand by default" never adds a query.
     *
     * @return ?list<int>
     */
    public function pathIdsTo(int $categoryId): ?array
    {
        if ($this->category->id === $categoryId) {
            return [$this->category->id];
        }

        foreach ($this->children as $child) {
            if ($childPath = $child->pathIdsTo($categoryId)) {
                return [$this->category->id, ...$childPath];
            }
        }

        return null;
    }
}
