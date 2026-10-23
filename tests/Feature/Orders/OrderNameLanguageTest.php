<?php

namespace Tests\Feature\Orders;

use App\Models\User;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Actions\EditOrder;
use App\Modules\Orders\Actions\OrderLineParser;
use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Actions\AnswerReplacement;
use App\Modules\Rental\Actions\OfferReplacement;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Enums\OfferAnswer;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * P-435: the name an order line remembers is in the language of the order (`orders.locale`); an order with no language
 * (typed by a manager) keeps the old order, ru then uk. The money is not touched: the same totals as before.
 */
class OrderNameLanguageTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        $this->manager = User::factory()->fullAccess()->create();
    }

    private function product(string $slug, ?string $uk, ?string $ru): CatalogueProduct
    {
        $p = CatalogueProduct::create(['slug' => $slug, 'is_rentable' => true, 'servicing_days' => 1]);
        $uk === null || CatalogueProductTranslation::create(['catalogue_product_id' => $p->id, 'locale' => 'uk', 'name' => $uk]);
        $ru === null || CatalogueProductTranslation::create(['catalogue_product_id' => $p->id, 'locale' => 'ru', 'name' => $ru]);
        $tariff = RentalTariff::create(['catalogue_product_id' => $p->id, 'currency' => 'UAH', 'price_next' => 150, 'tier_count' => 3, 'weekend_mode' => null]);
        foreach ([1 => 500, 2 => 900, 3 => 1250] as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }

        return $p;
    }

    private function line(CatalogueProduct $p): array
    {
        return ['product_id' => $p->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 1];
    }

    private function create(CatalogueProduct $p, ?string $locale): Order
    {
        $client = DB::table('clients')->insertGetId(['name' => 'Іван', 'phone' => '+38 (067) 123-45-67', 'phone_key' => '671234567', 'source_site' => 'prokat', 'created_at' => now(), 'updated_at' => now()]);

        return (new CreateOrder)($this->manager, $client, null, [$this->line($p)], locale: $locale)->order;
    }

    public function test_the_snapshot_is_in_the_language_of_the_order_and_falls_back_to_the_other_then_the_slug(): void
    {
        $both = $this->product('both', 'Намет укр', 'Палатка рус');
        $onlyRu = $this->product('only-ru', null, 'Палатка рус 2');
        $onlyUk = $this->product('only-uk', 'Намет укр 3', null);
        $none = $this->product('none', null, null);

        $this->assertSame('Намет укр', OrderLineParser::nameSnapshot($both, 'uk'));
        $this->assertSame('Палатка рус', OrderLineParser::nameSnapshot($both, 'ru'));
        $this->assertSame('Палатка рус', OrderLineParser::nameSnapshot($both, null), 'no language: the old order, ru first');
        $this->assertSame('Палатка рус', OrderLineParser::nameSnapshot($both), 'the default is the old behaviour');
        $this->assertSame('Палатка рус 2', OrderLineParser::nameSnapshot($onlyRu, 'uk'), 'a product with no uk name is shown in ru, never empty');
        $this->assertSame('Намет укр 3', OrderLineParser::nameSnapshot($onlyUk, 'ru'));
        $this->assertSame('none', OrderLineParser::nameSnapshot($none, 'uk'));
        $this->assertSame('Палатка рус', OrderLineParser::nameSnapshot($both, 'de'), 'a language the storefront has not: the old order');
    }

    public function test_create_order_writes_the_locale_and_the_name_of_it_and_the_money_is_the_same_in_each_language(): void
    {
        $p = $this->product('tent', 'Намет укр', 'Палатка рус');

        $uk = $this->create($p, 'uk');
        $ru = $this->create($p, 'ru');
        $manager = $this->create($p, null);

        $this->assertSame('uk', $uk->locale);
        $this->assertSame('Намет укр', OrderItem::where('order_id', $uk->id)->value('name_snapshot'));
        $this->assertSame('Палатка рус', OrderItem::where('order_id', $ru->id)->value('name_snapshot'));
        $this->assertNull($manager->locale);
        $this->assertSame('Палатка рус', OrderItem::where('order_id', $manager->id)->value('name_snapshot'), 'a manager-typed order: ru as before');
        $this->assertSame((string) $uk->fresh()->total_amount, (string) $ru->fresh()->total_amount);
        $this->assertSame((string) $uk->fresh()->total_amount, (string) $manager->fresh()->total_amount);
        $this->assertSame(
            DB::table('order_items')->where('order_id', $uk->id)->value('total_price'),
            DB::table('order_items')->where('order_id', $ru->id)->value('total_price'),
        );
    }

    public function test_a_line_added_by_editing_speaks_the_language_of_the_order(): void
    {
        $a = $this->product('a', 'Намет А', 'Палатка А');
        $b = $this->product('b', 'Намет Б', 'Палатка Б');
        $order = $this->create($a, 'uk');
        $existing = OrderItem::where('order_id', $order->id)->sole();

        (new EditOrder)($this->manager, $order, [
            ['item_id' => $existing->id] + $this->line($a),
            $this->line($b),
        ]);

        $this->assertEqualsCanonicalizing(['Намет А', 'Намет Б'], OrderItem::where('order_id', $order->id)->pluck('name_snapshot')->all());
    }

    public function test_a_replaced_model_is_remembered_in_the_language_of_the_order(): void
    {
        $a = $this->product('a', 'Намет А', 'Палатка А');
        $b = $this->product('b', 'Намет Б', 'Палатка Б');
        $order = $this->create($a, 'uk');
        $booking = \App\Modules\Rental\Models\RentalBooking::where('order_id', $order->id)->sole();

        $offer = app(OfferReplacement::class)($booking, $this->manager, 'Інший намет');
        app(AnswerReplacement::class)($offer, OfferAnswer::Accepted, $this->manager, $b, null);

        $this->assertSame('Намет Б', OrderItem::where('order_id', $order->id)->value('name_snapshot'));
    }

    /** The card marks a name "differs" only when the product was renamed, not because the snapshot is in the other language. */
    public function test_the_card_does_not_call_a_uk_snapshot_a_rename(): void
    {
        $p = $this->product('tent', 'Намет укр', 'Палатка рус');
        $item = OrderItem::where('order_id', $this->create($p, 'uk')->id)->sole()->load('product.translations');

        $this->assertSame('Палатка рус', OrderCardPresenter::currentName($item), 'the admin screen is not forced into the language of the buyer');
        $this->assertFalse(OrderCardPresenter::nameDiffers($item));

        $item->product->translations->firstWhere('locale', 'uk')->update(['name' => 'Намет інший']);
        $item->load('product.translations');
        $this->assertTrue(OrderCardPresenter::nameDiffers($item), 'a real rename is still shown');
    }
}
