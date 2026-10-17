<?php

namespace App\Modules\Sites\Parity;

use App\Modules\Seo\Baseline\HtmlPageParser;
use App\Modules\Seo\Baseline\Snapshot;
use Closure;

/**
 * Holds the storefront against the production snapshot of P-03 (docs/seo/<host>-<date>.json).
 *
 * For every address of the snapshot it asks the storefront (through the `$fetch` closure, so a
 * test and the console command use the same logic with different transports) and compares what
 * the snapshot records: status, the target of a 301, canonical, hreflang and noindex.
 *
 * An address the storefront answers with 404 where production answered 200 is *not yet
 * answered* and is listed apart - the frame does not serve static pages or the blog, and a
 * category or a product missing from our data lands there too. It is not a mismatch, but it is
 * never hidden: callers see the list and its kinds.
 *
 * Titles, headings, text length and JSON-LD are deliberately not compared: this is the frame.
 */
final class SnapshotParity
{
    /**
     * @param  Closure(string): array{status: int, location: ?string, body: string}  $fetch  by path with query
     */
    public function __construct(private readonly Closure $fetch, private readonly HtmlPageParser $parser = new HtmlPageParser) {}

    /**
     * @param  string  $ourRoot  scheme and host the storefront prints in its own absolute URLs
     */
    public function run(Snapshot $snapshot, string $ourRoot): ParityResult
    {
        $theirRoot = $this->origin($snapshot->sourceUrl);
        $checked = 0;
        $unanswered = [];
        $mismatches = [];

        foreach ($snapshot->pages as $expected) {
            $path = substr($expected->url, strlen($theirRoot));
            $got = ($this->fetch)($path);

            if ($got['status'] === 404 && $expected->status !== 404) {
                $unanswered[] = $path;

                continue;
            }

            $checked++;
            $found = [];

            if ($got['status'] !== $expected->status) {
                $found['status'] = [$expected->status, $got['status']];
            }

            if ($expected->status === 301) {
                $location = $got['location'] === null ? null : $this->swapRoot($got['location'], $ourRoot, $theirRoot);
                if ($location !== $expected->redirectTo) {
                    $found['redirect_to'] = [$expected->redirectTo, $location];
                }
            } else {
                $page = $this->parser->parse($got['body']);
                $canonical = $page['canonical'] === null ? null : $this->swapRoot($page['canonical'], $ourRoot, $theirRoot);
                $hreflang = array_map(fn (string $href) => $this->swapRoot($href, $ourRoot, $theirRoot), $page['hreflang']);

                if ($canonical !== $expected->canonical) {
                    $found['canonical'] = [$expected->canonical, $canonical];
                }
                if ($this->sorted($hreflang) !== $this->sorted($expected->hreflang)) {
                    $found['hreflang'] = [$expected->hreflang, $hreflang];
                }
                if ($page['noindex'] !== $expected->noindex) {
                    $found['noindex'] = [$expected->noindex, $page['noindex']];
                }
            }

            if ($found !== []) {
                $mismatches[] = ['url' => $expected->url, 'fields' => $found];
            }
        }

        return new ParityResult(total: count($snapshot->pages), checked: $checked, unanswered: $unanswered, mismatches: $mismatches);
    }

    private function origin(string $url): string
    {
        $parts = parse_url($url);

        return ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '');
    }

    private function swapRoot(string $url, string $ours, string $theirs): string
    {
        return str_starts_with($url, $ours) ? $theirs.substr($url, strlen($ours)) : $url;
    }

    /**
     * @param  array<string, string>  $set
     * @return array<string, string>
     */
    private function sorted(array $set): array
    {
        ksort($set);

        return $set;
    }
}
