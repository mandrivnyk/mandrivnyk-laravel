<?php

namespace App\Modules\Rental\Deletion;

/**
 * docs/tasks/P-24-delete-guards.md, updated by
 * docs/tasks/P-27-category-children.md: the category-specific "не блокує,
 * але попереджаємо" summary, totalled across a whole bulk selection for the
 * mass-delete confirmation modal. Only one non-blocking effect is left —
 * `catalogue_category_product` rows that will be cut loose. Children used
 * to be the second one, but since P-27 a category with children blocks
 * instead of warning, so it is folded into `$blockedCount` like any other
 * blocker rather than counted separately. A category blocked by a
 * canonical product or by children is not going anywhere, so its own pivot
 * rows are not counted here either — only reported as one more blocked
 * category.
 */
final class CategoryBulkWarnings
{
    public function __construct(
        public readonly int $blockedCount,
        public readonly int $pivotLinksTotal,
    ) {}

    /**
     * `null` when the selection has nothing to say: nothing blocked, no
     * links to cut. Same rule as `DeletionCheck::warningsSentence()` — a
     * zero consequence is not a warning, and naming it trains people to
     * skip the real one.
     */
    public function sentence(): ?string
    {
        $parts = [];

        if ($this->blockedCount > 0) {
            $parts[] = __('Категорій, які видалити не вдасться (є канонічні товари або підкатегорії): :count', ['count' => $this->blockedCount]);
        }

        if ($this->pivotLinksTotal > 0) {
            $parts[] = __('Звʼязків із товарами буде розірвано: :count', ['count' => $this->pivotLinksTotal]);
        }

        if ($parts === []) {
            return null;
        }

        return implode('. ', $parts).'.';
    }
}
