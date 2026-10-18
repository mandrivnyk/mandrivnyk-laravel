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

    /** `none` - never loaded; `stale` - loaded, but longer ago than the term; `fresh` - offered to the checkout. */
    public function state(): string
    {
        $load = $this->lastLoad();
        if ($load === null || $load->cities < 1 || ! NovaPoshtaCity::query()->exists()) {
            return 'none';
        }

        return $load->finished_at->greaterThan(now()->subDays($this->freshDays())) ? 'fresh' : 'stale';
    }

    public function isUsable(): bool
    {
        return $this->state() === 'fresh';
    }

    /**
     * Cities whose name starts with the typed text (two letters at least; legacy asks for the same minimum
     * and the same 30 at most), a name first and its region beside it, as legacy labels them.
     *
     * @return list<array{ref: string, name: string, label: string}>
     */
    public function cities(string $query): array
    {
        $query = mb_substr(trim($query), 0, 100);
        if (mb_strlen($query) < 2 || ! $this->isUsable()) {
            return [];
        }

        return NovaPoshtaCity::query()
            ->where('name', 'like', str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query).'%')
            ->orderBy('name')->orderBy('area')->limit(self::FOUND_CITIES)->get()
            ->map(fn (NovaPoshtaCity $c): array => [
                'ref' => $c->ref, 'name' => $c->name,
                'label' => $c->name.($c->area !== null && $c->area !== '' ? ' — '.$c->area.' обл.' : ''),
            ])->all();
    }

    /** @return list<array{ref: string, name: string, address: string, number: int}> by branch number, as legacy sorts them */
    public function branches(string $cityRef): array
    {
        if (! $this->isUsable() || ! self::isRef($cityRef)) {
            return [];
        }

        return NovaPoshtaBranch::query()->where('city_ref', $cityRef)->orderBy('number')->orderBy('name')->get()
            ->map(fn (NovaPoshtaBranch $b): array => [
                'ref' => $b->ref, 'name' => $b->name, 'address' => (string) $b->address, 'number' => $b->number,
            ])->all();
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
