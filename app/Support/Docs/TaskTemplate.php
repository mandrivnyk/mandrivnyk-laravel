<?php

namespace App\Support\Docs;

/**
 * The value lists live in TEMPLATE.md (the first fenced block), not in this
 * code and not in the M-01 card: `Вид: a | b | c`, `Віха: ...`, `Статус: ...`.
 */
final class TaskTemplate
{
    /** @param  array<string, list<string>>  $lists */
    public function __construct(public readonly array $lists) {}

    public static function parse(string $text): self
    {
        $lists = [];
        $in = false;

        foreach (preg_split('/\r\n|\n/', $text) as $line) {
            if (preg_match('/^\s*```/', $line)) {
                if ($in) {
                    break;
                }
                $in = true;

                continue;
            }

            if ($in && preg_match('/^(Вид|Віха|Статус):(.*)$/u', $line, $m)) {
                $lists[$m[1]] = array_values(array_filter(array_map('trim', explode('|', $m[2])), fn ($v) => $v !== ''));
            }
        }

        return new self($lists);
    }

    /**
     * The `**Обовʼязкові поля:**` paragraph under the field block: every
     * backticked name in it, up to the first em dash or blank line.
     *
     * @return list<string>
     */
    public static function requiredFields(string $text): array
    {
        $lines = preg_split('/\r\n|\n/', $text);
        $out = [];
        $in = false;

        foreach ($lines as $line) {
            if (! $in && str_starts_with($line, '**Обовʼязкові поля:**')) {
                $in = true;
            } elseif ($in && trim($line) === '') {
                break;
            }
            if ($in) {
                // The list ends at the first em dash: what follows is prose.
                $dash = mb_strpos($line, ' — ');
                $head = $dash === false ? $line : mb_substr($line, 0, $dash);
                if (preg_match_all('/`([^`]+)`/u', $head, $m)) {
                    array_push($out, ...$m[1]);
                }
                if ($dash !== false) {
                    break;
                }
            }
        }

        return $out;
    }

    /** @return list<string> */
    public function list(string $key): array
    {
        return $this->lists[$key] ?? [];
    }
}
