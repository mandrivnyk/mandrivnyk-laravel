<?php

namespace App\Modules\Sites\Parity;

use App\Modules\Content\Models\StaticPageTranslation;
use App\Modules\Seo\Baseline\HtmlPageParser;
use App\Modules\Seo\Baseline\Snapshot;
use App\Modules\Sites\Seo\PageMeta;
use App\Modules\Sites\Support\StorefrontUrl;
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
 * Text length is deliberately not compared: this is the frame. Nor are the `og:`/`twitter:` card, the `<h1>` of the pages
 * that are not landings and the heading outline: {@see SnapshotContentParity} (P-445) holds those.
 *
 * **Known divergences (P-322).** A mismatch the named list {@see KnownSnapshotDivergences} explains - the same
 * address and exactly the same fields - is counted apart (`known`) and does not fail the run; the aim is zero
 * *unexplained* ones. A listed row that no mismatch matches any more (`stale`) fails it too, or the list would rot.
 *
 * **Titles and descriptions (P-314)** are compared only when asked (`$withText`) and only on the
 * kinds whose text the storefront builds from the legacy masks - {@see self::TEXT_KINDS}. The home
 * page and the static pages carry text of their own that is not in our data yet; comparing them
 * would only list what is known to be missing. They are counted apart (`textSkipped`), never
 * silently dropped. The comparison is exact: the same string, character for character.
 *
 * **The static pages (P-346)** are text kinds when the caller names them (`$staticPages`): their title and
 * description are the page's own or the `page` mask of the plugin ({@see PageMeta::staticPage()}).
 *
 * **The six intent landings (P-321)** are text kinds too, and the only pages whose `<h1>` is compared
 * as well: their `h1` (the SQL `name`), `<title>` (the SQL `title`) and description are three different
 * texts, and a page that prints one for another would pass a comparison of any two of them.
 */
final class SnapshotParity
{
    /**
     * P-315: kinds whose list of JSON-LD types is compared when asked (`$withTypes`): the pages whose
     * structured data the storefront builds - category and product - and the six intent landings.
     * The home page, the static pages and the blog carry types of their own that other cards bring;
     * they are counted apart (`typesSkipped`), not compared and not dropped silently.
     */
    public const TYPE_KINDS = ['category', 'product'];

    /** Kinds ({@see ParityResult::kind()}) whose title and description come from {@see PageMeta}. */
    public const TEXT_KINDS = ['category', 'product'];

    /**
     * @param  Closure(string): array{status: int, location: ?string, body: string}  $fetch  by path with query
     */
    public function __construct(private readonly Closure $fetch, private readonly HtmlPageParser $parser = new HtmlPageParser) {}

