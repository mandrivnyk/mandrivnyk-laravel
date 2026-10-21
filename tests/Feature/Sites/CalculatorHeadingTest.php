<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-417: the heading of the calculator on the product page is the production word.
 *
 * Source of the values, measured in the legacy database on 2026-10-21: table `wa_app_settings`,
 * `app_id = 'shop.prokat'`, keys `message_calculator_title` ("Калькулятор прокату") and
 * `message_calculator_title_ru` ("Калькулятор аренды"). The subtitle is pinned beside it from the keys
 * `message_calculator_subtitle` and `message_calculator_subtitle_ru`, which P-390 carried over character
 * for character. Spelling is the production spelling: changing it is the owner's decision, in all places at once.
 * The heading was once replaced silently ("Розрахувати вартість прокату"); a deviation has to be named in ADR 0014.
 */
class CalculatorHeadingTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    public function test_the_heading_and_the_subtitle_on_the_product_page_are_the_production_texts_in_both_languages(): void
    {
        $product = $this->product('heading-tent');
        // The calculator is printed only for a product that has a tariff.
        RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 90, 'tier_count' => 1])->tiers()->create(['day' => 1, 'price' => 100]);

        $uk = $this->get($this->at('/product/heading-tent/'))->assertOk()->getContent();
        $ru = $this->get($this->at('/ru/product/heading-tent/'))->assertOk()->getContent();

        $this->assertStringContainsString('<h2>Калькулятор прокату</h2>', $uk);
        $this->assertStringContainsString('<p class="calculator__subtitle">Виберіть дати отримання та повернення</p>', $uk);
        $this->assertStringContainsString('<h2>Калькулятор аренды</h2>', $ru);
        $this->assertStringContainsString('<p class="calculator__subtitle">Выберите даты получения и возврата</p>', $ru);
    }

    public function test_the_language_files_carry_the_production_values(): void
    {
        $this->assertSame('Калькулятор прокату', trans('sites.calculator.title', [], 'uk'));
        $this->assertSame('Калькулятор аренды', trans('sites.calculator.title', [], 'ru'));
        $this->assertSame('Виберіть дати отримання та повернення', trans('sites.calculator.subtitle', [], 'uk'));
        $this->assertSame('Выберите даты получения и возврата', trans('sites.calculator.subtitle', [], 'ru'));
    }
}
