<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-627: a removal from the cart can be undone.
 *
 * The owner's new cart kit asks for «Товар видалено · Повернути» in place of a window that asks «are you
 * sure». The difference is not decoration, and it is the whole claim of this card: a confirmation stops
 * EVERY removal to guard against the rare wrong one, and an undo stops none and mends that one.
 *
 * What has to be true for that trade to be honest is what is asked here: the row goes back as THE row it
 * was - the same line id, the same dates, the same quantity, the same tick - and a token is spent once.
 */
class RemovalCanBeUndoneTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $product = $this->product('p627-tent');
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 90, 'tier_count' => 14]);
        for ($day = 1; $day <= 14; $day++) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => '9000', 'is_available' => true, 'stock' => 5, 'sort' => 0]);
    }

    private const RENT = ['product' => 'p627-tent', 'from' => '2031-07-12', 'to' => '2031-07-15', 'quantity' => 2];

    /** @return array{0: string, 1: array<string, mixed>} the line's id and the cart as the session holds it */
    private function rented(): array
    {
        $this->post($this->at('/cart/add/'), self::RENT)->assertRedirect();
        $cart = (array) session('prokat.cart');
        $this->assertCount(1, $cart);

        return [(string) array_key_first($cart), $cart];
    }

    public function test_the_page_offers_to_put_back_what_was_just_removed(): void
    {
        [$id] = $this->rented();

        $this->post($this->at('/cart/remove/'), ['line' => $id])->assertRedirect();
        $page = $this->get($this->at('/cart/'))->assertOk()->getContent();

        $this->assertStringContainsString('Товар видалено.', $page);
        $this->assertStringContainsString('Повернути', $page);
        $this->assertMatchesRegularExpression('~<form class="cart__undo" method="post" action="/cart/restore/"~', $page, 'a form, so it works with no script at all');
    }

    public function test_the_line_goes_back_as_the_line_it_was(): void
    {
        [$id, $before] = $this->rented();

        $this->post($this->at('/cart/remove/'), ['line' => $id])->assertRedirect();
        $this->assertSame([], (array) session('prokat.cart'), 'it really went out');

        $undo = session('cart_undo');
        $this->assertIsString($undo);
        $this->post($this->at('/cart/restore/'), ['undo' => $undo])->assertRedirect();

        $this->assertSame($before, (array) session('prokat.cart'), 'the same id, the same dates, the same quantity, the same variant');
    }

    public function test_a_row_that_was_unticked_comes_back_unticked(): void
    {
        [$id] = $this->rented();

        // P-603: the request says what IS ticked, so an empty list unticks everything there is.
        $this->post($this->at('/cart/select/'), ['lines' => [], 'stay' => '1'])->assertNoContent();
        $this->post($this->at('/cart/remove/'), ['line' => $id])->assertRedirect();
        $this->post($this->at('/cart/restore/'), ['undo' => session('cart_undo')])->assertRedirect();

        $page = $this->get($this->at('/cart/'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('~name="lines\[\]" value="'.preg_quote($id, '~').'"(?![^>]*checked)~', $page, 'it came back the way it left - not ticked');
    }

    public function test_a_token_is_spent_once_and_an_invented_one_puts_nothing_back(): void
    {
        [$id] = $this->rented();
        $this->post($this->at('/cart/remove/'), ['line' => $id])->assertRedirect();
        $undo = session('cart_undo');

        $this->post($this->at('/cart/restore/'), ['undo' => $undo])->assertRedirect();
        $this->assertCount(1, (array) session('prokat.cart'));

        // The same token again: nothing is added, and the page says so rather than pretending.
        $this->post($this->at('/cart/restore/'), ['undo' => $undo])->assertRedirect();
        $this->assertCount(1, (array) session('prokat.cart'), 'the same thing is not put back twice');
        $this->assertStringContainsString('Це вже не повернути', $this->get($this->at('/cart/'))->getContent());

        $this->post($this->at('/cart/restore/'), ['undo' => 'nothinglikeatoken'])->assertRedirect();
        $this->assertCount(1, (array) session('prokat.cart'));
    }

    public function test_a_piece_that_is_bought_can_be_put_back_too(): void
    {
        $variant = CatalogueProductVariant::query()->where('condition', 'new')->firstOrFail();
        $this->post($this->at('/cart/buy/'), ['variant' => (string) $variant->id, 'quantity' => '3'])->assertRedirect();
        $this->assertSame([$variant->id => 3], (array) session('prokat.sale'));

        $this->post($this->at('/cart/unbuy/'), ['piece' => $variant->id])->assertRedirect();
        $this->assertSame([], (array) session('prokat.sale'));

        $this->post($this->at('/cart/restore/'), ['undo' => session('cart_undo')])->assertRedirect();
        $this->assertSame([$variant->id => 3], (array) session('prokat.sale'), 'three of them went out and three came back');
    }

    public function test_a_script_is_given_the_token_in_the_answer(): void
    {
        [$id] = $this->rented();

        $this->postJson($this->at('/cart/remove/'), ['line' => $id])->assertOk()->assertJsonStructure(['undo']);
    }
}
