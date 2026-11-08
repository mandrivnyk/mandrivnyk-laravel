<?php

namespace App\Modules\Sites\Support;

/**
 * P-642 (the owner, 08.11): «признач уже всім, щоб вручну цього не робити».
 *
 * THE one place that decides which sign a section wears when nobody has chosen one. A list of words, in
 * ORDER, against the Ukrainian name and the slug; the first that matches wins. Order is the whole design:
 * «намет» must be tried before «тент», «лижні черевики» before «лижі», «сноуборд» before «захист», because
 * a section is named by a phrase and the phrases overlap.
 *
 * The subject is the Ukrainian NAME. The slug is read too and almost never says anything: ours are
 * transliterated (`prokat-nametiv`), so a Ukrainian word is not in them - which is why the legacy rows that
 * have no name keep no sign. It stays in the signature because a slug that DOES carry the word should speak.
 *
 * It guesses from WORDS and nothing else - not from the tree, not from the products inside. A section the
 * words do not reach inherits its parent's sign ({@see self::forTree()}); one whose parent has none gets
 * nothing, and stays the plain row P-620 drew. There is deliberately no «general» fallback glyph: a wrong
 * sign reads as a statement about the section, while no sign reads as nothing, and nothing is the honest
 * answer when the words did not say.
 */
final class CategoryIconGuess
{
    /**
     * Word => icon id, in the order they are tried. Lower case; the subject is matched case-insensitively.
     *
     * @var array<string, string>
     */
    public const WORDS = [
        // The compound names first: each of these contains a word that would otherwise catch it.
        'лижних черевик' => 'cat-ski-boots',
        'лижні черевик' => 'cat-ski-boots',
        'черевик' => 'cat-ski-boots',
        'гірськолижної маск' => 'cat-goggles',
        'маск' => 'cat-goggles',
        'окуляр' => 'cat-goggles',
        'шолом' => 'cat-helmet',
        'каск' => 'cat-helmet',
        'захист' => 'cat-protection',
        'чохл' => 'cat-case',
        'одяг' => 'cat-clothing',
        'лижних палиц' => 'cat-poles',
        'лижні палиц' => 'cat-poles',
        'трекінгов' => 'cat-poles',
        'палиц' => 'cat-poles',
        'снігоступ' => 'cat-snowshoes',
        // «кіш» and not «кішк»: the section is «Прокат кішок», and the к falls out of the stem.
        'кіш' => 'cat-crampons',
        'льодоруб' => 'cat-ice-axe',
        'бахіл' => 'cat-gaiters',
        'гермомішк' => 'cat-drybag',
        'гермомішок' => 'cat-drybag',
        'мангал' => 'cat-grill',
        'шампур' => 'cat-grill',
        'сокир' => 'cat-axe',
        'пилк' => 'cat-axe',
        'пляжн' => 'cat-beach',
        // The chair BEFORE the table: «стільців» begins with «стіл», so a table would take it otherwise.
        'стільц' => 'cat-chair',
        'крісл' => 'cat-chair',
        'стол' => 'cat-table',
        'стіл' => 'cat-table',
        // The subjects P-632 already drew.
        'намет' => 'cat-tent',
        'рюкзак' => 'cat-backpack',
        'спальник' => 'cat-sleeping-bag',
        'килимк' => 'cat-mat',
        'меблі' => 'cat-furniture',
        'альпін' => 'cat-climbing',
        'сноуборд' => 'cat-ski',
        'гірськолижн' => 'cat-ski',
        'лиж' => 'cat-ski',
        'ремонт' => 'cat-repair',
        'дощ' => 'cat-rain',
        'poncho' => 'cat-rain',
        'пончо' => 'cat-rain',
        'тент' => 'cat-awning',
        'шатр' => 'cat-awning',
        'ліхтар' => 'cat-lantern',
        'пальник' => 'cat-burner',
        'котелк' => 'cat-cookware',
        'посуд' => 'cat-cookware',
        'термосум' => 'cat-cooler',
        'термохолодильник' => 'cat-cooler',
        'туристичного спорядження' => 'cat-backpack',
    ];

    /** The sign the words give this subject, or null when they say nothing. */
    public static function forWords(?string ...$subjects): ?string
    {
        $haystack = mb_strtolower(implode(' ', array_filter($subjects, fn (?string $s) => $s !== null && $s !== '')));
        if ($haystack === '') {
            return null;
        }

        foreach (self::WORDS as $word => $icon) {
            if (str_contains($haystack, $word)) {
                return $icon;
            }
        }

        return null;
    }

    /**
     * The sign for every row of a tree: the words first, then the nearest ancestor whose words DID say
     * something. A row the words never reach and whose ancestors are silent gets null.
     *
     * @param  array<int, array{id: int, parent_id: int|null, name: ?string, slug: ?string}>  $rows
     * @return array<int, string|null> id => icon id
     */
    public static function forTree(array $rows): array
    {
        $byId = [];
        foreach ($rows as $row) {
            $byId[$row['id']] = $row;
        }

        $own = [];
        foreach ($rows as $row) {
            $own[$row['id']] = self::forWords($row['name'], $row['slug']);
        }

        $out = [];
        foreach ($rows as $row) {
            $icon = $own[$row['id']];
            // Up the tree while the words were silent. `$seen` is the guard against a cycle in the data:
            // a parent chain that loops would otherwise hang the whole command.
            $seen = [$row['id'] => true];
            $at = $row['parent_id'];
            while ($icon === null && $at !== null && isset($byId[$at]) && ! isset($seen[$at])) {
                $seen[$at] = true;
                $icon = $own[$at] ?? null;
                $at = $byId[$at]['parent_id'];
            }
            $out[$row['id']] = $icon;
        }

        return $out;
    }
}
