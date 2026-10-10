<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Deposit\ProductDeposit;
use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Filament\Pages\RentalCatalogue;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\CatalogueProductResource;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\EditCatalogueProduct;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\ListCatalogueProducts;
use App\Modules\Rental\Filament\Support\ProductPriceColumn;
use App\Modules\Rental\Filament\Support\ProductReadinessColumn;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-192-hand-made-product-has-no-price.md: a product with no variant
 * is not fit for use (no price, no article, no deposit base), and the lists say
 * so in words. The two lacks, "no variant" and "no tariff", are told apart.
 * Every text assertion goes through a real request.
 */
class ProductReadinessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->staff()->create());
    }

    /** @return array<string, string> screen name => URL */
    private function screens(): array
    {
        return [
            'Товари' => CatalogueProductResource::getUrl('index'),
            'Каталог' => RentalCatalogue::getUrl(),
        ];
    }

    private function product(string $slug, bool $variant, bool $tariff, ?string $price = '3800'): CatalogueProduct
    {
        $product = CatalogueProduct::create(['slug' => $slug, 'is_rentable' => true, 'servicing_days' => 1]);
        if ($variant) {
            CatalogueProductVariant::create([
                'catalogue_product_id' => $product->id, 'condition' => VariantCondition::Used, 'price' => $price,
            ]);
        }
        if ($tariff) {
            RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 100, 'tier_count' => 14]);
        }

        return $product;
    }

    public function test_both_lists_flag_a_product_without_a_variant_and_a_product_without_a_tariff_apart(): void
    {
        $this->product('bare', variant: false, tariff: true);
        $this->product('no-tariff', variant: true, tariff: false);
        $this->product('complete', variant: true, tariff: true);

        foreach ($this->screens() as $screen => $url) {
            $html = $this->get($url)->assertOk()->getContent();

            $this->assertSame(1, substr_count($html, ProductReadinessColumn::NO_VARIANT), "{$screen}: exactly the bare product says it has no variant");
            $this->assertSame(1, substr_count($html, ProductReadinessColumn::NO_TARIFF), "{$screen}: exactly the tariff-less product says it has no tariff");
        }
    }

    public function test_a_product_lacking_both_says_both_and_a_complete_one_says_nothing(): void
    {
        $this->product('bare-and-no-tariff', variant: false, tariff: false);

        $html = $this->get(CatalogueProductResource::getUrl('index'))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, ProductReadinessColumn::NO_VARIANT));
        $this->assertSame(1, substr_count($html, ProductReadinessColumn::NO_TARIFF));

        $complete = $this->product('complete-alone', variant: true, tariff: true)->load('variants', 'tariff');
        $this->assertSame([], ProductReadinessColumn::lacks($complete));
    }

    public function test_the_filter_keeps_only_the_products_with_the_chosen_lack(): void
    {
        $bare = $this->product('bare', variant: false, tariff: true);
        $noTariff = $this->product('no-tariff', variant: true, tariff: false);
        $complete = $this->product('complete', variant: true, tariff: true);

        Livewire::test(ListCatalogueProducts::class)
            ->filterTable('readiness', 'no_variant')
            ->assertCanSeeTableRecords([$bare])
            ->assertCanNotSeeTableRecords([$noTariff, $complete]);

        Livewire::test(ListCatalogueProducts::class)
            ->filterTable('readiness', 'no_tariff')
            ->assertCanSeeTableRecords([$noTariff])
            ->assertCanNotSeeTableRecords([$bare, $complete]);
    }

    public function test_an_empty_price_is_never_shown_as_zero(): void
    {
        $this->product('bare', variant: false, tariff: true);
        $this->product('unpriced', variant: true, tariff: true, price: null);

        foreach ($this->screens() as $screen => $url) {
            $html = $this->get($url)->assertOk()->getContent();

            $this->assertStringContainsString(e(ProductPriceColumn::EMPTY_TEXT), $html, "{$screen}: the empty price says it is unknown");
            $this->assertDoesNotMatchRegularExpression('/(?<![\d ])0\s*грн/u', $html, "{$screen}: no zero in place of the missing price");
        }

        $this->assertNull(CatalogueProduct::query()->with('variants')->where('slug', 'bare')->first()->price);
        $this->assertNull(CatalogueProduct::query()->with('variants')->where('slug', 'unpriced')->first()->price);
    }

    public function test_the_list_query_count_does_not_grow_with_the_products(): void
    {
        foreach (range(1, 3) as $i) {
            $this->product("few-{$i}", variant: $i % 2 === 0, tariff: $i % 2 === 1);
        }
        $count = function (string $url): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get($url)->assertOk();

            return count(DB::getQueryLog());
        };
        $few = $count(CatalogueProductResource::getUrl('index'));

        foreach (range(1, 12) as $i) {
            $this->product("many-{$i}", variant: $i % 2 === 0, tariff: $i % 3 === 0);
        }
        $many = $count(CatalogueProductResource::getUrl('index'));

        $this->assertSame($few, $many, 'readiness reads variants and tariff by eager load, not per row');
    }

    /** P-149 through the card: the first used variant made by hand gives the deposit its base. */
    public function test_a_used_variant_made_on_the_card_gives_the_product_a_price_and_a_deposit_base(): void
    {
        $product = $this->product('hand-made', variant: false, tariff: true);
        $rule = RentalShopSetting::current()->depositRule();

        $before = $product->fresh()->load('variants');
        $this->assertNull($before->price);
        $this->assertSame(ProductDeposit::SOURCE_NONE, ProductDeposit::for($before, $rule)->source);
        $this->assertNull(ProductDeposit::for($before, $rule)->unit, 'unknown, not 0');

        Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()])
            ->callAction('createVariant', data: ['condition' => 'used', 'names' => ['uk' => 'Б/в'], 'price' => 3800, 'sort' => 0])
            ->assertHasNoFormErrors();

        $after = $product->fresh()->load('variants');
        $this->assertSame('3800.00', $after->price);
        $deposit = ProductDeposit::for($after, $rule);
        $this->assertSame(ProductDeposit::SOURCE_USED, $deposit->source);
        $this->assertSame(3800.0, $deposit->unit);
        $this->assertSame(1900.0, $rule->withDocument($deposit->unit));

        $html = $this->get(CatalogueProductResource::getUrl('index'))->assertOk()->getContent();
        $this->assertStringNotContainsString(ProductReadinessColumn::NO_VARIANT, $html, 'after the variant is made the product is no longer flagged');
        $this->assertStringContainsString('3 800 грн', $html);
    }
}
