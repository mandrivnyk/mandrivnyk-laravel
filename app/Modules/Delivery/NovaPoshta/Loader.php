<?php

namespace App\Modules\Delivery\NovaPoshta;

use App\Modules\Delivery\Models\NovaPoshtaBranch;
use App\Modules\Delivery\Models\NovaPoshtaCity;
use App\Modules\Delivery\Models\NovaPoshtaLoad;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * P-366: THE COUNTRY IS WALKED IN ONE PASS, `getWarehouses` WITHOUT A `CityRef`, page by page, and the cities are made from the
 * branch rows. This is the plan of P-343 again, and it replaces the walk city by city of P-358.
 *
 * WHY IT WAS ABANDONED, AND WHY IT IS BACK. P-358 read the carrier's client in legacy (`getWarehouses` is `if ($cityRef<>'') { ... }`
 * with no `else`, novaposhta2Api.class.php:162-169; the plugin refuses a non-UUID city too, NP:60) and concluded that the carrier
 * does not answer a call without a city. That was a conclusion about OUR CLIENT'S CAUTION, not about the carrier: "our client does not
 * ask so" and "the carrier does not answer so" are two different statements. The owner measured it with ONE request on 2026-10-18,
 * after the key appeared: `getWarehouses` without `CityRef` gave `success: true`, 500 rows, `info.totalCount` 55 137, 54 fields to
 * a row, 232 different `CityRef` on that one page. A walk city by city was 11 229 cities, 11 230 calls at least and 336 871 at most,
 * about an hour a night; the walk of the country is 111 pages (55 137 / 500, rounded up). The tree stays the oracle for what the
 * production DOES; it is not a proof of what the carrier CANNOT do.
 *
 * `getCities` IS GONE. It was added by P-358 only to get a city's name and region, because the five fields below had "0 occurrences in
 * the tree"; the 2026-10-18 measurement found all five in the branch row, so the second call has nothing left to give. Its only live
 * use was the dry run of P-358, which counted 11 229 cities and so priced the walk city by city.
 *
 * Paths below are relative to legacy/prokat; `API` = wa-plugins/shipping/novaposhta2/lib/classes/novaposhta2Api.class.php, `NP` =
 * wa-apps/shop/plugins/prokat/lib/classes/shopProkatNovaPoshta.class.php. The call: `Address` / `getWarehouses`, `Page` 1-based (NP:62),
 * `Limit` 500, `Language` UA (NP:63), stop on a page of fewer than 500 rows (NP:69). Per row:
 *
 *   Ref, Description, DescriptionRu, Number, CategoryOfWarehouse (Postomat is out, NP:65), WarehouseStatus (other than Working is
 *     out, NP:66)                                                                      CONFIRMED BY THE TREE
 *   CityRef, CityDescription, CityDescriptionRu, SettlementAreaDescription, ShortAddress, ShortAddressRu
 *                                                                                       CONFIRMED BY THE ANSWER (the owner's request
 *                                                                                       of 2026-10-18), not by the tree (0 occurrences)
 *
 * Russian names: the city (`CityDescriptionRu`), the branch (`DescriptionRu`) and its address (`ShortAddressRu`) are kept beside the
 * Ukrainian ones; where the carrier gave none the Ukrainian one is shown and the command COUNTS such rows. The region has no Russian
 * field in the row (`SettlementAreaDescription` only), so it stays Ukrainian on /ru/.
 *
 * THE CITIES are derived: a city exists in the directory iff the load saw at least one working branch (not a postomat, status Working)
 * with a valid `CityRef` and a name for it. Its name, region and Russian name are the first non-empty ones among its rows. A branch
 * with no valid city key or no city name is skipped and counted (`branch_without_city_key_or_name`).
 *
 * THE RULE OF SKIPPING (P-358, the owner's decision of 2026-10-18), moved from the city to the PAGE: a page that did not answer after its
 * retries is skipped and counted, the rows of the pages before and after it are kept, and the command exits non-zero. What changed with
 * it: a city is no longer a unit of failure, so a skipped page is not a named city, and rows that would have been on that page cannot
 * be told from rows that left the carrier's list. Therefore a load with a skipped page REMOVES NOTHING (the old rows of anything not
 * seen stay, under their older `load_id`), and a load without one removes what the carrier no longer lists, as before. Still: a failed
 * run can only keep or improve the directory. Two additions of this card, both to stop an outage from costing hours: three skipped
 * pages in a row fail the whole load (the carrier is evidently down; nothing is written), and the walk is cut at MAX_PAGES.
 *
 * NOT PROVEN, and cannot be without the live service: how many cities and branches the full walk keeps (55 137 is the carrier's own
 * `totalCount`, before the postomats and closed branches are dropped), how many rows carry no Russian field, and how long 111 calls
 * take. The command prints all of them after the first run.
 *
 * P-343: the ONLY place in the application that speaks to the carrier's server. It is called by the console
 * command alone - never while a page is being answered (the checkout reads {@see Directory}).
 *
 * What legacy does, and what is kept of it (shopProkatNovaPoshta::request): the same endpoint
 * `https://api.novaposhta.ua/v2.0/json/`, the same filters, the same timeouts (5 s to connect, 12 s in all), the same refusal on
 * "API key expired". What is NOT kept: the per-keystroke search and the hour of cache - they are replaced by a load of the whole list.
 *
 * All of the answer is read first, then written in ONE transaction: either the directory becomes the new list or it stays the
 * old one - never half. An expired key, three skipped pages in a row and an answer with no branch at all never touch it: the load says
 * so with the numbers it had reached and fails. The key is never printed, logged or put in a message: errors are one of the fixed
 * {@see LoadFailed::REASONS}.
 */
