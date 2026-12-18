<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Orders\Filament\OrderDepositPresenter;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Filament\Pages\ShopSettings;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Modules\Rental\Models\RentalShopSettingEvent;
use App\Modules\Rental\Settings\ShopSettingsJournal;
use App\Modules\Rental\ShopTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use LogicException;
use Tests\Concerns\MakesDepositFixtures;
use Tests\TestCase;

/**
 * P-277: a changed setting leaves a line in words (the labels of the screen), "old → new"; a save that
 * changes nothing leaves none; the numbers of an order do not move because of the journal.
 */
class ShopSettingsJournalTest extends TestCase
{
    use MakesDepositFixtures;
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));
        $this->owner = User::factory()->fullAccess()->create(['name' => 'Артем Власник']);
        $this->actingAs($this->owner);
    }

    private function save(array $over): void
    {
        Livewire::test(ShopSettings::class)->fillForm($over)->call('save')->assertHasNoFormErrors();
    }

    /** @return list<string> */
    private function notes(): array
    {
        return RentalShopSettingEvent::query()->orderBy('id')->pluck('note')->all();
    }

    private function text(string $html): string
    {
        return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html))));
    }

    private function window(): string
    {
        $test = Livewire::test(ShopSettings::class)->mountAction('journal');

        return $test->instance()->getMountedAction()->getModalContent()->render();
    }

    public function test_a_changed_setting_leaves_one_line_with_actor_time_label_and_old_to_new(): void
    {
        $this->save(['phone' => '050 111 22 33']);

        $this->assertSame(['Телефон: «тел. 093 662 49 36» → «050 111 22 33»'], $this->notes());
        $event = RentalShopSettingEvent::first();
        $this->assertSame($this->owner->id, $event->actor_id);
        $this->assertSame('phone', $event->field);
        $this->assertEqualsWithDelta(now()->timestamp, $event->occurred_at->timestamp, 5);
    }

    public function test_the_save_without_changes_writes_nothing_even_twice(): void
    {
        Livewire::test(ShopSettings::class)->call('save')->assertHasNoFormErrors();
        $this->save(['phone' => '050 111 22 33']);
        $this->assertCount(1, $this->notes());

        // The same values again, and a save of the untouched form.
        $this->save(['phone' => '050 111 22 33']);
        Livewire::test(ShopSettings::class)->call('save');

        $this->assertCount(1, $this->notes(), 'only the real change is a line');
    }

    public function test_both_names_are_covered_though_they_live_outside_the_settings_row(): void
    {
        $this->save(['name_uk' => 'Прокат Мандрівник', 'name_ru' => 'Прокат']);
        $this->assertSame([
            'Назва · Українська: порожньо → «Прокат Мандрівник»',
            'Назва · Русский: «Туристический прокат Mandrivnyk» → «Прокат»',
        ], $this->notes());

        $this->save(['name_uk' => '']);
        $this->assertSame('Назва · Українська: «Прокат Мандрівник» → порожньо', $this->notes()[2]);
        $this->assertCount(3, $this->notes());
    }

    public function test_every_field_of_the_form_is_said_in_the_words_of_the_screen(): void
    {
        $this->save([
            'name_uk' => 'Н', 'name_ru' => 'Р', 'phone' => 'T', 'sender_email' => 'a@b.co',
            'hours_mode' => 'days', 'hours_days' => ['6', '1'], 'hours_from' => '09:00', 'hours_to' => '20:00',
            'order_number_format' => 'M-{$order.id}', 'deposit_document_percent' => 60,
            'deposit_documents' => ['Паспорт'], 'deposit_forms' => ['Готівка', 'Картка'],
        ]);

        $this->assertSame([
            'Назва · Українська: порожньо → «Н»',
            'Назва · Русский: «Туристический прокат Mandrivnyk» → «Р»',
            'Телефон: «тел. 093 662 49 36» → «T»',
            'Пошта відправника: «shop@mandrivnyk.kiev.ua» → «a@b.co»',
            'Години роботи, дні: «Пн», «Вт», «Ср», «Чт», «Пт» → «Пн», «Сб»',
            'Години роботи, з: «10:00» → «09:00»',
            'Години роботи, до: «19:00» → «20:00»',
            'Формат номера замовлення: «#100{$order.id}» → «M-{$order.id}»',
            'Застава: частка грішми, коли залишено документ, %: 50 → 60',
            'Застава: прийнятні документи: «Водійські права», «Закордонний паспорт (біометричний)» → «Паспорт»',
            'Застава: форми внеску: «Готівка», «Переказ на рахунок» → «Готівка», «Картка»',
        ], $this->notes());

        $this->save(['hours_mode' => 'always']);
        $this->assertSame('Години роботи: «За днями» → «Цілодобово»', last($this->notes()));
        $this->assertCount(12, $this->notes(), 'the hidden days and range did not move, so they did not write');
    }

    public function test_the_words_come_from_the_form_not_from_a_copy(): void
    {
        $page = html_entity_decode($this->get(ShopSettings::getUrl())->assertOk()->getContent());
        $fields = Livewire::test(ShopSettings::class)->instance()->journalFields();

        $this->assertSame(ShopSettingsJournal::fields(), array_keys($fields), 'the journal knows exactly the fields of the form');
        foreach ($fields as $key => $field) {
            $this->assertNotSame('', $field['label'], $key);
            $this->assertStringContainsString($field['label'], $page, "«{$field['label']}» ({$key}) is not on the screen");
        }
    }

    public function test_the_journal_opens_from_the_screen_and_reads_without_codes(): void
    {
        // P-457: the line carries the MINUTE of the moment it was written, and the assertion at the end asks the clock again. Left running, the minute
        // can turn between the two (the window is a few tenths of a second wide, measured with a probe that waited for the edge). A frozen clock makes both the same minute.
        $this->freezeTime();
        $this->get(ShopSettings::getUrl())->assertOk()->assertSee('Журнал');
        $this->assertStringContainsString('Записів поки немає', $this->text($this->window()));

        $this->save(['phone' => '050 111 22 33', 'deposit_document_percent' => 60]);
        $words = $this->text($this->window());

        $this->assertStringContainsString('Артем Власник', $words);
        $this->assertStringContainsString('Телефон: «тел. 093 662 49 36» → «050 111 22 33»', $words);
        $this->assertStringContainsString('Застава: частка грішми, коли залишено документ, %: 50 → 60', $words);
        $this->assertStringNotContainsString('deposit_document_percent', $words);
        // The moment is the point's, not UTC (P-237).
        $this->assertStringContainsString(ShopTime::format(now()), $words);
    }

    public function test_a_line_is_neither_edited_nor_deleted_and_may_have_no_actor(): void
    {
        $line = RentalShopSettingEvent::create(['actor_id' => null, 'field' => 'phone', 'occurred_at' => now(), 'note' => 'x']);
        $this->assertSame('з оболонки сервера', $line->actorLabel());

        $this->expectException(LogicException::class);
        $line->update(['note' => 'y']);
    }

    public function test_a_line_is_not_deleted(): void
    {
        $line = RentalShopSettingEvent::create(['actor_id' => null, 'field' => 'phone', 'occurred_at' => now(), 'note' => 'x']);

        $this->expectException(LogicException::class);
        $line->delete();
    }

    public function test_a_failed_save_leaves_no_line_and_no_change(): void
    {
        Livewire::test(ShopSettings::class)->fillForm(['order_number_format' => '#100'])->call('save')->assertHasFormErrors(['order_number_format']);

        $this->assertSame([], $this->notes());
    }

    /**
     * Order 1712 of the dev base on 2026-10-13: one rental line of 280 грн, deposit 3 700 грн, its own
     * terms copied (50 %). The saving of the settings, with the journal, moves none of its figures.
     */
    public function test_the_figures_of_an_order_like_1712_do_not_move(): void
    {
        $this->depositLocation();
        $client = Client::create(['name' => 'Клієнт', 'phone' => '+38 (067) 123-0001', 'phone_key' => '671230001', 'source_site' => 'prokat']);
        $line = ['product_id' => $this->depositProduct('o1712', ['used' => 3700])->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 1];
        $order = (new CreateOrder)($this->owner, $client->id, null, [$line])->order->fresh();
        DB::table('order_items')->where('order_id', $order->id)->update(['total_price' => 280]);

        $figures = function () use ($order): array {
            $o = Order::with('items.rentalBooking', 'deposits')->find($order->id);
            $card = OrderDepositPresenter::card($o);

            return [$card['full'], $card['with_document'], $card['percent'], OrderCardPresenter::prepayment($o->items->first()->total_price)];
        };

        $before = $figures();
        $this->assertSame(['3 700 грн', '1 850 грн', 50, '84 грн'], $before);

        $this->save(['deposit_document_percent' => 70, 'phone' => '050', 'deposit_forms' => ['Картка']]);
        $this->assertGreaterThan(0, RentalShopSettingEvent::count(), 'the journal did write');

        $this->assertSame($before, $figures(), 'the order keeps the terms it copied; 30 % is of its own line');
        $this->assertSame(70, RentalShopSetting::current()->depositRule()->documentPercent, 'and the setting still acts on new orders');
    }
}
