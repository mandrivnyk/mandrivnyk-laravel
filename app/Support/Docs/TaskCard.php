<?php

namespace App\Support\Docs;

/**
 * One card file: the field block (the FIRST fenced code block of the file,
 * never "lines 3-13" — E-04 has a paragraph above it) plus the `#` heading.
 */
final class TaskCard
{
    /**
     * @param  array<string, list<array{value: string, line: int}>>  $fields  every occurrence of each key, in file order
     */
    public function __construct(
        public readonly string $id,
        public readonly string $file,
        public readonly string $path,
        public readonly array $fields,
        public readonly int $blockLine,
        public readonly bool $hasBlock,
        public readonly ?string $headingId,
        public readonly int $headingLine,
        /** @var list<int> line numbers of every ``` line in the file, inside and outside the field block */
        public readonly array $fenceLines = [],
        /** P-180: body of `## Перевірка власником`; null = no such heading, '' = heading with nothing under it */
        public readonly ?string $ownerCheck = null,
        public readonly int $ownerCheckLine = 0,
        /** P-263: body of `## Перевірка в браузері…` (heading by its beginning); null = no such section */
        public readonly ?string $browserCheck = null,
        public readonly int $browserCheckLine = 0,
    ) {}

    public function has(string $key): bool
    {
        return isset($this->fields[$key]);
    }

    public function value(string $key): string
    {
        return $this->fields[$key][0]['value'] ?? '';
    }

    public function line(string $key): int
    {
        return $this->fields[$key][0]['line'] ?? $this->blockLine;
    }

    /** The board title: the Ярлик field verbatim (never Назва). */
    public function label(): string
    {
        return $this->value('Ярлик');
    }

    /** Status without the parenthesised note: "done (moved to P-24)" is "done". */
    public function status(): string
    {
        return self::beforeParen($this->value('Статус'));
    }

    /**
     * M-18, moved into a field of its own by P-506: the commit a card was deliberately
     * reopened after — `Перевідкрито: a761626`. It used to be a parenthesised note
     * inside the status, which put load-bearing content in a value whose contract is
     * "this part is decoration" ({@see status()}, which cuts it off). A status change
     * therefore destroyed the only evidence of a deliberate reopen without a sound, and
     * 26.10 that cost both sessions 36 minutes of a frozen board (ADR 0038, P-505).
     *
     * The field is OPTIONAL: a card nobody reopened has none, and rule 6 does not ask
     * for it. The value is a hash of at least seven hex characters, first thing in the
     * field; rules 19 and 23 then check it against the commits they found themselves, so
     * the field proves the INTENT rather than merely being present (M-17). The old
     * wording left inside `Статус` is rule 31 — a finding, never a silent no-op,
     * because a note that looks exactly as it always did and means nothing is worse than
     * the defect this replaced.
     */
    public function reopenedAfter(): ?string
    {
        if (preg_match('/^\s*([0-9a-fA-F]{7,40})\b/', $this->value('Перевідкрито'), $m) !== 1) {
            return null;
        }

        return mb_strtolower($m[1]);
    }

    /** Executor as the board shows it: up to the first comma and the first parenthesis. */
    public function executor(): string
    {
        $name = self::beforeParen($this->value('Виконавець'));
        $comma = mb_strpos($name, ',');

        return trim($comma === false ? $name : mb_substr($name, 0, $comma));
    }

    /**
     * P-256: the one shape of "a reference to a card" (rule 8 reads Залежності with it,
     * rule 27 reads all of docs/ with it), so the two cannot disagree about what a reference is.
     */
    public const ID_REFERENCE = '/(?<![A-Za-z0-9])[A-Z]-\d{2,}(?!\d)/';

    /** @return list<string> card IDs mentioned in the free-text "Залежності" field */
    public function dependencyIds(): array
    {
        preg_match_all(self::ID_REFERENCE, $this->value('Залежності'), $m);

        return array_values(array_unique($m[0]));
    }

    public static function beforeParen(string $value): string
    {
        $paren = mb_strpos($value, '(');

        return trim($paren === false ? $value : mb_substr($value, 0, $paren));
    }
}
