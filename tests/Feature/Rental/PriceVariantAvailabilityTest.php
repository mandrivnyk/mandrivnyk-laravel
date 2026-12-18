<?php

namespace Tests\Feature\Rental;

use App\Modules\Rental\Catalogue\VariantPriceImpact;
use App\Modules\Rental\Deposit\ProductDeposit;
use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalShopSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesDepositFixtures;
use Tests\TestCase;

/**
 * docs/tasks/P-163-price-ignores-availability.md: an unavailable variant gives
 * no price, as in legacy (`shopProkatPurchaseOfferPolicy` line 35). Dev has
 * zero unavailable variants (measured 2026-10-09), so only fixtures can prove it.
 * The accessor, the sort subquery and the deposit base must agree on every case.
 */
class PriceVariantAvailabilityTest extends TestCase
{
    use MakesDepositFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: the words come from `__()` now, and a test that builds the panel or calls the class
        // directly never passes `SetAdminLocale`, so `app.locale` - `en` - would answer. Over HTTP the
        // panel pins the user's language, defaulting to `locales.default` (P-671/P-672); same pin here.
        app()->setLocale((string) config('locales.default'));
    }

    /**
     * @param  list<array{string, ?float, bool}>  $variants  [condition, price, available]
     */
    private function product(string $slug, array $variants): CatalogueProduct
    {
        $product = $this->depositProduct($slug);
        $sort = 0;
        foreach ($variants as [$condition, $price, $available]) {
            CatalogueProductVariant::create([
                'catalogue_product_id' => $product->id,
                'condition' => $condition === 'used' ? VariantCondition::Used : VariantCondition::New,
                'price' => $price, 'is_available' => $available, 'sort' => ++$sort,
            ]);
        }

        return $product->fresh()->load('variants');
    }

    private function sorted(CatalogueProduct $product): ?float
    {
        $price = CatalogueProduct::query()->whereKey($product->id)
            ->addSelect(['sort_price' => CatalogueProduct::priceSortSubquery()])->first()->sort_price;

        return $price === null ? null : (float) $price;
    }

    private function accessor(CatalogueProduct $product): ?float
    {
        return $product->price === null ? null : (float) $product->price;
    }

    /** @return array<string, array{list<array{string, ?float, bool}>, ?float, ?float}> variants, price, deposit base */
    public static function cases(): array
    {
        return [
            'unavailable used is skipped, the next used one is taken' => [[['used', 3000, false], ['used', 3500, true], ['new', 9000, true]], 3500.0, 3500.0],
            'only used is unavailable: falls back to the available new' => [[['used', 3000, false], ['new', 9000, true]], 9000.0, 9000.0],
            'unavailable new is skipped for the next new' => [[['new', 5000, false], ['new', 6000, true]], 6000.0, 6000.0],
            'everything unavailable: no price at all' => [[['used', 3000, false], ['new', 9000, false]], null, null],
            'available used still wins over a cheaper new' => [[['new', 100, true], ['used', 3000, true]], 3000.0, 3000.0],
            'a lone available unpriced used does not fall through (ADR 0023)' => [[['used', null, true], ['new', 700, true]], null, 700.0],
        ];
    }

    #[DataProvider('cases')]
    public function test_accessor_sort_subquery_and_deposit_base_agree(array $variants, ?float $price, ?float $deposit): void
    {
        $product = $this->product('p', $variants);

        $this->assertSame($price, $this->accessor($product), 'accessor');
        $this->assertSame($price, $this->sorted($product), 'sort subquery');
        $this->assertSame($deposit, ProductDeposit::for($product, RentalShopSetting::current()->depositRule())->unit, 'deposit base');
    }

    public function test_availability_does_not_reclassify_the_variant(): void
    {
        $product = $this->product('c', [['used', 3000, false]]);

        $this->assertSame(VariantCondition::Used, $product->variants->first()->condition);
        $this->assertNull($product->price);
        $this->assertNull($product->used_price);
    }

    public function test_the_preview_does_not_make_a_variant_available_by_editing_it(): void
    {
        $product = $this->product('v', [['used', 3000, false], ['new', 9000, true]]);
        $editing = $product->variants->first();

        $sentence = VariantPriceImpact::previewSentence($product, $editing, ['condition' => 'used', 'price' => 2000, 'sort' => 1]);

        $this->assertStringContainsString('Ціна й артикул товару не зміняться', $sentence, 'the unavailable used variant gave no price before, and gives none after');
    }
}
