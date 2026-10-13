<?php

namespace App\Support\Docs;

/**
 * P-263: the closing line of a `## Перевірка в браузері…` section, the one thing the screen
 * reads to tell "checked, only reading is left" from "checked, something is still the owner's".
 * Exactly one of two lines, on a line of its own:
 *
 *  - `**Власникові не лишається нічого.**`
 *  - `**Лишається власникові:** <що саме>` (the text may continue on the following lines up to
 *    the next blank line, since cards are wrapped by hand).
 *
 * Nothing is guessed from the surrounding prose. No line, or both, or a "Лишається" with no
 * words after it, is no summary (null), and rule 28 of the card check reports it.
 */
final class BrowserCheck
{
    public const NOTHING = 'nothing';

    public const REMAINS = 'remains';

    public const NOTHING_LINE = '**Власникові не лишається нічого.**';

    public const REMAINS_LINE = '**Лишається власникові:** <що саме>';

    /** @return array{kind: string, text: string}|null */
    public static function summary(?string $body): ?array
    {
        if ($body === null) {
            return null;
        }
        $lines = preg_split('/\r\n|\n/', $body);
        $found = [];
        foreach ($lines as $i => $line) {
            $line = trim($line);
            if (preg_match('/^\*\*Власникові не лишається нічого\.\*\*$/u', $line) === 1) {
                $found[] = ['kind' => self::NOTHING, 'text' => ''];
            } elseif (preg_match('/^\*\*Лишається власникові:\*\*\s*(.*)$/u', $line, $m) === 1) {
                $text = [$m[1]];
                for ($j = $i + 1; $j < count($lines) && trim($lines[$j]) !== ''; $j++) {
                    $text[] = trim($lines[$j]);
                }
                $found[] = ['kind' => self::REMAINS, 'text' => trim(implode(' ', $text))];
            }
        }

        if (count($found) !== 1 || ($found[0]['kind'] === self::REMAINS && $found[0]['text'] === '')) {
            return null;
        }

        return $found[0];
    }
}
