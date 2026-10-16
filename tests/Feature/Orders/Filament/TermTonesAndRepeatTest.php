<?php

namespace Tests\Feature\Orders\Filament;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\OrderCardPresenter as P;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Pages\ShopSettings;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Modules\Rental\Models\RentalShopSettingEvent;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-287: two settings of the owner about the term in the "Позиції" block. The tick "Підсвічувати строки"
 * (off: no colour at all; on: P-267 as it was) and "Однаковий строк" (`each`: in every line, as it was; `once`: a term
 * that is one for the whole group stands in the row of the group and the column "Строк" is gone). Pages go over real HTTP.
 */
class TermTonesAndRepeatTest extends TestCase
{
    use RefreshDatabase;

    private const FULL = 'name,quantity,price,sum,term,weekend,prepay,deposit';

    private function order(): Order
    {
        static $n = 0;
        $n++;
        $client = Client::create(['name' => "Строк Клієнт {$n}", 'phone' => sprintf('+38063%07d', $n), 'phone_key' => sprintf('63%07d', $n), 'source_site' => 'prokat']);

        return Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Processing, 'channel' => OrderChannel::Phone,
            'currency' => 'UAH', 'total_amount' => '1750', 'discount_amount' => '0', 'shipping_amount' => '0',
        ]);
    }

    private function rental(Order $order, ?string $from, string $name = 'Намет Denali', int $quantity = 1): OrderItem
    {
        $location = Location::firstOrCreate(['code' => 'rep-loc'], ['name' => 'Тест', 'role' => LocationRole::Customer, 'address' => 'Тест', 'is_active' => true]);
        $booking = $from === null ? null : RentalBooking::create([
            'pickup_location_id' => $location->id, 'return_location_id' => $location->id, 'order_id' => $order->id, 'catalogue_product_id' => null,
            'quantity' => $quantity, 'date_from' => $from, 'date_to' => date('Y-m-d', strtotime($from.' +3 days')), 'billed_days' => 2, 'is_weekend' => true,
            'unit_price' => 875, 'total_price' => 1750, 'deposit_amount' => '3800', 'status' => BookingStatus::Returned, 'channel' => 'site',
        ]);

        return OrderItem::create([
            'order_id' => $order->id, 'rental_booking_id' => $booking?->id, 'kind' => OrderItemKind::Rental,
            'name_snapshot' => $name, 'unit_price' => 875, 'quantity' => $quantity, 'total_price' => 1750,
        ]);
    }

    private function setting(array $values): void
    {
        RentalShopSetting::current()->update($values);
    }

    private function page(Order $order, ?string $columns = null): string
    {
        $user = User::factory()->fullAccess()->create();
        if ($columns !== null) {
            $user->forceFill(['order_item_columns' => $columns])->save();
        }

        return $this->actingAs($user)->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent();
    }

    private function xp(string $html): DOMXPath
    {
        $doc = new DOMDocument;
        @$doc->loadHTML('<?xml encoding="utf-8"?>'.$html);

        return new DOMXPath($doc);
    }

    /** @return list<string> the heads of the rental table, the thumbnail's left out, the drag mark left out */
    private function heads(string $html): array
    {
        $out = [];
        foreach ($this->xp($html)->query('//div[@data-group="rental"]//thead/tr/th[position() > 2]') as $th) {
            $out[] = trim(preg_replace('/\s+/u', ' ', $th->textContent));
        }

        return $out;
    }

    private function groupTitle(string $html): string
    {
        return trim(preg_replace('/\s+/u', ' ', $this->xp($html)->query('//div[@data-group="rental"]/h3')->item(0)->textContent));
    }

    /** @return list<string> the tone class of every row, '' for none */
    private function tones(string $html): array
    {
        $xp = $this->xp($html);
        $out = [];
        foreach ($xp->query('//div[@data-group="rental"]//tbody/tr') as $tr) {
            $has = '';
            foreach ($xp->query('.//td', $tr) as $td) {
                if (preg_match('/adm-ord-dates--(\S+)/', $td->getAttribute('class'), $m)) {
                    $has = $m[1];
                }
            }
            $out[] = $has;
        }

        return $out;
    }

    private function differentTerms(): Order
    {
        $order = $this->order();
        foreach (['2020-03-06', '2020-03-10', '2020-03-06', '2020-03-14', '2020-03-18'] as $from) {
            $this->rental($order, $from);
        }

        return $order;
    }

    private function sameTerm(int $lines = 3): Order
    {
        $order = $this->order();
        foreach (range(1, $lines) as $i) {
            $this->rental($order, '2020-03-06', "Намет {$i}");
        }

        return $order;
    }

    public function test_untouched_settings_are_what_the_card_did_before(): void
    {
        $row = RentalShopSetting::current();
        $this->assertTrue($row->term_tones);
        $this->assertSame('each', $row->term_repeat);

        $html = $this->page($this->differentTerms());
        $this->assertSame(['1', '2', '1', '3', '4'], $this->tones($html));
        $this->assertContains('Строк', $this->heads($html));
        $this->assertStringNotContainsString('data-group-term', $html);

        $same = $this->page($this->sameTerm());
        $this->assertContains('Строк', $this->heads($same), 'the default says the term in every line');
        $this->assertSame('Оренда (3)', $this->groupTitle($same));
    }

    public function test_tones_off_means_no_colour_at_all_and_tones_on_is_p267_again(): void
    {
        $order = $this->differentTerms();
        $this->setting(['term_tones' => false]);

        $html = $this->page($order);
        $this->assertSame(['', '', '', '', ''], $this->tones($html));
        $this->assertStringNotContainsString('adm-ord-dates', $html);
        $this->assertSame([null, null, null, null, null], P::dateTones($order->items()->with('rentalBooking')->get()));

        $this->setting(['term_tones' => true]);
        $tones = $this->tones($this->page($order));
        $this->assertSame(['1', '2', '1', '3', '4'], $tones);
        $this->assertCount(4, array_unique($tones));
    }

    public function test_an_order_with_one_term_is_never_painted_in_any_state(): void
    {
        $order = $this->sameTerm(4);
        foreach ([[true, 'each'], [true, 'once'], [false, 'each'], [false, 'once']] as [$tones, $repeat]) {
            $this->setting(['term_tones' => $tones, 'term_repeat' => $repeat]);
            $html = $this->page($order);
            $this->assertStringNotContainsString('adm-ord-dates', $html, "tones={$tones} repeat={$repeat}");
            $this->assertSame(['', '', '', ''], $this->tones($html));
        }
    }

    public function test_once_puts_the_term_in_the_group_row_and_removes_the_column(): void
    {
        $this->setting(['term_repeat' => 'once']);
        $html = $this->page($this->sameTerm(3));

        $this->assertSame('Оренда (3) · 06.03 — 09.03.2020', $this->groupTitle($html));
        $this->assertSame(['Назва', 'К-сть', 'Ціна', 'Сума', 'Вихідні', '30%', 'Застава'], $this->heads($html));
        $this->assertSame(7 + 2, $this->xp($html)->query('//div[@data-group="rental"]//tbody/tr[1]/td')->length, 'the row number (P-292), the thumbnail and seven cells');
        $this->assertStringNotContainsString('adm-ord-term-dates', $html, 'no first line holds the term either');
    }

    public function test_different_terms_bring_the_column_back_and_the_tones_work(): void
    {
        $this->setting(['term_repeat' => 'once']);
        $html = $this->page($this->differentTerms());

        $this->assertContains('Строк', $this->heads($html));
        $this->assertSame('Оренда (5)', $this->groupTitle($html));
        $this->assertSame(['1', '2', '1', '3', '4'], $this->tones($html));

        $this->setting(['term_tones' => false]);
        $html = $this->page($this->differentTerms());
        $this->assertContains('Строк', $this->heads($html), 'tones off does not touch the column');
        $this->assertSame(['', '', '', '', ''], $this->tones($html));
    }

    public function test_a_lone_line_and_lines_without_booking_follow_the_rule_of_two_bookings(): void
    {
        $this->setting(['term_repeat' => 'once']);

        $lone = $this->order();
        $this->rental($lone, '2020-03-06');
        $this->assertContains('Строк', $this->heads($this->page($lone)), 'one line repeats nothing');

        $order = $this->order();
        $this->rental($order, '2020-03-06');
        $this->rental($order, '2020-03-06');
        $this->rental($order, null);
        $html = $this->page($order);
        $this->assertNotContains('Строк', $this->heads($html), 'the lines with a booking agree, the one without has nothing to say');
        $this->assertSame('Оренда (3) · 06.03 — 09.03.2020', $this->groupTitle($html));
        $this->assertStringContainsString('бронювання немає', $html);
    }

    public function test_the_saved_order_survives_the_vanishing_of_the_term_wherever_it_stood(): void
    {
        $stored = 'deposit,weekend,term,name,quantity,price,sum,prepay';
        $this->setting(['term_repeat' => 'once']);

        $html = $this->page($this->sameTerm(2), $stored);
        $this->assertSame(['Застава', 'Вихідні', 'Назва', 'К-сть', 'Ціна', 'Сума', '30%'], $this->heads($html), 'the rest in the same order, none moved');
        $tr = $this->xp($html)->query('//tr[@data-items-column-head]')->item(0);
        $this->assertSame($stored, $tr->getAttribute('data-column-order'), 'the whole stored order still names the term');
        $this->assertSame('deposit,weekend,name,quantity,price,sum,prepay', $tr->getAttribute('data-group-columns'));

        $html = $this->page($this->differentTerms(), $stored);
        $this->assertSame(['Застава', 'Вихідні', 'Строк', 'Назва', 'К-сть', 'Ціна', 'Сума', '30%'], $this->heads($html), 'back at the third place, where it stood');

        $user = User::where('order_item_columns', $stored)->first();
        $this->assertNotNull($user, 'the stored string was never rewritten');
    }

    public function test_the_closing_row_stays_right_without_the_term_cell(): void
    {
        $this->setting(['term_repeat' => 'once']);
        $order = $this->order();
        $this->rental($order, '2020-03-06', 'Намет 1', 2);
        $this->rental($order, '2020-03-06', 'Намет 2', 3);
        $stored = 'deposit,term,sum,name,quantity,weekend,price,prepay';
        $html = $this->page($order, $stored);

        $heads = $this->heads($html);
        $this->assertSame(['Застава', 'Сума', 'Назва', 'К-сть', 'Вихідні', 'Ціна', '30%'], $heads);

        $foot = $this->xp($html)->query('//div[@data-group="rental"]//tfoot/tr/td');
        $this->assertSame(count($heads) + 2, $foot->length, 'the number and thumbnail cells (P-292) and one cell per head');
        $keys = [];
        foreach ($foot as $i => $td) {
            if ($i > 1) {   // P-292: the number and the thumbnail cells stand before the columns
                $keys[] = $td->getAttribute('data-total') ?: 'name';
            }
        }
        $this->assertSame(['deposit', 'sum', 'name', 'quantity', 'weekend', 'price', 'prepay'], $keys, 'every total under its own head');
        $by = [];
        foreach ($foot as $td) {
            $by[$td->getAttribute('data-total')] = trim(preg_replace('/\s+/u', ' ', $td->textContent));
        }
        $this->assertSame('5', $by['quantity']);
        $this->assertStringContainsString('3', $by['sum']);
        $this->assertSame('так', $by['weekend']);
        $this->assertArrayNotHasKey('days', $by, 'no cell of the term, so no days either');
    }

    public function test_the_screen_has_the_tick_and_the_choice_and_a_change_goes_to_the_journal(): void
    {
        $user = User::factory()->fullAccess()->create();
        $html = $this->actingAs($user)->get(ShopSettings::getUrl())->assertOk()->getContent();
        foreach (['Підсвічувати строки', 'Однаковий строк', 'У кожному рядку', 'Один раз на групу'] as $word) {
            $this->assertStringContainsString($word, $html);
        }

        Livewire::test(ShopSettings::class)->fillForm(['term_tones' => false, 'term_repeat' => 'once'])->call('save')->assertHasNoFormErrors();
        $row = RentalShopSetting::fetch();
        $this->assertFalse($row->term_tones);
        $this->assertSame('once', $row->term_repeat);
        $this->assertSame(
            ['Підсвічувати строки: увімкнено → вимкнено', 'Однаковий строк: «У кожному рядку» → «Один раз на групу»'],
            RentalShopSettingEvent::query()->orderBy('id')->pluck('note')->all(),
        );

        Livewire::test(ShopSettings::class)->fillForm(['term_repeat' => 'twice'])->call('save')->assertHasFormErrors(['term_repeat']);
        $this->assertSame('once', RentalShopSetting::fetch()->term_repeat);
    }
}
