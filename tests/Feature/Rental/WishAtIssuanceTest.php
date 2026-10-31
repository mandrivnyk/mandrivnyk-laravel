<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Enums\OrderItemVariantRole;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Actions\IssueUnit;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Resources\Bookings\BookingIssuanceResource;
use App\Modules\Rental\Filament\Resources\Bookings\Pages\ListBookingIssuance;
use App\Modules\Rental\Fleet\FreeByVariant;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * P-543 (owner 28.10): the visitor's colour is a WISH the manager confirms by phone, so the manager must SEE it
 * and what is left for the dates. The wish is read off the line's ROLE (P-542), never off `condition`; the booking
 * keeps the product (ADR 0010) and gains no column; units that name no variant are shown, not dropped.
 *
 * Border of the proof: markup and Livewire state. How it reads on the eye is for the owner's check.
 */
class WishAtIssuanceTest extends TestCase
{
    use RefreshDatabase;

    private Location $depot;

    private CatalogueProduct $tent;

    private CatalogueProductVariant $green;

    private CatalogueProductVariant $red;

    private CatalogueProductVariant $usedGreen;

    private CatalogueProductVariant $usedRed;

    private Order $order;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->depot = Location::create(['code' => 'p543', 'name' => 'P543', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->tent = CatalogueProduct::create(['slug' => 'p543-tent', 'servicing_days' => 1, 'tracks_units' => true]);
        $this->green = $this->variant('new', 'Зелений');
        $this->red = $this->variant('new', 'Червоний');
        $this->usedGreen = $this->variant('used', 'Зелений б/в');
        $this->usedRed = $this->variant('used', 'Червоний б/в');
        $this->order = $this->newOrder();
    }

    private function variant(string $condition, string $name): CatalogueProductVariant
    {
        $v = CatalogueProductVariant::create(['catalogue_product_id' => $this->tent->id, 'condition' => $condition, 'is_available' => true, 'sort' => 0]);
        $v->translations()->create(['locale' => 'uk', 'name' => $name]);

        return $v;
    }

    private function newOrder(): Order
    {
        $this->n++;
        $client = Client::create(['name' => "P543 {$this->n}", 'phone' => sprintf('+38050%07d', $this->n), 'phone_key' => sprintf('50%07d', $this->n), 'source_site' => 'prokat']);

        return Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Processing, 'channel' => OrderChannel::Site,
            'currency' => 'UAH', 'total_amount' => '1000', 'discount_amount' => '0', 'shipping_amount' => '0',
        ]);
    }

    private function booking(?Order $order = null, string $from = '2026-12-10', string $to = '2026-12-12', BookingStatus $status = BookingStatus::Paid): RentalBooking
    {
        return RentalBooking::create([
            'pickup_location_id' => $this->depot->id, 'return_location_id' => $this->depot->id, 'order_id' => ($order ?? $this->order)->id,
            'catalogue_product_id' => $this->tent->id, 'quantity' => 1, 'date_from' => $from, 'date_to' => $to,
            'billed_days' => 2, 'is_weekend' => false, 'unit_price' => 500, 'total_price' => 1000, 'status' => $status, 'channel' => 'site',
        ]);
    }

    private function line(?Order $order, RentalBooking $booking, ?CatalogueProductVariant $variant, ?OrderItemVariantRole $role): OrderItem
    {
        return OrderItem::create([
            'order_id' => ($order ?? $this->order)->id, 'catalogue_product_id' => $this->tent->id, 'catalogue_product_variant_id' => $variant?->id,
            'variant_role' => $role, 'rental_booking_id' => $booking->id, 'kind' => OrderItemKind::Rental,
            'name_snapshot' => 'Намет P543', 'unit_price' => 500, 'quantity' => 1, 'total_price' => 1000,
        ]);
    }

    private function unit(string $no, ?CatalogueProductVariant $variant): FleetUnit
    {
        return FleetUnit::create([
            'catalogue_product_id' => $this->tent->id, 'inventory_no' => $no, 'catalogue_product_variant_id' => $variant?->id,
            'current_location_id' => $this->depot->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
        ]);
    }

    private function card(Order $order): string
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        return $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent();
    }

    /** One of two colours is taken for the dates: the taken colour is not in the list, the free one is. */
    private function twoColoursOneTaken(): void
    {
        $taken = $this->unit('G-1', $this->usedGreen);
        $this->unit('R-1', $this->usedRed);
        $other = $this->newOrder();
        app(IssueUnit::class)($this->booking($other, '2026-12-09', '2026-12-11'), $taken, User::factory()->fullAccess()->create());
    }

    public function test_the_card_shows_the_wish_and_what_is_left_and_not_the_taken_colour(): void
    {
        $this->twoColoursOneTaken();
        $this->line(null, $this->booking(), $this->green, OrderItemVariantRole::Wish);

        $html = $this->card($this->order);
        $this->assertStringContainsString('data-order-chosen', $html);
        $html = preg_replace('/\s+/u', ' ', strip_tags($html));

        $this->assertMatchesRegularExpression('/Побажання клієнта:\s*Зелений\b/u', $html);
        $this->assertMatchesRegularExpression('/Вільні на ці дати:\s*Червоний — 1\./u', $html);
        $this->assertStringNotContainsString('Зелений — 1', $html, 'the colour whose only unit is out is not offered');
    }

    public function test_a_line_on_which_nothing_was_chosen_invents_none(): void
    {
        $this->unit('R-1', $this->usedRed);
        $this->line(null, $this->booking(), null, null);

        $html = $this->card($this->order);
        $this->assertStringNotContainsString('data-order-chosen', $html);
        $this->assertStringNotContainsString('Побажання', $html);
        $this->assertStringNotContainsString('Обрано', $html);
        $this->assertStringNotContainsString('Вільні на ці дати', $html);
    }

    /**
     * P-573: the ordinary case of the catalogue - the visitor chose a USED piece, so the line's role is `Piece`.
     * Until that card this showed the manager NOTHING, and he could not see which colour had been picked. The word
     * is the role's own: «Обрано», not «Побажання клієнта», because nothing here waits for a phone call.
     */
    public function test_a_chosen_used_piece_is_shown_as_chosen_and_not_as_a_wish(): void
    {
        $this->unit('R-1', $this->usedRed);
        $this->line(null, $this->booking(), $this->usedGreen, OrderItemVariantRole::Piece);

        $html = $this->card($this->order);
        $this->assertStringContainsString('data-order-chosen', $html);
        $text = preg_replace('/\s+/u', ' ', strip_tags($html));
        // «Зелений», not «Зелений б/в»: the one composer (P-40) tells the rows of ONE condition apart, so the part
        // they share - here the « б/в» of both used rows - is not what the manager is being shown.
        $this->assertMatchesRegularExpression('/Обрано:\s*Зелений\b/u', $text);
        $this->assertStringNotContainsString('Побажання', $text, 'a piece is not a wish: nobody confirms it by phone');
    }

    /** And a SALE line says nothing: there the variant IS the thing sold, and the row already names it (P-573). */
    public function test_a_sale_line_says_nothing_about_a_chosen_variant(): void
    {
        $sale = OrderItem::create([
            'order_id' => $this->order->id, 'catalogue_product_id' => $this->tent->id,
            'catalogue_product_variant_id' => $this->usedGreen->id, 'variant_role' => OrderItemVariantRole::Piece,
            'kind' => OrderItemKind::Sale, 'name_snapshot' => 'Намет P543', 'unit_price' => 500, 'quantity' => 1, 'total_price' => 500,
        ]);

        $this->assertNull(app(FreeByVariant::class)->chosen($sale->load('variant.translations')));
        $this->assertStringNotContainsString('data-order-chosen', $this->card($this->order));
    }

    /** The role decides, the state does not: a NEW variant on a role `piece` is no wish, a USED one on `wish` is. */
    public function test_the_role_decides_not_the_condition(): void
    {
        $finder = app(FreeByVariant::class);
        $asPiece = $this->line(null, $this->booking(), $this->green, OrderItemVariantRole::Piece);
        $this->assertNull($finder->wishLabel($asPiece->load('variant.translations')), 'a NEW variant on a role piece is no wish');
        // P-573: and the one reader still sees it - as a choice, with the role's own word.
        $this->assertSame(
            ['role' => OrderItemVariantRole::Piece, 'label' => 'Зелений'],
            $finder->chosen($asPiece->load('variant.translations')),
        );

        $asWish = $this->line(null, $this->booking(), $this->usedGreen, OrderItemVariantRole::Wish);
        $this->assertSame('Зелений', $finder->wishLabel($asWish->load('variant.translations')));
        $this->assertSame(OrderItemVariantRole::Wish, $finder->chosen($asWish->load('variant.translations'))['role'], 'a USED variant on a role wish is a wish');
    }

    public function test_units_without_a_named_variant_are_shown_not_dropped(): void
    {
        $this->unit('N-1', null);
        $this->unit('N-2', null);
        $this->unit('R-1', $this->usedRed);

        $left = app(FreeByVariant::class)->left($this->tent->id, CarbonImmutable::parse('2026-12-10'), CarbonImmutable::parse('2026-12-12'));

        $this->assertSame([['label' => 'Червоний', 'count' => 1], ['label' => null, 'count' => 2]], $left);
        $this->assertSame('Вільні на ці дати: Червоний — 1, варіант не названо — 2.', FreeByVariant::sentence($left));

        $this->line(null, $this->booking(), $this->green, OrderItemVariantRole::Wish);
        $this->assertStringContainsString('варіант не названо — 2', strip_tags($this->card($this->order)));
    }

    public function test_identical_units_are_one_row_with_a_count(): void
    {
        $this->unit('R-1', $this->usedRed);
        $this->unit('R-2', $this->usedRed);

        $left = app(FreeByVariant::class)->left($this->tent->id, CarbonImmutable::parse('2026-12-10'), CarbonImmutable::parse('2026-12-12'));

        $this->assertSame([['label' => 'Червоний', 'count' => 2]], $left);
    }

    public function test_nothing_left_is_said_aloud(): void
    {
        $this->line(null, $this->booking(), $this->green, OrderItemVariantRole::Wish);

        $this->assertStringContainsString('Вільних одиниць на ці дати немає.', $this->card($this->order));
    }

    /**
     * P-574: «вільні на ці дати» is for the manager who is still CHOOSING. Under a booking that is past the issue
     * the thing is already on the client's hands, or back, or the booking is gone - and the count is noise he has
     * to read past. The LABEL stays in all three states: what the visitor chose is history, and history does not
     * expire.
     */
    public function test_what_is_left_is_hidden_once_the_booking_is_past_the_issue(): void
    {
        $this->unit('R-1', $this->usedRed);

        foreach ([BookingStatus::Issued, BookingStatus::Returned, BookingStatus::Cancelled] as $status) {
            $order = $this->newOrder();
            $this->line($order, $this->booking($order, '2026-12-10', '2026-12-12', $status), $this->green, OrderItemVariantRole::Wish);

            $text = preg_replace('/\s+/u', ' ', strip_tags($this->card($order)));

            $this->assertStringContainsString('Побажання клієнта: Зелений', $text, $status->value.': the wish is history, and stays');
            $this->assertStringNotContainsString('Вільні на ці дати', $text, $status->value.': nothing is being chosen any more');
            $this->assertStringNotContainsString('Вільних одиниць на ці дати немає', $text, $status->value.': and the empty answer is not printed either');
        }
    }

    public function test_what_is_left_stays_while_the_manager_is_still_choosing(): void
    {
        $this->unit('R-1', $this->usedRed);

        foreach ([BookingStatus::Request, BookingStatus::Verbal, BookingStatus::Paid] as $status) {
            $order = $this->newOrder();
            $this->line($order, $this->booking($order, '2026-12-10', '2026-12-12', $status), $this->green, OrderItemVariantRole::Wish);

            $text = preg_replace('/\s+/u', ' ', strip_tags($this->card($order)));

            $this->assertStringContainsString('Вільні на ці дати: Червоний — 1.', $text, $status->value);
            $this->assertTrue($status->isBeforeIssuance(), $status->value);
        }
    }

    /** The threshold is named ONCE: the view neither lists the statuses nor picks between them (P-574). */
    public function test_the_threshold_of_states_is_named_in_one_place(): void
    {
        $blade = (string) file_get_contents(base_path('resources/views/filament/orders/items.blade.php'));

        foreach (BookingStatus::cases() as $status) {
            $this->assertStringNotContainsString($status->value, $blade, 'the view does not enumerate booking states');
        }
        $this->assertStringNotContainsString('BookingStatus', $blade);
        $this->assertStringContainsString('isBeforeIssuance', (string) file_get_contents(base_path('app/Modules/Orders/Filament/OrderCardPresenter.php')));
    }

    public function test_the_issue_form_shows_the_wish_and_the_free_colours(): void
    {
        $this->twoColoursOneTaken();
        $booking = $this->booking();
        $this->line(null, $booking, $this->green, OrderItemVariantRole::Wish);
        $this->actingAs(User::factory()->fullAccess()->create());

        $this->assertSame('Побажання клієнта: Зелений.', BookingIssuanceResource::chosenText($booking));

        Livewire::test(ListBookingIssuance::class)->filterTable('status', 'paid')
            ->mountAction(TestAction::make('issue')->table($booking))
            ->assertMountedActionModalSee('Побажання клієнта: Зелений.')
            ->assertMountedActionModalSee('Вільні на ці дати: Червоний — 1.')
            ->assertMountedActionModalDontSee('Зелений — 1');
    }

    /** P-573: at the counter the chosen used piece is named too - before the card the form was silent about it. */
    public function test_the_issue_form_names_a_chosen_used_piece_and_stays_silent_with_no_choice(): void
    {
        $this->unit('R-1', $this->usedRed);
        $chosen = $this->booking();
        $this->line(null, $chosen, $this->usedGreen, OrderItemVariantRole::Piece);

        $this->assertSame('Обрано: Зелений.', BookingIssuanceResource::chosenText($chosen));

        $nothing = $this->booking();
        $this->line(null, $nothing, null, null);
        $this->assertSame('', BookingIssuanceResource::chosenText($nothing));
    }

    public function test_the_booking_gained_no_column(): void
    {
        $this->assertEqualsCanonicalizing(
            ['id', 'order_id', 'catalogue_product_id', 'quantity', 'date_from', 'date_to'],
            array_values(array_intersect(Schema::getColumnListing('rental_bookings'), ['id', 'order_id', 'catalogue_product_id', 'quantity', 'date_from', 'date_to'])),
        );
        $this->assertSame([], array_values(array_filter(
            Schema::getColumnListing('rental_bookings'),
            fn (string $c): bool => str_contains($c, 'variant') || str_contains($c, 'unit') && $c !== 'unit_price' || $c === 'role',
        )), 'a booking names neither a variant nor a unit: it holds the product');
    }
}
