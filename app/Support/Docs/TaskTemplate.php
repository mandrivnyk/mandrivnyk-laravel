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

    /** @return list<string> */
    public function list(string $key): array
    {
        return $this->lists[$key] ?? [];
    }
}
