<?php

namespace App\Support\Docs;

final class TaskCardParser
{
    public const KEYS = [
        'ID', 'Назва', 'Ярлик', 'Мета', 'Вид', 'Віха', 'Контекст', 'Межі',
        'Готово, коли', 'Виконавець', 'Залежності', 'Статус', 'Після картки',
    ];

    /** The body section the owner reads when a card waits for review (P-180). */
    public const OWNER_CHECK_HEADING = 'Перевірка власником';

    /** A card file is `<ID>-<slug>.md`, ID being a letter, a hyphen and two or more digits. */
    public static function idFromFileName(string $file): ?string
    {
        return preg_match('/^([A-Z]-\d{2,})-.+\.md$/', $file, $m) ? $m[1] : null;
    }

    public function parse(string $file, string $absolutePath, string $displayPath): TaskCard
    {
        $lines = preg_split('/\r\n|\n/', (string) file_get_contents($absolutePath));

        $fields = [];
        $inBlock = false;
        $blockDone = false;
        $hasBlock = false;
        $blockLine = 1;
        $current = null;
        $fenceLines = [];
        $headingId = null;
        $headingLine = 1;
        $headingSeen = false;

        foreach ($lines as $index => $text) {
            $n = $index + 1;

            if (! $headingSeen && ! $inBlock && preg_match('/^#\s+(.*)$/', $text, $h)) {
                $headingSeen = true;
                $headingLine = $n;
                $headingId = preg_match('/^([A-Z]-\d{2,})\b/', $h[1], $hm) ? $hm[1] : null;
            }

            if (preg_match('/^\s*```/', $text)) {
                $fenceLines[] = $n;
                if (! $blockDone && ! $inBlock) {
                    $inBlock = true;
                    $hasBlock = true;
                    $blockLine = $n;
                } elseif ($inBlock) {
                    $inBlock = false;
                    $blockDone = true;
                }

                continue;
            }

            if (! $inBlock) {
                continue;
            }

            if (preg_match('/^('.implode('|', array_map('preg_quote', self::KEYS)).'):(.*)$/u', $text, $m)) {
                $fields[$m[1]][] = ['value' => trim($m[2]), 'line' => $n];
                $current = [$m[1], count($fields[$m[1]]) - 1];
            } elseif ($current !== null && preg_match('/^\s+\S/', $text)) {
                $entry = &$fields[$current[0]][$current[1]];
                $entry['value'] = trim($entry['value'].' '.trim($text));
                unset($entry);
            } else {
                $current = null;
            }
        }

        $owner = $this->ownerCheckSection($lines);

        return new TaskCard(
            id: (string) self::idFromFileName($file),
            file: $file,
            path: $displayPath,
            fields: $fields,
            blockLine: $blockLine,
            hasBlock: $hasBlock,
            headingId: $headingId,
            headingLine: $headingLine,
            fenceLines: $fenceLines,
            ownerCheck: $owner['text'],
            ownerCheckLine: $owner['line'],
        );
    }

    /**
     * P-180: the body of the `## Перевірка власником` section, or null when the card has no
     * such heading. The section ends at the next `#` or `##` heading; headings inside a
     * fenced block do not count, either as the start or as the end. HTML comments are
     * dropped before the body is judged, so a placeholder left in a comment is not text.
     *
     * @param  list<string>  $lines
     * @return array{text: ?string, line: int}
     */
    private function ownerCheckSection(array $lines): array
    {
        $fenced = false;
        $start = null;
        $body = [];

        foreach ($lines as $index => $text) {
            if (preg_match('/^\s*```/', $text)) {
                $fenced = ! $fenced;
            }
            if (! $fenced && preg_match('/^#{1,2}\s+(.*?)\s*$/u', $text, $h)) {
                if ($start !== null) {
                    break;
                }
                if ($h[1] === self::OWNER_CHECK_HEADING && str_starts_with($text, '## ')) {
                    $start = $index + 1;
                }

                continue;
            }
            if ($start !== null) {
                $body[] = $text;
            }
        }

        if ($start === null) {
            return ['text' => null, 'line' => 0];
        }

        $clean = preg_replace('/<!--.*?-->/su', '', implode("\n", $body));

        return ['text' => trim((string) $clean), 'line' => $start];
    }
}
