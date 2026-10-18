<?php

namespace App\Modules\Delivery\NovaPoshta;

use App\Modules\Delivery\Models\NovaPoshtaBranch;
use App\Modules\Delivery\Models\NovaPoshtaCity;
use App\Modules\Delivery\Models\NovaPoshtaLoad;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * P-358: THE LIST IS WALKED CITY BY CITY, the way the carrier's client in legacy does it, and no other way. Paths below are
 * relative to legacy/prokat; `API` = wa-plugins/shipping/novaposhta2/lib/classes/novaposhta2Api.class.php,
 * `NP` = wa-apps/shop/plugins/prokat/lib/classes/shopProkatNovaPoshta.class.php,
 * `SHIP` = wa-plugins/shipping/novaposhta2/lib/novaposhta2Shipping.class.php.
 *
 *   1. ONE `Address` / `getCities` call, no properties (SHIP:149, the whole list, cached two days there). Per row:
 *        Ref               SHIP:852, NP:52                                                      CONFIRMED
 *        Description       API:771, NP:52                                                       CONFIRMED
 *        DescriptionRu     SHIP:850                                                             CONFIRMED
 *        AreaDescription   NP:53                                                                CONFIRMED
 *   2. For EACH city, `Address` / `getWarehouses` with its `CityRef` (API:161-166, NP:63, SHIP:887), page by page:
 *        `Page` 1-based (NP:62), `Limit` 500, `Language` UA (NP:63), stop on a page of fewer than 500 rows (NP:69), at most 30 pages
 *        (NP:62). Per row:
 *        Ref               API:797, NP:67                                                       CONFIRMED
 *        Description       API:221, NP:67                                                       CONFIRMED
 *        DescriptionRu     API:222, SHIP:964                                                    CONFIRMED
 *        Number            NP:67                                                                CONFIRMED
 *        CategoryOfWarehouse = Postomat is out (NP:65); WarehouseStatus other than Working is out (NP:66)   CONFIRMED
 *
 * THERE IS NO CALL WITHOUT A CITY. `getWarehouses` in legacy is `if ($cityRef<>'') { ... }` with no `else` (API:162-169): an empty
 * city gets nothing back, so a whole-country call is not a thing the tree knows. This loader had one (P-343); P-358 removed it, and
 * no second path was left behind "in case": if it is ever proven to work, it is a saving and a card of its own, on that proof.
 *
 * Not read any more, because the tree never reads them (0 occurrences): `CityDescription`, `CityDescriptionRu`,
 * `SettlementAreaDescription`; the city comes from `getCities`. STILL read, NOT CONFIRMED (0 occurrences in the tree, kept from P-343
 * because the checkout shows `address` of a branch and P-358 does not touch the checkout): `ShortAddress`, empty when the carrier
 * does not give it.
 *
 * NOT PROVEN, and cannot be without the key: that one `getCities` call without `Limit` returns the whole list (legacy relied on it,
 * SHIP:149), how many cities there are, and how long one walk takes (one call per city; nothing in the tree says which city has no
 * branch - it has no such flag). The command prints the numbers of the first run.
 *
 * P-343: the ONLY place in the application that speaks to the carrier's server. It is called by the console
 * command alone - never while a page is being answered (the checkout reads {@see Directory}).
 *
 * What legacy does, and what is kept of it (shopProkatNovaPoshta::request): the same endpoint
 * `https://api.novaposhta.ua/v2.0/json/`, the same filters, the same timeouts (5 s to connect, 12 s in all), the same refusal on
 * "API key expired". What is NOT kept: the per-keystroke `getCities` search and the hour of cache - they are replaced by a load
 * of the whole list at once.
 *
 * THE BOUND of what is loaded: every city that has at least one working branch, and its branches. A city of `getCities` with none
 * is counted as skipped (and why), not stored: a village with no branch cannot be picked for a branch anyway.
 *
 * All of the answer is read first, then written in ONE transaction: either the directory becomes the new list or it stays the
 * old one - never half. A failure of `getCities`, an expired key and an answer with no branch at all never touch it: the load says
 * so with the numbers it had reached and fails. A city whose own calls failed (after their retries) is skipped and counted, and its
 * old rows stay (P-358, the owner's decision of 2026-10-18): a failed run can only keep or improve the directory, so no threshold
 * is needed, and the command exits non-zero when even one city was skipped. The key is never printed, logged or put in a message: errors are one
 * of the fixed {@see LoadFailed::REASONS}.
 */
final class Loader
{
    public const ENDPOINT = 'https://api.novaposhta.ua/v2.0/json/';

    public const PAGE_SIZE = 500;

    /** NP:62 asks 1..30 pages of 500 for one city. */
    public const MAX_PAGES = 30;

    /** P-354: whether the key is set - a state of the setup, not a failure. The key itself is never handed out. */
    public function hasKey(): bool
    {
        return (string) config('services.nova_poshta.key') !== '';
    }

    /**
     * @return array{cities: int, branches: int, skipped: int, skipped_why: array<string, int>, failed_cities: int, failed_names: list<string>, removed_cities: int, removed_branches: int}
     */
    public function load(): array
    {
        $key = (string) config('services.nova_poshta.key');
        if ($key === '') {
            throw new LoadFailed('no_key');
        }

        [$cities, $branches, $skipped, $failed] = $this->fetch($key);
        if ($branches === []) {
            throw new LoadFailed('empty', ['stage' => 'branches', 'cities' => 0, 'branches' => 0]);
        }

        return $this->write($cities, $branches, array_keys($failed)) + [
            'skipped' => array_sum($skipped), 'skipped_why' => $skipped,
            'failed_cities' => count($failed), 'failed_names' => array_slice(array_values($failed), 0, 10),
        ];
    }

    /**
     * P-358, the dry run: asks `getCities` and nothing else, writes nothing (no row, no record of a load), and says how many cities a
     * full load would walk and how many calls that is at most (30 pages a city, NP:62; at least one call a city).
     *
     * @return array{cities: int, calls_min: int, calls_max: int, skipped: int}
     */
    public function dryRun(): array
    {
        $key = (string) config('services.nova_poshta.key');
        if ($key === '') {
            throw new LoadFailed('no_key');
        }

        [$listed, $skipped] = $this->listCities($key);

        return ['cities' => count($listed), 'calls_min' => count($listed) + 1, 'calls_max' => count($listed) * self::MAX_PAGES + 1, 'skipped' => $skipped];
    }

    /** @return array{0: array<string, array>, 1: int} the cities of `getCities` that have a key and a name, and how many had not */
    private function listCities(string $key): array
    {
        $listed = [];
        $skipped = 0;
        foreach ($this->call($key, 'getCities', null, 'cities', 0, 0) as $row) {
            $ref = is_array($row) ? ($row['Ref'] ?? null) : null;
            $name = is_array($row) ? trim((string) ($row['Description'] ?? '')) : '';
            if (! is_string($ref) || ! Directory::isRef($ref) || $name === '') {
                $skipped++;

                continue;
            }
            $area = trim((string) ($row['AreaDescription'] ?? ''));
            $listed[$ref] = [
                'ref' => $ref, 'name' => mb_substr($name, 0, 255), 'name_ru' => self::second($row['DescriptionRu'] ?? null),
                'area' => $area === '' ? null : mb_substr($area, 0, 255),
            ];
        }
        if ($listed === []) {
            throw new LoadFailed('no_cities', ['stage' => 'cities', 'cities' => 0, 'branches' => 0]);
        }

        return [$listed, $skipped];
    }

    /** @return array{0: array<string, array>, 1: array<string, array>, 2: array<string, int>, 3: array<string, string>} cities with a branch, branches, skipped by reason, failed cities (ref => name) */
    private function fetch(string $key): array
    {
        $cities = [];
        $branches = [];
        $failed = [];
        $skipped = ['city_without_key_or_name' => 0, 'city_without_working_branch' => 0, 'branch_without_key_or_name' => 0];

        [$listed, $skipped['city_without_key_or_name']] = $this->listCities($key);

        foreach ($listed as $cityRef => $city) {
            $found = 0;
            $mine = [];
            try {
                for ($page = 1; ; $page++) {
                    if ($page > self::MAX_PAGES) {
                        throw new LoadFailed('too_many_pages');
                    }
                    $rows = $this->call(
                        $key, 'getWarehouses',
                        ['CityRef' => $cityRef, 'Language' => 'UA', 'Limit' => (string) self::PAGE_SIZE, 'Page' => (string) $page],
                        'branches', count($cities), count($branches),
                    );

                    foreach ($rows as $row) {
                        if (! is_array($row)) {
                            $skipped['branch_without_key_or_name']++;

                            continue;
                        }
                        if (($row['CategoryOfWarehouse'] ?? null) === 'Postomat') {
                            continue;
                        }
                        if (! empty($row['WarehouseStatus']) && $row['WarehouseStatus'] !== 'Working') {
                            continue;
                        }
                        $ref = $row['Ref'] ?? null;
                        $name = trim((string) ($row['Description'] ?? ''));
                        if (! is_string($ref) || ! Directory::isRef($ref) || $name === '') {
                            $skipped['branch_without_key_or_name']++;

                            continue;
                        }
                        $address = trim((string) ($row['ShortAddress'] ?? ''));
                        $mine[$ref] = [
                            'ref' => $ref, 'city_ref' => $cityRef, 'number' => max(0, (int) ($row['Number'] ?? 0)),
                            'name' => mb_substr($name, 0, 255), 'name_ru' => self::second($row['DescriptionRu'] ?? null),
                            'address' => $address === '' ? null : mb_substr($address, 0, 255),
                        ];
                        $found++;
                    }

                    if (count($rows) < self::PAGE_SIZE) {
                        break;
                    }
                }
            } catch (LoadFailed $e) {
                // An expired key fails every city alike: that is the load's failure, not a city's.
                if ($e->reason === 'key_expired') {
                    throw $e;
                }
                // P-358: a city that did not answer after its retries is skipped and counted; its old rows stay where they are.
                $failed[$cityRef] = $city['name'];

                continue;
            }
            $branches += $mine;

            if ($found === 0) {
                $skipped['city_without_working_branch']++;

                continue;
            }
            $cities[$cityRef] = $city;
        }

        return [$cities, $branches, $skipped, $failed];
    }

    /** The Russian name of a row: what the carrier gave, trimmed; nothing (not the Ukrainian one) when it gave none. */
    private static function second(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : mb_substr($value, 0, 255);
    }

    /**
     * One call of the carrier. A failure gives one of the fixed reasons, and `$stage` with the two numbers says how far the load had
     * got, so that the command can print them: a failure is a number, not a silent zero.
     *
     * @param  array<string, string>|null  $properties
     * @return list<mixed>
     */
    private function call(string $key, string $method, ?array $properties, string $stage, int $cities, int $branches): array
    {
        $progress = ['stage' => $stage, 'cities' => $cities, 'branches' => $branches];
        try {
            $response = Http::acceptJson()->asJson()->connectTimeout(5)->timeout(12)->retry(2, 1000, throw: false)->post(self::ENDPOINT, [
                'apiKey' => $key, 'modelName' => 'Address', 'calledMethod' => $method, 'methodProperties' => $properties,
            ]);
            $status = $response->status();
            $result = $response->json();
        } catch (Throwable) {
            // Not chained and not reported with its message: the reason is one of the fixed few.
            throw new LoadFailed('transport', $progress);
        }

        if (is_array($result) && in_array('API key expired', (array) ($result['errors'] ?? []), true)) {
            throw new LoadFailed('key_expired', $progress);
        }
        if ($status !== 200 || ! is_array($result) || empty($result['success']) || ! isset($result['data']) || ! is_array($result['data'])) {
            throw new LoadFailed('bad_answer', $progress);
        }

        return array_values($result['data']);
    }

    /**
     * @param  array<string, array>  $cities
     * @param  array<string, array>  $branches
     * @return array{cities: int, branches: int, removed_cities: int, removed_branches: int}
     */
    private function write(array $cities, array $branches, array $keep = []): array
    {
        return DB::transaction(function () use ($cities, $branches, $keep): array {
            $load = NovaPoshtaLoad::query()->create(['finished_at' => null]);
            $now = now();

            foreach (array_chunk(array_values($cities), 500) as $chunk) {
                NovaPoshtaCity::query()->upsert(
                    array_map(fn (array $r): array => $r + ['load_id' => $load->id, 'created_at' => $now, 'updated_at' => $now], $chunk),
                    ['ref'], ['name', 'name_ru', 'area', 'load_id', 'updated_at'],
                );
            }
            foreach (array_chunk(array_values($branches), 500) as $chunk) {
                NovaPoshtaBranch::query()->upsert(
                    array_map(fn (array $r): array => $r + ['load_id' => $load->id, 'created_at' => $now, 'updated_at' => $now], $chunk),
                    ['ref'], ['city_ref', 'number', 'name', 'name_ru', 'address', 'load_id', 'updated_at'],
                );
            }

            // A city that failed to answer keeps its city row and its branches (P-358): they carry an older load_id, which is how
            // the directory knows how stale they are.
            $removedBranches = NovaPoshtaBranch::query()->where('load_id', '!=', $load->id)->whereNotIn('city_ref', $keep)->delete();
            $removedCities = NovaPoshtaCity::query()->where('load_id', '!=', $load->id)->whereNotIn('ref', $keep)->delete();
            $load->update(['finished_at' => $now, 'cities' => count($cities), 'branches' => count($branches)]);

            return ['cities' => count($cities), 'branches' => count($branches), 'removed_cities' => $removedCities, 'removed_branches' => $removedBranches];
        });
    }
}
