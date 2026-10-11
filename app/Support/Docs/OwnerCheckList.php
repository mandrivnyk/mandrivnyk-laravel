<?php

namespace App\Support\Docs;

/**
 * P-213: the "Перевірка власником" sections of every `review` card gathered into one
 * generated file (docs/tasks/OWNER-CHECKS.md), grouped by the place the owner goes to.
 * Nothing here is invented: the group key is read from the card's own "Де" text, and the
 * "Де" and "Що" blocks are copied verbatim. The card is the source, the file is derived.
 *
 * Group key, in this order, the first that fits:
 *  1. the text opens with "дивитися нічого" -> the group of cards with nothing to look at;
 *  2. every `/admin/...` address in "Де", cut to its first two segments, so that
 *     `/admin/orders`, `/admin/orders/<id>` and `/admin/orders/1711` are one screen;
 *  3. the name in guillemets right after "екран", "меню" or "список" (a bare quoted word
 *     can be a button or a column, and is not taken for a screen);
 *  4. otherwise "інше", counted and named in the file.
 * A card whose "Де" names two screens stands in both groups.
 *
 * Output is deterministic (no clock, no locale): groups by card count, then by key, bytewise.
 */
final class OwnerCheckList
{
    public const FILE = 'OWNER-CHECKS.md';

    public const NOTHING = 'Дивитися нічого';

    public const OTHER = 'Інше';

    /** Line-start marker of a labelled paragraph; `**Де:**` and a bare `Де:` both count. */
    private const WHERE = '/^[ \t]*(?:\*\*)?Де:(?:\*\*)?/mu';

    private const WHAT = '/^[ \t]*(?:\*\*)?Що:(?:\*\*)?/mu';

    /** Any other bold label at the start of a line: `**Чого не доведено:**`. */
    private const OTHER_LABEL = '/^[ \t]*\*\*[^*\n]{1,80}:\*\*/mu';

    /**
     * The "Де" paragraph, from its marker to the next labelled paragraph, or null when
     * there is no "Де" line or nothing after the marker (rule 26 asks the same).
     */
    public static function where(?string $ownerCheck): ?string
    {
        if ($ownerCheck === null || preg_match(self::WHERE, $ownerCheck, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        $start = $m[0][1];
        $rest = substr($ownerCheck, $start + strlen($m[0][0]));
        $end = strlen($rest);
        if (preg_match(self::OTHER_LABEL, $rest, $n, PREG_OFFSET_CAPTURE) === 1) {
            $end = $n[0][1];
        }
        if (trim(substr($rest, 0, $end)) === '') {
            return null;
        }

        return trim(substr($ownerCheck, $start, strlen($m[0][0]) + $end));
    }

    /** The "Що" paragraph, from its marker to the end of the section (it holds the bullets), or null. */
    public static function what(?string $ownerCheck): ?string
    {
        if ($ownerCheck === null || preg_match(self::WHAT, $ownerCheck, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        return trim(substr($ownerCheck, $m[0][1]));
    }

    /** @return list<string> group keys read from the "Де" text */
    public static function keys(string $where): array
    {
        $body = trim(preg_replace(self::WHERE, '', $where, 1) ?? $where);
        if (preg_match('/^\W*дивитися\s+нічого/iu', $body) === 1) {
            return [self::NOTHING];
        }

        $keys = [];
        if (preg_match_all('#/admin(?:/[A-Za-z0-9_-]+)?#', $body, $m) > 0) {
            foreach ($m[0] as $address) {
                if ($address !== '/admin') {
                    $keys[$address] = true;
                }
            }
        }
        if ($keys === [] && preg_match('/(?:екран|меню|список)\s+\**«([^»]+)»/u', $body, $q) === 1) {
            $keys['«'.$q[1].'»'] = true;
        }

        return $keys === [] ? [self::OTHER] : array_keys($keys);
    }

    /**
     * @return array{groups: list<array{key: string, cards: list<TaskCard>}>, review: int}
     */
    public static function group(TaskCorpus $corpus): array
    {
        $review = array_values(array_filter($corpus->cards, fn (TaskCard $c) => $c->status() === 'review'));
        usort($review, fn (TaskCard $a, TaskCard $b) => self::idOrder($a->id) <=> self::idOrder($b->id) ?: strcmp($a->id, $b->id));

        $groups = [];
        foreach ($review as $card) {
            $where = self::where($card->ownerCheck);
            foreach ($where === null ? [self::OTHER] : self::keys($where) as $key) {
                $groups[$key][] = $card;
            }
        }

        $list = [];
        foreach ($groups as $key => $cards) {
            $list[] = ['key' => (string) $key, 'cards' => $cards];
        }
        $tail = fn (string $key) => $key === self::OTHER ? 2 : ($key === self::NOTHING ? 1 : 0);
        usort($list, fn ($a, $b) => $tail($a['key']) <=> $tail($b['key'])
            ?: count($b['cards']) <=> count($a['cards'])
            ?: strcmp($a['key'], $b['key']));

        return ['groups' => $list, 'review' => count($review)];
    }

    public function render(TaskCorpus $corpus): string
    {
        ['groups' => $groups, 'review' => $review] = self::group($corpus);

        $out = [];
        $out[] = '# Перевірки власника: що подивитися і де';
        $out[] = '';
        $out[] = '<!-- Згенерований файл. Не редагувати руками: `php artisan docs:tasks:check --write --board` перезапише його з розділів «Перевірка власником» карток. Джерело — картки. -->';
        $out[] = '';
        $other = 0;
        $nothing = 0;
        foreach ($groups as $g) {
            $other += $g['key'] === self::OTHER ? count($g['cards']) : 0;
            $nothing += $g['key'] === self::NOTHING ? count($g['cards']) : 0;
        }
        $out[] = sprintf(
            'Карток у `review`: %d. Груп: %d (з них «%s» — %d карток, «%s» — %d). Група — це перша адреса `/admin/...` у рядку «Де» (до двох сегментів), а коли адреси немає — назва екрана в лапках після слів «екран», «меню», «список»; картка, що називає два екрани, стоїть в обох.',
            $review, count($groups), self::NOTHING, $nothing, self::OTHER, $other,
        );
        $out[] = '';
        $out[] = '| Група | Карток |';
        $out[] = '|---|---|';
        foreach ($groups as $g) {
            $out[] = '| '.str_replace('|', '\|', $g['key']).' | '.count($g['cards']).' |';
        }

        foreach ($groups as $g) {
            $out[] = '';
            $out[] = '## '.$g['key'].' ('.count($g['cards']).')';
            foreach ($g['cards'] as $card) {
                $label = $card->label() !== '' ? $card->label() : $card->id;
                $out[] = '';
                $out[] = "### [{$card->id}]({$card->file}) — {$label}";
                $out[] = '';
                $out[] = self::where($card->ownerCheck) ?? '**Де:** (рядка «Де» немає)';
                $out[] = '';
                $out[] = self::what($card->ownerCheck) ?? '**Що:** (рядка «Що» окремим абзацом немає, див. картку)';
            }
        }

        return implode("\n", $out)."\n";
    }

    public function write(TaskCorpus $corpus): void
    {
        file_put_contents($corpus->dir.'/'.self::FILE, $this->render($corpus));
    }

    /** Letter first, then the number: P-9 before P-10, M before P. */
    private static function idOrder(string $id): string
    {
        return preg_match('/^([A-Z])-(\d+)$/', $id, $m) === 1 ? $m[1].sprintf('%08d', (int) $m[2]) : $id;
    }
}
