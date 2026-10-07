<?php

namespace App\Modules\Rental\Fleet\Sheet;

use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\FleetUnit;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * P-123: turns the owner-confirmed proposal (the TSV of P-122) into fleet units.
 *
 * Two phases that never mix. `plan()` only reads: for every row it names the product it
 * guesses, how sure it is, and what would be created. `apply()` executes a plan and is the
 * only place that writes, so a dry run cannot write by construction.
 *
 * The guess is deliberately weak and deliberately visible. Only `confident` (exactly one
 * product whose name ends with the model, token by token) and `assigned` (named by the owner
 * in an assignment file) create anything; `ambiguous`, `tentative` and `none` create
 * nothing, because a unit under the wrong model adds availability where there is none.
 */
class FleetSheetApplier
{
    public const CONFIDENT = 'confident';

    public const ASSIGNED = 'assigned';

    public const AMBIGUOUS = 'ambiguous';

    public const TENTATIVE = 'tentative';

    public const NONE = 'none';

    /**
     * @return list<array{sheet:string,model:string,units:?int}>
     */
    public function readProposal(string $path): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException("Proposal file not found or unreadable: {$path}");
        }
        $lines = preg_split('/\r\n|\n|\r/', trim((string) file_get_contents($path)));
        $header = explode("\t", (string) array_shift($lines));
        foreach (['sheet', 'model', 'units'] as $need) {
            if (! in_array($need, $header, true)) {
                throw new RuntimeException("Not a fleet proposal: column `{$need}` is missing (expected the TSV written by rental:fleet:read-sheet).");
            }
        }
        $rows = [];
        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = array_pad(explode("\t", $line), count($header), '');
            $r = array_combine($header, array_slice($cells, 0, count($header)));
            $units = trim($r['units']);
            if ($units !== '' && ! ctype_digit($units)) {
                throw new RuntimeException("Not a whole number in `units` for model {$r['model']}.");
            }
            $rows[] = ['sheet' => $r['sheet'], 'model' => trim($r['model']), 'units' => $units === '' ? null : (int) $units];
        }

        return $rows;
    }

    /**
     * Assignment file: `model<TAB>product_id`, the owner's answer for rows the guess left open.
     *
     * @return array<string,int>
     */
    public function readAssignments(string $path): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException("Assignment file not found or unreadable: {$path}");
        }
        $map = [];
        foreach (preg_split('/\r\n|\n|\r/', trim((string) file_get_contents($path))) as $line) {
            $cells = explode("\t", $line);
            if (count($cells) < 2 || ! ctype_digit(trim($cells[1]))) {
                continue; // header or blank
            }
            $map[trim($cells[0])] = (int) $cells[1];
        }

        return $map;
    }

    /**
     * Read-only. One entry per proposal row.
     *
     * @param  list<array{sheet:string,model:string,units:?int}>  $rows
     * @param  array<string,int>  $assignments  one-off `--assign`, keyed by model; wins over the map
     * @param  array<string,int>  $map  the committed model map (P-126), keyed by "sheet\tmodel"
     * @return array{rows:list<array<string,mixed>>,summary:array<string,int>,groups:array<int,list<string>>}
     */
    public function plan(array $rows, array $assignments = [], array $map = []): array
    {
        $names = [];
        foreach (CatalogueProductTranslation::query()->get(['catalogue_product_id', 'name']) as $t) {
            $names[$t->catalogue_product_id][] = $this->tokens($t->name);
        }
        $products = CatalogueProduct::query()->withCount('fleetUnits')
            ->get(['id', 'short_name', 'tracks_units', 'fleet_capacity'])->keyBy('id');

        $planned = [];
        foreach ($rows as $row) {
            $planned[] = $this->guess($row, $names, $products, $assignments, $map);
        }

        // Two rows claiming one product by guess: neither is believed. A row the owner assigned
        // (flag or map) is a decision and stands; several models of one product add up (P-126).
        $claims = [];
        foreach ($planned as $i => $p) {
            if ($p['product_id'] !== null) {
                $claims[$p['product_id']][] = $i;
            }
        }
        $groups = [];
        foreach ($claims as $productId => $idx) {
            if (count($idx) > 1) {
                foreach ($idx as $i) {
                    if ($planned[$i]['confidence'] !== self::ASSIGNED) {
                        $planned[$i]['confidence'] = self::AMBIGUOUS;
                        $planned[$i]['note'] = 'several rows claim the same product';
                        $planned[$i]['product_id'] = null;
                    }
                }
            }
        }
        foreach ($planned as $p) {
            if ($p['product_id'] !== null) {
                $groups[$p['product_id']][] = $p['model'];
            }
        }
        $groups = array_filter($groups, fn ($models) => count($models) > 1);

        $summary = ['rows' => count($planned), 'rows_with_units' => 0, 'units_to_create' => 0, 'rows_creating' => 0,
            'confident' => 0, 'unassigned' => 0, 'unmatched_rows' => 0, 'rows_skipped' => 0, 'name_overwrites_skipped' => 0,
            'names_to_set' => 0, 'tracking_to_enable' => 0, 'name_conflicts' => 0, 'products_creating' => 0, 'quantity_empty' => 0, 'quantity_zero' => 0];

        $conflictSeen = [];
        $trackingSeen = [];
        $creatingSeen = [];
        foreach ($planned as &$p) {
            $product = $p['product_id'] === null ? null : $products->get($p['product_id']);
            $p['create'] = 0;
            $p['name'] = 'none';
            $p['skip'] = null;
            $p['enable_tracking'] = false;

            if ($p['units'] === null) {
                $summary['quantity_empty']++;
            } elseif ($p['units'] === 0) {
                $summary['quantity_zero']++;
            }
            $hasUnits = $p['units'] !== null && $p['units'] > 0;
            if ($hasUnits) {
                $summary['rows_with_units']++;
            }
            if ($product === null) {
                $summary['unmatched_rows']++;
                if ($hasUnits) {
                    $summary['unassigned']++;
                    $p['skip'] = 'no confident product';
                    $summary['rows_skipped']++;
                }

                continue;
            }
            if ($hasUnits) {
                $summary['confident']++;
            }

            $current = trim((string) $product->short_name);
            $p['shared'] = isset($groups[$p['product_id']]);
            if ($current === '' && $p['shared']) {
                // Several models, several different names: choosing one would be inventing.
                $p['name'] = 'conflict';
                $base = $p['model'];
                if (! isset($conflictSeen[$p['product_id']])) {
                    $conflictSeen[$p['product_id']] = true;
                    $summary['name_conflicts']++;
                }
            } elseif ($current === '') {
                $p['name'] = 'set';
                $summary['names_to_set']++;
                $base = $p['model'];
            } elseif ($current === $p['model']) {
                $p['name'] = 'same';
                $base = $current;
            } else {
                $p['name'] = 'kept';
                $summary['name_overwrites_skipped']++;
                $base = $current;
            }

            if (! $hasUnits) {
                continue;
            }
            if ($product->fleet_units_count > 0) {
                $p['skip'] = 'model already has units; left untouched';
            } elseif ($product->fleet_capacity !== null) {
                $p['skip'] = 'model has an entered capacity; switching it to unit tracking is the owner\'s call';
            } else {
                $p['create'] = $p['units'];
                $p['base'] = $base;
                $p['enable_tracking'] = ! $product->tracks_units && ! isset($trackingSeen[$p['product_id']]);
                $trackingSeen[$p['product_id']] = true;
            }
            if ($p['skip'] !== null) {
                $summary['rows_skipped']++;
            } else {
                $summary['rows_creating']++;
                if (! isset($creatingSeen[$p['product_id']])) {
                    $creatingSeen[$p['product_id']] = true;
                    $summary['products_creating']++;
                }
                $summary['units_to_create'] += $p['create'];
                $summary['tracking_to_enable'] += $p['enable_tracking'] ? 1 : 0;
            }
        }
        unset($p);

        return ['rows' => $planned, 'summary' => $summary, 'groups' => $groups];
    }

    /**
     * Writes. Each product is its own transaction and is re-checked under a lock, so a unit
     * entered between the plan and the write is not duplicated and nothing existing is
     * renumbered. Several sheet models of one product are written together: their units add up.
     *
     * @param  array{rows:list<array<string,mixed>>,summary:array<string,int>}  $plan
     * @return array{created:int,names_set:int,tracking_enabled:int,skipped:list<string>}
     */
    public function apply(array $plan, int $locationId): array
    {
        $out = ['created' => 0, 'names_set' => 0, 'tracking_enabled' => 0, 'skipped' => []];

        $byProduct = [];
        foreach ($plan['rows'] as $p) {
            if ($p['product_id'] === null || ($p['name'] !== 'set' && $p['create'] === 0)) {
                continue;
            }
            $byProduct[$p['product_id']][] = $p;
        }

        foreach ($byProduct as $productId => $rows) {
            DB::transaction(function () use ($productId, $rows, $locationId, &$out) {
                $product = CatalogueProduct::query()->lockForUpdate()->findOrFail($productId);

                foreach ($rows as $p) {
                    if ($p['name'] === 'set' && trim((string) $product->short_name) === '') {
                        $product->short_name = $p['model'];
                        $product->save();
                        $out['names_set']++;
                    }
                }
                $creating = array_values(array_filter($rows, fn ($p) => $p['create'] > 0));
                if ($creating === []) {
                    return;
                }
                $label = implode(' + ', array_column($creating, 'model'));
                if ($product->fleetUnits()->exists() || $product->fleet_capacity !== null) {
                    $out['skipped'][] = "{$label}: changed since the plan";

                    return;
                }
                $numbers = [];
                $counter = [];
                foreach ($creating as $p) {
                    $base = trim((string) $product->short_name) ?: $p['model'];
                    for ($i = 1; $i <= $p['create']; $i++) {
                        $counter[$base] = ($counter[$base] ?? 0) + 1;
                        $numbers[] = "{$base} №{$counter[$base]}";
                    }
                }
                if (FleetUnit::query()->whereIn('inventory_no', $numbers)->exists()) {
                    $out['skipped'][] = "{$label}: an inventory number is already taken by another model";

                    return;
                }
                if (! $product->tracks_units) {
                    $product->tracks_units = true;
                    $product->save();
                    $out['tracking_enabled']++;
                }
                foreach ($numbers as $no) {
                    FleetUnit::query()->create([
                        'catalogue_product_id' => $product->id,
                        'inventory_no' => $no,
                        'size' => null,
                        'current_location_id' => $locationId,
                        'status' => FleetUnitStatus::Ready,
                        'acquired_at' => null,
                    ]);
                    $out['created']++;
                }
            });
        }

        return $out;
    }

    /** @return array<string,mixed> */
    private function guess(array $row, array $names, $products, array $assignments, array $map = []): array
    {
        $base = $row + ['product_id' => null, 'confidence' => self::NONE, 'note' => '', 'candidates' => 0, 'candidate_ids' => []];
        $model = $row['model'];

        $decided = $assignments[$model] ?? $map[$row['sheet']."\t".$model] ?? null;
        if ($decided !== null) {
            if (! $products->has($decided)) {
                $base['note'] = 'assigned product does not exist';

                return $base;
            }

            return ['product_id' => $decided, 'confidence' => self::ASSIGNED] + $base;
        }

        $want = $this->tokens($model);
        if ($want === []) {
            return $base;
        }
        $tail = [];
        $inside = [];
        foreach ($names as $productId => $variants) {
            foreach ($variants as $tokens) {
                $at = $this->find($tokens, $want);
                if ($at === null) {
                    continue;
                }
                if ($at + count($want) === count($tokens)) {
                    $tail[$productId] = true;
                } else {
                    $inside[$productId] = true;
                }
            }
        }
        if (count($tail) === 1) {
            return ['product_id' => array_key_first($tail), 'confidence' => self::CONFIDENT, 'candidates' => 1] + $base;
        }
        if (count($tail) > 1) {
            return ['confidence' => self::AMBIGUOUS, 'candidates' => count($tail), 'note' => 'several products end with this name', 'candidate_ids' => array_keys($tail)] + $base;
        }
        if ($inside !== []) {
            return ['confidence' => self::TENTATIVE, 'candidates' => count($inside), 'note' => 'the name occurs only inside other names', 'candidate_ids' => array_keys($inside)] + $base;
        }

        return $base;
    }

    /** @return list<string> */
    private function tokens(string $name): array
    {
        return preg_split('/\s+/u', mb_strtolower(trim($name)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    private function find(array $haystack, array $needle): ?int
    {
        for ($i = 0; $i + count($needle) <= count($haystack); $i++) {
            if (array_slice($haystack, $i, count($needle)) === $needle) {
                return $i;
            }
        }

        return null;
    }
}