final class Loader
{
    public const ENDPOINT = 'https://api.novaposhta.ua/v2.0/json/';

    public const PAGE_SIZE = 500;

    /** A guard, not a bound of the data: 55 137 rows are 111 pages (2026-10-18); 300 pages are 150 000 rows. */
    public const MAX_PAGES = 300;

    /** Pages skipped one after another that mean the carrier is down, not that one page is bad. */
    public const MAX_PAGES_FAILED_IN_A_ROW = 3;

    /** P-354: whether the key is set - a state of the setup, not a failure. The key itself is never handed out. */
    public function hasKey(): bool
    {
        return (string) config('services.nova_poshta.key') !== '';
    }

    /**
     * @return array{cities: int, branches: int, pages: int, rows: int, postomats: int, not_working: int, skipped: int, skipped_why: array<string, int>, failed_pages: int, failed_page_numbers: list<int>, failed_page_why: array<string, int>, removed_cities: int, removed_branches: int}
     */
    public function load(): array
    {
        $key = (string) config('services.nova_poshta.key');
        if ($key === '') {
            throw new LoadFailed('no_key');
        }

        $walk = $this->fetch($key);
        if ($walk['branches'] === []) {
            throw new LoadFailed('empty', ['stage' => 'branches', 'cities' => 0, 'branches' => 0, 'page' => $walk['pages']]);
        }

        // A skipped page hides which old rows are gone from the carrier and which were only on that page: then nothing is removed.
        $written = $this->write($walk['cities'], $walk['branches'], $walk['failed'] === [], array_keys($walk['failed']), array_count_values($walk['failed']));

        return $written + [
            'pages' => $walk['pages'], 'rows' => $walk['rows'], 'postomats' => $walk['postomats'], 'not_working' => $walk['not_working'],
            'skipped' => array_sum($walk['skipped']), 'skipped_why' => $walk['skipped'],
            'failed_pages' => count($walk['failed']), 'failed_page_numbers' => array_keys($walk['failed']), 'failed_page_why' => array_count_values($walk['failed']),
        ];
    }

    /**
     * P-366, the dry run: asks the FIRST page of the walk (the very call the load starts with) and nothing else, writes nothing
     * (no row, no record of a load), and says how many pages a full load would be: the carrier's `info.totalCount` over the page
     * size, rounded up. `total` and `pages` are null when the answer carried no `totalCount`.
     *
     * @return array{total: ?int, pages: ?int, rows_on_page: int}
     */
    public function dryRun(): array
    {
        $key = (string) config('services.nova_poshta.key');
        if ($key === '') {
            throw new LoadFailed('no_key');
        }

        $first = $this->page($key, 1, 0, 0);
        $total = $first['total'];

        return ['total' => $total, 'pages' => $total === null ? null : (int) ceil($total / self::PAGE_SIZE), 'rows_on_page' => count($first['rows'])];
    }

