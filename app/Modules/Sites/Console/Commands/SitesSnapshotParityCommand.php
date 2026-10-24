<?php

namespace App\Modules\Sites\Console\Commands;

use App\Modules\Seo\Baseline\Snapshot;
use App\Modules\Sites\Parity\KnownAddressGaps;
use App\Modules\Sites\Parity\KnownSnapshotDivergences;
use App\Modules\Sites\Parity\SnapshotParity;
use App\Modules\Sites\Support\BlogAddresses;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

/**
 * Asks the storefront, in this process, for every address of the production snapshot and compares
 * status, 301 target, canonical, hreflang and noindex - and, for category and product pages, the title
 * and the description (P-314), the set of JSON-LD types (P-315), and for the six intent landings the `h1` as well (P-321) - (see {@see SnapshotParity}). Reads the
 * database the application is configured with and writes nothing: the storefront has no session.
 * Exits non-zero on an *unexplained* mismatch and on a stale row of the named list (P-322); the mismatches
 * {@see KnownSnapshotDivergences} explains are listed, not failed. P-323: the unanswered and the extra addresses and the
 * pages that are not compared have their named lists ({@see KnownAddressGaps}) and fail the same way, and every number
 * of the output unfolds into addresses with `--list`.
 *
 * **What this command does not look at (P-445):** the `<h1>` of the pages that are not landings, the `og:`/`twitter:` card
 * and the outline of `<h2>`/`<h3>` headings. A green run here says nothing about them - on 2026-10-24 it was green (zero
 * unexplained) while every one of the 451 pages differed in one of the three. `sites:snapshot:content` holds the storefront
 * against the snapshot on exactly those; it is red until each difference is closed or explained.
 */
class SitesSnapshotParityCommand extends Command
{
    protected $signature = 'sites:snapshot:parity {--snapshot=docs/seo/prokat.mandrivnyk.kiev.ua-2026-09-22.json : Snapshot file}
        {--list : Print every address a counter counts: unanswered, extra, known divergences, mismatches, the pages not compared and the ones that are not a 200 page}';

    protected $description = 'Compare what the rental storefront answers with the production snapshot';

