<?php

namespace App\Modules\Rental\Fleet\Sheet;

/**
 * P-144: sets the strips of the sheet against the bookings of the database. Pure: it is given
 * rows and returns numbers, it opens no connection.
 *
 * Verdict of a strip: `match` (a booking of the same product overlaps its days), `sheet-only`
 * (the model is mapped to a product and no booking overlaps), `unmapped` (the model has no
 * product in the model map, so there is nothing to compare with).
 *
 * Verdict of a booking: `matched` (some strip of its product overlaps), `db-only` (its product is
 * mapped, its days fall in a month the sheet has a block for, and no strip overlaps),
 * `outside-sheet-window` (mapped product, but no block covers its days), `product-not-on-sheet`
 * (no sheet model maps to its product).
 */
final class SheetStripsReconciler
{
    /**
     * @param  list<array<string,mixed>>  $strips
     * @param  list<array<string,mixed>>  $blocks  blocks actually read (sheet, ym)
     * @param  array<string,int>  $decisions  "sheet\tmodel" => product id
     * @param  list<array{id:int,product:int,from:string,to:string}>  $bookings
     * @param  string  $today  Y-m-d; only splits the booking numbers into "ends today or later"
     * @return array{verdicts:list<string>,strips:array<string,int>,bookings:array<string,int>,futureBookings:array<string,int>,byBlock:array<string,array<string,int>>}
     */
    public function reconcile(array $strips, array $blocks, array $decisions, array $bookings, string $today): array
    {
        $productOf = fn (array $s): ?int => $decisions[$s['sheet']."\t".$s['model']] ?? null;

        $byProduct = [];
        foreach ($strips as $s) {
            $p = $productOf($s);
            if ($p !== null) {
                $byProduct[$p][] = [$s['from'], $s['to']];
            }
        }

        $verdicts = [];
        $counts = ['match' => 0, 'sheet-only' => 0, 'unmapped' => 0];
        $byBlock = [];
        $bookingsByProduct = [];
        foreach ($bookings as $b) {
            $bookingsByProduct[$b['product']][] = $b;
        }
        foreach ($strips as $s) {
            $p = $productOf($s);
            $v = 'unmapped';
            if ($p !== null) {
                $v = 'sheet-only';
                foreach ($bookingsByProduct[$p] ?? [] as $b) {
                    if ($b['from'] <= $s['to'] && $b['to'] >= $s['from']) {
                        $v = 'match';
                        break;
                    }
                }
            }
            $verdicts[] = $v;
            $counts[$v]++;
            $byBlock[$s['sheet'].' '.substr($s['from'], 0, 7)][$v] = ($byBlock[$s['sheet'].' '.substr($s['from'], 0, 7)][$v] ?? 0) + 1;
        }
        ksort($byBlock, SORT_STRING);

        // months the sheet covers, per product
        $window = [];
        foreach ($decisions as $key => $p) {
            [$sheet] = explode("\t", $key, 2);
            foreach ($blocks as $bl) {
                if ($bl['sheet'] === $sheet && ($bl['read'] ?? false)) {
                    $window[$p][$bl['ym']] = true;
                }
            }
        }

        $book = ['matched' => 0, 'db-only' => 0, 'outside-sheet-window' => 0, 'product-not-on-sheet' => 0];
        $future = $book;
        foreach ($bookings as $b) {
            $p = $b['product'];
            if (! isset($window[$p])) {
                $v = 'product-not-on-sheet';
            } else {
                $inWindow = false;
                for ($ym = substr($b['from'], 0, 7); $ym <= substr($b['to'], 0, 7); $ym = $this->nextMonth($ym)) {
                    if (isset($window[$p][$ym])) {
                        $inWindow = true;
                        break;
                    }
                }
                $hit = false;
                foreach ($byProduct[$p] ?? [] as [$f, $t]) {
                    if ($f <= $b['to'] && $t >= $b['from']) {
                        $hit = true;
                        break;
                    }
                }
                $v = $hit ? 'matched' : ($inWindow ? 'db-only' : 'outside-sheet-window');
            }
            $book[$v]++;
            if ($b['to'] >= $today) {
                $future[$v]++;
            }
        }

        return ['verdicts' => $verdicts, 'strips' => $counts, 'bookings' => $book, 'futureBookings' => $future, 'byBlock' => $byBlock];
    }

    private function nextMonth(string $ym): string
    {
        [$y, $m] = array_map('intval', explode('-', $ym));

        return $m === 12 ? sprintf('%04d-01', $y + 1) : sprintf('%04d-%02d', $y, $m + 1);
    }
}
