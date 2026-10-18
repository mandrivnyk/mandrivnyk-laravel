<?php

namespace App\Modules\Delivery\NovaPoshta;

use App\Modules\Delivery\Models\NovaPoshtaBranch;
use App\Modules\Delivery\Models\NovaPoshtaCity;
use App\Modules\Delivery\Models\NovaPoshtaLoad;

/**
 * P-343: the READ side of the Nova Poshta directory - what the checkout sees. It reads our own tables and
 * nothing else: no class here, and none that calls it, reaches for the network. Only {@see Loader} does,
 * and only the console command `nova-poshta:load` calls that (NovaPoshtaDirectoryIsNeverAskedOnAPageTest
 * pins both ends).
 *
 * Freshness: a directory is OFFERED to the checkout while its last finished load is younger than
 * `services.nova_poshta.fresh_days` (7) and it holds at least one city. After that - or when nothing was
 * ever loaded - {@see self::isUsable()} is false and the checkout shows the city and the branch as plain
 * text, as it did before this card (P-342). The rows are NOT deleted: the directory stays on disk, and the
 * next successful load makes it fresh again with no other step. Nothing else changes for the visitor, and
 * no order is refused.
 *
 * Legacy differs on purpose: it holds nothing and asks the carrier on every keystroke, keeping each answer
 * for an hour (waSerializeCache, shopProkatNovaPoshta::request). Here a page never waits for the carrier.
 */
final class Directory
{
    public const FOUND_CITIES = 30;

    public function freshDays(): int
    {
        return max(1, (int) config('services.nova_poshta.fresh_days', 7));
    }

    public function lastLoad(): ?NovaPoshtaLoad
    {
        return NovaPoshtaLoad::query()->whereNotNull('finished_at')->orderByDesc('finished_at')->orderByDesc('id')->first();
    }

    /**
     * `none` - never loaded; `stale` - loaded, but longer ago than the term; `partial` - within the term, but the last load did not get an
     * answer to every page (P-367); `fresh` - within the term AND complete. "Fresh" says completeness, not only the date: ANY missed page
     * makes it partial, there is no threshold. Partial is still offered to the checkout (it is what we have), but it is not fine.
     */
    public function state(): string
    {
        $load = $this->lastLoad();
        if ($load === null || $load->cities < 1 || ! NovaPoshtaCity::query()->exists()) {
            return 'none';
        }
        if (! $load->finished_at->greaterThan(now()->subDays($this->freshDays()))) {
            return 'stale';
        }

        return $load->pages_failed > 0 ? 'partial' : 'fresh';
    }

    public function isUsable(): bool
    {
        return in_array($this->state(), ['fresh', 'partial'], true);
    }

    /** P-367: the last load that answered EVERY page - the only one after which a row absent from the carrier's answer is really absent. */
    public function lastFullLoad(): ?NovaPoshtaLoad
    {
        return NovaPoshtaLoad::query()->whereNotNull('finished_at')->where('pages_failed', 0)->orderByDesc('finished_at')->orderByDesc('id')->first();
    }

    /**
     * P-367: what the last load missed. `pages` is how many; `numbers` EVERY one of them; `why` the reason => how many pages.
     *
     * @return array{pages: int, numbers: list<int>, why: array<string, int>}
     */
    public function missedPages(): array
    {
        $load = $this->lastLoad();

        return [
            'pages' => (int) ($load?->pages_failed ?? 0),
            'numbers' => array_values(array_map('intval', $load?->failed_pages ?? [])),
            'why' => array_map('intval', $load?->failed_why ?? []),
        ];
    }

    /**
     * P-367: the page numbers as text, none cut silently: all of them when $limit is null or they fit, otherwise the first $limit and
     * how many are not shown.
     *
     * @param  list<int>  $pages
     */
    public static function pagesText(array $pages, ?int $limit = null): string
    {
        if ($limit === null || count($pages) <= $limit) {
            return implode(', ', $pages);
        }

        return implode(', ', array_slice($pages, 0, $limit)).sprintf(' and %d more not shown', count($pages) - $limit);
    }

    /** P-367: the reasons as text, each with its count: `http 502: 3, timeout: 1`. */
    public static function whyText(array $why): string
    {
        uksort($why, fn (string $a, string $b): int => [$why[$b], $a] <=> [$why[$a], $b]);

        return implode(', ', array_map(fn (string $k, int $n): string => str_replace('_', ' ', $k).': '.$n, array_keys($why), $why));
    }

    /**
     * P-353: the language a list is shown in. The two lists live at ONE address for both pages (the route is shared and
     * cacheable, and carries no language), so the page's script says which it is in `?lang=`; anything but `ru` is
     * Ukrainian. Read from the request here because the controller answering is not this module's to change.
     */
    public function language(): string
    {
        return request()->query('lang') === 'ru' ? 'ru' : 'uk';
    }

    /**
     * Cities whose name (in either language) starts with the typed text (two letters at least; legacy asks for the same
     * minimum and the same 30 at most), a name first and its region beside it, as legacy labels them. `name` and `label`
     * are in the language of the page; where the carrier gave no Russian name the Ukrainian one is shown. `ambiguous` is
     * true when another city shows the very same label - the script then picks nothing by that label (P-353).
     *
     * @return list<array{ref: string, name: string, label: string, ambiguous: bool}>
     */
    public function cities(string $query): array
    {
        $query = mb_substr(trim($query), 0, 100);
        if (mb_strlen($query) < 2 || ! $this->isUsable()) {
            return [];
        }

        $ru = $this->language() === 'ru';
        $shown = $ru ? 'coalesce(name_ru, name)' : 'name';
        $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query).'%';

