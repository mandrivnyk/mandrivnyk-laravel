<?php

namespace App\Modules\Delivery\NovaPoshta;

use App\Modules\Delivery\Models\NovaPoshtaBranch;
use App\Modules\Delivery\Models\NovaPoshtaCity;
use App\Modules\Delivery\Models\NovaPoshtaLoad;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * P-343: the ONLY place in the application that speaks to the carrier's server. It is called by the console
 * command alone - never while a page is being answered (the checkout reads {@see Directory}).
 *
 * What legacy does, and what is kept of it (shopProkatNovaPoshta::request): the same endpoint
 * `https://api.novaposhta.ua/v2.0/json/`, model `Address`, the same method `getWarehouses` with `Language UA`
 * and `Limit 500` page by page, the same filters (no postomat, and a status other than `Working` is out), the
 * same timeouts (5 s to connect, 12 s in all), the same refusal on "API key expired". What is NOT kept: the
 * per-keystroke `getCities` and the hour of cache - they are replaced by a load of the whole list at once.
 *
 * THE BOUND of what is loaded: every city that has at least one working branch, and its branches. Not the
 * whole list of the carrier's settlements (a village with no branch cannot be picked for a branch anyway),
 * and cities come out of the branches themselves, so no call to `getCities` is made. How many that is cannot
 * be said without the key; the command prints it after each load.
 *
 * All of the answer is read first, then written in ONE transaction: either the directory becomes the new
 * list or it stays the old one - never half. An empty answer never wipes it. The key is never printed,
 * logged or put in a message: errors are one of the fixed {@see LoadFailed::REASONS}.
 */
final class Loader
{
    public const ENDPOINT = 'https://api.novaposhta.ua/v2.0/json/';

    public const PAGE_SIZE = 500;

    /** 500 a page: 300 pages are 150 000 branches, many times the carrier's whole network. */
    public const MAX_PAGES = 300;

    /**
     * @return array{cities: int, branches: int, skipped: int, removed_cities: int, removed_branches: int}
     */
    public function load(): array
    {
        $key = (string) config('services.nova_poshta.key');
        if ($key === '') {
            throw new LoadFailed('no_key');
        }

        [$cities, $branches, $skipped] = $this->fetch($key);
        if ($branches === []) {
            throw new LoadFailed('empty');
        }

        return $this->write($cities, $branches) + ['skipped' => $skipped];
    }

    /** @return array{0: array<string, array>, 1: array<string, array>, 2: int} */
    private function fetch(string $key): array
    {
        $cities = [];
        $branches = [];
        $skipped = 0;

        for ($page = 1; ; $page++) {
            if ($page > self::MAX_PAGES) {
                throw new LoadFailed('too_many_pages');
            }
            $rows = $this->page($key, $page);

            foreach ($rows as $row) {
                if (! is_array($row)) {
                    $skipped++;

                    continue;
                }
                if (($row['CategoryOfWarehouse'] ?? null) === 'Postomat') {
                    continue;
                }
                if (! empty($row['WarehouseStatus']) && $row['WarehouseStatus'] !== 'Working') {
                    continue;
                }
                $ref = $row['Ref'] ?? null;
                $cityRef = $row['CityRef'] ?? null;
                $cityName = trim((string) ($row['CityDescription'] ?? ''));
                $name = trim((string) ($row['Description'] ?? ''));
                if (! is_string($ref) || ! is_string($cityRef) || ! Directory::isRef($ref) || ! Directory::isRef($cityRef) || $cityName === '' || $name === '') {
                    $skipped++;

                    continue;
                }
                $area = trim((string) ($row['SettlementAreaDescription'] ?? $row['AreaDescription'] ?? ''));
                $cities[$cityRef] = ['ref' => $cityRef, 'name' => mb_substr($cityName, 0, 255), 'area' => $area === '' ? null : mb_substr($area, 0, 255)];
                $address = trim((string) ($row['ShortAddress'] ?? ''));
                $branches[$ref] = [
                    'ref' => $ref, 'city_ref' => $cityRef, 'number' => max(0, (int) ($row['Number'] ?? 0)),
                    'name' => mb_substr($name, 0, 255), 'address' => $address === '' ? null : mb_substr($address, 0, 255),
                ];
            }

            if (count($rows) < self::PAGE_SIZE) {
                return [$cities, $branches, $skipped];
            }
        }
    }

    /** @return list<mixed> */
    private function page(string $key, int $page): array
    {
        try {
            $response = Http::acceptJson()->asJson()->connectTimeout(5)->timeout(12)->retry(2, 1000, throw: false)->post(self::ENDPOINT, [
                'apiKey' => $key, 'modelName' => 'Address', 'calledMethod' => 'getWarehouses',
                'methodProperties' => ['Language' => 'UA', 'Limit' => (string) self::PAGE_SIZE, 'Page' => (string) $page],
            ]);
            $status = $response->status();
            $result = $response->json();
        } catch (Throwable) {
            // Not chained and not reported with its message: the reason is one of the fixed few.
            throw new LoadFailed('transport');
        }

        if (is_array($result) && in_array('API key expired', (array) ($result['errors'] ?? []), true)) {
            throw new LoadFailed('key_expired');
        }
        if ($status !== 200 || ! is_array($result) || empty($result['success']) || ! isset($result['data']) || ! is_array($result['data'])) {
            throw new LoadFailed('bad_answer');
        }

        return array_values($result['data']);
    }

    /**
     * @param  array<string, array>  $cities
     * @param  array<string, array>  $branches
     * @return array{cities: int, branches: int, removed_cities: int, removed_branches: int}
     */
    private function write(array $cities, array $branches): array
    {
        return DB::transaction(function () use ($cities, $branches): array {
            $load = NovaPoshtaLoad::query()->create(['finished_at' => null]);
            $now = now();

            foreach (array_chunk(array_values($cities), 500) as $chunk) {
                NovaPoshtaCity::query()->upsert(
                    array_map(fn (array $r): array => $r + ['load_id' => $load->id, 'created_at' => $now, 'updated_at' => $now], $chunk),
                    ['ref'], ['name', 'area', 'load_id', 'updated_at'],
                );
            }
            foreach (array_chunk(array_values($branches), 500) as $chunk) {
                NovaPoshtaBranch::query()->upsert(
                    array_map(fn (array $r): array => $r + ['load_id' => $load->id, 'created_at' => $now, 'updated_at' => $now], $chunk),
                    ['ref'], ['city_ref', 'number', 'name', 'address', 'load_id', 'updated_at'],
                );
            }

            $removedBranches = NovaPoshtaBranch::query()->where('load_id', '!=', $load->id)->delete();
            $removedCities = NovaPoshtaCity::query()->where('load_id', '!=', $load->id)->delete();
            $load->update(['finished_at' => $now, 'cities' => count($cities), 'branches' => count($branches)]);

            return ['cities' => count($cities), 'branches' => count($branches), 'removed_cities' => $removedCities, 'removed_branches' => $removedBranches];
        });
    }
}
