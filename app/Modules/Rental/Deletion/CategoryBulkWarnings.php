<?php

namespace App\Modules\Rental\Deletion;

/**
 * docs/tasks/P-24-delete-guards.md: the category-specific "не блокує, але
 * попереджаємо" summary, totalled across a whole bulk selection for the
 * mass-delete confirmation modal — same two non-blocking effects as the
 * single-category card (`catalogue_category_product` rows that will be
 * cut loose, children that will be reparented to root), but summed only
 * over the categories that would actually be deleted. A category blocked
 * by a canonical product is not going anywhere, so its own children and
 * pivot rows are not counted here — only reported as one more blocked
 * category.
 */
final class CategoryBulkWarnings
{
    public function __construct(
        public readonly int $blockedCount,
        public readonly int $pivotLinksTotal,
        public readonly int $childrenTotal,
    ) {}

    /**
     * `null` when the selection has nothing to say: nothing blocked, no
     * links to cut, no children to reparent. Same rule as
     * `DeletionCheck::warningsSentence()` — a zero consequence is not a
     * warning, and naming it trains people to skip the real one.
     */
    public function sentence(): ?string
    {
        $parts = [];

        if ($this->blockedCount > 0) {
            $parts[] = "Категорій, які видалити не вдасться (є канонічні товари): {$this->blockedCount}";
        }

        if ($this->pivotLinksTotal > 0) {
            $parts[] = "Звʼязків із товарами буде розірвано: {$this->pivotLinksTotal}";
        }

        if ($this->childrenTotal > 0) {
            $parts[] = "Підкатегорій підніметься в корінь: {$this->childrenTotal}";
        }

        if ($parts === []) {
            return null;
        }

        return implode('. ', $parts).'.';
    }
}