    /**
     * @param  string  $ourRoot  scheme and host the storefront prints in its own absolute URLs
     * @param  list<string>  $served  P-320: paths the storefront serves that are asked to be checked against
     *                                the snapshot's own list; those the snapshot lacks come back as `extra`
     *                                - a record we have and production's sitemap does not, not a mismatch
     * @param  bool  $withTypes  P-315: also compare the set of JSON-LD types of {@see self::TYPE_KINDS} and the landings,
     *                           exactly: a type the snapshot has and we lack, or the other way round, is a mismatch
     * @param  array<string, array{0: list<string>, 1: string}>  $known  P-322: {@see KnownSnapshotDivergences::all()}, path =>
     *                                                                   [exact set of fields, reason]. A mismatch that is the same path with the same set of fields
     *                                                                   goes to `known`, not to `mismatches`; every other one stays unexplained. A listed row that no
     *                                                                   mismatch matched - the text came to agree, or a different set of fields differs - comes
     *                                                                   back as `stale` and, like a new mismatch, fails the run. P-323: a row may carry a third element, the
     *                                                                   fingerprint of OUR value ({@see KnownSnapshotDivergences::fingerprint()}); our value being another one
     *                                                                   makes the mismatch unexplained, whatever the set of fields
     * @param  ?array<string, array{0: string, 1: string}>  $knownUnanswered  P-323: {@see KnownAddressGaps::unanswered()}; null - the
     *                                                                        unanswered are listed and not judged. Given: one that is not listed is unexplained, a listed one that is
     *                                                                        answered now is stale, both fail the run
     * @param  ?array<string, array{0: string, 1: string}>  $knownExtra  P-323: the same for `$served` addresses the snapshot lacks
     * @param  ?array<string, array{0: int, 1: string, 2: string}>  $knownBlind  P-323: {@see KnownAddressGaps::notCompared()}; null -
     *                                                                           the pages not compared are listed and not judged. Given: a class whose count differs from the listed one fails
     * @param  list<string>  $staticPages  P-346: paths of the static pages the storefront serves ({@see self::staticPagePaths()});
     *                                     their title and description are compared like the category's. Empty: they stay in the
     *                                     not-compared class `static`, as before. Their JSON-LD types are compared too (P-360)
     * @param  bool  $homeAndBlog  P-347: the home page and the blog addresses (config `sites.blogs`) are text and type kinds too:
     *                             their title, description and JSON-LD types are compared like the category's. False: they stay
     *                             in the not-compared classes `home` and `blog`, as before
     * @param  ?array<string, array{0: int, 1: string, 2: string}>  $knownTypesBlind  P-347: {@see KnownAddressGaps::typesNotCompared()};
     *                                                                                the same judgement as `$knownBlind`, but for the JSON-LD types: the class (blog posts, static pages) whose
     *                                                                                count differs from the listed one - or is not listed at all - is drift and fails the run. null: listed, not judged
     */
    public function run(Snapshot $snapshot, string $ourRoot, bool $withText = false, array $served = [], bool $withTypes = false, array $known = [], ?array $knownUnanswered = null, ?array $knownExtra = null, ?array $knownBlind = null, array $staticPages = [], bool $homeAndBlog = false, ?array $knownTypesBlind = null): ParityResult
    {
        $theirRoot = $this->origin($snapshot->sourceUrl);
        $checked = 0;
        $unanswered = [];
        $mismatches = [];
        $explained = [];
        $textCompared = 0;
        $textSkipped = 0;
        $typesCompared = 0;
        $typesSkipped = 0;
        $blind = [];
        $typesBlind = [];
        $typesMeasure = [];
        $notPages = [];
        $pinBroken = [];

        foreach ($snapshot->pages as $expected) {
            $path = substr($expected->url, strlen($theirRoot));
            $got = ($this->fetch)($path);

            if ($got['status'] === 404 && $expected->status !== 404) {
                $unanswered[] = $path;

                continue;
            }

            $checked++;
            $found = [];

            if ($expected->status !== 200) {
                $notPages[] = ['path' => $path, 'status' => $expected->status];
            }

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
                    $landing = self::isLanding($path);
                    if ($landing || in_array(ParityResult::kind($path), self::TEXT_KINDS, true) || in_array($path, $staticPages, true) || ($homeAndBlog && self::isHomeOrBlog($path))) {
                        $textCompared++;
                        if ($landing && $page['h1'] !== $expected->h1) {
                            $found['h1'] = [$expected->h1, $page['h1']];
                        }
                        if ($page['title'] !== $expected->title) {
                            $found['title'] = [$expected->title, $page['title']];
                        }
                        if ($page['meta_description'] !== $expected->metaDescription) {
                            $found['meta_description'] = [$expected->metaDescription, $page['meta_description']];
                        }
                    } else {
                        $textSkipped++;
                        $blind[self::blindClass($path)][] = $path;
                    }
                }

                if ($withTypes && $expected->status === 200) {
                    if (self::isLanding($path) || in_array(ParityResult::kind($path), self::TYPE_KINDS, true) || in_array($path, $staticPages, true) || ($homeAndBlog && self::isHomeOrBlog($path))) {
                        $typesCompared++;
                        $expectedTypes = array_values($expected->jsonLdTypes);
                        sort($expectedTypes, SORT_STRING);
                        if ($page['json_ld_types'] !== $expectedTypes) {
                            $found['json_ld_types'] = [$expectedTypes, $page['json_ld_types']];
                        }
                    } else {
                        $typesSkipped++;
                        $class = self::blindClass($path);
                        $typesBlind[$class][] = $path;
                        $expectedTypes = array_values($expected->jsonLdTypes);
                        sort($expectedTypes, SORT_STRING);
                        $measure = $typesMeasure[$class] ?? ['blind' => 0, 'ours' => 0, 'theirs' => 0, 'same' => 0];
                        $measure['blind']++;
                        $measure['ours'] += $page['json_ld_types'] === [] ? 0 : 1;
                        $measure['theirs'] += $expectedTypes === [] ? 0 : 1;
                        $measure['same'] += $page['json_ld_types'] === $expectedTypes ? 1 : 0;
                        $typesMeasure[$class] = $measure;
                    }
                }
            }

