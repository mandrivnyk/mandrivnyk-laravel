<?php

namespace App\Modules\Seo\Baseline;

/**
 * Compares two {@see Snapshot} documents and groups the differences into the
 * eight categories from docs/tasks/P-03-seo-baseline.md.
 *
 * Reading choices, spelled out because the spec's wording differs subtly between rows:
 * - "canonical" flags disappearance AND value changes.
 * - "hreflang" only flags a locale that was present before and is gone now; a changed
 *   href for a locale that survives is not reported, matching the literal "зник запис".
 * - "noindex" only flags pages that gained it; losing noindex is not reported.
 * - "title or h1" flags any change in either field, including appearing/disappearing.
 * - "JSON-LD type" only flags a type that was present before and is gone now; new
 *   types are not reported, matching "зник тип".
 */
class SnapshotComparator
{
    public function compare(Snapshot $before, Snapshot $after): SnapshotDiff
    {
        $beforePages = $before->pagesByUrl();
        $afterPages = $after->pagesByUrl();

        $statusChanges = [];
        $canonicalChanges = [];
        $hreflangLost = [];
        $noindexAppeared = [];
        $titleOrH1Changes = [];
        $jsonLdTypesLost = [];
        $textDropped = [];
        $urlsChanged = [];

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
                    $hreflangLost[] = ['url' => $url, 'locale' => $locale, 'before' => $href];
                }
            }

            if (! $b->noindex && $a->noindex) {
                $noindexAppeared[] = ['url' => $url];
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

        foreach (array_diff_key($beforePages, $afterPages) as $url => $page) {
            $urlsChanged[] = ['url' => $url, 'change' => 'removed'];
        }
        foreach (array_diff_key($afterPages, $beforePages) as $url => $page) {
            $urlsChanged[] = ['url' => $url, 'change' => 'added'];
        }
        usort($urlsChanged, static fn (array $x, array $y) => $x['url'] <=> $y['url']);

        return new SnapshotDiff(
            statusChanges: $statusChanges,
            canonicalChanges: $canonicalChanges,
            hreflangLost: $hreflangLost,
            noindexAppeared: $noindexAppeared,
            titleOrH1Changes: $titleOrH1Changes,
            jsonLdTypesLost: $jsonLdTypesLost,
            textDropped: $textDropped,
            urlsChanged: $urlsChanged,
        );
    }
}
