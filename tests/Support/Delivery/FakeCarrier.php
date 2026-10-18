<?php

namespace Tests\Support\Delivery;

use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * P-358: a stand-in for the carrier that answers the way the carrier's client in legacy is answered - and only that way.
 *
 * `getCities` gives the list of cities; `getWarehouses` gives the branches of ONE city, by its `CityRef` and `Page`, and for a
 * call WITHOUT a `CityRef` it gives nothing, as legacy does (novaposhta2Api.class.php:161-171: `if ($cityRef<>'')`, no `else`).
 * The calls are not recorded here: `Http::recorded()` has them, and {@see self::warehouseCalls()} reads the ones to `getWarehouses`.
 */
final class FakeCarrier
{
    /**
     * @param  list<array<string, mixed>>  $rows  branches as the carrier gives them, each with the `CityRef` and the `CityDescription*`
     *                                            / `SettlementAreaDescription` of its city - from which the list of cities is made
     */
    public static function answering(array $rows): Closure
    {
        $cities = [];
        foreach ($rows as $row) {
            $ref = $row['CityRef'];
            $cities[$ref] ??= array_filter([
                'Ref' => $ref, 'Description' => $row['CityDescription'] ?? '', 'DescriptionRu' => $row['CityDescriptionRu'] ?? null,
                'AreaDescription' => $row['SettlementAreaDescription'] ?? null,
            ], fn ($v) => $v !== null);
        }

        return function (Request $request) use ($rows, $cities) {
            $method = $request['calledMethod'];
            if ($method === 'getCities') {
                return Http::response(['success' => true, 'data' => array_values($cities), 'errors' => []]);
            }
            if ($method === 'getWarehouses') {
                $properties = $request['methodProperties'] ?? [];
                $cityRef = $properties['CityRef'] ?? '';
                $mine = $cityRef === '' ? [] : array_values(array_filter($rows, fn (array $r): bool => $r['CityRef'] === $cityRef));
                $limit = (int) ($properties['Limit'] ?? 500);
                $page = max(1, (int) ($properties['Page'] ?? 1));

                return Http::response(['success' => true, 'data' => array_slice($mine, ($page - 1) * $limit, $limit), 'errors' => []]);
            }

            return Http::response(['success' => false, 'errors' => ['unknown method']]);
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
