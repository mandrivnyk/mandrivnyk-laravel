<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Sites\Support\GuestLists;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-591: «Вибране» - the list a visitor marks for himself, and the one button that puts a thing on it.
 *
 * The page is P-590's controller with one more route, so what is held here is what P-591 adds: that the button is
 * ONE component printed in two places, that the SERVER draws it in the state the cookie says (a button corrected
 * afterwards by a script flickers, and on a page that is cached it would simply lie), and that a list page shows
 * the button that takes a thing off instead of a second button about the same list.
 */
class FavouritesTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private function rentable(string $slug, string $uk): int
    {
        $product = $this->product($slug, uk: $uk);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 90, 'tier_count' => 3]);
        for ($day = 1; $day <= 3; $day++) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }

        return (int) $product->id;
    }

    public function test_the_page_is_the_same_pattern_as_the_viewed_one(): void
    {
        $id = $this->rentable('p591-tent', 'Намет P-591');

        $html = $this->withUnencryptedCookie(GuestLists::FAVOURITES, (string) $id)
            ->get($this->at('/favourites/'))->assertOk()->getContent();

        $this->assertStringContainsString('<h1>Вибране</h1>', $html);
        $this->assertStringContainsString('Намет P-591', $html);
        $this->assertStringContainsString('data-list-remove="favourites" data-product="'.$id.'"', $html);
        $this->assertSame(1, preg_match('~<li data-bar-node="favourites">.*?data-bar-count[^>]*>1<~s', $html));
        $this->assertStringContainsString('<meta name="robots" content="noindex,follow">', $html);

        $this->assertStringContainsString('<h1>Избранное</h1>', $this->get($this->at('/ru/favourites/'))->assertOk()->getContent());
    }

    public function test_an_empty_list_says_so(): void
    {
        $this->get($this->at('/favourites/'))->assertOk()->assertSee('У вибраному поки нічого немає.');
    }

    /** The button on the product page and the button on a card are the same component - asked of the markup itself. */
    public function test_one_button_stands_on_the_product_and_on_every_card(): void
    {
        $id = $this->rentable('p591-card', 'Намет P-591');
        $category = $this->category('p591-cat');
        $category->products()->attach($id, ['sort' => 0]);
        CatalogueProduct::whereKey($id)->update(['catalogue_category_id' => $category->id]);

        foreach (['/product/p591-card/', '/category/p591-cat/'] as $path) {
            $html = $this->get($this->at($path))->assertOk()->getContent();
            $this->assertSame(1, preg_match('~<button type="button" class="list-toggle" data-list-toggle="favourites" data-product="'.$id.'"[^>]*aria-pressed="false"[^>]*hidden>Вибране</button>~', $html), $path);
        }
    }

    /** The state is the server's reading of the same cookie the script writes. */
    public function test_a_thing_already_on_the_list_arrives_pressed(): void
    {
        $id = $this->rentable('p591-on', 'Намет P-591');

        $html = $this->withUnencryptedCookie(GuestLists::FAVOURITES, (string) $id)
            ->get($this->at('/product/p591-on/'))->assertOk()->getContent();

        $this->assertSame(1, preg_match('~class="list-toggle is-active"[^>]*aria-pressed="true"~', $html));
        $this->assertTrue(GuestLists::has(GuestLists::FAVOURITES, $id, request()->setCookie ?? request()));
    }

    /** On a list page the card carries the button that takes it OFF, and not a second one about the same list. */
    public function test_a_list_page_has_no_toggle_on_its_cards(): void
    {
        $id = $this->rentable('p591-off', 'Намет P-591');

        $html = $this->withUnencryptedCookie(GuestLists::FAVOURITES, (string) $id)
            ->get($this->at('/favourites/'))->assertOk()->getContent();

        $this->assertStringNotContainsString('data-list-toggle', $html);
        $this->assertStringContainsString('data-list-remove', $html);
    }
}
