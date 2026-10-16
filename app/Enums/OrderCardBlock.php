<?php

namespace App\Enums;

/**
 * P-159: the six blocks of the order card. The cases are the blocks, and their
 * declaration order is the default order the owner named in P-158: Замовлення,
 * Клієнт, Позиції, Застава, Доставка, Події.
 *
 * A user's order is stored in `users.order_card_blocks` as these values joined
 * by commas; since P-293 a word may carry its width in columns after a colon (`items:1`),
 * and since P-295 a word without one is the whole row (both columns). {@see self::spans()} is the only reader of that string ({@see self::parse()} is its keys), and it is
 * built so that no stored value can make a block vanish: a block is never
 * hidden, only moved.
 */
enum OrderCardBlock: string
{
    case Order = 'order';
    case Client = 'client';
    case Items = 'items';
    case Deposit = 'deposit';
    case Delivery = 'delivery';
    case Events = 'events';

    public function title(): string
    {
        return match ($this) {
            self::Order => 'Замовлення',
            self::Client => 'Клієнт',
            self::Items => 'Позиції',
            self::Deposit => 'Застава',
            self::Delivery => 'Доставка',
            self::Events => 'Події',
        };
    }

    /** @return list<self> */
    public static function defaultOrder(): array
    {
        return self::cases();
    }

    public static function defaultString(): string
    {
        return self::implode(self::defaultOrder());
    }

    /** @param  list<self>  $blocks */
    public static function implode(array $blocks): string
    {
        return implode(',', array_map(fn (self $b): string => $b->value, $blocks));
    }

    /** P-293: the widest a block may stand, in columns of the card's grid. */
    public const MAX_SPAN = 2;

    /**
     * P-295: the width of a block nobody narrowed: both columns, i.e. the whole row, which is how an untouched
     * card always looked (before P-295 a plain word was one column of a one-column grid, also the whole row).
     */
    public const DEFAULT_SPAN = self::MAX_SPAN;

    /**
     * What a stored string means. Unknown words and repeats are dropped; blocks
     * the string forgot are appended in the default order. Always all six.
     * A width after a colon (P-293) is not part of the word here: {@see self::layout()} reads it.
     *
     * @return list<self>
     */
    public static function parse(?string $stored): array
    {
        return array_map(fn (string $value): self => self::from((string) $value), array_keys(self::spans($stored)));
    }

    /**
     * P-293: the placement a stored string means: every block, in order, with the number of columns it
     * stands across. A word without a number is the whole row ({@see self::DEFAULT_SPAN}, P-295: before it such a word
     * was drawn across the whole card too, so every value stored before reads as it looked). `:1` is one column.
     * A number that is not a whole number from 1 to {@see self::MAX_SPAN} (`items:0`,
     * `items:9`, `items:x`, `items:2:3`) is read as the plain word for that word only; the order and the other
     * words are untouched. A repeated word keeps its first place and its first width.
     *
     * @return array<string, int> block value => columns, six entries
     */
    public static function spans(?string $stored): array
    {
        $spans = [];
        foreach (explode(',', (string) $stored) as $word) {
            [$name, $span] = array_pad(explode(':', trim($word), 2), 2, null);
            $block = self::tryFrom(trim((string) $name));
            if ($block === null || isset($spans[$block->value])) {
                continue;
            }
            $spans[$block->value] = $span !== null && preg_match('/^[1-9]$/', $span) === 1 && (int) $span <= self::MAX_SPAN ? (int) $span : self::DEFAULT_SPAN;
        }

        foreach (self::cases() as $block) {
            $spans[$block->value] ??= self::DEFAULT_SPAN;
        }

        return $spans;
    }

    /**
     * The string to store for a placement: the words in order, a number only where the block is narrowed
     * to one column (the plain word is the whole row, so an untouched card stores exactly what it stored before).
     *
     * @param  array<string, int>  $spans  block value => columns, in the order of the card
     */
    public static function implodeSpans(array $spans): string
    {
        return implode(',', array_map(fn (string $value, int $span): string => $span < self::DEFAULT_SPAN ? $value.':'.$span : $value, array_keys($spans), $spans));
    }

    /** The width after the button of a block is pressed: the whole row narrows to one column and back. */
    public static function nextSpan(int $span): int
    {
        return $span >= self::MAX_SPAN ? 1 : $span + 1;
    }

    /**
     * A submitted order is acceptable only if it is exactly a permutation of the
     * six blocks: nothing missing (that would hide one), nothing repeated, nothing
     * foreign (a list from another screen).
     *
     * @param  array<int, mixed>  $submitted
     * @return list<self>|null
     */
    public static function strict(array $submitted): ?array
    {
        $blocks = [];
        foreach ($submitted as $word) {
            $block = is_string($word) ? self::tryFrom($word) : null;
            if ($block === null || in_array($block, $blocks, true)) {
                return null;
            }
            $blocks[] = $block;
        }

        return count($blocks) === count(self::cases()) ? $blocks : null;
    }
}
