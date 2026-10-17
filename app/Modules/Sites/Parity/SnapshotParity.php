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
 * Headings, text length and JSON-LD are deliberately not compared: this is the frame.
 *
 * **Titles and descriptions (P-314)** are compared only when asked (`$withText`) and only on the
 * kinds whose text the storefront builds from the legacy masks - {@see self::TEXT_KINDS}. The home
 * page and the static pages carry text of their own that is not in our data yet; comparing them
 * would only list what is known to be missing. They are counted apart (`textSkipped`), never
 * silently dropped. The comparison is exact: the same string, character for character.
 */
final class SnapshotParity
{
    /** Kinds ({@see ParityResult::kind()}) whose title and description come from {@see \App\Modules\Sites\Seo\PageMeta}. */
    public const TEXT_KINDS = ['category', 'product'];

    /**
     * @param  Closure(string): array{status: int, location: ?string, body: string}  $fetch  by path with query
     */
    public function __construct(private readonly Closure $fetch, private readonly HtmlPageParser $parser = new HtmlPageParser) {}

    /**
     * @param  string  $ourRoot  scheme and host the storefront prints in its own absolute URLs
     * @param  list<string>  $served  P-320: paths the storefront serves that are asked to be checked against
     *                               the snapshot's own list; those the snapshot lacks come back as `extra`
     *                               - a record we have and production's sitemap does not, not a mismatch
     */
    public function run(Snapshot $snapshot, string $ourRoot, bool $withText = false, array $served = []): ParityResult
    {
        $theirRoot = $this->origin($snapshot->sourceUrl);
        $checked = 0;
        $unanswered = [];
        $mismatches = [];
        $textCompared = 0;
        $textSkipped = 0;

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

                if ($withText && $expected->status === 200) {
                    if (in_array(ParityResult::kind($path), self::TEXT_KINDS, true)) {
                        $textCompared++;
                        if ($page['title'] !== $expected->title) {
                            $found['title'] = [$expected->title, $page['title']];
                        }
                        if ($page['meta_description'] !== $expected->metaDescription) {
                            $found['meta_description'] = [$expected->metaDescription, $page['meta_description']];
                        }
                    } else {
                        $textSkipped++;
                    }
                }
            }

            if ($found !== []) {
                $mismatches[] = ['url' => $expected->url, 'fields' => $found];
            }
        }

        $known = array_map(fn ($page) => substr($page->url, strlen($theirRoot)), $snapshot->pages);
        $extra = array_values(array_diff($served, $known));

        return new ParityResult(total: count($snapshot->pages), checked: $checked, unanswered: $unanswered, mismatches: $mismatches, textCompared: $textCompared, textSkipped: $textSkipped, extra: $extra);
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
