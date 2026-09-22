<?php

namespace App\Modules\Seo\Baseline;

/**
 * Result of {@see SnapshotComparator::compare()}, grouped into the eight
 * categories from docs/tasks/P-03-seo-baseline.md.
 *
 * The first six categories are "blocking": finding any of them is why
 * `seo:baseline:compare` exits non-zero. The last two (text volume, URLs
 * added/removed) are reported but do not affect the exit code — read
 * literally, the spec ties the exit code to "perhaps first six categories" only.
 */
final class SnapshotDiff
{
    /**
     * @param  list<array{url: string, before: int, after: int}>  $statusChanges
     * @param  list<array{url: string, before: ?string, after: ?string}>  $canonicalChanges
     * @param  list<array{url: string, locale: string, before: string}>  $hreflangLost
     * @param  list<array{url: string}>  $noindexAppeared
     * @param  list<array{url: string, field: string, before: ?string, after: ?string}>  $titleOrH1Changes
     * @param  list<array{url: string, type: string}>  $jsonLdTypesLost
     * @param  list<array{url: string, before: int, after: int, percent: float}>  $textDropped
     * @param  list<array{url: string, change: string}>  $urlsChanged
     */
    public function __construct(
        public readonly array $statusChanges = [],
        public readonly array $canonicalChanges = [],
        public readonly array $hreflangLost = [],
        public readonly array $noindexAppeared = [],
        public readonly array $titleOrH1Changes = [],
        public readonly array $jsonLdTypesLost = [],
        public readonly array $textDropped = [],
        public readonly array $urlsChanged = [],
    ) {}

    public function hasBlockingChanges(): bool
    {
        return $this->statusChanges !== []
            || $this->canonicalChanges !== []
            || $this->hreflangLost !== []
            || $this->noindexAppeared !== []
            || $this->titleOrH1Changes !== []
            || $this->jsonLdTypesLost !== [];
    }

    public function isEmpty(): bool
    {
        return ! $this->hasBlockingChanges()
            && $this->textDropped === []
            && $this->urlsChanged === [];
    }

    public function render(): string
    {
        if ($this->isEmpty()) {
            return "No differences found.\n";
        }

        $lines = [];

        $lines[] = $this->section('Status code changed', $this->statusChanges, static function (array $c) {
            return sprintf('%s: %d -> %d', $c['url'], $c['before'], $c['after']);
        });
        $lines[] = $this->section('Canonical missing or changed', $this->canonicalChanges, static function (array $c) {
            return sprintf('%s: %s -> %s', $c['url'], $c['before'] ?? '(none)', $c['after'] ?? '(none)');
        });
        $lines[] = $this->section('Hreflang entry disappeared', $this->hreflangLost, static function (array $c) {
            return sprintf('%s: %s (was %s)', $c['url'], $c['locale'], $c['before']);
        });
        $lines[] = $this->section('Noindex appeared', $this->noindexAppeared, static function (array $c) {
            return $c['url'];
        });
        $lines[] = $this->section('Title or H1 changed', $this->titleOrH1Changes, static function (array $c) {
            return sprintf('%s [%s]: %s -> %s', $c['url'], $c['field'], $c['before'] ?? '(none)', $c['after'] ?? '(none)');
        });
        $lines[] = $this->section('JSON-LD type disappeared', $this->jsonLdTypesLost, static function (array $c) {
            return sprintf('%s: %s', $c['url'], $c['type']);
        });
        $lines[] = $this->section('Text volume dropped more than 20%', $this->textDropped, static function (array $c) {
            return sprintf('%s: %d -> %d chars (-%.1f%%)', $c['url'], $c['before'], $c['after'], $c['percent']);
        });
        $lines[] = $this->section('URL added or removed', $this->urlsChanged, static function (array $c) {
            return sprintf('%s %s', $c['change'] === 'added' ? '+' : '-', $c['url']);
        });

        return implode("\n", array_filter($lines))."\n";
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     */
    private function section(string $title, array $entries, callable $format): string
    {
        if ($entries === []) {
            return '';
        }

        $lines = [sprintf('%s (%d):', $title, count($entries))];
        foreach ($entries as $entry) {
            $lines[] = '  '.$format($entry);
        }

        return implode("\n", $lines)."\n";
    }
}
