<?php

namespace App\Modules\Sites\Parity;

/**
 * P-445: what {@see SnapshotContentParity} found. A page is a row with the three comparisons; a comparison that was not
 * made (the snapshot did not record the field) is null, never an empty list.
 *
 * "Poorer" is a page where production has something ours lacks (a card tag, a heading); "richer" the other way round; a
 * page can be both. A different `h1` or a different card value is neither - it is a difference of words, and listed as such.
 */
final class ContentParityResult
{
    /**
     * @param  list<array{path: string, kind: string, h1: ?array{0: ?string, 1: ?string}, card: ?array{missing: list<string>, extra: list<string>, differs: array<string, array{0: list<string>, 1: list<string>}>}, headings: ?array{production_only: list<array{level: string, text: string}>, ours_only: list<array{level: string, text: string}>, relevelled: list<array{text: string, production: string, ours: string}>}, text_length: array{0: int, 1: int}}>  $pages
     * @param  list<string>  $unanswered
     */
    public function __construct(
        public readonly int $total,
        public readonly int $compared,
        public readonly array $pages,
        public readonly array $unanswered,
        public readonly int $cardNotRecorded,
        public readonly int $headingsNotRecorded,
    ) {}

    /** @param array{path: string, kind: string, h1: ?array, card: ?array, headings: ?array} $page */
    public static function isPoorer(array $page): bool
    {
        return ($page['card']['missing'] ?? []) !== []
            || ($page['headings']['production_only'] ?? []) !== [];
    }

    /** @param array{path: string, kind: string, h1: ?array, card: ?array, headings: ?array} $page */
    public static function isRicher(array $page): bool
    {
        return ($page['card']['extra'] ?? []) !== []
            || ($page['headings']['ours_only'] ?? []) !== [];
    }

    /** @param array{path: string, kind: string, h1: ?array, card: ?array, headings: ?array} $page */
    public static function differs(array $page): bool
    {
        return $page['h1'] !== null
            || self::isPoorer($page)
            || self::isRicher($page)
            || ($page['card']['differs'] ?? []) !== []
            || ($page['headings']['relevelled'] ?? []) !== [];
    }

    /** @param array{path: string, kind: string, h1: ?array, card: ?array, headings: ?array} $page */
    public static function verdict(array $page): string
    {
        $poorer = self::isPoorer($page);
        $richer = self::isRicher($page);

        return match (true) {
            $poorer && $richer => 'both',
            $poorer => 'poorer',
            $richer => 'richer',
            self::differs($page) => 'words',
            default => 'same',
        };
    }

    /** @return list<array<string, mixed>> the pages that differ in anything */
    public function differing(): array
    {
        return array_values(array_filter($this->pages, fn (array $page) => self::differs($page)));
    }

    public function clean(): bool
    {
        return $this->differing() === [];
    }
}
