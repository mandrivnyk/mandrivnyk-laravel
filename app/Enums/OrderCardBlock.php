<?php

namespace App\Enums;

/**
 * P-159: the six blocks of the order card. The cases are the blocks, and their
 * declaration order is the default order the owner named in P-158: Замовлення,
 * Клієнт, Позиції, Застава, Доставка, Події.
 *
 * A user's order is stored in `users.order_card_blocks` as these values joined
 * by commas. {@see self::parse()} is the only reader of that string, and it is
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

    /**
     * What a stored string means. Unknown words and repeats are dropped; blocks
     * the string forgot are appended in the default order. Always all six.
     *
     * @return list<self>
     */
    public static function parse(?string $stored): array
    {
        $seen = [];
        foreach (explode(',', (string) $stored) as $word) {
            $block = self::tryFrom(trim($word));
            if ($block !== null && ! in_array($block, $seen, true)) {
                $seen[] = $block;
            }
        }

        foreach (self::cases() as $block) {
            if (! in_array($block, $seen, true)) {
                $seen[] = $block;
            }
        }

        return $seen;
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
