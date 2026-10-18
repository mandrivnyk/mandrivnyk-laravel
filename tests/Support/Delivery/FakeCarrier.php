<?php

namespace Tests\Support\Delivery;

use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * P-366: a stand-in for the carrier that answers the way the carrier was MEASURED to answer on 2026-10-18 (one request of the owner):
 * `getWarehouses` WITHOUT a `CityRef` gives the branches of the whole country, `Page` by `Limit`, with `info.totalCount` - the number
 * of ALL rows, not of the page. With a `CityRef` it gives that city's rows (the way legacy asks); nothing else is known to the stand-in:
 * a call to any other method, `getCities` included, is answered `success: false`, so a loader that still asks for it goes red.
 * (P-358 had a stand-in that refused a call without a city; that was our reading of the legacy client, not the carrier, and is gone.)
 *
 * The calls are not recorded here: `Http::recorded()` has them, and {@see self::warehouseCalls()} reads the ones to `getWarehouses`.
 */
final class FakeCarrier
{
    /**
     * @param  list<array<string, mixed>>  $rows  branches as the carrier gives them, each with the `CityRef` and the `CityDescription*`
     *                                            / `SettlementAreaDescription` of its city - from which the loader makes the cities
     */
    public static function answering(array $rows): Closure
    {
        return function (Request $request) use ($rows) {
            if ($request['calledMethod'] !== 'getWarehouses') {
                return Http::response(['success' => false, 'errors' => ['unknown method']]);
            }
            $properties = $request['methodProperties'] ?? [];
            $cityRef = $properties['CityRef'] ?? '';
            $mine = $cityRef === '' ? $rows : array_values(array_filter($rows, fn (array $r): bool => $r['CityRef'] === $cityRef));
            $limit = (int) ($properties['Limit'] ?? 500);
            $page = max(1, (int) ($properties['Page'] ?? 1));

            return Http::response([
                'success' => true, 'data' => array_slice($mine, ($page - 1) * $limit, $limit),
                'info' => ['totalCount' => count($mine)], 'errors' => [],
            ]);
        };
    }

    /**
     * The country of $total rows without holding it in memory: a page is made when it is asked for. `info.totalCount` is $total,
     * as the owner measured (55 137) - the rows only exist for the page being answered. Without a `CityRef` only.
     *
     * @param  Closure(int): array<string, mixed>  $row  the row number $i (1-based)
     */
    public static function generating(int $total, Closure $row): Closure
    {
        return function (Request $request) use ($total, $row) {
            $properties = $request['methodProperties'] ?? [];
            if ($request['calledMethod'] !== 'getWarehouses' || ($properties['CityRef'] ?? '') !== '') {
                return Http::response(['success' => false, 'errors' => ['unknown method']]);
            }
            $limit = (int) ($properties['Limit'] ?? 500);
            $from = (max(1, (int) ($properties['Page'] ?? 1)) - 1) * $limit + 1;
            $data = [];
            for ($i = $from; $i < $from + $limit && $i <= $total; $i++) {
                $data[] = $row($i);
            }

            return Http::response(['success' => true, 'data' => $data, 'info' => ['totalCount' => $total], 'errors' => []]);
        };
    }

    /** @return list<Request> */
    public static function warehouseCalls(): array
    {
        $calls = [];
        foreach (Http::recorded() as [$request]) {
            if ($request['calledMethod'] === 'getWarehouses') {
                $calls[] = $request;
            }
        }

        return $calls;
    }
}
