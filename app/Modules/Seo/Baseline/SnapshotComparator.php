<?php

namespace App\Modules\Seo\Baseline;

/**
 * Compares two {@see Snapshot} documents and groups the differences into the
 * ten categories from docs/tasks/P-03-seo-baseline.md, each with an explicit
 * weight (blocking or informational) declared on {@see SnapshotDiff} — never
 * inferred from the order categories are built in here.
 *
 * Reading choices, spelled out because the spec's wording differs subtly between rows:
 * - "hreflang" flags a locale that disappeared AND a locale whose href changed while
 *   surviving. A brand-new locale is not reported — the spec names neither case for it.
 * - "noindex" flags it appearing AND disappearing (losing it is a regression too: some
 *   pages are deliberately noindex — see migration/03-seo.md).
 * - "canonical" and "title or h1" flag any change, including appearing/disappearing.
 * - "JSON-LD type" flags a type that disappeared (blocking) separately from a type that
 *   is new (informational) — two categories, not one.
 * - "URL" flags a removed address (blocking) separately from a new one (informational).
 */
class SnapshotComparator
{
    public function compare(Snapshot $before, Snapshot $after): SnapshotDiff
    {
        $beforePages = $before->pagesByUrl();
        $afterPages = $after->pagesByUrl();

        $statusChanges = [];
        $canonicalChanges = [];
        $hreflangChanges = [];
        $noindexChanges = [];
        $titleOrH1Changes = [];
        $jsonLdTypesLost = [];
        $jsonLdTypesAdded = [];
        $textDropped = [];

        $commonUrls = array_intersect_key($beforePages, $afterPages);
        $urls = array_keys($commonUrls);
        sort($urls, SORT_STRING);

        foreach ($urls as $url) {
            $b = $beforePages[$url];
            $a = $afterPages[$url];

            if ($b->status !== $a->status) {
                $statusChanges[] = ['url' => $url, 'before' => $b->status, 'after' => $a->status];
            }

            if ($b->canonical !== $a->canonical) {
                $canonicalChanges[] = ['url' => $url, 'before' => $b->canonical, 'after' => $a->canonical];
            }

            foreach ($b->hreflang as $locale => $href) {
                if (! array_key_exists($locale, $a->hreflang)) {
                    $hreflangChanges[] = ['url' => $url, 'locale' => $locale, 'before' => $href, 'after' => null];
                } elseif ($a->hreflang[$locale] !== $href) {
                    $hreflangChanges[] = ['url' => $url, 'locale' => $locale, 'before' => $href, 'after' => $a->hreflang[$locale]];
                }
            }

            if ($b->noindex !== $a->noindex) {
                $noindexChanges[] = ['url' => $url, 'before' => $b->noindex, 'after' => $a->noindex];
            }

            if ($b->title !== $a->title) {
                $titleOrH1Changes[] = ['url' => $url, 'field' => 'title', 'before' => $b->title, 'after' => $a->title];
            }
            if ($b->h1 !== $a->h1) {
                $titleOrH1Changes[] = ['url' => $url, 'field' => 'h1', 'before' => $b->h1, 'after' => $a->h1];
            }

            foreach ($b->jsonLdTypes as $type) {
                if (! in_array($type, $a->jsonLdTypes, true)) {
                    $jsonLdTypesLost[] = ['url' => $url, 'type' => $type];
                }
            }
            foreach ($a->jsonLdTypes as $type) {
                if (! in_array($type, $b->jsonLdTypes, true)) {
                    $jsonLdTypesAdded[] = ['url' => $url, 'type' => $type];
                }
            }

            if ($b->textLength > 0) {
                $drop = ($b->textLength - $a->textLength) / $b->textLength;
                if ($drop > 0.20) {
                    $textDropped[] = [
                        'url' => $url,
                        'before' => $b->textLength,
                        'after' => $a->textLength,
                        'percent' => $drop * 100,
                    ];
                }
            }
        }

        $urlsRemoved = [];
        foreach (array_diff_key($beforePages, $afterPages) as $url => $page) {
            $urlsRemoved[] = ['url' => $url];
        }
        usort($urlsRemoved, static fn (array $x, array $y) => $x['url'] <=> $y['url']);

        $urlsAdded = [];
        foreach (array_diff_key($afterPages, $beforePages) as $url => $page) {
            $urlsAdded[] = ['url' => $url];
        }
        usort($urlsAdded, static fn (array $x, array $y) => $x['url'] <=> $y['url']);

        return new SnapshotDiff(
            urlsRemoved: $urlsRemoved,
            statusChanges: $statusChanges,
            canonicalChanges: $canonicalChanges,
            hreflangChanges: $hreflangChanges,
            noindexChanges: $noindexChanges,
            titleOrH1Changes: $titleOrH1Changes,
            jsonLdTypesLost: $jsonLdTypesLost,
            textDropped: $textDropped,
            urlsAdded: $urlsAdded,
            jsonLdTypesAdded: $jsonLdTypesAdded,
        );
    }
}
