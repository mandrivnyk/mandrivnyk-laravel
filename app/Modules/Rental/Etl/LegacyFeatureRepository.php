<?php

namespace App\Modules\Rental\Etl;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read-only access to the legacy `prokat` database for P-89
 * (docs/tasks/P-89-features-etl.md), over the `legacy_prokat` connection
 * bound to the `legacy_ro` user (read grants only).
 *
 * Every id column below is `int`; every comparison is number-to-number
 * (CLAUDE.md: never compare a text column with a number). The only text
 * columns involved, `shop_feature.type` and the dimension `unit`, are
 * compared with strings.
 */
class LegacyFeatureRepository implements LegacyFeatureSource
{
    /** @var list<int>|null */
    private ?array $productIds = null;

    /** @var list<int>|null */
    private ?array $typeIds = null;

    /** @var list<int>|null */
    private ?array $featureIds = null;

    private function connection()
    {
        return DB::connection('legacy_prokat');
    }

    /** @return list<int> */
    private function productIds(): array
    {
        return $this->productIds ??= $this->products()->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    /** @return list<int> */
    private function typeIds(): array
    {
        return $this->typeIds ??= $this->products()->pluck('type_id')->map(fn ($v) => (int) $v)->unique()->values()->all();
    }

    /** @return list<int> */
    private function featureIds(): array
    {
        if ($this->featureIds !== null) {
            return $this->featureIds;
        }

        $viaTypes = $this->connection()->table('shop_type_features')
            ->whereIn('type_id', $this->typeIds())->pluck('feature_id');
        $used = $this->connection()->table('shop_product_features')
            ->whereIn('product_id', $this->productIds())->distinct()->pluck('feature_id');

        $ids = $viaTypes->merge($used)->map(fn ($v) => (int) $v)->unique();

        // A component's container belongs to the scope with it (P-95): the
        // parent link must have something to point at.
        $parents = $this->connection()->table('shop_feature')
            ->whereIn('id', $ids->all())->whereNotNull('parent_id')->where('parent_id', '<>', 0)
            ->pluck('parent_id');

        return $this->featureIds = $ids->merge($parents)->map(fn ($v) => (int) $v)->unique()->sort()->values()->all();
    }

    public function products(): Collection
    {
        return $this->connection()->table('shop_product as sp')
            ->join('shop_prokat as sk', 'sk.product_id', '=', 'sp.id')
            ->tap(fn ($q) => LegacyRentalScope::apply($q, 'sk', 'sp'))
            ->select(['sp.id', 'sp.type_id'])
            ->orderBy('sp.id')
            ->get();
    }

    public function types(): Collection
    {
        return $this->connection()->table('shop_type')
            ->whereIn('id', $this->typeIds())
            ->select(['id', 'name', 'icon', 'sort'])
            ->orderBy('id')
            ->get();
    }

    public function features(): Collection
    {
        return $this->connection()->table('shop_feature')
            ->whereIn('id', $this->featureIds())
            ->select(['id', 'parent_id', 'code', 'status', 'name', 'type', 'selectable', 'multiple'])
            ->orderBy('id')
            ->get();
    }

    public function typeFeatures(): Collection
    {
        return $this->connection()->table('shop_type_features')
            ->whereIn('type_id', $this->typeIds())
            ->select(['type_id', 'feature_id', 'sort'])
            ->orderBy('type_id')->orderBy('feature_id')
            ->get();
    }

    public function dictionary(): Collection
    {
        // Containers have no dictionary rows of their own.
        $features = $this->features()->filter(fn ($f) => LegacyFeatureType::valueType($f->type) !== null && ! LegacyFeatureType::isComposite($f->type));
        $byTable = [
            'varchar' => $features->where('type', 'varchar')->pluck('id')->all(),
            'color' => $features->where('type', 'color')->pluck('id')->all(),
            'double' => $features->where('type', 'double')->pluck('id')->all(),
            'dimension' => $features->filter(fn ($f) => str_starts_with($f->type, 'dimension.'))->pluck('id')->all(),
        ];

        $rows = collect();

        $rows = $rows->merge($this->connection()->table('shop_feature_values_varchar')
            ->whereIn('feature_id', $byTable['varchar'])
            ->selectRaw('feature_id, id, sort, value, NULL as unit, NULL as base, NULL as code')->get());
        $rows = $rows->merge($this->connection()->table('shop_feature_values_color')
            ->whereIn('feature_id', $byTable['color'])
            ->selectRaw('feature_id, id, sort, value, NULL as unit, NULL as base, code')->get());
        $rows = $rows->merge($this->connection()->table('shop_feature_values_double')
            ->whereIn('feature_id', $byTable['double'])
            ->selectRaw('feature_id, id, sort, value, NULL as unit, NULL as base, NULL as code')->get());
        $rows = $rows->merge($this->connection()->table('shop_feature_values_dimension')
            ->whereIn('feature_id', $byTable['dimension'])
            ->selectRaw('feature_id, id, sort, value, unit, value_base_unit as base, NULL as code')->get());

        return $rows->sortBy([['feature_id', 'asc'], ['id', 'asc']])->values();
    }

    public function links(): Collection
    {
        return $this->connection()->table('shop_product_features')
            ->whereIn('product_id', $this->productIds())
            ->select(['product_id', 'sku_id', 'feature_id', 'feature_value_id'])
            ->orderBy('id')
            ->get();
    }

    public function featureUkNames(): array
    {
        $names = [];
        $rows = $this->connection()->table('mylang')
            ->where('type', 'feature')->where('subtype', 'name')->where('locale', 'uk_UA')
            ->whereNotNull('text')->where('text', '<>', '')
            ->select(['type_id', 'text'])->get();
        foreach ($rows as $row) {
            $names[(int) $row->type_id] = $row->text;
        }

        return $names;
    }

    public function valueUkNames(): array
    {
        $names = ['varchar' => [], 'color' => []];
        $rows = $this->connection()->table('mylang')
            ->where('type', 'feature_value')->whereIn('subtype', ['varchar', 'color'])->where('locale', 'uk_UA')
            ->whereNotNull('text')->where('text', '<>', '')
            ->select(['subtype', 'type_id', 'text'])->get();
        foreach ($rows as $row) {
            $names[$row->subtype][(int) $row->type_id] = $row->text;
        }

        return $names;
    }
}
