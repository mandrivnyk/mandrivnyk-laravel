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

        $this->assertStringContainsString('АБО Водійські права + 1 850 грн АБО Закордонний паспорт (біометричний) + 1 850 грн АБО Посвідка на проживання + 1 850 грн</p>', $uk);
        $this->assertStringContainsString('ИЛИ Водительские права + 1 850 грн ИЛИ Загранпаспорт (биометрический) + 1 850 грн ИЛИ Посвідка на проживання + 1 850 грн</p>', $ru);
        $this->assertStringContainsString('data-documents="[&quot;Водительские права&quot;,&quot;Загранпаспорт (биометрический)&quot;,&quot;Посвідка на проживання&quot;]"', $ru);
        $this->assertStringContainsString('data-documents="[&quot;Водійські права&quot;', $uk);
        $this->assertSame(['Водійські права', 'Закордонний паспорт (біометричний)', 'Посвідка на проживання'], RentalShopSetting::current()->fresh()->deposit_documents, 'the settings are not rewritten');
    }
}
