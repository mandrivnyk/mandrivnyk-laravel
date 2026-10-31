<?php

namespace Tests\Feature\Sites;

use App\Modules\Orders\Enums\OrderItemVariantRole;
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
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-494, docs/tasks/P-494-renting-without-choosing-a-variant.md. Until this card a rental line knew no
 * variant at all, because the visitor never picked one - and among the skis and the ski bags the variants
 * differ by SIZE. Now the page asks where there is something to ask about, the line carries the answer,
 * and the request carries the same one.
 *
 * The three shapes of the catalogue are all here, as the card measured them: variants that differ (55
 * products), one label for all of them (22), and no label at all (70).
 */
class RentingAsksWhichVariantTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    /** @param  list<?string>  $labels  one per new variant; null means a variant with no name at all */
    private function rentable(string $slug, array $labels): CatalogueProduct
    {
        $product = $this->product($slug);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 14]);
        for ($day = 1; $day <= 14; $day++) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        // P-570: the choice is the PARK and nothing else, so every variant the visitor is asked about is entered in the
        // park - one unit ready to hand over. The condition stays `new`: that is what P-542's role below is about.
        // A unit goes only on a product tracked unit by unit (P-107, FleetUnit's own guard).
        $product->update(['tracks_units' => true]);
        // The ONE active customer location, reused: checkout demands exactly one, and a test that makes its own calls
        // this helper after it (P-570).
        $depot = Location::query()->where('role', LocationRole::Customer)->where('is_active', true)->first()
            ?? Location::create(['code' => 'p494-park', 'name' => 'P494 park', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        foreach ($labels as $sort => $label) {
            $variant = CatalogueProductVariant::create([
                'catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 1000, 'is_available' => true, 'sort' => $sort,
            ]);
            if ($label !== null) {
                $variant->translations()->create(['locale' => 'uk', 'name' => $label]);
                $variant->translations()->create(['locale' => 'ru', 'name' => $label]);
            }
            FleetUnit::create([
                'catalogue_product_id' => $product->id, 'inventory_no' => $slug.'-'.$sort, 'catalogue_product_variant_id' => $variant->id,
                'current_location_id' => $depot->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
            ]);
        }

        return $product->fresh();
    }

    private function add(string $slug, array $extra = []): TestResponse
    {
        return $this->post($this->at('/cart/add/'), array_merge([
            'product' => $slug, 'from' => '2031-03-04', 'to' => '2031-03-07', 'quantity' => 1,
        ], $extra));
    }

    private function cart(): string
    {
        return $this->get($this->at('/cart/'))->assertOk()->getContent();
    }

    public function test_a_product_whose_variants_differ_asks_which_one_and_refuses_to_guess(): void
    {
        $product = $this->rentable('p494-bag', ['Розмір: 165 см', 'Розмір: 175 см']);
        $ids = $product->variants->pluck('id')->all();

        $page = $this->get($this->at('/product/p494-bag/'))->assertOk()->getContent();
        $this->assertStringContainsString('<select name="variant" required>', $page, 'the choice is a question, not a default');
        $this->assertStringContainsString('<option value="">', $page, 'and nothing is pre-chosen');
        $this->assertStringContainsString('<option value="'.$ids[0].'">Розмір: 165 см</option>', $page);
        $this->assertStringContainsString('<option value="'.$ids[1].'">Розмір: 175 см</option>', $page);

        // Without an answer the line does not go in, and the cart says why.
        $this->add('p494-bag')->assertRedirect($this->at('/cart/'));
        $cart = $this->cart();
        $this->assertStringContainsString(__('sites.cart.variant_needed', [], 'uk'), $cart);
        $this->assertStringContainsString('cart__empty', $cart, 'nothing was added');
    }

    public function test_a_variant_of_another_product_is_not_an_answer(): void
    {
        $this->rentable('p494-bag', ['Розмір: 165 см', 'Розмір: 175 см']);
        $other = $this->rentable('p494-other', ['Колір: червоний', 'Колір: синій']);

        $this->add('p494-bag', ['variant' => $other->variants->first()->id])->assertRedirect();

        $cart = $this->cart();
        $this->assertStringContainsString(__('sites.cart.variant_needed', [], 'uk'), $cart, 'a stranger id is not a choice');
        $this->assertStringContainsString('cart__empty', $cart);
    }

    public function test_the_cart_shows_the_variant_that_was_chosen_in_the_page_s_own_words(): void
    {
        $product = $this->rentable('p494-bag', ['Розмір: 165 см', 'Розмір: 175 см']);
        $second = $product->variants->sortBy('sort')->values()[1];

        $this->add('p494-bag', ['variant' => $second->id])->assertRedirect();
        $cart = $this->cart();

        $this->assertStringContainsString('<p class="cart__variant">Розмір: 175 см</p>', $cart);
        $this->assertStringNotContainsString('165', $cart, 'and not the one that was not chosen');
        // The same code writes both: the page's option and the cart's line (P-40, no second assembler).
        $page = $this->get($this->at('/product/p494-bag/'))->assertOk()->getContent();
        $this->assertStringContainsString('>Розмір: 175 см<', $page);
    }

    public function test_two_sizes_are_two_lines_and_the_same_size_adds_up(): void
    {
        $product = $this->rentable('p494-bag', ['Розмір: 165 см', 'Розмір: 175 см']);
        [$first, $second] = $product->variants->sortBy('sort')->values()->all();

        $this->add('p494-bag', ['variant' => $first->id]);
        $this->add('p494-bag', ['variant' => $second->id]);
        $this->add('p494-bag', ['variant' => $first->id, 'quantity' => 2]);

        $lines = (new CartStore(app('session.store')))->all();
        $this->assertCount(2, $this->get($this->at('/cart/'))->getContent() ? $this->lineIds($this->cart()) : [], 'two sizes, two lines');
        $this->assertSame([3, 1], array_values(array_map(fn (array $line): int => $line['quantity'], $lines)), 'the same size adds up');
    }

    /** @return list<string> */
    private function lineIds(string $html): array
    {
        preg_match_all('~data-line="([a-z0-9]+)"~', $html, $m);

        return $m[1];
    }

    public function test_where_there_is_nothing_to_choose_nothing_is_asked(): void
    {
        // One label for every variant (22 products on dev), and no label at all (70).
        $this->rentable('p494-same', ['Колір: зелений', 'Колір: зелений']);
        $this->rentable('p494-bare', [null, null]);

        foreach (['p494-same', 'p494-bare'] as $slug) {
            $page = $this->get($this->at('/product/'.$slug.'/'))->assertOk()->getContent();
            // Only the SELECT: the page's buying list (P-507) has radios of the same name, and it is not
            // the rental choice.
            $this->assertStringNotContainsString('<select name="variant"', $page, $slug.': no question where there is no choice');

            $this->add($slug)->assertRedirect();
        }

        $cart = $this->cart();
        $this->assertCount(2, $this->lineIds($cart), 'both went in without being asked');
        $this->assertStringNotContainsString('cart__variant', $cart, 'and neither line prints a label');
        $this->assertStringNotContainsString(__('sites.cart.variant_needed', [], 'uk'), $cart);
    }

    public function test_a_line_stored_before_this_card_opens_the_cart_and_prints_no_label(): void
    {
        $product = $this->rentable('p494-bag', ['Розмір: 165 см', 'Розмір: 175 см']);

        // Exactly the old shape: no `variant` key at all.
        $this->withSession(['prokat.cart' => ['oldline0001' => [
            'product' => $product->id, 'from' => '2031-03-04', 'to' => '2031-03-07', 'quantity' => 1,
        ]]]);
        $cart = $this->get($this->at('/cart/'))->assertOk()->getContent();

        $this->assertCount(1, $this->lineIds($cart), 'the old line still lives');
        $this->assertStringNotContainsString('cart__variant', $cart, 'and simply says nothing about a variant');
    }

    public function test_the_request_carries_the_very_variant_that_was_chosen(): void
    {
        Location::create(['code' => 'p494', 'name' => 'P494', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $product = $this->rentable('p494-bag', ['Розмір: 165 см', 'Розмір: 175 см']);
        $chosen = $product->variants->sortBy('sort')->values()[1];
        $this->rentable('p494-bare', [null]);

        $this->add('p494-bag', ['variant' => $chosen->id])->assertRedirect();
        $this->add('p494-bare')->assertRedirect();
        $confirm = $this->get($this->at('/checkout/'))->assertOk();
        $this->post($this->at('/checkout/'), ['name' => 'Тест Покупець', 'phone' => '+38 (050) 123-45-67', 'email' => ''])->assertStatus(303);
        $this->post($this->at('/checkout/delivery/'), ['method' => 'pickup'])->assertStatus(303);
        $this->post($this->at('/checkout/confirm/'), ['comment' => ''])->assertRedirect($this->at('/checkout/success/'));

        $items = OrderItem::query()->where('kind', 'rental')->orderBy('id')->get();
        $this->assertCount(2, $items);
        $this->assertSame($chosen->id, $items[0]->catalogue_product_variant_id, 'the chosen variant reached the request');
        $this->assertNull($items[1]->catalogue_product_variant_id, 'and a line with no choice carries the null it always had');
        $this->assertSame(OrderItemVariantRole::Wish, $items[0]->variant_role, 'P-542: a NEW variant chosen on a rental line is the visitor\'s wish');
        $this->assertNull($items[1]->variant_role, 'and a line without a variant has no role');
    }
}