    /**
     * @return array{cities: array<string, array>, branches: array<string, array>, skipped: array<string, int>, failed: array<int, string>, pages: int, rows: int, postomats: int, not_working: int}
     */
    private function fetch(string $key): array
    {
        $cities = [];
        $seenCities = [];
        $branches = [];
        $failed = [];
        $inARow = 0;
        $rows = $postomats = $notWorking = 0;
        $skipped = ['branch_without_key_or_name' => 0, 'branch_without_city_key_or_name' => 0, 'city_without_working_branch' => 0];

        for ($page = 1; ; $page++) {
            if ($page > self::MAX_PAGES) {
                throw new LoadFailed('too_many_pages', ['stage' => 'branches', 'cities' => count($cities), 'branches' => count($branches), 'page' => $page]);
            }
            try {
                $answer = $this->page($key, $page, count($cities), count($branches));
            } catch (LoadFailed $e) {
                // An expired key fails every page alike: that is the load's failure, not a page's.
                if ($e->reason === 'key_expired') {
                    throw $e;
                }
                // P-366 (P-358 moved from the city to the page): a page that did not answer after its retries is skipped and counted.
                // P-367: the page number and why - every page is kept, the reasons are counted from them.
                $failed[$page] = $e->detail !== '' ? $e->detail : $e->reason;
                if (++$inARow >= self::MAX_PAGES_FAILED_IN_A_ROW) {
                    throw new LoadFailed($e->reason, $e->progress);
                }

                continue;
            }
            $inARow = 0;

            foreach ($answer['rows'] as $row) {
                $rows++;
                if (! is_array($row)) {
                    $skipped['branch_without_key_or_name']++;

                    continue;
                }
                $cityKey = $row['CityRef'] ?? null;
                if (is_string($cityKey) && Directory::isRef($cityKey)) {
                    $seenCities[$cityKey] = true;
                }
                if (($row['CategoryOfWarehouse'] ?? null) === 'Postomat') {
                    $postomats++;

                    continue;
                }
                if (! empty($row['WarehouseStatus']) && $row['WarehouseStatus'] !== 'Working') {
                    $notWorking++;

                    continue;
                }
                $ref = $row['Ref'] ?? null;
                $name = trim((string) ($row['Description'] ?? ''));
                if (! is_string($ref) || ! Directory::isRef($ref) || $name === '') {
                    $skipped['branch_without_key_or_name']++;

                    continue;
                }
                $cityName = trim((string) ($row['CityDescription'] ?? ''));
                if (! is_string($cityKey) || ! Directory::isRef($cityKey) || $cityName === '') {
                    $skipped['branch_without_city_key_or_name']++;

                    continue;
                }

                $address = trim((string) ($row['ShortAddress'] ?? ''));
                $branches[$ref] = [
                    'ref' => $ref, 'city_ref' => $cityKey, 'number' => max(0, (int) ($row['Number'] ?? 0)),
                    'name' => mb_substr($name, 0, 255), 'name_ru' => self::second($row['DescriptionRu'] ?? null),
                    'address' => $address === '' ? null : mb_substr($address, 0, 255), 'address_ru' => self::second($row['ShortAddressRu'] ?? null),
                ];

                // The city is the first non-empty of what its rows say; a later row fills only what an earlier one left empty.
                $area = trim((string) ($row['SettlementAreaDescription'] ?? ''));
                $city = $cities[$cityKey] ?? ['ref' => $cityKey, 'name' => mb_substr($cityName, 0, 255), 'name_ru' => null, 'area' => null];
                $city['name_ru'] ??= self::second($row['CityDescriptionRu'] ?? null);
                $city['area'] ??= $area === '' ? null : mb_substr($area, 0, 255);
                $cities[$cityKey] = $city;
            }

            if (count($answer['rows']) < self::PAGE_SIZE) {
                break;
            }
        }

        // Cities met only as postomats, closed branches or branches with no name: not kept, a city with no working branch cannot be picked.
        $skipped['city_without_working_branch'] = count(array_diff_key($seenCities, $cities));

        return [
            'cities' => $cities, 'branches' => $branches, 'skipped' => $skipped, 'failed' => $failed, 'pages' => $page,
            'rows' => $rows, 'postomats' => $postomats, 'not_working' => $notWorking,
        ];
    }

