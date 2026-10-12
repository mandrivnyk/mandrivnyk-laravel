<?php

namespace Tests\Feature\Orders;

use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Filament\OrderCardPresenter;
use ReflectionClassConstant;
use Tests\TestCase;

/**
 * P-234: the guard of completeness for the words of the order journal. It reads the map itself, not
 * eventTypeLabel(), because that method falls back to the code and would hide a forgotten kind.
 */
class OrderEventTypeWordsTest extends TestCase
{
    public function test_every_kind_of_order_event_is_in_the_map(): void
    {
        $map = (new ReflectionClassConstant(OrderCardPresenter::class, 'EVENT_TYPE'))->getValue();

        $missing = array_values(array_filter(
            array_map(fn (OrderEventType $t) => $t->value, OrderEventType::cases()),
            fn (string $code) => ! isset($map[$code]) || $map[$code] === '',
        ));

        $this->assertSame([], $missing, 'kinds of order event without a word');
    }

    public function test_every_kind_gets_a_word_from_the_label_method(): void
    {
        foreach (OrderEventType::cases() as $type) {
            $this->assertNotSame('', OrderCardPresenter::eventTypeLabel($type));
        }
    }
}