            if ($found !== []) {
                $entry = ['url' => $expected->url, 'fields' => $found];
                if (isset($known[$path]) && $this->sameFields($known[$path][0], array_keys($found))) {
                    $ours = KnownSnapshotDivergences::fingerprint(array_map(fn (array $pair) => $pair[1], $found));
                    if (isset($known[$path][2]) && $known[$path][2] !== $ours) {
                        $pinBroken[$path] = true;
                        $mismatches[] = $entry + ['pinned' => 'our value is not the one the listed row pinned (listed '.$known[$path][2].', ours now '.$ours.')'];
                    } else {
                        $explained[] = $entry + ['reason' => $known[$path][1], 'ours' => $ours];
                    }
                } else {
                    $mismatches[] = $entry;
                }
            }
        }

        $knownPaths = array_map(fn ($page) => substr($page->url, strlen($theirRoot)), $snapshot->pages);
        $extra = array_values(array_diff($served, $knownPaths));
        $matched = array_map(fn (array $entry) => substr($entry['url'], strlen($theirRoot)), $explained);
        $stale = [];
        foreach ($known as $path => [$fields]) {
            if (! in_array($path, $matched, true) && ! isset($pinBroken[$path])) {
                $stale[$path] = $fields;
            }
        }

        [$unansweredUnexplained, $unansweredKnown, $unansweredStale] = $this->judge($unanswered, $knownUnanswered);
        [$extraUnexplained, $extraKnown, $extraStale] = $this->judge($extra, $knownExtra);

        $drift = [];
        if ($knownBlind !== null) {
            foreach (array_unique([...array_keys($blind), ...array_keys($knownBlind)]) as $class) {
                $actual = count($blind[$class] ?? []);
                $expectedCount = $knownBlind[$class][0] ?? 0;
                if ($actual !== $expectedCount) {
                    $drift[$class] = ['expected' => $expectedCount, 'actual' => $actual];
                }
            }
        }

        $typesDrift = [];
        if ($knownTypesBlind !== null) {
            foreach (array_unique([...array_keys($typesBlind), ...array_keys($knownTypesBlind)]) as $class) {
                $actual = count($typesBlind[$class] ?? []);
                $expectedCount = $knownTypesBlind[$class][0] ?? 0;
                if ($actual !== $expectedCount) {
                    $typesDrift[$class] = ['expected' => $expectedCount, 'actual' => $actual];
                }
            }
        }

        return new ParityResult(total: count($snapshot->pages), checked: $checked, unanswered: $unanswered, mismatches: $mismatches, textCompared: $textCompared, textSkipped: $textSkipped, extra: $extra, typesCompared: $typesCompared, typesSkipped: $typesSkipped, known: $explained, stale: $stale, unansweredUnexplained: $unansweredUnexplained, unansweredKnown: $unansweredKnown, unansweredStale: $unansweredStale, extraUnexplained: $extraUnexplained, extraKnown: $extraKnown, extraStale: $extraStale, blind: $blind, blindDrift: $drift, notPages: $notPages, typesBlind: $typesBlind, typesBlindDrift: $typesDrift, typesBlindMeasure: $typesMeasure);
    }

    /**
     * P-323: class of a 200 page that is not asked for its text and types: the home page, a blog address
     * (the first segment is the path of a blog in config `sites.blogs`) or - everything else - a static page.
     * What is a landing, a category or a product never gets here.
     */
    public static function blindClass(string $path): string
    {
        $kind = ParityResult::kind($path);
        if ($kind === 'home') {
            return KnownAddressGaps::CLASS_HOME;
        }

        return in_array($kind, array_column((array) config('sites.blogs'), 'path'), true) ? KnownAddressGaps::CLASS_BLOG : KnownAddressGaps::CLASS_STATIC;
    }

    /** P-347: the home page or a blog address - the two classes {@see self::blindClass()} names `home` and `blog`. */
    public static function isHomeOrBlog(string $path): bool
    {
        return self::blindClass($path) !== KnownAddressGaps::CLASS_STATIC;
    }

    /**
     * @param  list<string>  $found  the paths that are so (unanswered, extra)
     * @param  ?array<string, array{0: string, 1: string}>  $listed
     * @return array{0: list<string>, 1: array<string, array{0: string, 1: string}>, 2: array<string, array{0: string, 1: string}>} unexplained, known, stale
     */
    private function judge(array $found, ?array $listed): array
    {
        if ($listed === null) {
            return [[], [], []];
        }

        return [
            array_values(array_filter($found, fn (string $path) => ! isset($listed[$path]))),
            array_intersect_key($listed, array_flip($found)),
            array_diff_key($listed, array_flip($found)),
        ];
    }

    /**
     * P-346: the addresses of the published static pages, both languages, as the storefront serves them
     * (`/kontakti/`, `/ru/contact/`) - the slug is stored with its trailing slash.
     *
     * @return list<string>
     */
    public static function staticPagePaths(): array
    {
        $paths = [];
        foreach (StaticPageTranslation::query()->whereHas('page', fn ($page) => $page->where('is_published', true))->get(['locale', 'slug']) as $translation) {
            $paths[] = StorefrontUrl::path($translation->locale, rtrim($translation->slug, '/'));
        }

        return $paths;
    }

    /** P-321: whether the address is one of the intent landings' (config `sites.landings`), in either language. */
    public static function isLanding(string $path): bool
    {
        foreach ((array) config('sites.landings.pages') as $page) {
            foreach ((array) $page['slug'] as $locale => $slug) {
                if ($path === StorefrontUrl::path($locale, $slug)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $listed
     * @param  list<string>  $found
     */
    private function sameFields(array $listed, array $found): bool
    {
        sort($listed);
        sort($found);

        return $listed === $found;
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
