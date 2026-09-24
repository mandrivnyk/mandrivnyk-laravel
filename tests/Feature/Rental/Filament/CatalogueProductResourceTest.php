<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\CreateCatalogueProduct;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\EditCatalogueProduct;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\ListCatalogueProducts;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Rental\Models\RentalTariffTier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-04-rental-catalogue-admin.md, item 3: the main screen.
 * No pricing/availability logic is exercised — only that the form reads and
 * writes the schema the way docs/architecture/rental-schema.md and ADR 0014
 * describe it.
 */
class CatalogueProductResourceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
    }

    private function makeProduct(array $overrides = []): CatalogueProduct
    {
        static $sequence = 0;
        $sequence++;

        return CatalogueProduct::create(array_merge([
            'slug' => "product-{$sequence}",
            'article' => null,
            'status' => 'enabled',
            'max_quantity' => 5,
            'servicing_days' => 1,
        ], $overrides));
    }

    private function minimalFormData(array $overrides = []): array
    {
        return array_merge([
            'slug' => 'tent-4',
            'status' => 'enabled',
            'max_quantity' => 5,
            'servicing_days' => 1,
            'translations' => [
                'ru' => ['name' => 'Палатка на 4 места'],
            ],
            'tariff' => [
                'currency' => 'UAH',
                'price_next' => 60,
                'tier_count' => 14,
            ],
        ], $overrides);
    }

    public function test_the_list_page_renders(): void
    {
        $this->makeProduct();

        Livewire::test(ListCatalogueProducts::class)->assertSuccessful();
    }

    public function test_creating_a_product_saves_the_record_its_translation_and_its_tariff(): void
    {
        Livewire::test(CreateCatalogueProduct::class)
            ->fillForm($this->minimalFormData())
            ->call('create')
            ->assertHasNoFormErrors();

        $product = CatalogueProduct::where('slug', 'tent-4')->firstOrFail();
        $this->assertSame(
            'Палатка на 4 места',
            CatalogueProductTranslation::where('catalogue_product_id', $product->id)->where('locale', 'ru')->value('name')
        );

        $tariff = RentalTariff::where('catalogue_product_id', $product->id)->firstOrFail();
        $this->assertSame('60.00', $tariff->price_next);
        $this->assertSame(14, $tariff->tier_count);
    }

    public function test_editing_a_product_does_not_lose_its_translations_or_tariff_tiers(): void
    {
        $product = $this->makeProduct();
        CatalogueProductTranslation::create(['catalogue_product_id' => $product->id, 'locale' => 'ru', 'name' => 'Палатка']);
        CatalogueProductTranslation::create(['catalogue_product_id' => $product->id, 'locale' => 'uk', 'name' => 'Намет']);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 60, 'tier_count' => 14]);
        RentalTariffTier::create(['tariff_id' => $tariff->id, 'day' => 1, 'price' => 100]);
        RentalTariffTier::create(['tariff_id' => $tariff->id, 'day' => 2, 'price' => 180]);

        Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()])
            ->fillForm(['max_quantity' => 9])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(9, $product->fresh()->max_quantity);
        $this->assertSame('Палатка', CatalogueProductTranslation::where('catalogue_product_id', $product->id)->where('locale', 'ru')->value('name'));
        $this->assertSame('Намет', CatalogueProductTranslation::where('catalogue_product_id', $product->id)->where('locale', 'uk')->value('name'));
        $this->assertSame(2, RentalTariffTier::where('tariff_id', $tariff->id)->count());
    }

    public function test_saving_a_tariff_with_only_three_filled_tiers_stores_exactly_three_rows(): void
    {
        Livewire::test(CreateCatalogueProduct::class)
            ->fillForm($this->minimalFormData([
                'slug' => 'tent-sparse',
                'tariff_tiers' => [
                    1 => 100,
                    2 => 90,
                    7 => 50,
                ],
            ]))
            ->call('create')
            ->assertHasNoFormErrors();

        $product = CatalogueProduct::where('slug', 'tent-sparse')->firstOrFail();
        $tariff = RentalTariff::where('catalogue_product_id', $product->id)->firstOrFail();

        $this->assertSame(3, RentalTariffTier::where('tariff_id', $tariff->id)->count());
        $this->assertSame(
            [1 => '100.00', 2 => '90.00', 7 => '50.00'],
            RentalTariffTier::where('tariff_id', $tariff->id)->orderBy('day')->pluck('price', 'day')->all()
        );
    }

    public function test_a_tier_entered_as_zero_is_not_stored(): void
    {
        Livewire::test(CreateCatalogueProduct::class)
            ->fillForm($this->minimalFormData([
                'slug' => 'tent-zero-tier',
                'tariff_tiers' => [1 => 100, 2 => 0],
            ]))
            ->call('create')
            ->assertHasNoFormErrors();

        $tariff = CatalogueProduct::where('slug', 'tent-zero-tier')->firstOrFail()->tariff;

        $this->assertSame([1 => '100.00'], $tariff->tiers()->pluck('price', 'day')->all());
    }

    public function test_editing_extra_info_is_saved(): void
    {
        $product = $this->makeProduct();
        CatalogueProductTranslation::create(['catalogue_product_id' => $product->id, 'locale' => 'ru', 'name' => 'Палатка'])
            ->forceFill(['extra_info' => 'Старая комплектация'])->save();

        Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()])
            ->fillForm(['translations.ru.extra_info' => 'Новая комплектация'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(
            'Новая комплектация',
            CatalogueProductTranslation::where('catalogue_product_id', $product->id)->where('locale', 'ru')->value('extra_info'),
        );
    }

    public function test_clearing_a_previously_filled_tier_removes_its_row(): void
    {
        $product = $this->makeProduct();
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 60, 'tier_count' => 14]);
        RentalTariffTier::create(['tariff_id' => $tariff->id, 'day' => 1, 'price' => 100]);
        RentalTariffTier::create(['tariff_id' => $tariff->id, 'day' => 2, 'price' => 180]);

        Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()])
            ->fillForm(['tariff_tiers' => [1 => 100, 2 => '']])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame([1 => '100.00'], RentalTariffTier::where('tariff_id', $tariff->id)->pluck('price', 'day')->all());
    }

    public function test_deposit_amount_left_blank_saves_as_null_not_zero(): void
    {
        Livewire::test(CreateCatalogueProduct::class)
            ->fillForm($this->minimalFormData(['slug' => 'tent-no-deposit']))
            ->call('create')
            ->assertHasNoFormErrors();

        $product = CatalogueProduct::where('slug', 'tent-no-deposit')->firstOrFail();
        $this->assertNull($product->deposit_amount);
    }

    public function test_deposit_amount_entered_as_zero_saves_as_zero_not_null(): void
    {
        Livewire::test(CreateCatalogueProduct::class)
            ->fillForm($this->minimalFormData(['slug' => 'tent-zero-deposit', 'deposit_amount' => 0]))
            ->call('create')
            ->assertHasNoFormErrors();

        $product = CatalogueProduct::where('slug', 'tent-zero-deposit')->firstOrFail();
        $this->assertNotNull($product->deposit_amount);
        $this->assertSame('0.00', $product->deposit_amount);
    }

    public function test_editing_a_product_with_no_ukrainian_translation_does_not_create_a_blank_one(): void
    {
        $product = $this->makeProduct();
        CatalogueProductTranslation::create(['catalogue_product_id' => $product->id, 'locale' => 'ru', 'name' => 'Палатка']);

        Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()])
            ->fillForm(['max_quantity' => 3])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull(CatalogueProductTranslation::where('catalogue_product_id', $product->id)->where('locale', 'uk')->first());
    }

    public function test_the_edit_form_preloads_translations_and_tiers_and_leaves_missing_locale_blank(): void
    {
        $product = $this->makeProduct();
        CatalogueProductTranslation::create(['catalogue_product_id' => $product->id, 'locale' => 'ru', 'name' => 'Палатка']);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 60, 'tier_count' => 14]);
        RentalTariffTier::create(['tariff_id' => $tariff->id, 'day' => 1, 'price' => 100]);

        Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()])
            ->assertFormSet([
                'translations.ru.name' => 'Палатка',
                'translations.uk.name' => null,
                'tariff_tiers.1' => '100.00',
            ]);
    }

    public function test_list_search_finds_a_product_by_slug(): void
    {
        $this->makeProduct(['slug' => 'findable-tent']);
        $this->makeProduct(['slug' => 'other-product']);

        Livewire::test(ListCatalogueProducts::class)
            ->searchTable('findable-tent')
            ->assertCanSeeTableRecords(CatalogueProduct::where('slug', 'findable-tent')->get())
            ->assertCanNotSeeTableRecords(CatalogueProduct::where('slug', 'other-product')->get());
    }

    public function test_list_search_finds_a_product_by_translated_name(): void
    {
        $named = $this->makeProduct(['slug' => 'named-tent']);
        CatalogueProductTranslation::create(['catalogue_product_id' => $named->id, 'locale' => 'ru', 'name' => 'Уникальная палатка']);
        $other = $this->makeProduct(['slug' => 'other-tent']);
        CatalogueProductTranslation::create(['catalogue_product_id' => $other->id, 'locale' => 'ru', 'name' => 'Обычная палатка']);

        Livewire::test(ListCatalogueProducts::class)
            ->searchTable('Уникальная')
            ->assertCanSeeTableRecords([$named])
            ->assertCanNotSeeTableRecords([$other]);
    }

    public function test_list_filter_by_status(): void
    {
        $enabled = $this->makeProduct(['slug' => 'enabled-tent', 'status' => 'enabled']);
        $disabled = $this->makeProduct(['slug' => 'disabled-tent', 'status' => 'disabled']);

        Livewire::test(ListCatalogueProducts::class)
            ->filterTable('status', 'disabled')
            ->assertCanSeeTableRecords([$disabled])
            ->assertCanNotSeeTableRecords([$enabled]);
    }

    public function test_list_filter_by_category(): void
    {
        $categoryA = CatalogueCategory::create(['sort' => 1, 'is_active' => true]);
        $categoryB = CatalogueCategory::create(['sort' => 2, 'is_active' => true]);
        $inA = $this->makeProduct(['slug' => 'in-a', 'catalogue_category_id' => $categoryA->id]);
        $inB = $this->makeProduct(['slug' => 'in-b', 'catalogue_category_id' => $categoryB->id]);

        Livewire::test(ListCatalogueProducts::class)
            ->filterTable('catalogue_category_id', $categoryA->id)
            ->assertCanSeeTableRecords([$inA])
            ->assertCanNotSeeTableRecords([$inB]);
    }

    public function test_list_filter_by_ukrainian_translation_presence(): void
    {
        $withUk = $this->makeProduct(['slug' => 'with-uk']);
        CatalogueProductTranslation::create(['catalogue_product_id' => $withUk->id, 'locale' => 'uk', 'name' => 'Намет']);
        $withoutUk = $this->makeProduct(['slug' => 'without-uk']);

        Livewire::test(ListCatalogueProducts::class)
            ->filterTable('has_uk_translation', true)
            ->assertCanSeeTableRecords([$withUk])
            ->assertCanNotSeeTableRecords([$withoutUk]);

        Livewire::test(ListCatalogueProducts::class)
            ->filterTable('has_uk_translation', false)
            ->assertCanSeeTableRecords([$withoutUk])
            ->assertCanNotSeeTableRecords([$withUk]);
    }

    public function test_prices_are_mass_assignable_and_nullable(): void
    {
        // Laravel 13 declares fillable via the #[Fillable] attribute; a column
        // missing from that list is dropped by update() without an error, which
        // is how price and used_price first failed to save (ADR 0014: the
        // default deposit is derived from used_price).
        $product = $this->makeProduct();

        $product->update(['price' => 1234.56, 'used_price' => 789.00]);
        $this->assertSame('1234.56', $product->fresh()->price);
        $this->assertSame('789.00', $product->fresh()->used_price);

        $product->update(['price' => null, 'used_price' => null]);
        $this->assertNull($product->fresh()->price);
        $this->assertNull($product->fresh()->used_price);
    }

}
