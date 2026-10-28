<?php

namespace App\Modules\Sites\Parity;

final class ParityResult
{
    /**
     * @param  list<string>  $unanswered  paths the storefront answers 404 while production answered 200/301
     * @param  list<array{url: string, fields: array<string, array{0: mixed, 1: mixed}>}>  $mismatches  unexplained (P-322: what the known list explains is in `known`)
     * @param  int  $textCompared  pages whose title and description were compared (P-314)
     * @param  int  $textSkipped  answered pages of other kinds, whose text was not compared
     * @param  list<string>  $extra  P-320: addresses the storefront serves that the snapshot does not have
     * @param  int  $typesCompared  P-315: pages whose set of JSON-LD types was compared
     * @param  int  $typesSkipped  P-315: answered pages of other kinds (home, static, blog), whose types were not compared
     * @param  list<array{url: string, fields: array<string, array{0: mixed, 1: mixed}>, reason: string}>  $known  P-322: mismatches the named list explains
     * @param  array<string, list<string>>  $stale  P-322: path => fields of listed rows no mismatch matched
     * @param  list<string>  $unansweredUnexplained  P-323: unanswered paths the named list {@see KnownAddressGaps::unanswered()} does not hold (judged only when the list was passed)
     * @param  array<string, array{0: string, 1: string}>  $unansweredKnown  P-323: path => [reason, date] of the listed ones that are unanswered
     * @param  array<string, array{0: string, 1: string}>  $unansweredStale  P-323: listed rows that are not unanswered any more
     * @param  list<string>  $extraUnexplained  P-323: the same for the addresses we serve and the snapshot lacks
     * @param  array<string, array{0: string, 1: string}>  $extraKnown
     * @param  array<string, array{0: string, 1: string}>  $extraStale
     * @param  array<string, list<string>>  $blind  P-323: class (home, blog, static) => the 200 pages whose title, description and JSON-LD types are not compared
     * @param  array<string, array{expected: int, actual: int}>  $blindDrift  P-323: classes whose count differs from {@see KnownAddressGaps::notCompared()}
     * @param  list<array{path: string, status: int}>  $notPages  P-323: the addresses that are not a 200 page at all (a probe that answers 404, redirects): compared by status and target, in neither count
     * @param  array<string, list<string>>  $typesBlind  P-347: class => the 200 pages whose JSON-LD types are not compared
     * @param  array<string, array{expected: int, actual: int}>  $typesBlindDrift  P-347: classes whose count differs from {@see KnownAddressGaps::typesNotCompared()}
     * @param  array<string, array{blind: int, ours: int, theirs: int, same: int}>  $typesBlindMeasure  P-359: class => measured on this run from the HTML already in hand:
     *                                                                                                  the blind pages, how many print JSON-LD types here, how many have them in the snapshot, how many have the same set
     */
    public function __construct(
        public readonly int $total,
        public readonly int $checked,
        public readonly array $unanswered,
        public readonly array $mismatches,
        public readonly int $textCompared = 0,
        public readonly int $textSkipped = 0,
        public readonly array $extra = [],
        public readonly int $typesCompared = 0,
        public readonly int $typesSkipped = 0,
        public readonly array $known = [],
        public readonly array $stale = [],
        public readonly array $unansweredUnexplained = [],
        public readonly array $unansweredKnown = [],
        public readonly array $unansweredStale = [],
        public readonly array $extraUnexplained = [],
        public readonly array $extraKnown = [],
        public readonly array $extraStale = [],
        public readonly array $blind = [],
        public readonly array $blindDrift = [],
        public readonly array $notPages = [],
        public readonly array $typesBlind = [],
        public readonly array $typesBlindDrift = [],
        public readonly array $typesBlindMeasure = [],
    ) {}

    /**
     * P-322: nothing unexplained and no listed row left over - what the exit code of the comparison stands for.
     * P-323: the same for the unanswered and the extra addresses and for the count of the pages not compared.
     */
    public function clean(): bool
    {
        return $this->mismatches === [] && $this->stale === []
            && $this->unansweredUnexplained === [] && $this->unansweredStale === []
            && $this->extraUnexplained === [] && $this->extraStale === []
            && $this->blindDrift === [] && $this->typesBlindDrift === [];
    }

    /**
     * P-359: what this run measured about the JSON-LD types of a class that is not compared, in words. Nothing is pinned:
     * the three numbers (blind, printing types here, having them in the snapshot) are counted on every run.
     * 'збігаються' means every blind page has the very set the snapshot has (also: none here, none there) - the class
     * is then a candidate to be brought into the comparison; 'у нас порожньо' - the snapshot has types, we print none.
     *
     * @return array{verdict: string, line: string, candidate: bool}
     */
    public function typesVerdict(string $class): array
    {
        $m = $this->typesBlindMeasure[$class] ?? ['blind' => 0, 'ours' => 0, 'theirs' => 0, 'same' => 0];
        $numbers = "{$m['blind']} blind addresses; {$m['ours']} of {$m['blind']} print types here, {$m['theirs']} of {$m['blind']} have them in the snapshot";

        if ($m['blind'] === 0) {
            return ['verdict' => 'немає сліпих', 'line' => 'no blind addresses', 'candidate' => false];
        }
        if ($m['same'] === $m['blind']) {
            return ['verdict' => 'збігаються', 'line' => "{$numbers} - збігаються: кандидат на введення в порівняння", 'candidate' => true];
        }
        if ($m['ours'] === 0) {
            return ['verdict' => 'у нас порожньо', 'line' => "{$numbers} - у нас порожньо", 'candidate' => false];
        }

        return ['verdict' => 'різняться', 'line' => "{$numbers} - різняться", 'candidate' => false];
    }

    /**
     * Unanswered paths counted by the first segment, without the language prefix: `category`,
     * `product`, `news`, ... (`/` is `home`).
     *
     * @return array<string, int>
     */
    public function unansweredByKind(): array
    {
        $kinds = [];
        foreach ($this->unanswered as $path) {
            $kinds[self::kind($path)] = ($kinds[self::kind($path)] ?? 0) + 1;
        }
        ksort($kinds);

        return $kinds;
    }

    public static function kind(string $path): string
    {
        $path = preg_replace('~^/ru(?=/|$)~', '', $path);
        $segment = explode('/', trim($path, '/'))[0];

        return $segment === '' ? 'home' : $segment;
    }
}
