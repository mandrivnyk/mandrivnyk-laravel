<?php

namespace App\Modules\Rental\Fleet\Sheet;

use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;

/**
 * P-133: the rows of the model-map screen. Read only.
 *
 * A row is a sheet model that has a positive quantity in the proposal, or no quantity at all
 * (P-143), and no `product_id` in the map (or is not in the map at all). The candidate column is
 * shown as it is; it never becomes a decision here.
 *
 * A model with an empty quantity ("the sheet cannot count it", P-125) gives only its short name,
 * never units: it is flagged `short_name_only`. A model with quantity 0 ("zero places") is not
 * listed: nothing is known to name or to count there.
 */
class FleetModelMapRows
{
    public function __construct(private FleetSheetApplier $applier, private FleetModelMap $map) {}

    /**
     * @return array{rows:list<array<string,mixed>>,decided:list<array<string,mixed>>,withUnits:int,shortOnly:int}
     */
    public function build(string $proposalPath, string $mapPath): array
    {
        $proposal = $this->applier->readProposal($proposalPath);
        $mapRows = $this->map->read($mapPath);

        $rows = [];
        $decided = [];
        $withUnits = 0;
        $shortOnly = 0;
        foreach ($proposal as $p) {
            if ($p['units'] !== null && $p['units'] <= 0) {
                continue;
            }
            $noQuantity = $p['units'] === null;
            $noQuantity ? $shortOnly++ : $withUnits++;
            $key = $p['sheet']."\t".$p['model'];
            if (($mapRows[$key]['product_id'] ?? null) !== null) {
                $decided[$key] = ['key' => $key, 'sheet' => $p['sheet'], 'model' => $p['model'], 'units' => $p['units'], 'short_name_only' => $noQuantity, 'product_id' => $mapRows[$key]['product_id']];

                continue;
            }
            $ids = [];
            foreach (explode(',', $mapRows[$key]['candidate'] ?? '') as $c) {
                if (ctype_digit(trim($c)) && (int) trim($c) > 0) {
                    $ids[] = (int) trim($c);
                }
            }
            $rows[$key] = ['key' => $key, 'sheet' => $p['sheet'], 'model' => $p['model'], 'units' => $p['units'], 'short_name_only' => $noQuantity, 'candidate_ids' => $ids];
        }

        $stats = $this->describe(array_merge(...array_column($rows, 'candidate_ids') ?: [[]]));
        foreach ($rows as &$r) {
            $r['candidates'] = array_values(array_filter(array_map(fn (int $id) => $stats[$id] ?? ['id' => $id, 'missing' => true], $r['candidate_ids'])));
        }
        unset($r);

        // P-135: a decision is not final. Its rows are listed too, with what the product is and how
        // many units it already has, so a wrong pairing can be seen and corrected.
        $ids = array_values(array_unique(array_column($decided, 'product_id')));
        $about = $this->describe($ids);
        $have = $ids === [] ? [] : FleetUnit::query()->whereIn('catalogue_product_id', $ids)
            ->selectRaw('catalogue_product_id, count(*) as n')->groupBy('catalogue_product_id')->pluck('n', 'catalogue_product_id')->all();
        foreach ($decided as &$d) {
            $d['product'] = $about[$d['product_id']] ?? ['id' => $d['product_id'], 'missing' => true];
            $d['existing_units'] = (int) ($have[$d['product_id']] ?? 0);
        }
        unset($d);

        // Rows that give units come first: the work that creates the park is not buried under names.
        $first = fn (array $list): array => array_values(array_merge(
            array_filter($list, fn ($r) => ! $r['short_name_only']),
            array_filter($list, fn ($r) => $r['short_name_only']),
        ));

        return ['rows' => $first($rows), 'decided' => $first($decided), 'withUnits' => $withUnits, 'shortOnly' => $shortOnly];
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
