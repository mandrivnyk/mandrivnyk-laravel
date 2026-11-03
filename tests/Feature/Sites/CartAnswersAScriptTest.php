<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Sites\Cart\CartAnswer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * ADR 0039 / P-593: the storefront answers a SCRIPT in JSON and a plain form exactly as before.
 *
 * Both branches are held here, because the point of the decision is that there is one address and two answers -
 * the moment the form branch changes, a visitor without JavaScript loses the cart, and nothing on a screen would
 * say so.
 *
 * The last test is the one that will go red for a reason nobody intended: the refusal sentences the script shows
 * are the cart page's own lines, and that pairing is a silent dependency (the same shape as P-586's reader and
 * writer). It is asked by rendering the page with each flag and reading the sentence off it.
 */
class CartAnswersAScriptTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['p593-tent' => 100, 'p593-bag' => 40] as $slug => $step) {
            $product = $this->product($slug);
            $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 90, 'tier_count' => 14]);
            for ($day = 1; $day <= 14; $day++) {
                $tariff->tiers()->create(['day' => $day, 'price' => $step * $day]);
            }
            CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => '12182', 'is_available' => true, 'sort' => 0]);
        }
    }

    private function asAScript(array $payload, string $path = '/cart/add/'): TestResponse
    {
        return $this->postJson($this->at($path), $payload);
    }

    private function asAForm(array $payload, string $path = '/cart/add/'): TestResponse
    {
        return $this->post($this->at($path), $payload);
    }

    private const GOOD = ['product' => 'p593-tent', 'from' => '2031-07-12', 'to' => '2031-07-15', 'quantity' => 1];

    public function test_a_script_is_answered_with_the_carts_own_numbers_and_stays_where_it_is(): void
    {
        $answer = $this->asAScript(self::GOOD)->assertOk();

        $answer->assertJsonPath('added', true);
        $answer->assertJsonPath('cart.count', 1);
        $answer->assertJsonPath('refusal', null);
        $answer->assertJsonPath('toast', 'Спорядження додано в кошик для оформлення оренди.');
        $this->assertSame('300 грн', $answer->json('cart.sum_text'), 'the sum is written as the storefront writes it');

        // A second thing: the numbers grow, and they are the cart's, not a tally kept here.
        $second = $this->asAScript(['product' => 'p593-bag', 'from' => '2031-07-12', 'to' => '2031-07-15', 'quantity' => 1])->assertOk();
        $second->assertJsonPath('cart.count', 2);

        // And the page itself says the same two numbers - in the header and in the bar.
        $html = $this->get($this->at('/cart/'))->assertOk()->getContent();
        $this->assertStringContainsString('Кошик (2) на суму '.$second->json('cart.sum_text'), $html);
        $this->assertStringContainsString('<span class="bottom-bar__sum" data-bar-sum>'.$second->json('cart.sum_text').'</span>', $html);
    }

    public function test_a_plain_form_is_still_answered_with_the_redirect_it_always_was(): void
    {
        $this->asAForm(self::GOOD)->assertRedirect($this->at('/cart/'))->assertStatus(303);

        // The line went in by the old road too.
        $this->assertStringContainsString('Кошик (1)', $this->get($this->at('/cart/'))->getContent());
    }

    public function test_the_signal_is_the_first_type_the_request_accepts_and_nothing_else(): void
    {
        // A browser posting a form says text/html first, whatever else it will take.
        $browser = $this->post($this->at('/cart/add/'), self::GOOD, ['Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,application/json;q=0.8']);
        $browser->assertStatus(303);

        $script = $this->post($this->at('/cart/add/'), self::GOOD, ['Accept' => 'application/json']);
        $script->assertOk()->assertJsonPath('added', true);

        $this->assertSame('application/json', CartAnswer::SIGNAL);
    }

    public function test_a_refusal_travels_in_the_json_instead_of_a_flash_and_nothing_goes_in(): void
    {
        $this->product('p593-sold', published: true)->update(['is_rentable' => false]);

        $answer = $this->asAScript(['product' => 'p593-sold', 'from' => '2031-07-12', 'to' => '2031-07-15', 'quantity' => 1])->assertOk();

        $answer->assertJsonPath('added', false);
        $answer->assertJsonPath('refusal.flag', 'cart_not_rentable');
        $answer->assertJsonPath('toast', null);
        $answer->assertJsonPath('cart.count', 0);
        $this->assertNotEmpty($answer->json('refusal.text'));

        // And the sentence is NOT left in the session: a visitor who stays on the page must not meet last
        // minute's refusal the next time he opens the cart.
        $this->assertFalse($this->app['session.store']->has('cart_not_rentable'));
        $this->assertStringNotContainsString($answer->json('refusal.text'), $this->get($this->at('/cart/'))->getContent());
    }

    public function test_the_same_refusal_by_a_form_is_flashed_and_printed_as_before(): void
    {
        $this->product('p593-sold2', published: true)->update(['is_rentable' => false]);

        $this->asAForm(['product' => 'p593-sold2', 'from' => '2031-07-12', 'to' => '2031-07-15', 'quantity' => 1])
            ->assertStatus(303)
            ->assertSessionHas('cart_not_rentable', true);
    }

    /** P-387/P-454: a line whose dates were moved goes IN, and the sentence about it travels as a note, not a refusal. */
    public function test_moved_dates_are_a_note_beside_a_line_that_went_in(): void
    {
        $answer = $this->asAScript(['product' => 'p593-tent', 'from' => '2020-01-02', 'to' => '2020-01-05', 'quantity' => 1])->assertOk();

        $answer->assertJsonPath('added', true);
        $answer->assertJsonPath('refusal', null);
        $this->assertSame('cart_dates_corrected', $answer->json('note.flag'));
        $this->assertNotEmpty($answer->json('note.text'));
        $answer->assertJsonPath('cart.count', 1);
    }

    /** P-507: buying answers the same way, with its own sentence - a thing bought is not a thing rented. */
    public function test_buying_answers_a_script_too(): void
    {
        $product = $this->product('p593-buy');
        $variant = CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => '2500', 'is_available' => true, 'sort' => 0]);

        $this->asAScript(['variant' => (string) $variant->id], '/cart/buy/')->assertOk()
            ->assertJsonPath('added', true)
            ->assertJsonPath('toast', 'Товар додано в кошик.')
            ->assertJsonPath('cart.count', 1);

        $this->asAScript(['variant' => '9999999'], '/cart/buy/')->assertOk()
            ->assertJsonPath('added', false)
            ->assertJsonPath('refusal.flag', 'cart_no_such_piece');
    }

    /**
     * The circular guard. Every sentence the script shows is a line the CART PAGE prints for the same flag - read
     * off the page itself, not copied here. Reword the page and this goes red, instead of the script quietly
     * saying something the page no longer says.
     */
    public function test_every_sentence_the_script_shows_is_the_sentence_the_page_prints(): void
    {
        $flags = [
            'cart_invalid' => true,
            'cart_not_rentable' => true,
            'cart_variant_needed' => true,
            'cart_no_such_piece' => true,
            'cart_sale_taken' => true,
            'cart_new_taken' => true,
            'cart_quantity_invalid' => true,
            'cart_dates_refused' => 'weekend_rejected',
            'cart_dates_corrected' => 'schedule',
        ];

        // In BOTH languages, and the locale is named rather than assumed: the application's own default is `en`,
        // which has no words at all - the storefront's language is put on by its middleware, per request.
        foreach (['uk' => '', 'ru' => '/ru'] as $locale => $prefix) {
            foreach ($flags as $flag => $value) {
                $html = $this->withSession([$flag => $value])->get($this->at($prefix.'/cart/'))->assertOk()->getContent();
                preg_match_all('~<p class="cart__[a-z-]+"[^>]*>([^<]+)</p>~', $html, $printed);

                app()->setLocale($locale);
                $sentence = CartAnswer::sentence($flag, $value);

                $this->assertNotNull($sentence, "{$flag} has no sentence");
                $this->assertStringNotContainsString('sites.', (string) $sentence, "{$flag} in {$locale}: the key did not resolve to a sentence");
                $this->assertContains($sentence, array_map('trim', $printed[1]), "{$flag} in {$locale}: the script would say what the page does not");
                $this->assertSame($flag !== 'cart_dates_corrected', CartAnswer::isRefusal($flag), "{$flag} is on the wrong side of «it went in»");
            }
        }
    }

    /**
     * P-612: a removal answers a script with what is LEFT, and a plain form exactly as it did before the card.
     *
     * Both branches again, and for the same reason as the rest of this file: the moment the form branch stops
     * being a 303 to the cart, a visitor without JavaScript cannot take anything out, and the screen says
     * nothing about it.
     */
    public function test_a_removal_answers_a_script_with_what_is_left(): void
    {
        $this->asAScript(self::GOOD)->assertOk();
        $this->asAScript(['product' => 'p593-bag', 'from' => '2031-07-12', 'to' => '2031-07-15', 'quantity' => 1])->assertOk();

        $lines = array_keys(session('prokat.cart', []));
        $this->assertCount(2, $lines);

        $answer = $this->asAScript(['line' => $lines[0]], '/cart/remove/')->assertOk();
        $answer->assertJsonPath('ok', true);
        $answer->assertJsonPath('empty', false);
        $answer->assertJsonPath('cart.count', 1);
        // The count of what the next order takes is the SERVER's, because the choice lives in the session.
        $answer->assertJsonPath('takes', 1);
        // The deposit comes back as the sentence the page prints, never as a number for a script to format.
        $this->assertStringContainsString('deposit', (string) $answer->json('totals.deposit'));
        $this->assertCount(1, session('prokat.cart', []));

        $last = $this->asAScript(['line' => $lines[1]], '/cart/remove/')->assertOk();
        $last->assertJsonPath('empty', true);
        $last->assertJsonPath('takes', 0);
        $last->assertJsonPath('cart.count', 0);
        $this->assertSame([], session('prokat.cart', []));
    }

    public function test_a_removal_by_a_plain_form_is_the_redirect_it_always_was(): void
    {
        $this->asAScript(self::GOOD)->assertOk();
        $lines = array_keys(session('prokat.cart', []));

        $this->asAForm(['line' => $lines[0]], '/cart/remove/')
            ->assertStatus(303)
            ->assertRedirectContains('/cart');
        $this->assertSame([], session('prokat.cart', []));
    }

    /** P-612: the purchase half answers the same way, because to a visitor the two halves are one list. */
    public function test_unbuying_a_piece_answers_a_script_too(): void
    {
        // A USED piece: a new one is bought only where there is stock (P-483), and these variants are the
        // deposit's, which carry none.
        $piece = CatalogueProductVariant::create([
            'catalogue_product_id' => CatalogueProduct::query()->where('slug', 'p593-bag')->firstOrFail()->id,
            'condition' => 'used', 'price' => 3000, 'is_available' => true, 'sort' => 1,
        ]);

        // The id goes as a STRING, as a form sends it and as `buy` requires (it refuses anything that is not
        // a string of digits); `postJson` would otherwise send a number and be answered «no such piece».
        $this->asAScript(['variant' => (string) $piece->id], '/cart/buy/')->assertJsonPath('added', true);
        // P-614: the session holds variant id => quantity now, so the IDS are the keys.
        $this->assertSame([$piece->id], array_keys(session('prokat.sale', [])));

        $answer = $this->asAScript(['piece' => $piece->id], '/cart/unbuy/')->assertOk();
        $answer->assertJsonPath('ok', true);
        $answer->assertJsonPath('empty', true);
        $answer->assertJsonPath('takes', 0);
        $this->assertSame([], session('prokat.sale', []));

        $this->asAScript(['variant' => (string) $piece->id], '/cart/buy/')->assertJsonPath('added', true);
        $this->asAForm(['piece' => $piece->id], '/cart/unbuy/')->assertStatus(303)->assertRedirectContains('/cart');
        $this->assertSame([], session('prokat.sale', []));
    }
}
