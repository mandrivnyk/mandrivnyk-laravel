<?php

namespace App\Modules\Sites\Console\Commands;

use App\Modules\Seo\Baseline\Snapshot;
use App\Modules\Sites\Support\ContentLocale;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

/**
 * P-336: holds `/sitemap.xml` against the production snapshot (P-03), so that the list cannot drift silently.
 * It asks the storefront, in this process, for the sitemap itself and then for EVERY address in it, and checks:
 *
 * - the sitemap answers 200 and holds no `priority`, `changefreq` or `lastmod` (production's file has none);
 * - every address answers 200 - a redirect, a 404 or a hidden page in the list turns it red;
 * - the addresses are exactly the 200 pages of the snapshot (not its 301s and not the probe that answers 404):
 *   a record the snapshot lacks, or a page of the snapshot the sitemap lacks, is named and fails;
 * - the `hreflang` set of each record equals the one the snapshot recorded for that page.
 *
 * P-677: the snapshot is of a TWO-language site. Addresses under a prefix added after it (de, en) are
 * counted and named apart - they are the new work, not drift - and the languages it never saw are left
 * out of every hreflang comparison. What the command still holds still is uk and ru, exactly as before.
 *
 * Reads the database the application is configured with and writes nothing. Exits non-zero on any of these.
 */
class SitesSitemapVerifyCommand extends Command
{
    protected $signature = 'sites:sitemap:verify {--snapshot=docs/seo/prokat.mandrivnyk.kiev.ua-2026-09-22.json : Snapshot file}';

    protected $description = 'Compare the rental sitemap with the production snapshot and ask every address in it';

    public function handle(Kernel $kernel): int
    {
        $file = (string) $this->option('snapshot');
        $file = str_starts_with($file, '/') ? $file : base_path($file);
        if (! is_file($file)) {
            $this->components->error("Snapshot not found: {$file}");

            return self::FAILURE;
        }

        $snapshot = Snapshot::fromJson((string) file_get_contents($file));
        $theirRoot = $this->origin($snapshot->sourceUrl);
        $root = 'http://'.config('sites.prokat.host');
        $ask = fn (string $path) => $kernel->handle(Request::create($root.$path, 'GET'));

        $response = $ask('/sitemap.xml');
        $xml = (string) $response->getContent();
        $failed = $response->getStatusCode() !== 200;
        $this->line('/sitemap.xml answers: '.$response->getStatusCode());

        $document = new \DOMDocument;
        $loaded = $xml !== '' && @$document->loadXML($xml);
        if (! $loaded) {
            $this->line('  NOT A VALID XML');

            return self::FAILURE;
        }

        $forbidden = [];
        foreach (['priority', 'changefreq', 'lastmod'] as $tag) {
            $forbidden[$tag] = $document->getElementsByTagName($tag)->length;
        }
        $this->line('priority / changefreq / lastmod: '.implode(' / ', $forbidden));
        $failed = $failed || array_sum($forbidden) > 0;

        $ours = [];
        $sets = [];
        foreach ($document->getElementsByTagName('url') as $url) {
            $path = substr(trim($url->getElementsByTagName('loc')->item(0)?->textContent ?? ''), strlen($root));
            $ours[] = $path;
            $set = [];
            foreach ($url->getElementsByTagName('link') as $link) {
                $set[$link->getAttribute('hreflang')] = $theirRoot.substr($link->getAttribute('href'), strlen($root));
            }
            $sets[$path] = $set;
        }

        $codes = [];
        $notOk = [];
        foreach ($ours as $path) {
            $code = $ask($path)->getStatusCode();
            $codes[$code] = ($codes[$code] ?? 0) + 1;
            if ($code !== 200) {
                $notOk[$path] = $code;
            }
        }
        ksort($codes);
        $this->line('addresses in the sitemap: '.count($ours).' (distinct '.count(array_unique($ours)).')');
        $this->line('each one asked; answers: '.implode(', ', array_map(fn ($code, $n) => "{$code} x {$n}", array_keys($codes), $codes)));
        foreach ($notOk as $path => $code) {
            $this->line("  NOT 200 ({$code}) {$path}");
        }

        $expected = [];
        $hreflang = [];
        $others = 0;
        foreach ($snapshot->pages as $page) {
            $path = substr($page->url, strlen($theirRoot));
            if ($page->status === 200) {
                $expected[] = $path;
                $hreflang[$path] = $page->hreflang;
            } else {
                $others++;
            }
        }
        $this->line('pages of the snapshot: '.count($snapshot->pages).'; 200: '.count($expected)." (not a 200 page, so not in the sitemap: {$others})");

        // P-677: the snapshot was taken of a two-language site, so an address under a prefix it never
        // had cannot be «missing» from it or «extra» in us - it is the new work itself. Those are
        // counted and named, and compared against nothing; the uk and ru addresses, which are what
        // this command exists to hold still, are compared exactly as before.
        $newLanguages = array_values(array_filter(
            ContentLocale::served(),
            static fn (string $locale) => ContentLocale::borrows($locale),
        ));
        $isNew = static function (string $path) use ($newLanguages): bool {
            foreach ($newLanguages as $locale) {
                $prefix = (string) config("sites.locales.{$locale}");
                if ($prefix !== '' && str_starts_with($path, '/'.$prefix.'/')) {
                    return true;
                }
            }

            return false;
        };
        $ofNewLanguages = array_values(array_filter($ours, $isNew));
        $oursOld = array_values(array_filter($ours, static fn (string $path) => ! $isNew($path)));
        $this->line('addresses of the languages added after the snapshot ('.implode(', ', $newLanguages).'): '.count($ofNewLanguages).' - they are translated pages, not drift');
        foreach ($ofNewLanguages as $path) {
            $this->line("  NEW LANGUAGE {$path}");
        }

        $missing = array_values(array_diff($expected, $oursOld));
        $extra = array_values(array_diff($oursOld, $expected));
        $this->line('in the snapshot and not in the sitemap: '.count($missing).'; in the sitemap and not in the snapshot: '.count($extra));
        foreach ($missing as $path) {
            $this->line("  MISSING {$path}");
        }
        foreach ($extra as $path) {
            $this->line("  EXTRA {$path}");
        }

        $withSet = 0;
        $bare = 0;
        $differ = [];
        foreach ($ours as $path) {
            $sets[$path] === [] ? $bare++ : $withSet++;
            // A record the snapshot knows may now carry a de or en alternate it could not have had;
            // such a set is compared without the languages the snapshot never saw.
            if (isset($hreflang[$path]) && ! $isNew($path)) {
                $a = array_diff_key($sets[$path], array_flip($newLanguages));
                $b = $hreflang[$path];
                ksort($a);
                ksort($b);
                if ($a !== $b) {
                    $differ[] = $path;
                }
            }
        }
        $this->line("records with an hreflang set: {$withSet}; with none: {$bare}; whose set differs from the snapshot's: ".count($differ));
        foreach ($differ as $path) {
            $this->line("  HREFLANG DIFFERS {$path}");
        }

        return ! $failed && $notOk === [] && $missing === [] && $extra === [] && $differ === [] && count($ours) === count(array_unique($ours)) ? self::SUCCESS : self::FAILURE;
    }

    private function origin(string $url): string
    {
        $parts = parse_url($url);

        return ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '');
    }
}
