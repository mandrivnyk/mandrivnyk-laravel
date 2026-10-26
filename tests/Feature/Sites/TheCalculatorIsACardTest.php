<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-508 (the owner's mock-up of 26.10): the rental block is one card - a tinted head, the fields, a stepper, a
 * price panel with a badge of the billed days, the deposit plate, and a button across the whole width. The
 * structure is the mock-up's; the colours are this site's, which the owner confirmed the same day.
 *
 * The card's own find is here too: the deposit used to be printed TWICE on a product page - a line above the
 * calculator (P-450) and a row inside its result - word for word, both at once on the owner's screenshot. Now it
 * is one, it stands before the calculator has answered, and the script updates it.
 */
class TheCalculatorIsACardTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private function priced(string $slug = 'p508'): string
    {
        $product = $this->product($slug);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 14]);
        for ($day = 1; $day <= 14; $day++) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => 3700, 'is_available' => true, 'sort' => 0]);

        return $this->get($this->at('/product/'.$slug.'/'))->assertOk()->getContent();
    }

    public function test_the_block_is_a_card_with_a_head_a_price_panel_a_deposit_plate_and_a_wide_button(): void
    {
        $html = $this->priced();

        foreach (['calculator__head', 'calculator__dates', 'calculator__stepper', 'calculator__price',
            'calculator__price-label', 'calculator__price-sum', 'calculator__days', 'calculator__unit',
            'calculator__deposit', 'calculator__submit'] as $part) {
            $this->assertStringContainsString($part, $html, $part);
        }

        // the stepper is an ADDITION: the field stays a number field, reachable from a keyboard
        $this->assertStringContainsString('<input type="number" name="quantity" min="1" step="1" value="1" required>', $html);
        $this->assertSame(2, substr_count($html, 'class="calculator__step"'), 'minus and plus');
        $this->assertStringContainsString('type="button"', $html, 'and they are buttons, not submits');

        // the per-unit line is in the markup and starts hidden: the owner's decision is "only above one thing"
        $this->assertMatchesRegularExpression('~data-calculator-unit-row hidden~', $html);
    }

    public function test_the_deposit_is_printed_once_and_stands_before_the_calculator_has_answered(): void
    {
        $html = $this->priced();

        // ONE deposit on the page - this is the test that fails on the old code, where there were two
        $this->assertSame(1, preg_match_all('~<p class="[^"]*deposit[^"]*">~', $html), 'one deposit on the page');

        // and it says its words already, with no answer from the calculator
        preg_match('~<p class="[^"]*deposit[^"]*">(.*?)</p>~s', $html, $plate);
        $this->assertSame(
            'Застава: 3 700 грн АБО вод. посв. + 1 850 грн АБО закорд. паспорт (біом.) + 1 850 грн',
            trim(preg_replace('/\s+/u', ' ', strip_tags($plate[1]))),
            'the plate carries the deposit of one unit from the start'
        );
        // the nodes the script writes into are there, so the answer updates this very line and prints no second one
        $this->assertStringContainsString('data-calculator-deposit', $html);
        $this->assertStringContainsString('data-calculator-deposit-docs', $html);
    }

    public function test_the_button_says_what_it_does_in_both_languages_and_no_key_was_left_an_orphan(): void
    {
        $this->assertStringContainsString('>Взяти в оренду</button>', $this->priced());
        $this->assertStringContainsString('>Взять в аренду</button>', $this->get($this->at('/ru/product/p508/'))->assertOk()->getContent());

        // `sites.cart.add` was the calculator's word and nothing else used it, so it is gone, not left behind
        app()->setLocale('uk');
        $this->assertSame('sites.cart.add', __('sites.cart.add'));
        $this->assertSame('Менше', __('sites.calculator.less'));
        $this->assertSame('Більше', __('sites.calculator.more'));
    }

    public function test_the_answer_carries_the_days_in_words_and_no_number_of_the_park(): void
    {
        $this->priced();

        $answer = $this->postJson($this->at('/product/p508/calculate/'), ['from' => '2031-03-04', 'to' => '2031-03-09', 'quantity' => 2])->assertOk()->json();

        $this->assertSame(6, $answer['days'], '04.03 to 09.03 is six billed days by this tariff');
        $this->assertSame('за 6 днів', $answer['days_text'], 'P-474: the unit is in the words, and the words are made on the server');
        $this->assertArrayNotHasKey('available', $answer);
        $this->assertArrayNotHasKey('stock', $answer, 'ADR 0010: nothing of the park, by name or by badge');
    }
}