    /** The Russian name of a row: what the carrier gave, trimmed; nothing (not the Ukrainian one) when it gave none. */
    private static function second(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : mb_substr($value, 0, 255);
    }

    /**
     * One page of the walk: `getWarehouses` with no `CityRef` (the carrier answers it, measured 2026-10-18). A failure gives one of the
     * fixed reasons, and the progress says how far the load had got, so that the command can print it: a failure is a number, not a
     * silent zero.
     *
     * @return array{rows: list<mixed>, total: ?int}
     */
    private function page(string $key, int $page, int $cities, int $branches): array
    {
        $progress = ['stage' => 'branches', 'cities' => $cities, 'branches' => $branches, 'page' => $page];
        try {
            $response = Http::acceptJson()->asJson()->connectTimeout(5)->timeout(12)->retry(2, 1000, throw: false)->post(self::ENDPOINT, [
                'apiKey' => $key, 'modelName' => 'Address', 'calledMethod' => 'getWarehouses',
                'methodProperties' => ['Language' => 'UA', 'Limit' => (string) self::PAGE_SIZE, 'Page' => (string) $page],
            ]);
            $status = $response->status();
            $result = $response->json();
        } catch (Throwable $e) {
            // Not chained and not reported with its message: the reason is one of the fixed few. The message is read only to tell a timeout
            // from a connection that never opened, and is kept nowhere (P-367).
            $timeout = str_contains($e->getMessage(), 'cURL error 28') || stripos($e->getMessage(), 'timed out') !== false;
            throw new LoadFailed('transport', $progress, $timeout ? 'timeout' : 'connection');
        }

        if (is_array($result) && in_array('API key expired', (array) ($result['errors'] ?? []), true)) {
            throw new LoadFailed('key_expired', $progress);
        }
        if ($status !== 200 || ! is_array($result) || empty($result['success']) || ! isset($result['data']) || ! is_array($result['data'])) {
            // P-367: the code of the answer when it is not 200 (429 is the service limiting us); what the body lacked when it is 200.
            $why = $status !== 200 ? 'http_'.$status : (is_array($result) && empty($result['success']) ? 'refused' : 'not_a_list');
            throw new LoadFailed('bad_answer', $progress, $why);
        }

        $total = $result['info']['totalCount'] ?? null;

        return ['rows' => array_values($result['data']), 'total' => is_numeric($total) ? max(0, (int) $total) : null];
    }

    /**
     * @param  array<string, array>  $cities
     * @param  array<string, array>  $branches
     * @param  bool  $removeGone  false when a page was skipped: what was not seen then is not known to be gone
     * @param  list<int>  $failedPages  P-367: the pages that did not answer, recorded on the load so that the state can read "partial"
     * @param  array<string, int>  $failedWhy  P-367: why, with a count for each
     * @return array{cities: int, branches: int, removed_cities: int, removed_branches: int}
     */
    private function write(array $cities, array $branches, bool $removeGone, array $failedPages, array $failedWhy): array
    {
        return DB::transaction(function () use ($cities, $branches, $removeGone, $failedPages, $failedWhy): array {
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
                    ['ref'], ['city_ref', 'number', 'name', 'name_ru', 'address', 'address_ru', 'load_id', 'updated_at'],
                );
            }

            // Rows not seen keep their older load_id, which is how the directory knows how stale they are (P-358).
            $removedBranches = $removeGone ? NovaPoshtaBranch::query()->where('load_id', '!=', $load->id)->delete() : 0;
            $removedCities = $removeGone ? NovaPoshtaCity::query()->where('load_id', '!=', $load->id)->delete() : 0;
            $load->update([
                'finished_at' => $now, 'cities' => count($cities), 'branches' => count($branches),
                'pages_failed' => count($failedPages), 'failed_pages' => $failedPages === [] ? null : $failedPages, 'failed_why' => $failedWhy === [] ? null : $failedWhy,
            ]);

            return ['cities' => count($cities), 'branches' => count($branches), 'removed_cities' => $removedCities, 'removed_branches' => $removedBranches];
        });
    }
}
