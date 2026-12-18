<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\OrderFormPresenter;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Actions\ExtendBooking;
use App\Modules\Rental\Actions\IssueUnit;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Pages\ShopSettings;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalBookingEvent;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Modules\Rental\Models\RentalShopSettingEvent;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Rental\ShopTime;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * P-285: the owner chooses how a term is written. The table below is every format against every case; the rest drives the
 * screens (over real HTTP), the heading's year, the place of the length, the journal of the settings, and the one thing the
 * choice must never reach: the text of a journal event.
 */
class TermFormatTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));
    }

    private const ONE_DAY = ['2026-09-02', '2026-09-02'];

    private const ONE_MONTH = ['2026-08-20', '2026-08-29'];

    private const TWO_MONTHS = ['2026-09-03', '2026-11-04'];

    private const TWO_YEARS = ['2025-12-29', '2026-01-03'];

    /** @return array<string, array{0: string, 1: array{0: string, 1: string}, 2: string}> format, case, expected */
    public static function table(): array
    {
        $rows = [
            'full' => ['02.09.2026', '20.08.2026 — 29.08.2026', '03.09.2026 — 04.11.2026', '29.12.2025 — 03.01.2026'],
            'year_once' => ['02.09.2026', '20.08 — 29.08.2026', '03.09 — 04.11.2026', '29.12.2025 — 03.01.2026'],
            'year_once_dash' => ['02.09.2026', '20.08-29.08.2026', '03.09-04.11.2026', '29.12.2025-03.01.2026'],
            'month_once' => ['02.09.2026', '20-29.08.2026', '03.09 — 04.11.2026', '29.12.2025 — 03.01.2026'],
            'month_word' => ['2 вересня 2026', '20-29 серпня 2026', '3 вересня — 4 листопада 2026', '29 грудня 2025 — 3 січня 2026'],
            'month_word_head' => ['2 вересня 2026', '20-29 серпня 2026', '3 вересня — 4 листопада 2026', '29 грудня 2025 — 3 січня 2026'],
        ];
        $cases = ['one day' => self::ONE_DAY, 'one month' => self::ONE_MONTH, 'two months' => self::TWO_MONTHS, 'two years' => self::TWO_YEARS];
        $out = [];
        foreach ($rows as $format => $expected) {
            foreach (array_keys($cases) as $i => $name) {
                $out["$format / $name"] = [$format, $cases[$name], $expected[$i]];
            }
        }

        return $out;
    }

    #[DataProvider('table')]
    public function test_every_format_against_every_case(string $format, array $dates, string $expected): void
    {
        $this->assertSame($expected, ShopTime::span($dates[0], $dates[1], $format));

        RentalShopSetting::current()->update(['term_format' => $format]);
        $this->assertSame($expected, ShopTime::span($dates[0], $dates[1]), 'the stored choice writes the same as the explicit one');
    }

    public function test_the_year_in_the_heading_leaves_the_year_off_only_in_the_one_format_and_never_for_two_years(): void
    {
        $head = RentalShopSetting::TERM_MONTH_WORD_HEAD;

        $this->assertSame('2 вересня', ShopTime::span('2026-09-02', '2026-09-02', $head, true));
        $this->assertSame('20-29 серпня', ShopTime::span('2026-08-20', '2026-08-29', $head, true));
        $this->assertSame('3 вересня — 4 листопада', ShopTime::span('2026-09-03', '2026-11-04', $head, true));
        $this->assertSame('29 грудня 2025 — 3 січня 2026', ShopTime::span('2025-12-29', '2026-01-03', $head, true), 'two years: both dates in full, whatever the head says');
        foreach (array_diff(RentalShopSetting::TERM_FORMATS, [$head]) as $format) {
            $this->assertSame(ShopTime::span('2026-08-20', '2026-08-29', $format), ShopTime::span('2026-08-20', '2026-08-29', $format, true), "$format ignores the head");
        }
    }

    public function test_all_twelve_months_are_in_the_genitive(): void
    {
        $words = [];
        foreach (range(1, 12) as $m) {
            $words[] = explode(' ', ShopTime::span(sprintf('2026-%02d-05', $m), sprintf('2026-%02d-05', $m), 'month_word'))[1];
        }

        $this->assertSame(['січня', 'лютого', 'березня', 'квітня', 'травня', 'червня', 'липня', 'серпня', 'вересня', 'жовтня', 'листопада', 'грудня'], $words);
    }

    public function test_a_missing_end_and_an_unknown_stored_value(): void
    {
        $this->assertSame('2 вересня 2026', ShopTime::span('2026-09-02', null, 'month_word'));
        $this->assertSame('', ShopTime::span(null, null, 'month_word'));

        RentalShopSetting::current()->update(['term_format' => 'garbage']);
        $this->assertSame('20.08 — 29.08.2026', ShopTime::span('2026-08-20', '2026-08-29'), 'a value outside the list reads as the default, not as an empty cell');
    }

    public function test_the_defaults_are_the_spelling_and_the_place_in_force_before_the_card(): void
    {
        $row = RentalShopSetting::current();

        $this->assertSame('year_once', $row->term_format);
        $this->assertSame('under', $row->term_days_place);
        $this->assertSame('20.08 — 29.08.2026', ShopTime::span('2026-08-20', '2026-08-29'));
    }

    public function test_the_heading_year_is_one_only_when_every_date_of_the_table_is_of_it(): void
    {
        $head = RentalShopSetting::TERM_MONTH_WORD_HEAD;

        $this->assertSame(2026, ShopTime::headingYear([self::ONE_MONTH, self::ONE_DAY, self::TWO_MONTHS], $head));
        $this->assertNull(ShopTime::headingYear([self::ONE_MONTH, self::TWO_YEARS], $head), 'one row crossing the year');
        $this->assertNull(ShopTime::headingYear([self::ONE_MONTH, ['2027-01-10', '2027-01-12']], $head), 'two rows of two years');
        $this->assertNull(ShopTime::headingYear([self::ONE_MONTH], 'month_word'), 'another format puts no year in the head');
        $this->assertNull(ShopTime::headingYear([], $head));
    }

    // --- the screens, over real HTTP -----------------------------------------------------------------------------------

    /** @param  list<array{0: string, 1: string}>  $terms */
    private function orderPage(array $terms): string
    {
        $client = Client::create(['name' => 'Строк Клієнт', 'phone' => '+380501234567', 'phone_key' => '501234567', 'source_site' => 'prokat']);
        $order = Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Processing, 'channel' => OrderChannel::Phone,
            'currency' => 'UAH', 'total_amount' => '3500', 'discount_amount' => '0', 'shipping_amount' => '0',
        ]);
        $location = Location::firstOrCreate(['code' => 'term-loc'], ['name' => 'Тест', 'role' => LocationRole::Customer, 'address' => 'Тест', 'is_active' => true]);
        foreach ($terms as [$from, $to]) {
            $booking = RentalBooking::create([
                'pickup_location_id' => $location->id, 'return_location_id' => $location->id, 'order_id' => $order->id, 'catalogue_product_id' => null,
                'quantity' => 1, 'date_from' => $from, 'date_to' => $to, 'billed_days' => 9, 'is_weekend' => false,
                'unit_price' => 100, 'total_price' => 900, 'deposit_amount' => '3800', 'status' => BookingStatus::Returned, 'channel' => 'site',
            ]);
            OrderItem::create([
                'order_id' => $order->id, 'rental_booking_id' => $booking->id, 'kind' => OrderItemKind::Rental,
                'name_snapshot' => 'Намет Denali', 'unit_price' => 100, 'quantity' => 1, 'total_price' => 900,
            ]);
        }
        $this->actingAs(User::factory()->fullAccess()->create());

        return $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent();
    }

    /** @return array{heads: list<string>, cells: list<string>, tds: list<string>} the rental table: term head, term cells (text), their class */
    private function rentalTerm(string $html): array
    {
        $doc = new DOMDocument;
        @$doc->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $x = new DOMXPath($doc);
        $norm = fn (string $t): string => trim(preg_replace('/\s+/u', ' ', $t));
        $heads = [];
        foreach ($x->query('//div[@data-group="rental"]//thead//th') as $th) {
            $heads[] = $norm($th->textContent);
        }
        $cells = [];
        $tds = [];
        foreach ($x->query('//div[@data-group="rental"]//tbody//td[.//span[contains(@class,"adm-ord-term-dates")]]') as $td) {
            $cells[] = $norm($td->textContent);
            $tds[] = $td->getAttribute('class');
        }

        return ['heads' => $heads, 'cells' => $cells, 'tds' => $tds];
    }

    public function test_the_order_card_writes_the_chosen_format_and_the_head_stays_plain_by_default(): void
    {
        $terms = [self::ONE_MONTH, self::ONE_DAY, self::TWO_MONTHS];

        $default = $this->rentalTerm($this->orderPage($terms));
        $this->assertContains('Строк', $default['heads']);
        $this->assertSame(['20.08 — 29.08.2026 (9 днів)', '02.09.2026 (9 днів)', '03.09 — 04.11.2026 (9 днів)'], $default['cells']);

        RentalShopSetting::current()->update(['term_format' => 'month_word']);
        $words = $this->rentalTerm($this->orderPage($terms));
        $this->assertContains('Строк', $words['heads']);
        $this->assertSame(['20-29 серпня 2026 (9 днів)', '2 вересня 2026 (9 днів)', '3 вересня — 4 листопада 2026 (9 днів)'], $words['cells']);
    }

    public function test_the_year_goes_to_the_head_when_the_table_is_of_one_year(): void
    {
        RentalShopSetting::current()->update(['term_format' => 'month_word_head']);

        $page = $this->rentalTerm($this->orderPage([self::ONE_MONTH, self::ONE_DAY, self::TWO_MONTHS]));

        $this->assertContains('Строк, 2026', $page['heads']);
        $this->assertSame(['20-29 серпня (9 днів)', '2 вересня (9 днів)', '3 вересня — 4 листопада (9 днів)'], $page['cells']);
    }

    /** Order 1583 of the dev base (2026-10-14): two rows, both 2023-12-28..2024-01-04, i.e. a term over the new year. */
    public function test_the_head_does_not_lie_on_an_order_with_two_years(): void
    {
        RentalShopSetting::current()->update(['term_format' => 'month_word_head']);

        $page = $this->rentalTerm($this->orderPage([['2023-12-28', '2024-01-04'], ['2023-12-28', '2024-01-04']]));

        $this->assertContains('Строк', $page['heads'], 'the head carries no year');
        $this->assertNotContains('Строк, 2023', $page['heads']);
        $this->assertNotContains('Строк, 2024', $page['heads']);
        $this->assertSame(['28 грудня 2023 — 4 січня 2024 (9 днів)', '28 грудня 2023 — 4 січня 2024 (9 днів)'], $page['cells'], 'the cells say their years themselves');
    }

    public function test_one_row_of_another_year_takes_the_year_from_the_head_and_gives_it_to_every_cell(): void
    {
        RentalShopSetting::current()->update(['term_format' => 'month_word_head']);

        $page = $this->rentalTerm($this->orderPage([self::ONE_MONTH, ['2027-01-10', '2027-01-12']]));

        $this->assertContains('Строк', $page['heads']);
        $this->assertSame(['20-29 серпня 2026 (9 днів)', '10-12 січня 2027 (9 днів)'], $page['cells']);
    }

    public function test_the_place_of_the_length_is_the_second_line_or_the_same_line(): void
    {
        $under = $this->orderPage([self::ONE_MONTH]);
        $this->assertStringContainsString('adm-ord-term-days--under', $under);
        $this->assertStringNotContainsString('adm-ord-term--inline', $under);

        RentalShopSetting::current()->update(['term_days_place' => 'inline']);
        $inline = $this->orderPage([self::ONE_MONTH]);
        $this->assertStringNotContainsString('adm-ord-term-days--under', $inline);
        $this->assertStringContainsString('adm-ord-term--inline', $inline);

        $this->assertSame(['20.08 — 29.08.2026 (9 днів)'], $this->rentalTerm($inline)['cells'], 'the words are the same in both places');
        $this->assertSame(['20.08 — 29.08.2026 (9 днів)'], $this->rentalTerm($under)['cells']);
    }

    public function test_the_stylesheet_keeps_each_part_whole_in_both_places(): void
    {
        $css = file_get_contents(resource_path('css/filament/orders/order-card.css'));

        $this->assertMatchesRegularExpression('~\.adm-ord-term-days--under\s*\{\s*display:\s*block;~', $css, 'under: the length is a block, the second line at any width');
        $this->assertDoesNotMatchRegularExpression('~td\.adm-ord-term--inline[^{]*\{[^}]*white-space~', $css, 'inline: no rule of its own, the cell wraps between its parts in the narrow block like the one of under (P-291)');
        $this->assertMatchesRegularExpression('~\.adm-ord-term-dates,\s*\.adm-ord-term-days\s*\{\s*white-space:\s*nowrap;~', $css, 'neither part breaks inside');
    }

    public function test_other_screens_take_the_choice_too(): void
    {
        RentalShopSetting::current()->update(['term_format' => 'month_word']);
        $b = (new RentalBooking)->forceFill(['date_from' => '2026-08-20', 'date_to' => '2026-08-29', 'quantity' => 2, 'order_id' => 77, 'status' => BookingStatus::Paid]);

        $this->assertStringStartsWith('20-29 серпня 2026, 2 шт., замовлення №77', OrderFormPresenter::conflictLines(new Collection([$b]))[0]);
    }

    // --- the settings screen and its journal ---------------------------------------------------------------------------

    public function test_the_settings_screen_shows_a_live_example_beside_every_variant_over_http(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        $page = html_entity_decode($this->get(ShopSettings::getUrl())->assertOk()->getContent());
        $text = preg_replace('/\s+/u', ' ', strip_tags($page));

        foreach ([
            'Повний' => '20.08.2026 — 29.08.2026',
            'Рік один раз' => '20.08 — 29.08.2026',
            'Рік один раз, короткий дефіс' => '20.08-29.08.2026',
            'Місяць один раз' => '20-29.08.2026',
            'Місяць словом' => '20-29 серпня 2026',
            'Місяць словом, рік у заголовку' => '20-29 серпня',
        ] as $label => $example) {
            $this->assertMatchesRegularExpression('~'.preg_quote($label, '~').'\s+'.preg_quote($example, '~').'(?!\S)~u', $text, "$label is followed by its example");
        }
        $this->assertStringContainsString('Другим рядком', $page);
        $this->assertStringContainsString('У тому самому рядку', $page);
        $this->assertStringNotContainsString('d.m.Y', $page, 'no field for a template of the owner');
    }

    public function test_saving_the_choice_writes_the_old_to_new_line_in_the_journal_of_the_settings(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        Livewire::test(ShopSettings::class)->fillForm(['term_format' => 'month_word', 'term_days_place' => 'inline'])->call('save')->assertHasNoFormErrors();

        $this->assertSame([
            'Як писати строк: «Рік один раз» → «Місяць словом»',
            'Де писати довжину строку: «Другим рядком» → «У тому самому рядку»',
        ], RentalShopSettingEvent::query()->orderBy('id')->pluck('note')->all());
        $this->assertSame('month_word', RentalShopSetting::fetch()->term_format);
    }

    public function test_the_list_is_closed_a_value_outside_it_is_refused(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        Livewire::test(ShopSettings::class)->fillForm(['term_format' => 'd.m.Y'])->call('save')->assertHasFormErrors(['term_format']);
        Livewire::test(ShopSettings::class)->fillForm(['term_days_place' => 'nowhere'])->call('save')->assertHasFormErrors(['term_days_place']);
        $this->assertSame('year_once', RentalShopSetting::fetch()->term_format);
    }

    // --- the text of an event does not change --------------------------------------------------------------------------

    public function test_the_text_of_the_extension_event_is_the_same_in_every_format(): void
    {
        CarbonImmutable::setTestNow('2030-02-06 10:00:00');
        try {
            $manager = User::factory()->fullAccess()->create();
            $location = Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
            $tent = CatalogueProduct::create(['slug' => 'tent', 'is_rentable' => true, 'servicing_days' => 1, 'tracks_units' => true]);
            CatalogueProductTranslation::create(['catalogue_product_id' => $tent->id, 'locale' => 'uk', 'name' => 'Намет']);
            $tariff = RentalTariff::create(['catalogue_product_id' => $tent->id, 'currency' => 'UAH', 'price_next' => 150, 'tier_count' => 5, 'weekend_mode' => null]);
            foreach ([1 => 500.40, 2 => 900.60, 3 => 1250.60, 4 => 1500, 5 => 1700] as $day => $price) {
                $tariff->tiers()->create(['day' => $day, 'price' => $price]);
            }

            $notes = [];
            foreach (RentalShopSetting::TERM_FORMATS as $i => $format) {
                RentalShopSetting::current()->update(['term_format' => $format, 'term_days_place' => $i % 2 === 0 ? 'under' : 'inline']);
                $client = \DB::table('clients')->insertGetId(['name' => 'Іван', 'phone' => '+38 (067) 123-45-67', 'phone_key' => '671234567', 'source_site' => 'prokat', 'created_at' => now(), 'updated_at' => now()]);
                $order = (new CreateOrder)($manager, $client, null, [['product_id' => $tent->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 1]])->order;
                $booking = RentalBooking::where('order_id', $order->id)->sole();
                $unit = FleetUnit::create(['catalogue_product_id' => $tent->id, 'inventory_no' => "T-$i", 'current_location_id' => $location->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01']);
                app(IssueUnit::class)($booking, $unit, $manager);
                app(ExtendBooking::class)($booking->fresh(), '2030-02-12', $manager, 'Клієнт подзвонив');
                $notes[$format] = RentalBookingEvent::where('booking_id', $booking->id)->where('note', 'like', 'Продовжено до%')->value('note');
            }
        } finally {
            CarbonImmutable::setTestNow();
        }

        $this->assertSame(array_fill_keys(RentalShopSetting::TERM_FORMATS, 'Продовжено до 12.02.2030 (було 08.02.2030): Клієнт подзвонив'), $notes);
    }
}
