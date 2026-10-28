<?php

namespace App\Modules\Seo\Console\Commands;

use App\Modules\Rental\ShopTime;
use App\Modules\Seo\Baseline\PageCrawler;
use App\Modules\Seo\Baseline\SitemapFetcher;
use App\Modules\Seo\Baseline\Snapshot;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * Crawls a storefront's sitemap plus a handful of hardcoded control addresses
 * and writes a deterministic JSON snapshot to docs/seo/<host>-<date>.json.
 *
 * See docs/tasks/P-03-seo-baseline.md for the full specification.
 */
class SeoBaselineCommand extends Command
{
    protected $signature = 'seo:baseline
        {--url= : Storefront base URL, e.g. https://prokat.mandrivnyk.kiev.ua (required, no default on purpose)}
        {--delay=300 : Pause between page requests, in milliseconds}
        {--limit= : Crawl at most this many sitemap URLs, for debugging}
        {--directory= : Where the snapshot is written (default: docs/seo in the repository; tests point it outside it)}';

    protected $description = 'Capture an SEO snapshot of a storefront by crawling its sitemap';

    /**
     * Checked on every run in addition to the sitemap: both must answer 301
     * and keep the rest of the path (docs/migration/03-seo.md, step 17).
     */
    private const CONTROL_PATHS = [
        '/ua/',
        '/ua/faq/',
    ];

    /**
     * An address that is guaranteed not to exist, to confirm 404s still look right.
     * Deliberately not random, so two snapshots taken on different days diff cleanly.
     */
    private const MISSING_PATH = '/seo-baseline-check-nonexistent-page/';

    public function __construct(
        private readonly SitemapFetcher $sitemapFetcher,
        private readonly PageCrawler $pageCrawler,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $url = trim((string) $this->option('url'));
        if ($url === '') {
            $this->components->error('The --url option is required (no default on purpose: the host must never be hardcoded).');

            return self::FAILURE;
        }

        $parts = parse_url($url);
        if (
            $parts === false
            || empty($parts['scheme'])
            || empty($parts['host'])
            || ! in_array(strtolower($parts['scheme']), ['http', 'https'], true)
        ) {
            $this->components->error("Invalid --url: {$url}");

            return self::FAILURE;
        }

        $base = rtrim($url, '/');
        $host = strtolower($parts['host']);

        $delay = max(0, (int) $this->option('delay'));
        $limitOption = $this->option('limit');
        $limit = $limitOption !== null ? max(1, (int) $limitOption) : null;

        $this->components->info("Fetching sitemap from {$base}/sitemap.xml");
        $sitemapUrls = $this->sitemapFetcher->fetch($base);
        if ($limit !== null) {
            $sitemapUrls = array_slice($sitemapUrls, 0, $limit);
        }

        $controlUrls = array_map(static fn (string $path) => $base.$path, self::CONTROL_PATHS);
        $controlUrls[] = $base.self::MISSING_PATH;

        $targets = array_values(array_unique(array_merge($sitemapUrls, $controlUrls)));
        sort($targets, SORT_STRING);

        $this->components->info(sprintf(
            'Crawling %d addresses (%d from sitemap, %d control)...',
            count($targets),
            count($sitemapUrls),
            count($controlUrls)
        ));

        $pages = [];
        $bar = $this->output->createProgressBar(count($targets));
        $bar->start();
        $last = array_key_last($targets);
        foreach ($targets as $index => $target) {
            $pages[] = $this->pageCrawler->crawl($target);
            $bar->advance();
            if ($delay > 0 && $index !== $last) {
                Sleep::for($delay)->milliseconds();
            }
        }
        $bar->finish();
        $this->newLine();

        $robotsResponse = Http::timeout(15)->get($base.'/robots.txt');
        $robotsHash = $robotsResponse->successful() ? hash('sha256', $robotsResponse->body()) : null;

        $snapshot = new Snapshot(
            sourceUrl: $base,
            capturedAt: now()->toIso8601String(),
            robotsTxtHash: $robotsHash,
            pages: $pages,
        );

        $directoryOption = trim((string) $this->option('directory'));
        $directory = $directoryOption !== '' ? rtrim($directoryOption, '/') : base_path('docs/seo');
        if (! is_dir($directory) && ! mkdir($directory, 0755, true) && ! is_dir($directory)) {
            $this->components->error("Could not create directory: {$directory}");

            return self::FAILURE;
        }

        $path = $directory.'/'.$host.'-'.ShopTime::dateString().'.json';
        file_put_contents($path, $snapshot->toJson());

        $this->components->info("Snapshot written to {$path}");

        return self::SUCCESS;
    }
}
