<?php

namespace Tests\Support\Rental;

use App\Modules\Rental\Etl\LegacyCategoryFieldsSource;
use Illuminate\Support\Collection;

/**
 * In-memory stand-in for the P-90 category fields. Sentinels default to the
 * numbers measured 2026-10-04 (0, 1, 0, 0, 0).
 */
class FakeLegacyCategoryFieldsSource implements LegacyCategoryFieldsSource
{
    /** @var list<object> */
    private array $rows = [];

    /** @var array<int, string> */
    private array $uk = [];

    private int $outOfScope = 0;

    /** @var array<string, int> */
    public array $sentinels = [
        'sort_products_filled' => 0, 'routes_rows' => 1, 'og_rows' => 0, 'dynamic_categories' => 0, 'image_kinds_other' => 0,
    ];

    public function addCategory(
        int $id,
        bool $includeSub = false,
        ?string $filter = null,
        ?string $keywords = null,
        ?string $homepageParam = null,
        int $showMainPage = 0,
        ?string $ukKeywords = null,
    ): static {
        $this->rows[] = (object) [
            'id' => $id,
            'include_sub_categories' => $includeSub ? 1 : 0,
            'show_main_page' => $showMainPage,
            'filter' => $filter,
            'meta_keywords' => $keywords,
            'show_on_homepage_param' => $homepageParam,
        ];
        if ($ukKeywords !== null) {
            $this->uk[$id] = $ukKeywords;
        }

        return $this;
    }

    public function addOutOfScopeCategories(int $count): static
    {
        $this->outOfScope += $count;

        return $this;
    }

    public function categories(): Collection
    {
        return collect($this->rows);
    }

    public function ukKeywords(): array
    {
        return $this->uk;
    }

    public function totalCategories(): int
    {
        return count($this->rows) + $this->outOfScope;
    }

    public function sentinels(): array
    {
        return $this->sentinels;
    }
}
