<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Sites\Catalogue\DepositNames;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-471: the stored documents and forms are Ukrainian; a Russian page reads them in Russian (product page, the
 * calculator's data), the Ukrainian page is untouched, and a text the dictionary lacks is printed as stored.
 */
class DepositNamesTest extends TestCase
{
    /** The deposit as the page prints it, words only (P-508: that is the calculator's plate now). */
    private function plate(string $html): string
    {
        preg_match('~<p class="[^"]*deposit[^"]*">(.*?)</p>~s', $html, $m);

        return trim(preg_replace('/\s+/u', ' ', strip_tags($m[1] ?? '')));
    }

    use CreatesStorefrontRecords;
    use RefreshDatabase;

    public function test_the_dictionary_reads_stored_text_by_locale_and_leaves_unknown_text_as_it_is(): void
    {
        app()->setLocale('ru');
        $this->assertSame('Водительские права', DepositNames::of('Водійські права'));
        $this->assertSame('Перевод на счёт', DepositNames::of('Переказ на рахунок'));
        $this->assertSame('Посвідка на проживання', DepositNames::of('Посвідка на проживання'), 'a third document is printed as stored');
        $this->assertSame(['Наличные', 'Х'], DepositNames::all(['Готівка', 'Х']));

        app()->setLocale('uk');
        $this->assertSame('Водійські права', DepositNames::of('Водійські права'));
    }

    public function test_the_product_page_and_the_calculator_name_the_documents_in_the_language_of_the_page(): void
    {
        RentalShopSetting::current()->update(['deposit_documents' => ['Водійські права', 'Закордонний паспорт (біометричний)', 'Посвідка на проживання']]);
        $product = $this->product('p471');
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => '3700.00', 'article' => null, 'is_available' => true, 'sort' => 0]);

        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 40, 'tier_count' => 2]);
        foreach ([1 => 100, 2 => 150] as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }

        $uk = $this->get($this->at('/product/p471/'))->assertOk()->getContent();
        $ru = $this->get($this->at('/ru/product/p471/'))->assertOk()->getContent();

        // P-508: the plate of the calculator holds them now - the words are the claim, the markup is its business.
        $this->assertSame('Застава: 3 700 грн АБО вод. посв. + 1 850 грн АБО закорд. паспорт (біом.) + 1 850 грн АБО Посвідка на проживання + 1 850 грн', $this->plate($uk));
        $this->assertSame('Залог: 3 700 грн ИЛИ вод. права + 1 850 грн ИЛИ загр. паспорт (биом.) + 1 850 грн ИЛИ Посвідка на проживання + 1 850 грн', $this->plate($ru));
        // P-492: the calculator carries no document list any more - the answer brings the words ready, so the
        // names cannot drift between the page and the script. The claim of P-471 is held by the printed text above.
        $this->assertStringNotContainsString('data-documents', $uk);
        $this->assertStringNotContainsString('data-documents', $ru);
        $this->assertSame(['Водійські права', 'Закордонний паспорт (біометричний)', 'Посвідка на проживання'], RentalShopSetting::current()->fresh()->deposit_documents, 'the settings are not rewritten');
    }
}
