<?php

namespace App\Modules\Rental\Fleet\Sheet;

use App\Modules\Rental\Models\CatalogueProduct;

/**
 * P-133: the rows of the model-map screen. Read only.
 *
 * A row is a sheet model that has a positive quantity in the proposal and no `product_id` in the
 * map (or is not in the map at all). The candidate column is shown as it is; it never becomes a
 * decision here.
 */
class FleetModelMapRows
{
    public function __construct(private FleetSheetApplier $applier, private FleetModelMap $map) {}

    /**
     * @return array{rows:list<array<string,mixed>>,withUnits:int}
     */
    public function build(string $proposalPath, string $mapPath): array
    {
        $proposal = $this->applier->readProposal($proposalPath);
        $mapRows = $this->map->read($mapPath);

        $rows = [];
        $withUnits = 0;
        foreach ($proposal as $p) {
            if ($p['units'] === null || $p['units'] <= 0) {
                continue;
            }
            $withUnits++;
            $key = $p['sheet']."\t".$p['model'];
            if (($mapRows[$key]['product_id'] ?? null) !== null) {
                continue;
            }
            $ids = [];
            foreach (explode(',', $mapRows[$key]['candidate'] ?? '') as $c) {
                if (ctype_digit(trim($c)) && (int) trim($c) > 0) {
                    $ids[] = (int) trim($c);
                }
            }
            $rows[$key] = ['key' => $key, 'sheet' => $p['sheet'], 'model' => $p['model'], 'units' => $p['units'], 'candidate_ids' => $ids];
        }

        $stats = $this->describe(array_merge(...array_column($rows, 'candidate_ids') ?: [[]]));
        foreach ($rows as &$r) {
            $r['candidates'] = array_values(array_filter(array_map(fn (int $id) => $stats[$id] ?? ['id' => $id, 'missing' => true], $r['candidate_ids'])));
        }
        unset($r);

        return ['rows' => array_values($rows), 'withUnits' => $withUnits];
    }

    /**
     * What a candidate is: the three numbers that tell a live product from a dead duplicate.
     *
     * @param  list<int>  $ids
     * @return array<int,array{id:int,name:string,published:bool,variants:int,bookings:int}>
     */
    public function describe(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (CatalogueProduct::query()->whereIn('id', array_unique($ids))->with('translations')
            ->withCount(['variants', 'bookings'])->get() as $p) {
            $out[$p->id] = ['id' => $p->id, 'name' => self::name($p), 'published' => (bool) $p->is_published,
                'variants' => (int) $p->variants_count, 'bookings' => (int) $p->bookings_count];
        }

        return $out;
    }

    public static function name(CatalogueProduct $p): string
    {
        return $p->translations->firstWhere('locale', 'ru')?->name
            ?? $p->translations->firstWhere('locale', 'uk')?->name
            ?? $p->slug;
    }
}
