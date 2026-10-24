<?php

namespace App\Modules\Seo\Baseline;

/**
 * Result of {@see SnapshotComparator::compare()}, grouped into the ten
 * categories from docs/tasks/P-03-seo-baseline.md.
 *
 * Each category's weight (blocking or informational) is declared explicitly
 * in {@see self::BLOCKING_PROPERTIES} below, by property name — never by the
 * order categories are listed in a constructor, a docblock, or `render()`.
 * A property's position in this file carries no meaning; only its presence
 * or absence in that list does. This is deliberate: an earlier version tied
 * blocking status to "the first six categories" in a prose list, which broke
 * silently the moment a category was reordered or added.
 */
final class SnapshotDiff
{
    /** @var list<string> property names whose non-empty state blocks the exit code */
    private const BLOCKING_PROPERTIES = [
        'urlsRemoved',
        'statusChanges',
        'canonicalChanges',
        'hreflangChanges',
        'noindexChanges',
        'titleOrH1Changes',
        'jsonLdTypesLost',
        'textDropped',
        'cardChanges',
        'headingsLost',
    ];

    /** @var list<string> property names that are reported but never block the exit code */
    private const INFORMATIONAL_PROPERTIES = [
        'urlsAdded',
        'jsonLdTypesAdded',
        'headingsAdded',
    ];

    /**
     * @param  list<array{url: string}>  $urlsRemoved
     * @param  list<array{url: string, before: int, after: int}>  $statusChanges
     * @param  list<array{url: string, before: ?string, after: ?string}>  $canonicalChanges
     * @param  list<array{url: string, locale: string, before: string, after: ?string}>  $hreflangChanges
     * @param  list<array{url: string, before: bool, after: bool}>  $noindexChanges
     * @param  list<array{url: string, field: string, before: ?string, after: ?string}>  $titleOrH1Changes
     * @param  list<array{url: string, type: string}>  $jsonLdTypesLost
     * @param  list<array{url: string, before: int, after: int, percent: float}>  $textDropped
     * @param  list<array{url: string}>  $urlsAdded
     * @param  list<array{url: string, type: string}>  $jsonLdTypesAdded
     * @param  list<array{url: string, tag: string, before: ?string, after: ?string}>  $cardChanges  P-445
     * @param  list<array{url: string, level: string, text: string}>  $headingsLost  P-445
     * @param  list<array{url: string, level: string, text: string}>  $headingsAdded  P-445
     */
    public function __construct(
        public readonly array $urlsRemoved = [],
        public readonly array $statusChanges = [],
        public readonly array $canonicalChanges = [],
        public readonly array $hreflangChanges = [],
        public readonly array $noindexChanges = [],
        public readonly array $titleOrH1Changes = [],
        public readonly array $jsonLdTypesLost = [],
        public readonly array $textDropped = [],
        public readonly array $urlsAdded = [],
        public readonly array $jsonLdTypesAdded = [],
        public readonly array $cardChanges = [],
        public readonly array $headingsLost = [],
        public readonly array $headingsAdded = [],
    ) {}

    public function hasBlockingChanges(): bool
    {
        foreach (self::BLOCKING_PROPERTIES as $property) {
            if ($this->{$property} !== []) {
                return true;
            }
        }

        return false;
    }

    public function isEmpty(): bool
    {
        foreach ([...self::BLOCKING_PROPERTIES, ...self::INFORMATIONAL_PROPERTIES] as $property) {
            if ($this->{$property} !== []) {
                return false;
            }
        }

        return true;
    }

    public function render(): string
    {
        if ($this->isEmpty()) {
            return "No differences found.\n";
        }

        $lines = [];

        $lines[] = $this->section('URL removed [blocking]', $this->urlsRemoved, static function (array $c) {
            return $c['url'];
        });
        $lines[] = $this->section('Status code changed [blocking]', $this->statusChanges, static function (array $c) {
            return sprintf('%s: %d -> %d', $c['url'], $c['before'], $c['after']);
        });
        $lines[] = $this->section('Canonical missing or changed [blocking]', $this->canonicalChanges, static function (array $c) {
            return sprintf('%s: %s -> %s', $c['url'], $c['before'] ?? '(none)', $c['after'] ?? '(none)');
        });
        $lines[] = $this->section('Hreflang entry disappeared or changed [blocking]', $this->hreflangChanges, static function (array $c) {
            return sprintf('%s: %s: %s -> %s', $c['url'], $c['locale'], $c['before'], $c['after'] ?? '(none)');
        });
        $lines[] = $this->section('Noindex appeared or disappeared [blocking]', $this->noindexChanges, static function (array $c) {
            return sprintf('%s: %s -> %s', $c['url'], $c['before'] ? 'noindex' : 'index', $c['after'] ? 'noindex' : 'index');
        });
        $lines[] = $this->section('Title or H1 changed [blocking]', $this->titleOrH1Changes, static function (array $c) {
            return sprintf('%s [%s]: %s -> %s', $c['url'], $c['field'], $c['before'] ?? '(none)', $c['after'] ?? '(none)');
        });
        $lines[] = $this->section('JSON-LD type disappeared [blocking]', $this->jsonLdTypesLost, static function (array $c) {
            return sprintf('%s: %s', $c['url'], $c['type']);
        });
        $lines[] = $this->section('Text volume dropped more than 20% [blocking]', $this->textDropped, static function (array $c) {
            return sprintf('%s: %d -> %d chars (-%.1f%%)', $c['url'], $c['before'], $c['after'], $c['percent']);
        });
        $lines[] = $this->section('Social card tag disappeared, appeared or changed [blocking]', $this->cardChanges, static function (array $c) {
            return sprintf('%s [%s]: %s -> %s', $c['url'], $c['tag'], $c['before'] ?? '(none)', $c['after'] ?? '(none)');
        });
        $lines[] = $this->section('Heading disappeared [blocking]', $this->headingsLost, static function (array $c) {
            return sprintf('%s [%s]: %s', $c['url'], $c['level'], $c['text']);
        });
        $lines[] = $this->section('URL added [informational]', $this->urlsAdded, static function (array $c) {
            return $c['url'];
        });
        $lines[] = $this->section('JSON-LD type added [informational]', $this->jsonLdTypesAdded, static function (array $c) {
            return sprintf('%s: %s', $c['url'], $c['type']);
        });
        $lines[] = $this->section('Heading added [informational]', $this->headingsAdded, static function (array $c) {
            return sprintf('%s [%s]: %s', $c['url'], $c['level'], $c['text']);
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
