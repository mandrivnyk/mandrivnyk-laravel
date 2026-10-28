<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCollection;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-478: a product with `is_rentable` = 0 (the gas cylinders) is sold, not let out. ProductDeposit hands back the price of the thing when it has no
 * deposit of its own, so the storefront printed "Застава 361" under a cylinder that costs 361. Now: no deposit anywhere, and the price of the
 * MAIN variant instead (not the cheapest: the cylinder here has two variants, 129 and 511, as tramp-220gr has). Every surface is a real request.
 */
class AThingThatIsSoldShowsItsPriceNotADepositTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private function cylinder(): CatalogueProduct
    {
        $product = $this->product('cyl');
        $product->update(['is_rentable' => false]);
        $cheap = CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 129, 'is_available' => true, 'sort' => 0]);
        $main = CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 511, 'is_available' => true, 'sort' => 1]);
        $product->update(['main_variant_id' => $main->id]);
        $this->category('cat')->products()->attach($product->id, ['sort' => 0]);
        $promo = CatalogueCollection::create(['legacy_id' => 'promo', 'slug' => 'promo', 'sort' => 2]);
        $promo->translations()->create(['locale' => 'uk', 'name' => 'Промо']);
        $promo->entries()->create(['catalogue_product_id' => $product->id, 'sort' => 0, 'legacy_id' => 'promo:1']);

        return $product;
    }

    private function rented(): CatalogueProduct
    {
        $product = $this->product('tent');
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 20, 'tier_count' => 14]);
        for ($day = 1; $day <= 14; $day++) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 2000, 'is_available' => true, 'sort' => 0]);
        CatalogueCategory::where('slug', 'cat')->first()->products()->attach($product->id, ['sort' => 1]);
        $promo = CatalogueCollection::query()->first();
        $promo->entries()->create(['catalogue_product_id' => $product->id, 'sort' => 1, 'legacy_id' => 'promo:2']);

        return $product;
    }

    private function text(string $html, string $class): array
    {
        preg_match_all('~<p class="'.$class.'[^"]*">(.*?)</p>~s', $html, $m);

        return array_map(fn (string $p) => trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($p)))), $m[1]);
    }

    public function test_the_sold_thing_has_no_deposit_on_any_surface_and_the_rented_one_keeps_its_own(): void
    {
        $this->cylinder();
        $this->rented();

        foreach (['/', '/category/cat/', '/ru/category/cat/'] as $path) {
            $html = $this->get($this->at($path))->assertOk()->getContent();
            $deposits = $this->text($html, 'deposit');
            $this->assertCount(1, $deposits, $path.': the rented tent has its deposit, the cylinder has none');
            $this->assertStringContainsString('2 000', $deposits[0], $path);
        }

        $page = $this->get($this->at('/product/cyl/'))->assertOk()->getContent();
        $this->assertSame([], $this->text($page, 'deposit'), 'the cylinder page');
        $this->assertStringNotContainsString('Застава', $page);

        $tent = $this->get($this->at('/product/tent/'))->assertOk()->getContent();
        $this->assertCount(1, $this->text($tent, 'deposit'), 'the tent page keeps its deposit');
    }

    public function test_the_sold_thing_shows_the_price_of_its_main_variant_on_every_surface(): void
    {
        $this->cylinder();
        $this->rented();

        foreach (['/' => 1, '/category/cat/' => 1, '/search/?query=cyl' => 1, '/product/cyl/' => 1] as $path => $count) {
            $sale = $this->text($this->get($this->at($path))->assertOk()->getContent(), 'sale');
            $this->assertSame(['Ціна: 511 грн'], $sale, $path.': the main variant, not the cheaper 129');
        }
        $this->assertSame(['Цена: 511 грн'], $this->text($this->get($this->at('/ru/category/cat/'))->getContent(), 'sale'));
        $this->assertSame([], $this->text($this->get($this->at('/product/tent/'))->getContent(), 'sale'), 'a rented thing has no sale price');
    }

    public function test_a_hand_made_request_cannot_put_the_sold_thing_in_the_rental_cart_at_all(): void
    {
        $this->cylinder();
        $this->post($this->at('/cart/add/'), ['product' => 'cyl', 'from' => '2031-03-04', 'to' => '2031-03-07', 'quantity' => 1]);
        $cart = $this->get($this->at('/cart/'))->assertOk()->getContent();

        // The page has no button that puts a sold thing in the cart (no calculator), so only a hand-made POST gets here.
        // P-482: it used to land as a line priced 0 with deposit 0; now the cart does not take it at all, so no deposit cell exists.
        $this->assertStringNotContainsString('cart__line', $cart);
        $this->assertStringNotContainsString('class="cart__deposit"', $cart);
        $this->assertStringNotContainsString('511', $cart);
        $this->assertStringNotContainsString('129', $cart);
    }
}
