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
    ) {}

    /** P-322: nothing unexplained and no listed row left over - what the exit code of the comparison stands for. */
    public function clean(): bool
    {
        return $this->mismatches === [] && $this->stale === [];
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
