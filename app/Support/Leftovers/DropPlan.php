<?php

namespace App\Support\Leftovers;

/**
 * M-16: what `--drop=<prefix>` is allowed to remove. The only place that decides.
 *
 * Rules, each with a test that fails when it is removed:
 *  - one exact, fully written prefix; no pattern, no wildcard, nothing "like";
 *  - `mandrivnyk_app_test` and its `_test_<N>` databases are never dropped: every
 *    ordinary run rebuilds them, and other runs are standing on them;
 *  - a prefix that is itself a process database (`..._test_<N>`) is not a prefix;
 *  - the database this process is connected to is not dropped from under it;
 *  - what goes is the prefix database itself and `<prefix>_test_<digits>`,
 *    matched by equality with names that exist, never by LIKE.
 * Age is not a criterion anywhere.
 */
final class DropPlan
{
    /** @param list<string> $databases */
    private function __construct(public readonly ?string $refusal, public readonly array $databases) {}

    /**
     * @param  array<string, ?string>  $existing  name => last change
     */
    public static function for(string $prefix, array $existing, string $current): self
    {
        if (! preg_match('/^[A-Za-z0-9_]+$/', $prefix)) {
            return self::refuse("«{$prefix}» не є іменем префікса: дозволені лише літери, цифри й підкреслення, жодних взірців.");
        }
        if ($prefix === LeftoverReport::BASE || preg_match('/^'.LeftoverReport::BASE.'_test_\d+$/', $prefix)) {
            return self::refuse("«{$prefix}» — спільна база збірки (або її процесна); її перестворює кожен звичайний прогін, видаляти її не можна ніколи.");
        }
        if (! str_starts_with($prefix, LeftoverReport::BASE.'_')) {
            return self::refuse('Префікс має починатися з «'.LeftoverReport::BASE."_»; «{$prefix}» не починається.");
        }
        if (preg_match('/_test_\d+$/', $prefix)) {
            return self::refuse("«{$prefix}» — процесна база, а не префікс. Назви префікс (без «_test_<N>»), і піде він разом з усіма своїми процесними базами.");
        }

        $targets = [];
        foreach (array_keys($existing) as $name) {
            $name = (string) $name;
            if ($name === $prefix || preg_match('/^'.preg_quote($prefix, '/').'_test_\d+$/', $name)) {
                $targets[] = $name;
            }
        }

        if ($targets === []) {
            return self::refuse("Баз з префіксом «{$prefix}» немає: нічого видаляти.");
        }
        if (in_array($current, $targets, true)) {
            return self::refuse("Цей процес підʼєднаний до «{$current}»: базу не видаляють з-під нього.");
        }

        return new self(null, $targets);
    }

    private static function refuse(string $why): self
    {
        return new self($why, []);
    }
}
