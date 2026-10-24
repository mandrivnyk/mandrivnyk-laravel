<?php

namespace App\Modules\Sites\Console\Commands;

use App\Modules\Seo\Baseline\Snapshot;
use App\Modules\Sites\Parity\ContentParityResult;
use App\Modules\Sites\Parity\SnapshotContentParity;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

/**
 * P-445: asks the storefront, in this process, for every 200 address of the production snapshot and compares what
 * `sites:snapshot:parity` leaves out - the `h1` of every page, the `og:`/`twitter:` card and the `<h2>`/`<h3>` outline
 * (see {@see SnapshotContentParity}). Reads the database the application is configured with and writes nothing but the
 * `--tsv` file the caller names.
 *
 * Exits non-zero while ANY page differs. There is no list of explained differences here on purpose: the card that
 * brought this command only names the differences (what to build from them is the owner's decision), so the exit code
 * is red until each is either closed or explained, and a new difference cannot hide among the old ones.
 */
class SitesSnapshotContentCommand extends Command
{
    protected $signature = 'sites:snapshot:content {--snapshot=docs/seo/prokat.mandrivnyk.kiev.ua-2026-10-24-p445.json : Snapshot file, taken after P-445 (it carries og and headings)}
        {--list : Print every page that differs}
        {--tsv= : Write one row per compared page to this file}';

    protected $description = 'Compare the h1, the og/twitter card and the heading outline of the rental storefront with the production snapshot';

    public function handle(Kernel $kernel): int
    {
        $option = (string) $this->option('snapshot');
        $file = str_starts_with($option, '/') ? $option : base_path($option);
        if (! is_file($file)) {
            $this->components->error("Snapshot not found: {$file}");

            return self::FAILURE;
        }

        $root = 'http://'.config('sites.prokat.host');
        $fetch = function (string $path) use ($kernel, $root): array {
            $response = $kernel->handle(Request::create($root.$path, 'GET'));

            return ['status' => $response->getStatusCode(), 'location' => $response->headers->get('Location'), 'body' => (string) $response->getContent()];
        };

        $result = (new SnapshotContentParity($fetch))->run(Snapshot::fromJson((string) file_get_contents($file)), $root);

        $this->line("addresses in the snapshot: {$result->total}");
        $this->line("compared (production 200 and the storefront 200): {$result->compared}; the storefront does not answer 200: ".count($result->unanswered));
        $this->line("og/twitter card not recorded in the snapshot (not compared, not a difference): {$result->cardNotRecorded}");
        $this->line("headings not recorded in the snapshot (not compared, not a difference): {$result->headingsNotRecorded}");

        $verdicts = [];
        $perKind = [];
        $keys = ['missing' => [], 'extra' => [], 'differs' => []];
        $h1 = 0;
        foreach ($result->pages as $page) {
            $verdict = ContentParityResult::verdict($page);
            $verdicts[$verdict] = ($verdicts[$verdict] ?? 0) + 1;
            $perKind[$page['kind']][$verdict] = ($perKind[$page['kind']][$verdict] ?? 0) + 1;
            $h1 += $page['h1'] !== null ? 1 : 0;
            foreach (['missing', 'extra'] as $bucket) {
                foreach ($page['card'][$bucket] ?? [] as $key) {
                    $keys[$bucket][$key][$page['kind']] = ($keys[$bucket][$key][$page['kind']] ?? 0) + 1;
                }
            }
            foreach (array_keys($page['card']['differs'] ?? []) as $key) {
                $keys['differs'][$key][$page['kind']] = ($keys['differs'][$key][$page['kind']] ?? 0) + 1;
            }
        }
        ksort($verdicts);
        $this->line('pages by verdict: '.implode(', ', array_map(fn ($v, $n) => "{$v} {$n}", array_keys($verdicts), $verdicts)));
        $this->line("h1 differs: {$h1}");
        ksort($perKind);
        foreach ($perKind as $kind => $counts) {
            ksort($counts);
            $this->line("  {$kind}: ".implode(', ', array_map(fn ($v, $n) => "{$v} {$n}", array_keys($counts), $counts)));
        }
        foreach ($keys as $bucket => $byKey) {
            ksort($byKey);
            foreach ($byKey as $key => $kinds) {
                ksort($kinds);
                $this->line("card tag {$key} {$bucket}: ".implode(', ', array_map(fn ($k, $n) => "{$k} {$n}", array_keys($kinds), $kinds)));
            }
        }

        if ($this->option('list')) {
            foreach ($result->differing() as $page) {
                $this->line('  '.ContentParityResult::verdict($page).' '.$page['path'].' '.$this->describe($page));
            }
        }

        if ($this->option('tsv') !== null && $this->option('tsv') !== '') {
            file_put_contents((string) $this->option('tsv'), $this->tsv($result));
            $this->line('written: '.$this->option('tsv'));
        }

        $differing = count($result->differing());
        $this->line("pages that differ: {$differing} of {$result->compared}");

        return $result->clean() ? self::SUCCESS : self::FAILURE;
    }

    /** @param array<string, mixed> $page */
    private function describe(array $page): string
    {
        $parts = [];
        if ($page['h1'] !== null) {
            $parts[] = 'h1 '.json_encode($page['h1'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        foreach (['missing', 'extra'] as $bucket) {
            if (($page['card'][$bucket] ?? []) !== []) {
                $parts[] = "card {$bucket} ".implode(',', $page['card'][$bucket]);
            }
        }
        foreach ($page['card']['differs'] ?? [] as $key => $pair) {
            $parts[] = "{$key} ".json_encode($pair, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        foreach (['production_only', 'ours_only', 'relevelled'] as $side) {
            if (($page['headings'][$side] ?? []) !== []) {
                $parts[] = "headings {$side} ".count($page['headings'][$side]);
            }
        }

        return implode('; ', $parts);
    }

    private function tsv(ContentParityResult $result): string
    {
        $cell = fn (string $value) => str_replace(["\t", "\n", "\r"], ' ', $value);
        $join = fn (array $texts) => $cell(implode(' || ', $texts));
        $leveled = fn (array $items) => array_map(fn (array $item) => $item['level'].': '.$item['text'], $items);
        $rows = [implode("\t", ['path', 'kind', 'verdict', 'h1_production', 'h1_ours', 'card_missing', 'card_extra', 'card_differs', 'headings_production_only', 'headings_ours_only', 'headings_relevelled', 'text_production', 'text_ours'])];
        foreach ($result->pages as $page) {
            $differs = [];
            foreach ($page['card']['differs'] ?? [] as $key => [$theirs, $ours]) {
                $differs[] = $key.': '.implode(' | ', $theirs).' => '.implode(' | ', $ours);
            }
            $moved = array_map(fn (array $item) => $item['text'].' ('.$item['production'].' => '.$item['ours'].')', $page['headings']['relevelled'] ?? []);
            $rows[] = implode("\t", [
                $page['path'], $page['kind'], ContentParityResult::verdict($page),
                $cell((string) ($page['h1'][0] ?? '')), $cell((string) ($page['h1'][1] ?? '')),
                $join($page['card']['missing'] ?? []), $join($page['card']['extra'] ?? []), $join($differs),
                $join($leveled($page['headings']['production_only'] ?? [])), $join($leveled($page['headings']['ours_only'] ?? [])), $join($moved),
                (string) $page['text_length'][0], (string) $page['text_length'][1],
            ]);
        }

        return implode("\n", $rows)."\n";
    }
}