        $rows = NovaPoshtaCity::query()
            ->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('name_ru', 'like', $like))
            ->orderByRaw($shown)->orderBy('area')->limit(self::FOUND_CITIES)->get();

        $twins = [];
        if ($rows->isNotEmpty()) {
            $names = $rows->map(fn (NovaPoshtaCity $c): string => $ru ? ($c->name_ru ?? $c->name) : $c->name)->unique()->values()->all();
            $found = NovaPoshtaCity::query()->selectRaw("$shown as shown, area, count(*) as n")
                ->whereRaw("$shown in (".implode(',', array_fill(0, count($names), '?')).')', $names)
                ->groupByRaw("$shown, area")->havingRaw('count(*) > 1')->get();
            foreach ($found as $twin) {
                $twins[self::key($twin->shown.'|'.($twin->area ?? ''))] = true;
            }
        }

        return $rows->map(function (NovaPoshtaCity $c) use ($ru, $twins): array {
            $name = $ru ? ($c->name_ru ?? $c->name) : $c->name;

            return [
                'ref' => $c->ref, 'name' => $name,
                'label' => $name.($c->area !== null && $c->area !== '' ? ' — '.$c->area.' обл.' : ''),
                'ambiguous' => isset($twins[self::key($name.'|'.($c->area ?? ''))]),
            ];
        })->all();
    }

    /**
     * By branch number, as legacy sorts them. `name` is in the language of the page (the Ukrainian one where the carrier
     * gave no Russian one). `ambiguous` is true when another branch of the SAME city shows the same name: the script then
     * picks no key by that name, because a name cannot say which of the two the visitor meant (P-353).
     *
     * P-366: `address` follows the language of the page like `name` does - `address_ru` (the carrier's `ShortAddressRu`) on a Russian
     * page, the Ukrainian one where the carrier gave none.
     *
     * @return list<array{ref: string, name: string, address: string, number: int, ambiguous: bool}>
     */
    public function branches(string $cityRef): array
    {
        if (! $this->isUsable() || ! self::isRef($cityRef)) {
            return [];
        }

        $ru = $this->language() === 'ru';
        $rows = NovaPoshtaBranch::query()->where('city_ref', $cityRef)->orderBy('number')->orderBy('name')->get();
        $named = $rows->map(fn (NovaPoshtaBranch $b): string => $ru ? ($b->name_ru ?? $b->name) : $b->name);
        $count = array_count_values($named->map(fn (string $n): string => self::key($n))->all());

        return $rows->map(fn (NovaPoshtaBranch $b, int $i): array => [
            'ref' => $b->ref, 'name' => $named[$i], 'address' => (string) ($ru ? ($b->address_ru ?? $b->address) : $b->address), 'number' => $b->number,
            'ambiguous' => $count[self::key($named[$i])] > 1,
        ])->all();
    }

    /**
     * P-353: how many rows show their Ukrainian name for want of a Russian one - what a Russian page falls back on.
     *
     * @return array{cities: int, branches: int, cities_total: int, branches_total: int}
     */
    public function withoutSecondName(): array
    {
        return [
            'cities' => NovaPoshtaCity::query()->whereNull('name_ru')->count(),
            'branches' => NovaPoshtaBranch::query()->whereNull('name_ru')->count(),
            'cities_total' => NovaPoshtaCity::query()->count(),
            'branches_total' => NovaPoshtaBranch::query()->count(),
        ];
    }

    /**
     * P-366: how many branches show their Ukrainian address for want of a Russian one (`address_ru` empty). Apart from
     * {@see self::withoutSecondName()} so that its shape, which the existing tests pin, stays as it was.
     */
    public function withoutSecondAddress(): int
    {
        return NovaPoshtaBranch::query()->whereNull('address_ru')->count();
    }

    /**
     * P-358: cities the last load could not refresh. Such a city keeps its rows from an earlier load and so carries an older `load_id`
     * than the last finished load; `since` is when the oldest of those loads finished.
     *
     * @return array{count: int, since: ?\Illuminate\Support\Carbon}
     */
    public function staleCities(): array
    {
        $last = $this->lastLoad();
        if ($last === null) {
            return ['count' => 0, 'since' => null];
        }
        $ids = NovaPoshtaCity::query()->where('load_id', '!=', $last->id)->distinct()->pluck('load_id');
        $since = $ids->isEmpty() ? null : NovaPoshtaLoad::query()->whereIn('id', $ids)->min('finished_at');

        return [
            'count' => NovaPoshtaCity::query()->where('load_id', '!=', $last->id)->count(),
            'since' => $since === null ? null : \Illuminate\Support\Carbon::parse($since),
        ];
    }

    private static function key(string $text): string
    {
        return mb_strtolower(trim($text));
    }

    /**
     * What a visitor picked, by the carrier's keys: the city, and the branch if it belongs to that city.
     * A key that is not in a fresh directory picks nothing - the typed text is then kept as it was.
     *
     * @return array{city: ?NovaPoshtaCity, branch: ?NovaPoshtaBranch}
     */
    public function pick(string $cityRef, string $branchRef): array
    {
        $none = ['city' => null, 'branch' => null];
        if (! $this->isUsable() || ! self::isRef($cityRef)) {
            return $none;
        }
        $city = NovaPoshtaCity::query()->where('ref', $cityRef)->first();
        if ($city === null) {
            return $none;
        }
        $branch = self::isRef($branchRef)
            ? NovaPoshtaBranch::query()->where('ref', $branchRef)->where('city_ref', $city->ref)->first()
            : null;

        return ['city' => $city, 'branch' => $branch];
    }

    public static function isRef(string $value): bool
    {
        return preg_match('/^[a-f0-9-]{36}$/iD', $value) === 1;
    }
}
