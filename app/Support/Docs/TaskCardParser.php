<?php

namespace App\Support\Docs;

final class TaskCardParser
{
    public const KEYS = [
        'ID', 'Назва', 'Ярлик', 'Мета', 'Вид', 'Віха', 'Контекст', 'Межі',
        'Готово, коли', 'Виконавець', 'Залежності', 'Статус', 'Після картки',
    ];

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
        );
    }
}
