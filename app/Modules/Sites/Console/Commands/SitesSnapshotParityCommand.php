<?php

namespace App\Modules\Sites\Console\Commands;

use App\Modules\Seo\Baseline\Snapshot;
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
 * {@see KnownSnapshotDivergences} explains and the unanswered addresses are listed, not failed.
 */
class SitesSnapshotParityCommand extends Command
{
    protected $signature = 'sites:snapshot:parity {--snapshot=docs/seo/prokat.mandrivnyk.kiev.ua-2026-09-22.json : Snapshot file}
        {--list : Print every unanswered path, every known divergence and every mismatch}';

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

        $result = (new SnapshotParity($fetch))->run(Snapshot::fromJson((string) file_get_contents($file)), $root, withText: true, served: BlogAddresses::served(), withTypes: true, known: KnownSnapshotDivergences::all());

        $this->line("addresses in the snapshot: {$result->total}");
        $this->line("answered by the storefront and compared: {$result->checked}");
        $this->line('not answered (404 where production answered): '.count($result->unanswered));
        foreach ($result->unansweredByKind() as $kind => $count) {
            $this->line("  {$kind}: {$count}");
        }
        $this->line("title and description compared (category, product, the intent landings; the landings' h1 too): {$result->textCompared}; answered but not compared: {$result->textSkipped}");
        $this->line("JSON-LD types compared (category, product, the intent landings): {$result->typesCompared}; answered but not compared: {$result->typesSkipped}");
        $this->line('served and not in the snapshot (blog): '.count($result->extra));
        $this->line('unexplained mismatches: '.count($result->mismatches));
        $this->line('in the list of known divergences: '.count($result->known));
        foreach (KnownSnapshotDivergences::byReason() as $reason => $count) {
            $this->line("  {$count} - {$reason}");
        }
        $this->line('rows of the list that no longer hold (remove them): '.count($result->stale));

        if ($this->option('list')) {
            foreach ($result->unanswered as $path) {
                $this->line("  unanswered {$path}");
            }
        }
        foreach ($result->extra as $path) {
            $this->line("  EXTRA {$path}");
        }
        if ($this->option('list')) {
            foreach ($result->known as $known) {
                $this->line("  KNOWN {$known['url']} ".implode(',', array_keys($known['fields'])));
            }
        }
        foreach ($result->stale as $path => $fields) {
            $this->line("  STALE {$path} ".implode(',', $fields).': no longer differs as listed - remove the row from KnownSnapshotDivergences');
        }
        foreach ($result->mismatches as $mismatch) {
            $this->line("  MISMATCH {$mismatch['url']} ".json_encode($mismatch['fields'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        return $result->clean() ? self::SUCCESS : self::FAILURE;
    }
}
