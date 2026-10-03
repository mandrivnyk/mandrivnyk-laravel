<?php

namespace App\Modules\Rental\Etl;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read-only access to the category fields in the legacy `prokat` database
 * (P-90), over the `legacy_prokat` connection bound to `legacy_ro`. The scope
 * is whatever `LegacyCatalogueSource::categories()` returns, so it cannot
 * drift from the category import.
 */
class LegacyCategoryFieldsRepository implements LegacyCategoryFieldsSource
{
    public function __construct(private readonly LegacyCatalogueSource $catalogue) {}

    private function connection()
    {
        return DB::connection('legacy_prokat');
    }

    public function categories(): Collection
    {
        $ids = $this->catalogue->categories()->pluck('id')->map(fn ($id) => (int) $id)->all();

        if ($ids === []) {
            return collect();
        }

        return $this->connection()->table('shop_category as sc')
            ->leftJoin('shop_category_params as p', function ($join) {
                $join->on('p.category_id', '=', 'sc.id')->where('p.name', '=', 'show_on_homepage');
            })
            ->whereIn('sc.id', $ids)
            ->select([
                'sc.id',
                'sc.include_sub_categories',
                'sc.show_main_page',
                'sc.filter',
                'sc.meta_keywords',
                'p.value as show_on_homepage_param',
            ])
            ->orderBy('sc.id')
            ->get();
    }

    public function ukKeywords(): array
    {
        return $this->connection()->table('mylang')
            ->where('locale', 'uk_UA')
            ->where('type', 'category')
            ->where('subtype', 'meta_keywords')
            ->whereNotNull('text')
            ->where('text', '<>', '')
            ->pluck('text', 'type_id')
            ->mapWithKeys(fn (string $text, string $typeId) => [(int) $typeId => $text])
            ->all();
    }

    public function totalCategories(): int
    {
        return (int) $this->connection()->table('shop_category')->count();
    }

    public function sentinels(): array
    {
        $c = $this->connection();

        return [
            'sort_products_filled' => (int) $c->table('shop_category')->whereNotNull('sort_products')->where('sort_products', '<>', '')->count(),
            'routes_rows' => (int) $c->table('shop_category_routes')->count(),
            'og_rows' => (int) $c->table('shop_category_og')->count(),
            'dynamic_categories' => (int) $c->table('shop_category')->where('type', '<>', 0)->count(),
            'image_kinds_other' => (int) $c->table('shop_wmimageincat_images')->where('type_image', '<>', 'image')->count(),
        ];
    }
}
