<?php

namespace Tests\Feature\Sites;

use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Sites\Cart\CartStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-540: the rental cart and the order line no longer know a text `size` (P-518 added it, P-538 left it
 * without a source). A visitor's session may still hold a line stored with that key - the cart must show
 * it and the order must be placed from it, without an error and without writing the stale text anywhere.
 */
class ACartLineWithTheOldSizeKeyTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private function rentable(string $slug): CatalogueProduct
    {
        $product = $this->product($slug);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 14]);
        for ($day = 1; $day <= 14; $day++) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        // P-570: the variant a stale line names must be a real choice, and a choice comes only from the park.
        // A unit goes only on a product tracked unit by unit (P-107, FleetUnit's own guard).
        $product->update(['tracks_units' => true]);
        // The ONE active customer location, reused: checkout demands exactly one, and a test that makes its own calls
        // this helper after it (P-570).
        $depot = Location::query()->where('role', LocationRole::Customer)->where('is_active', true)->first()
            ?? Location::create(['code' => 'p540-park', 'name' => 'P540 park', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        foreach (['Розмір: 165 см', 'Розмір: 175 см'] as $sort => $label) {
            $variant = CatalogueProductVariant::create([
                'catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 1000, 'is_available' => true, 'sort' => $sort,
            ]);
            $variant->translations()->create(['locale' => 'uk', 'name' => $label]);
            $variant->translations()->create(['locale' => 'ru', 'name' => $label]);
            FleetUnit::create([
                'catalogue_product_id' => $product->id, 'inventory_no' => $slug.'-'.$sort, 'catalogue_product_variant_id' => $variant->id,
                'current_location_id' => $depot->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
            ]);
        }

        return $product->fresh();
    }

    private function staleLine(CatalogueProduct $product, int $variant): array
    {
        return ['product' => $product->id, 'from' => '2031-03-04', 'to' => '2031-03-07', 'quantity' => 1, 'variant' => $variant, 'size' => '42'];
    }

    public function test_the_order_line_has_no_size_column(): void
    {
        $this->assertFalse(Schema::hasColumn('order_items', 'size'));
    }

    public function test_a_stored_line_with_the_old_size_key_opens_the_cart_and_is_labelled_by_its_variant(): void
    {
        $product = $this->rentable('p540-cart');
        $variant = $product->variants->sortBy('sort')->values()[1];
        $this->withSession([CartStore::KEY => ['oldsizeline1' => $this->staleLine($product, $variant->id)]]);

        $page = $this->get($this->at('/cart/'))->assertOk()->getContent();

        $this->assertStringContainsString('Розмір: 175 см', $page, 'the label is the variant\'s');
        $this->assertStringNotContainsString('Розмір: 42', $page, 'the stale text is not printed');
    }

    public function test_a_stored_line_with_the_old_size_key_still_becomes_an_order_line_by_its_variant(): void
    {
        Location::create(['code' => 'p540', 'name' => 'P540', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $product = $this->rentable('p540-order');
        $variant = $product->variants->sortBy('sort')->values()[1];
        $this->withSession([CartStore::KEY => ['oldsizeline1' => $this->staleLine($product, $variant->id)]]);

        $this->get($this->at('/checkout/'))->assertOk();
        $this->post($this->at('/checkout/'), ['name' => 'Тест Покупець', 'phone' => '+38 (050) 123-45-67', 'email' => ''])->assertStatus(303);
        $this->post($this->at('/checkout/delivery/'), ['method' => 'pickup'])->assertStatus(303);
        $this->post($this->at('/checkout/confirm/'), ['comment' => ''])->assertRedirect($this->at('/checkout/success/'));

        $item = OrderItem::query()->where('kind', 'rental')->sole();
        $this->assertSame($variant->id, $item->catalogue_product_variant_id, 'the choice is the variant');
    }

    public function test_the_same_variant_added_again_joins_the_stored_line_whatever_the_old_key_said(): void
    {
        $product = $this->rentable('p540-merge');
        $variant = $product->variants->sortBy('sort')->values()[0];
        $this->withSession([CartStore::KEY => ['oldsizeline1' => $this->staleLine($product, $variant->id)]]);

        $this->post($this->at('/cart/add/'), ['product' => 'p540-merge', 'from' => '2031-03-04', 'to' => '2031-03-07', 'quantity' => 2, 'variant' => $variant->id])->assertRedirect();

        $lines = session(CartStore::KEY);
        $this->assertCount(1, $lines);
        $this->assertSame(3, array_values($lines)[0]['quantity']);
    }
}
