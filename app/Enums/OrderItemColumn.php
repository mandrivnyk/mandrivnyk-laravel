<?php

namespace App\Enums;

/**
 * P-283: the eight movable columns of the "Позиції" block of the order card. The column with the
 * thumbnail is not here: it has no heading, it anchors the row, and it never moves. The declaration
 * order is the default order (the one the screen had before the columns could move; P-282 made the
 * term and its length one column).
 *
 * A user's order is stored in `users.order_item_columns` as these values joined by commas.
 * {@see self::parse()} is the only reader of that string; a column is never hidden, only moved.
 *
 * The head, the rows and the closing row of the table are all drawn by walking ONE list of these
 * cases (see resources/views/filament/orders/items.blade.php), so a column cannot stand in one of
 * them and elsewhere in another. The rental group shows all eight; the sale group shows the ones
 * that fit it ({@see self::forGroup()}), in the same relative order.
 */
enum OrderItemColumn: string
{
    case Name = 'name';
    case Quantity = 'quantity';
    case Price = 'price';
    case Sum = 'sum';
    case Term = 'term';
    case Weekend = 'weekend';
    case Prepay = 'prepay';
    case Deposit = 'deposit';

    /** The one place the head's words are written. */
    public function title(): string
    {
        return match ($this) {
            self::Name => 'Назва',
            self::Quantity => 'К-сть',
            self::Price => 'Ціна',
            self::Sum => 'Сума',
            self::Term => 'Строк',
            self::Weekend => 'Вихідні',
            self::Prepay => '30%',
            self::Deposit => 'Застава',
        };
    }

    /** Whether the head and the cells of the column are right-aligned numbers. */
    public function numeric(): bool
    {
        return in_array($this, [self::Quantity, self::Price, self::Sum, self::Prepay], true);
    }

    /** A column that only a rental line has (it reads the booking). */
    public function rentalOnly(): bool
    {
        return in_array($this, [self::Term, self::Weekend, self::Prepay, self::Deposit], true);
    }

    /**
     * The columns of one group, in the order given.
     *
     * @param  list<self>  $columns
     * @return list<self>
     */
    public static function forGroup(array $columns, bool $rental): array
    {
        return array_values(array_filter($columns, fn (self $c): bool => $rental || ! $c->rentalOnly()));
    }

    /**
     * What the cells of a rental line without a booking are: the columns that need no booking one
     * each, the booking columns standing side by side as ONE cell that spans them (so the words
     * "бронювання немає" are said once per run, not once per column). `column` is null for such a run.
     *
     * @param  list<self>  $columns
     * @return list<array{column: ?self, span: int}>
     */
    public static function withoutBooking(array $columns): array
    {
        $cells = [];
        foreach ($columns as $column) {
            if (! $column->rentalOnly()) {
                $cells[] = ['column' => $column, 'span' => 1];
            } elseif ($cells !== [] && $cells[array_key_last($cells)]['column'] === null) {
                $cells[array_key_last($cells)]['span']++;
            } else {
                $cells[] = ['column' => null, 'span' => 1];
            }
        }

        return $cells;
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

    /** @param  list<self>  $columns */
    public static function implode(array $columns): string
    {
        return implode(',', array_map(fn (self $c): string => $c->value, $columns));
    }

    /**
     * What a stored string means. P-283 says the saved garbage (an unknown word, a repeat, a gap) is
     * thrown away by {@see self::strict()} and the screen is drawn in the default order: the string
     * is either exactly a permutation of the eight columns or it means nothing. Always all eight.
     *
     * (Unlike OrderCardBlock::parse(), which repairs a damaged string and keeps the words that
     * survive; the card asks for the default here, and for eight short words a half-kept order is
     * not worth guessing at.)
     *
     * @return list<self>
     */
    public static function parse(?string $stored): array
    {
        return self::strict(array_map('trim', explode(',', (string) $stored))) ?? self::defaultOrder();
    }

    /**
     * A submitted order is acceptable only if it is exactly a permutation of the eight columns:
     * nothing missing (that would hide one), nothing repeated, nothing foreign.
     *
     * @param  array<int, mixed>  $submitted
     * @return list<self>|null
     */
    public static function strict(array $submitted): ?array
    {
        $columns = [];
        foreach ($submitted as $word) {
            $column = is_string($word) ? self::tryFrom($word) : null;
            if ($column === null || in_array($column, $columns, true)) {
                return null;
            }
            $columns[] = $column;
        }

        return count($columns) === count(self::cases()) ? $columns : null;
    }
}