    public function handle(Kernel $kernel): int
    {
        $file = base_path((string) $this->option('snapshot'));
        if (! is_file($file)) {
            $this->components->error("Snapshot not found: {$file}");

            return self::FAILURE;
        }

        $root = 'http://'.config('sites.prokat.host');
        $fetch = function (string $path) use ($kernel, $root): array {
            $response = $kernel->handle(Request::create($root.$path, 'GET'));

            return [
                'status' => $response->getStatusCode(),
                'location' => $response->headers->get('Location'),
                'body' => (string) $response->getContent(),
            ];
        };

        $result = (new SnapshotParity($fetch))->run(Snapshot::fromJson((string) file_get_contents($file)), $root, withText: true, served: BlogAddresses::served(), withTypes: true, known: KnownSnapshotDivergences::all(), knownUnanswered: KnownAddressGaps::unanswered(), knownExtra: KnownAddressGaps::extra(), knownBlind: KnownAddressGaps::notCompared(), staticPages: SnapshotParity::staticPagePaths(), homeAndBlog: true, knownTypesBlind: KnownAddressGaps::typesNotCompared());
        $list = (bool) $this->option('list');
        $blindCount = array_sum(array_map('count', $result->blind));
        $accounted = $result->textCompared + $blindCount + count($result->notPages) + count($result->unanswered);

        $this->line("addresses in the snapshot: {$result->total}");
        $this->line("answered by the storefront and compared: {$result->checked}");
        $this->line('not answered (404 where production answered): '.count($result->unanswered));
        foreach ($result->unansweredByKind() as $kind => $count) {
            $this->line("  {$kind}: {$count}");
        }
        $this->line('  not in the named list KnownAddressGaps::unanswered() (unexplained): '.count($result->unansweredUnexplained).'; listed rows no longer true: '.count($result->unansweredStale));
        $this->line("title and description compared (home, blog, category, product, static pages, the intent landings; the landings' h1 too): {$result->textCompared}; answered but not compared: {$result->textSkipped}");
        $this->line("JSON-LD types compared (home, blog indexes, category, product, static pages, the intent landings): {$result->typesCompared}; answered but not compared: {$result->typesSkipped}");
        $this->line('served and not in the snapshot (blog): '.count($result->extra));
        $this->line('  not in the named list KnownAddressGaps::extra() (unexplained): '.count($result->extraUnexplained).'; listed rows no longer true: '.count($result->extraStale));
        foreach (KnownAddressGaps::notCompared() as $class => [$listed, $reason]) {
            $this->line("  not compared, {$class}: ".count($result->blind[$class] ?? [])." (listed {$listed}) - {$reason}");
        }
        $typesBlindClasses = array_unique([...array_keys($result->typesBlindMeasure), ...array_keys(KnownAddressGaps::typesNotCompared())]);
        $typesBlindClasses === [] && $this->line('  types not compared: no class (every class with types is compared)');
        foreach ($typesBlindClasses as $class) {
            $reason = KnownAddressGaps::typesNotCompared()[$class][1] ?? 'not listed';
            $this->line("  types not compared, {$class}: ".$result->typesVerdict($class)['line']." ({$reason})");
        }
        $this->line('  not a 200 page (compared by status and target, in neither count): '.count($result->notPages));
        $this->line("every address is in one place: {$result->textCompared} compared by text + {$blindCount} not compared + ".count($result->notPages).' not a 200 page + '.count($result->unanswered)." unanswered = {$accounted} of {$result->total}".($accounted === $result->total ? '' : ' - DOES NOT ADD UP'));
        $this->line('unexplained mismatches: '.count($result->mismatches));
        $this->line('in the list of known divergences: '.count($result->known));
        foreach (KnownSnapshotDivergences::byReason() as $reason => $count) {
            $this->line("  {$count} - {$reason}");
        }
        $this->line('rows of the list that no longer hold (remove them): '.count($result->stale));

        if ($list) {
            foreach ($result->unanswered as $path) {
                $this->line("  unanswered {$path}");
            }
        }
        foreach ($result->unansweredUnexplained as $path) {
            $this->line("  UNEXPLAINED UNANSWERED {$path}: not in KnownAddressGaps::unanswered()");
        }
        foreach ($result->unansweredStale as $path => [$reason]) {
            $this->line("  STALE UNANSWERED {$path}: answered now - remove the row from KnownAddressGaps::unanswered()");
        }
        foreach ($result->extra as $path) {
            $this->line("  EXTRA {$path}");
        }
        foreach ($result->extraUnexplained as $path) {
            $this->line("  UNEXPLAINED EXTRA {$path}: not in KnownAddressGaps::extra()");
        }
        foreach ($result->extraStale as $path => [$reason]) {
            $this->line("  STALE EXTRA {$path}: not extra any more - remove the row from KnownAddressGaps::extra()");
        }
        foreach ($result->blindDrift as $class => ['expected' => $expectedCount, 'actual' => $actual]) {
            $this->line("  NOT COMPARED DRIFT {$class}: {$actual} addresses, KnownAddressGaps::notCompared() lists {$expectedCount}");
        }
        foreach ($result->typesBlindDrift as $class => ['expected' => $expectedCount, 'actual' => $actual]) {
            $this->line("  TYPES NOT COMPARED DRIFT {$class}: {$actual} addresses, KnownAddressGaps::typesNotCompared() lists {$expectedCount}");
        }
        if ($list) {
            foreach ($result->blind as $class => $paths) {
                foreach ($paths as $path) {
                    $this->line("  NOT COMPARED {$class} {$path}");
                }
            }
            foreach ($result->notPages as $page) {
                $this->line("  NOT A 200 PAGE {$page['status']} {$page['path']}");
            }
            foreach ($result->known as $known) {
                $this->line("  KNOWN {$known['url']} ".implode(',', array_keys($known['fields'])).' ours='.$known['ours']);
            }
        }
        foreach ($result->stale as $path => $fields) {
            $this->line("  STALE {$path} ".implode(',', $fields).': no longer differs as listed - remove the row from KnownSnapshotDivergences');
        }
        foreach ($result->mismatches as $mismatch) {
            $this->line("  MISMATCH {$mismatch['url']} ".json_encode($mismatch['fields'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).(isset($mismatch['pinned']) ? " [{$mismatch['pinned']}]" : ''));
        }

        return $result->clean() && $accounted === $result->total ? self::SUCCESS : self::FAILURE;
    }
}
