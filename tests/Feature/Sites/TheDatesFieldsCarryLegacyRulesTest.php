<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Sites\Support\RentalDates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-569: the two date fields of the calculator carry the rules legacy gave them (prokat-v2.js:273 `from.min`, :290 `to.min`),
 * so a browser can judge a pair on its own - `cart-add.js` already asks it (`reportValidity()`, P-536). This reads the markup the
 * server really sends, over HTTP. What the script does with it afterwards (the return's `min` following the pickup, the disabled
 * button) is a browser's business: tests/Browser/TheReturnCannotPrecedeThePickupTest.php.
 *
 * The sentence is legacy's, word for word: prokat-v2.js:131 (uk) and lib/config/messages.php:10 (uk and ru). It lives in its OWN key:
 * `sites.calculator.invalid` is the 422 of a validator that judges the quantity and the date format as well, and it stays as it was.
 */
class TheDatesFieldsCarryLegacyRulesTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private function rentable(string $slug): void
    {
        $product = $this->product($slug);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 2]);
        $tariff->tiers()->create(['day' => 1, 'price' => 100]);
        $tariff->tiers()->create(['day' => 2, 'price' => 150]);
    }

    private function fieldTag(string $html, string $name): string
    {
        $this->assertSame(1, preg_match('~<input[^>]*type="date"[^>]*name="'.$name.'"[^>]*>~', $html, $m), "the {$name} field is on the page");

        return $m[0];
    }

    public function test_both_fields_start_at_the_earliest_day_the_page_itself_names(): void
    {
        $this->rentable('legacy-rules-tent');
        $html = $this->get($this->at('/product/legacy-rules-tent/'))->assertOk()->getContent();

        $earliest = RentalDates::earliest();
        $this->assertStringContainsString('data-earliest="'.$earliest.'"', $html);
        $this->assertStringContainsString('min="'.$earliest.'"', $this->fieldTag($html, 'from'));
        $this->assertStringContainsString('min="'.$earliest.'"', $this->fieldTag($html, 'to'));
    }

    public function test_the_sentence_for_a_return_before_the_pickup_is_legacys_in_both_languages_and_the_old_key_is_untouched(): void
    {
        $this->assertSame('Дата повернення не може бути раніше дати отримання.', trans('sites.calculator.return_before_pickup', [], 'uk'));
        $this->assertSame('Дата возврата не может быть раньше даты получения.', trans('sites.calculator.return_before_pickup', [], 'ru'));
        $this->assertSame('Перевірте дати й кількість.', trans('sites.calculator.invalid', [], 'uk'));
        $this->assertSame('Проверьте даты и количество.', trans('sites.calculator.invalid', [], 'ru'));

        $this->rentable('legacy-rules-bag');
        $html = $this->get($this->at('/product/legacy-rules-bag/'))->assertOk()->getContent();
        $this->assertStringContainsString('data-text-return-before-pickup="Дата повернення не може бути раніше дати отримання."', $html);
        $this->assertStringContainsString('data-text-invalid="Перевірте дати й кількість."', $html);
    }
}
