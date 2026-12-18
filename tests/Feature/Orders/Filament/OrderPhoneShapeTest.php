<?php

namespace Tests\Feature\Orders\Filament;

use App\Models\User;
use App\Modules\Customers\Filament\PhoneShape;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Filament\OrderFormPresenter;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Filament\Resources\Orders\Pages\CreateOrder as CreateOrderPage;
use App\Modules\Orders\Filament\Resources\Orders\Pages\EditOrder as EditOrderPage;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * docs/tasks/P-175-phone-has-no-shape.md: a phone typed into the order forms has
 * a shape. Both fields (`new_client_phone`, `client_phone`) are under one rule;
 * the stored value is never rewritten. All numbers here are invented.
 */
class OrderPhoneShapeTest extends TestCase
{
    use RefreshDatabase;

    private const JUNK = '09093845345345345345345345345';

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));

        Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        $this->manager = User::factory()->fullAccess()->create();
        $this->actingAs($this->manager);
    }

    private function product(): CatalogueProduct
    {
        $product = CatalogueProduct::create(['slug' => 'tent', 'is_rentable' => true, 'servicing_days' => 1]);
        CatalogueProductTranslation::create(['catalogue_product_id' => $product->id, 'locale' => 'uk', 'name' => 'Намет']);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 150, 'tier_count' => 5, 'weekend_mode' => null]);
        foreach ([1 => 500, 2 => 900, 3 => 1250, 4 => 1500, 5 => 1700] as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }

        return $product;
    }

    private function orderOf(string $phone): Order
    {
        $client = Client::create(['name' => 'Старий', 'phone' => $phone, 'phone_key' => strlen(preg_replace('/\D+/', '', $phone)) >= 9 ? substr(preg_replace('/\D+/', '', $phone), -9) : null, 'source_site' => 'prokat']);

        return (new CreateOrder)($this->manager, $client->id, null, [['product_id' => $this->product()->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 1]])->order->fresh();
    }

    private function create(string $phone): Testable
    {
        return Livewire::test(CreateOrderPage::class)->fillForm([
            'client_mode' => 'new', 'new_client_name' => 'Новий', 'new_client_phone' => $phone,
            'shared_from' => '2030-02-05', 'shared_to' => '2030-02-08', 'items' => [['product_id' => $this->product()->id, 'quantity' => 1]],
        ])->call('create');
    }

    private function correct(Order $order, string $phone): Testable
    {
        return Livewire::test(EditOrderPage::class, ['record' => $order->id])
            ->fillForm(['client_mode' => 'correct', 'client_name' => 'Виправлений', 'client_phone' => $phone])
            ->call('save');
    }

    public function test_the_pages_open_over_http(): void
    {
        $order = $this->orderOf('+38 (067) 123-45-67');

        $this->get(OrderResource::getUrl('create'))->assertOk();
        $this->get(OrderResource::getUrl('edit', ['record' => $order]))->assertOk();
    }

    public function test_the_sample_is_in_the_field_before_typing_in_both_forms(): void
    {
        Livewire::test(CreateOrderPage::class)->fillForm(['client_mode' => 'new'])
            ->assertSeeHtml('placeholder="'.PhoneShape::PLACEHOLDER.'"')
            ->assertSee(PhoneShape::HINT);

        $order = $this->orderOf('+38 (067) 123-45-67');
        Livewire::test(EditOrderPage::class, ['record' => $order->id])->fillForm(['client_mode' => 'correct'])
            ->assertSeeHtml('placeholder="'.PhoneShape::PLACEHOLDER.'"')
            ->assertSee(PhoneShape::HINT);
    }

    public function test_the_29_digit_string_is_refused_on_create_and_names_the_reason(): void
    {
        $this->create(self::JUNK)->assertHasFormErrors(['new_client_phone']);

        $this->assertSame('Забагато цифр: 29, найбільше 15 (довжина міжнародного номера).', PhoneShape::refusal(self::JUNK));
        $this->assertSame(0, Order::count());
        $this->assertSame(0, Client::count());
    }

    public function test_the_29_digit_string_is_refused_on_edit_and_nothing_is_written(): void
    {
        $order = $this->orderOf('+38 (067) 123-45-67');

        $this->correct($order, self::JUNK)->assertHasFormErrors(['client_phone']);

        $client = Client::sole();
        $this->assertSame('Старий', $client->name);
        $this->assertSame('+38 (067) 123-45-67', $client->phone);
    }

    public function test_the_refusal_says_what_is_wrong_not_only_that_it_is(): void
    {
        $this->assertStringContainsString('зайвий знак «x»', PhoneShape::refusal('067 123 45 6x'));
        $this->assertStringContainsString('зайвий знак «+»', PhoneShape::refusal('067+1234567'));
        $this->assertStringContainsString('Замало цифр: 7', PhoneShape::refusal('123-45-67'));
        $this->assertStringContainsString('Забагато цифр: 16', PhoneShape::refusal('+1234567890123456'));
    }

    /** @return array<string, array{string}> */
    public static function ordinary(): array
    {
        return [
            'brackets' => ['+38 (067) 123-45-67'],
            'plain' => ['0671234567'],
            'spaces, no plus' => ['38067 123 45 67'],
            'foreign, with plus and country code' => ['+1 202 555 0100'],
            'foreign, long' => ['+44 20 7946 0958'],
        ];
    }

    #[DataProvider('ordinary')]
    public function test_an_ordinary_or_foreign_number_is_accepted_on_create_and_stored_as_typed(string $phone): void
    {
        $this->create($phone)->assertHasNoFormErrors();

        $this->assertSame($phone, Client::sole()->phone);
    }

    #[DataProvider('ordinary')]
    public function test_an_ordinary_or_foreign_number_is_accepted_on_edit_and_stored_as_typed(string $phone): void
    {
        $order = $this->orderOf('+38 (050) 000-00-00');

        $this->correct($order, $phone)->assertHasNoFormErrors();

        $this->assertSame($phone, Client::sole()->phone);
    }

    public function test_a_client_with_a_short_old_phone_is_still_editable_without_retyping_it(): void
    {
        $order = $this->orderOf('12-34-56');

        $this->correct($order, '12-34-56')->assertHasNoFormErrors();
        $this->assertSame('Виправлений', Client::sole()->name);
        $this->assertSame('12-34-56', Client::sole()->phone);

        $this->get(OrderResource::getUrl('edit', ['record' => $order]))->assertOk();
        $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk();

        $this->correct($order, '12-34-5')->assertHasFormErrors(['client_phone']);
    }

    public function test_an_old_junk_phone_is_not_demanded_to_change_but_a_new_junk_one_is_refused(): void
    {
        $order = $this->orderOf(self::JUNK);

        $this->correct($order, self::JUNK)->assertHasNoFormErrors();
        $this->correct($order, self::JUNK.'1')->assertHasFormErrors(['client_phone']);
    }

    public function test_the_twin_note_says_what_matched(): void
    {
        Client::create(['name' => 'Двійник', 'phone' => '+38 (067) 123-45-67', 'phone_key' => '671234567', 'source_site' => 'prokat']);

        $byKey = OrderFormPresenter::twinNote('0671234567');
        $this->assertStringContainsString(OrderFormPresenter::TWIN_BY_KEY, $byKey);
        $this->assertStringNotContainsString('з таким телефоном', $byKey);

        $byText = OrderFormPresenter::twinNote('123-45-67');
        $this->assertStringContainsString(OrderFormPresenter::TWIN_BY_TEXT, $byText);
        $this->assertStringNotContainsString(OrderFormPresenter::TWIN_BY_KEY, $byText);
    }

    public function test_the_shape_check_leaves_the_search_of_twins_alone(): void
    {
        Client::create(['name' => 'Двійник', 'phone' => '1111111094444434345345345345', 'phone_key' => '345345345', 'source_site' => 'prokat']);

        $this->assertNotNull(OrderFormPresenter::twinNote(self::JUNK), 'the search still matches by the last nine digits');
    }
}
