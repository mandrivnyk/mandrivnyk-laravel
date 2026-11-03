<?php

namespace Tests\Feature\Sites;

use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-507, the owner's decision of 26.10 on two screenshots: the product page lists what can be bought ONCE, under
 * the calculator, with one button - used pieces and new variants together. "Show everything that could be, but
 * what is not there cannot be chosen."
 *
 * The shape of the owner's own product (prokat-spalynika-siesta-regular-300): one used piece and eight new
 * variants, one of them held back by the price rule of P-483.
 */
class OneListOfWhatIsForSaleTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private function sleepingBag(): CatalogueProduct
    {
        $product = $this->product('p507-bag');
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 14]);
        for ($day = 1; $day <= 14; $day++) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => 2200, 'is_available' => true, 'sort' => 0]);
        foreach (range(1, 7) as $n) {
            $variant = CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 3088, 'is_available' => true, 'stock' => 4, 'sort' => $n]);
            $variant->translations()->create(['locale' => 'uk', 'name' => "Блискавка: {$n}"]);
        }
        // The eighth: cheaper than the used piece, so P-483 holds it back - the row stands, the price never prints.
        $cheap = CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 1234, 'is_available' => true, 'stock' => 4, 'sort' => 8]);
        $cheap->translations()->create(['locale' => 'uk', 'name' => 'Блискавка: L зліва, синій / сірий']);

        return $product;
    }

    private function page(string $slug = 'p507-bag'): string
    {
        return $this->get($this->at('/product/'.$slug.'/'))->assertOk()->getContent();
    }

    private function usedId(string $slug = 'p507-bag'): int
    {
        return (int) CatalogueProductVariant::query()->whereHas('product', fn ($q) => $q->where('slug', $slug))->where('condition', 'used')->firstOrFail()->id;
    }

    /** P-459 put tab radios on the page, so what belongs to the purchase list is counted inside its own form. */
    private function list(string $html): string
    {
        preg_match('~<form[^>]*class="sale-offers".*?</form>~s', $html, $m);

        return $m[0] ?? '';
    }

    public function test_the_page_lists_every_variant_once_under_the_calculator_with_one_button(): void
    {
        $this->sleepingBag();
        $page = $this->page();

        // the table of P-338 is gone, and there is exactly one list
        $this->assertStringNotContainsString('class="variants"', $page);
        $this->assertSame(1, substr_count($page, 'class="sale-offers"'));
        $this->assertSame(8, substr_count($page, 'type="radio" name="variant"'), 'one used piece and the seven new ones that can be bought; the eighth is held back by P-483 and no longer a row (P-570)');
        $this->assertSame(1, preg_match('~<form[^>]*class="sale-offers".*?</form>~s', $page, $form));
        $this->assertSame(1, substr_count($form[0], 'type="submit"'), 'one button in the block');

        // the ORDER is the claim, not the presence: a test that only asks "is the block there" would pass on the old page
        $this->assertLessThan(strpos($page, 'class="sale-offers"'), strpos($page, 'data-calculator'), 'the list stands under the calculator');
        // P-623: the rate TABLE went below the two columns with the owner's design, so it is no longer what
        // stands «above». What does is the price of a thing that is sold, where there is one; where there is
        // none the first block is the calculator, which prints the sum itself (P-508). The claim that stays
        // is the ORDER of the three - price, calculator, and the list of what can be bought last.
        $price = strpos($page, 'class="sale-price"');
        if ($price !== false) {
            $this->assertLessThan(strpos($page, 'data-calculator'), $price, 'the price stays above');
        }

        // the used row is told apart by a WORD, not only by a colour
        $this->assertStringContainsString('<span class="sale-offers__mark">Б/в</span>', $page);
        $this->assertStringContainsString('<span class="sale-offers__mark">Новий</span>', $page);
        $this->assertStringContainsString('is-used', $page);
    }

    public function test_a_new_variant_that_cannot_be_bought_is_not_a_row_and_its_held_back_price_is_nowhere(): void
    {
        $this->sleepingBag();
        $page = $this->page();

        // P-570 (owner 31.10): a new row stands only for what NewForSale offers. Before, it stood disabled with a word.
        $cheap = (int) CatalogueProductVariant::query()->where('price', 1234)->firstOrFail()->id;
        $this->assertStringNotContainsString('Блискавка: L зліва, синій / сірий', $page, 'the held-back variant is not a row');
        $this->assertStringNotContainsString('value="'.$cheap.'"', $page);
        $this->assertSame(0, substr_count($page, 'Зараз купити не можна'));
        $this->assertStringNotContainsString('1 234', $page, 'P-483 holds that price back, so the page never prints it');
        $this->assertDatabaseHas('catalogue_product_variants', ['id' => $cheap, 'price' => 1234]);

        // the default is the first AVAILABLE row - the used piece here - and never just the first row
        $this->assertStringContainsString('value="'.$this->usedId().'" required  checked', $page);
        $this->assertSame(1, substr_count($this->list($page), 'checked'), 'exactly one row of the list is checked');
    }

    public function test_with_nothing_available_the_list_stands_and_the_button_does_not(): void
    {
        $product = $this->product('p507-sold');
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => 2200, 'is_available' => false, 'sort' => 0]);
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 3088, 'is_available' => true, 'stock' => 0, 'sort' => 1]);

        $page = $this->page('p507-sold');

        $this->assertSame(1, substr_count($page, 'class="sale-offers"'), 'the list is there');
        $this->assertSame(1, substr_count($page, 'type="radio" name="variant"'), 'the used piece stands (disabled); the new one with stock 0 is no row (P-570)');
        $this->assertStringNotContainsString('type="submit"', $this->list($page), 'a button that always refuses is worse than none');
        $this->assertStringNotContainsString('checked', $this->list($page));
    }

    public function test_the_three_refusals_of_the_one_door_are_three_different_sentences(): void
    {
        $product = $this->sleepingBag();
        $cheap = (int) CatalogueProductVariant::query()->where('price', 1234)->firstOrFail()->id;

        // a NEW variant the page shows but does not offer
        $this->post($this->at('/cart/buy/'), ['variant' => (string) $cheap])->assertStatus(303);
        $cart = $this->get($this->at('/cart/'))->getContent();
        $this->assertStringContainsString('cart__empty', $cart, 'nothing was put in');
        $this->assertStringContainsString('Це нове зараз купити не можна', $cart);

        // a USED piece a live sale line holds - somebody else's open order, as UsedForSale::held() reads it
        $used = $this->usedId();
        $client = Client::create(['name' => 'Інший', 'source_site' => 'prokat']);
        $order = Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => 'request', 'channel' => 'site',
            'currency' => 'UAH', 'total_amount' => '2200', 'discount_amount' => '0', 'shipping_amount' => '0',
        ]);
        OrderItem::create([
            'order_id' => $order->id, 'catalogue_product_id' => $product->id, 'catalogue_product_variant_id' => $used,
            'kind' => OrderItemKind::Sale, 'name_snapshot' => 'x', 'unit_price' => 2200, 'quantity' => 1, 'total_price' => 2200,
        ]);
        $this->post($this->at('/cart/buy/'), ['variant' => (string) $used])->assertStatus(303);
        $cart = $this->get($this->at('/cart/'))->getContent();
        $this->assertStringContainsString('Цю річ уже замовив хтось інший', $cart);
        $this->assertStringNotContainsString('Це нове зараз купити не можна', $cart, 'two different events, two different sentences');

        // an id of no variant of this page at all - the branch that used to blame the dates
        $this->post($this->at('/cart/buy/'), ['variant' => '999999'])->assertStatus(303);
        $cart = $this->get($this->at('/cart/'))->getContent();
        $this->assertStringContainsString('Такої речі тут немає', $cart);
        $this->assertStringNotContainsString('Перевірте дати й кількість', $cart, 'this request carries neither dates nor a quantity');

        // and the dates sentence is untouched where it is true
        app()->setLocale('uk');
        $this->assertSame('Перевірте дати й кількість.', __('sites.cart.invalid'));
        $this->assertSame('Проверьте даты и количество.', __('sites.cart.invalid', [], 'ru'));
        $this->post($this->at('/cart/add/'), ['product' => 'p507-bag', 'from' => '2031-03-10', 'to' => '2031-03-04', 'quantity' => 1]);
        $this->assertStringContainsString('Перевірте дати й кількість.', $this->get($this->at('/cart/'))->getContent());
    }
}
