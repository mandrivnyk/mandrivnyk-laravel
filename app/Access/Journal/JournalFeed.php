<?php

namespace App\Access\Journal;

use App\Models\User;
use App\Modules\Rental\ShopTime;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * P-280: the reading of all the journals as one list, without putting them in one table. Every
 * journal contributes `(source, id, occurred_at, actor_id)`; the union is ordered and cut into pages
 * IN THE DATABASE, and only the page is then turned into words, per journal, by the journal itself.
 * So 4 500 rows are never loaded, and a journal's columns are never read here.
 *
 * Order: `occurred_at` newest first, then `id` newest first, then the journal's key. The second key
 * is what keeps rows of one minute in a steady order (six access events fell in one minute); the
 * third only separates two journals whose rows share both, which ids of different tables do.
 *
 * Nothing here writes.
 */
final class JournalFeed
{
    public const PER_PAGE = 25;

    /**
     * @param  string  $tab  a journal's key, or '' for all of them
     * @param  string  $kind  `journalKey:code`, or ''
     * @param  bool  $withImported  show also the rows carried in from legacy, which have no author
     */
    public function __construct(
        public readonly string $tab = '',
        public readonly string $search = '',
        public readonly ?int $actor = null,
        public readonly string $from = '',
        public readonly string $to = '',
        public readonly string $kind = '',
        public readonly bool $withImported = false,
    ) {}

    public function page(int $page = 1): LengthAwarePaginator
    {
        $query = $this->union($this->tab);
        if ($query === null) {
            return new LengthAwarePaginator([], 0, self::PER_PAGE, $page);
        }

        $paginator = DB::query()->fromSub($query, 'j')
            ->orderByDesc('occurred_at')->orderByDesc('id')->orderBy('src')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);

        $byKey = [];
        foreach ($paginator->items() as $row) {
            $byKey[$row->src][] = (int) $row->id;
        }
        $entries = [];
        foreach ($byKey as $key => $ids) {
            $entries[$key] = JournalRegistry::find($key)?->entries($ids) ?? [];
        }

        return $paginator->setCollection($paginator->getCollection()
            ->map(fn ($row): ?JournalEntry => $entries[$row->src][(int) $row->id] ?? null)
            ->filter()->values());
    }

    /**
     * How many rows each journal has under the filters, whatever the tab is: one query.
     *
     * @return array<string, int> journal key => rows; every journal is a key, with 0 when it has none
     */
    public function counts(): array
    {
        $counts = array_fill_keys(array_map(fn (JournalSource $s) => $s->key(), JournalRegistry::sources()), 0);
        $query = $this->union('');
        if ($query === null) {
            return $counts;
        }

        $found = DB::query()->fromSub($query, 'j')->selectRaw('src, count(*) as n')->groupBy('src')->pluck('n', 'src');
        foreach ($found as $key => $n) {
            $counts[$key] = (int) $n;
        }

        return $counts;
    }

    /** @return array<int, string> id => name of everybody who is the actor of a row in any journal */
    public static function actors(): array
    {
        $ids = null;
        foreach (JournalRegistry::sources() as $source) {
            $query = DB::table(self::table($source))->whereNotNull('actor_id')->select('actor_id');
            $ids = $ids === null ? $query : $ids->union($query);
        }
        if ($ids === null) {
            return [];
        }

        return User::query()->whereIn('id', DB::query()->fromSub($ids, 'a')->select('actor_id'))->orderBy('name')->pluck('name', 'id')->all();
    }

    private static function table(JournalSource $source): string
    {
        return (new ($source->model()))->getTable();
    }

    /** The union of the journals the tab and the kind leave in, each cut by the filters; null when none is left. */
    private function union(string $tab): ?Builder
    {
        $union = null;
        foreach (JournalRegistry::sources() as $source) {
            if ($tab !== '' && $source->key() !== $tab) {
                continue;
            }
            if ($this->kind !== '' && strtok($this->kind, ':') !== $source->key()) {
                continue;
            }
            $query = $this->one($source);
            $union = $union === null ? $query : $union->unionAll($query);
        }

        return $union;
    }

    private function one(JournalSource $source): Builder
    {
        $table = self::table($source);
        $query = DB::table($table)->selectRaw('? as src, id, occurred_at, actor_id', [$source->key()]);

        $imported = $source->importedCondition();
        if (! $this->withImported && $imported !== null) {
            $query->whereRaw("not ({$imported})");
        }
        if ($this->actor !== null) {
            $query->where('actor_id', $this->actor);
        }
        [$from, $to] = $this->bounds();
        if ($from !== null) {
            $query->where('occurred_at', '>=', $from);
        }
        if ($to !== null) {
            $query->where('occurred_at', '<=', $to);
        }
        if ($this->kind !== '' && $source->kindColumn() !== null) {
            $query->where($source->kindColumn(), substr($this->kind, strlen($source->key()) + 1));
        }
        $term = trim($this->search);
        if ($term !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';
            $kinds = array_keys(array_filter($source->kinds(), fn (string $label) => mb_stripos($label, $term) !== false));
            $query->where(function (Builder $match) use ($source, $like, $kinds): void {
                foreach ($source->searchColumns() as $column) {
                    $match->orWhere($column, 'like', $like);
                }
                if ($kinds !== [] && $source->kindColumn() !== null) {
                    $match->orWhereIn($source->kindColumn(), $kinds);
                }
                // A journal with nothing to search in still takes a place in the OR: nothing matches.
                $match->orWhereRaw('1 = 0');
            });
        }

        return $query;
    }

    /** @return array{0: ?CarbonInterface, 1: ?CarbonInterface} the days as the shop counts them; a bad day is no bound */
    private function bounds(): array
    {
        $from = null;
        $to = null;
        try {
            if ($this->from !== '') {
                $from = ShopTime::dayBounds($this->from, $this->from)[0];
            }
            if ($this->to !== '') {
                $to = ShopTime::dayBounds($this->to, $this->to)[1];
            }
        } catch (Throwable) {
        }

        return [$from, $to];
    }
}
