<?php

namespace Tests\Feature\Orders;

use App\Enums\OrderCardBlock;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * P-293: how `users.order_card_blocks` is read once a word may carry a width (`items:2`).
 * The string is the ONE place the card's placement lives; these tests are the whole grammar of it.
 */
class OrderCardBlockSpansTest extends TestCase
{
    private const DEFAULT = ['order' => 2, 'client' => 2, 'items' => 2, 'deposit' => 2, 'delivery' => 2, 'events' => 2];

    /** A spoiled word keeps its place, so these read with `items` first. */
    private const ITEMS_FIRST = ['items' => 2, 'order' => 2, 'client' => 2, 'deposit' => 2, 'delivery' => 2, 'events' => 2];

    public function test_the_value_stored_before_the_widths_existed_reads_without_any_edit(): void
    {
        foreach (['order,client,items,deposit,delivery,events', 'events,delivery,deposit,items,client,order', 'client,order,items,deposit,delivery,events'] as $old) {
            $spans = OrderCardBlock::spans($old);

            $this->assertSame(explode(',', $old), array_keys($spans), $old);
            $this->assertSame([2], array_values(array_unique($spans)), "$old: a word without a number is the whole row");
            $this->assertSame(explode(',', $old), array_map(fn (OrderCardBlock $b): string => $b->value, OrderCardBlock::parse($old)), "$old: parse() keeps its meaning");
        }
    }

    /** P-295: the two forms of a stored word, side by side. */
    public function test_the_word_without_a_number_is_both_columns_and_colon_one_is_one(): void
    {
        $this->assertSame(2, OrderCardBlock::spans('client')['client']);
        $this->assertSame(1, OrderCardBlock::spans('client:1')['client']);
        $this->assertSame(2, OrderCardBlock::spans('client:2')['client']);
    }

    public function test_a_word_with_a_number_is_that_many_columns(): void
    {
        $this->assertSame(
            ['items' => 1, 'order' => 2, 'client' => 1, 'deposit' => 2, 'delivery' => 2, 'events' => 2],
            OrderCardBlock::spans('items:1,order,client:1,deposit:2'),
        );
    }

    /** @return array<string, array{0: ?string, 1: array<string, int>}> */
    public static function spoiled(): array
    {
        return [
            'null' => [null, self::DEFAULT],
            'empty' => ['', self::DEFAULT],
            'nonsense' => ['nonsense,,:2,:', self::DEFAULT],
            'zero' => ['items:0', self::ITEMS_FIRST],
            'negative' => ['items:-1', self::ITEMS_FIRST],
            'above the widest' => ['items:3', self::ITEMS_FIRST],
            'far above' => ['items:99', self::ITEMS_FIRST],
            'a letter' => ['items:x', self::ITEMS_FIRST],
            'empty number' => ['items:', self::ITEMS_FIRST],
            'two numbers' => ['items:2:2', self::ITEMS_FIRST],
            'a number with a space' => ['items: 2', self::ITEMS_FIRST],
            'a fraction' => ['items:1.5', self::ITEMS_FIRST],
            'a number of two digits' => ['items:10', self::ITEMS_FIRST],
            'the old plain word still stands next to a spoiled one' => ['order:7,items:1', ['order' => 2, 'items' => 1, 'client' => 2, 'deposit' => 2, 'delivery' => 2, 'events' => 2]],
            'a word of another screen' => ['nonsense:1,items:1', ['items' => 1, 'order' => 2, 'client' => 2, 'deposit' => 2, 'delivery' => 2, 'events' => 2]],
            'a repeat keeps the first width' => ['items:1,items:2,order:2,order:1', ['items' => 1, 'order' => 2, 'client' => 2, 'deposit' => 2, 'delivery' => 2, 'events' => 2]],
        ];
    }

    #[DataProvider('spoiled')]
    public function test_a_spoiled_value_reads_as_the_default_look_or_the_default_for_the_word_that_is_spoiled(?string $stored, array $expected): void
    {
        $this->assertSame($expected, OrderCardBlock::spans($stored));
        $this->assertCount(6, OrderCardBlock::parse($stored), 'no block can be hidden');
        $this->assertLessThanOrEqual(OrderCardBlock::MAX_SPAN, max(OrderCardBlock::spans($stored)));
    }

    public function test_what_is_written_reads_back_the_same_and_a_plain_card_writes_plain_words(): void
    {
        $spans = ['items' => 1, 'order' => 2, 'client' => 1, 'deposit' => 2, 'delivery' => 2, 'events' => 2];

        $this->assertSame('items:1,order,client:1,deposit,delivery,events', OrderCardBlock::implodeSpans($spans));
        $this->assertSame($spans, OrderCardBlock::spans(OrderCardBlock::implodeSpans($spans)));
        $this->assertSame(OrderCardBlock::defaultString(), OrderCardBlock::implodeSpans(self::DEFAULT));
    }

    public function test_the_longest_value_the_card_writes_fits_the_column(): void
    {
        $all = OrderCardBlock::implodeSpans(array_fill_keys(array_map(fn (OrderCardBlock $b): string => $b->value, OrderCardBlock::cases()), 1));

        $this->assertSame(54, strlen($all));
        $this->assertLessThanOrEqual(128, strlen($all));
    }

    public function test_the_button_goes_round(): void
    {
        $this->assertSame(2, OrderCardBlock::nextSpan(1));
        $this->assertSame(1, OrderCardBlock::nextSpan(OrderCardBlock::MAX_SPAN));
    }
}
