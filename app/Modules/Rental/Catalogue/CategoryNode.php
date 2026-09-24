<?php

namespace App\Modules\Rental\Catalogue;

use App\Modules\Rental\Models\RentalCategory;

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
        public readonly RentalCategory $category,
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
}
