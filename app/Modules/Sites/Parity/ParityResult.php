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
