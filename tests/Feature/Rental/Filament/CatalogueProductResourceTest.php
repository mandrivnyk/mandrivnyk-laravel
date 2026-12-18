<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\CatalogueProductResource;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\CreateCatalogueProduct;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\EditCatalogueProduct;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\ListCatalogueProducts;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Rental\Models\RentalTariffTier;
use Filament\Forms\Components\Field;
use Filament\Schemas\Components\Section;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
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

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));

        $this->actingAs(User::factory()->create());
    }

    private function makeProduct(array $overrides = []): CatalogueProduct
    {
        static $sequence = 0;
        $sequence++;

        return CatalogueProduct::create(array_merge([
            'slug' => "product-{$sequence}",
            'is_rentable' => true,
            'servicing_days' => 1,
        ], $overrides));
    }

    private function minimalFormData(array $overrides = []): array
    {
        return array_merge([
            'slug' => 'tent-4',
            'is_rentable' => true,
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
            ->fillForm(['servicing_days' => 9])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(9, $product->fresh()->servicing_days);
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
            ->fillForm(['servicing_days' => 3])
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

    /**
     * P-665: the tariff tiers are a dense grid (7 per row on a wide screen), not the old 4 tall columns.
     * The number of rendered fields is still tier_count (capped), untouched.
     */
    public function test_the_tariff_tiers_section_is_a_dense_grid_and_still_renders_tier_count_fields(): void
    {
        $product = $this->makeProduct();
        RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 60, 'tier_count' => 14]);

        $page = Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()]);

        $section = collect($page->instance()->getSchema('form')->getFlatComponents())
            ->first(fn ($c) => $c instanceof Section
                && (string) $c->getHeading() === 'Сходинки тарифу');

        $this->assertNotNull($section);
        $this->assertSame(CatalogueProductResource::TIER_GRID_COLUMNS, $section->getColumns());
        $this->assertGreaterThanOrEqual(7, CatalogueProductResource::TIER_GRID_COLUMNS['lg']);

        $fields = collect($page->instance()->getSchema('form')->getFlatComponents())
            ->filter(fn ($c) => $c instanceof Field && str_starts_with((string) $c->getStatePath(false), 'tariff_tiers.'));
        $this->assertCount(14, $fields);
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

    public function test_list_filter_by_is_rentable(): void
    {
        $enabled = $this->makeProduct(['slug' => 'enabled-tent', 'is_rentable' => true]);
        $disabled = $this->makeProduct(['slug' => 'disabled-tent', 'is_rentable' => false]);

        Livewire::test(ListCatalogueProducts::class)
            ->filterTable('is_rentable', false)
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

    /**
     * P-36 (docs/tasks/P-36-price-from-used-variant.md), ADR 0023: branch
     * 1 of 3 — "б/в є". A product with two new variants at 5420 and one
     * б/в variant at 3800 shows the б/в price 3800, not the cheapest new
     * one — this is exactly the case P-15 got wrong (it showed 5420, the
     * cheapest new variant, because that was its own guessed rule).
     */
    public function test_price_is_the_used_variants_price_when_the_product_has_one(): void
    {
        $product = $this->makeProduct();
        CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => VariantCondition::New,
            'price' => 5420,
        ]);
        CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => VariantCondition::New,
            'price' => 5420,
        ]);
        CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => VariantCondition::Used,
            'article' => 'DENALI-70-BU',
            'price' => 3800,
        ]);

        $fresh = $product->fresh();
        $this->assertSame('3800.00', $fresh->price, 'ADR 0023: shown price is the б/в variant\'s price, not the cheapest new one');
        $this->assertSame('3800.00', $fresh->used_price);
        $this->assertNull($fresh->article, 'P-76: article is the main variant\'s (first by sort here, a new one without an article), not the б/в variant\'s the price comes from');
    }

    /**
     * P-36, ADR 0023: branch 2 of 3 — "б/в немає". A product with only new
     * variants shows the price of the **first** one by `sort`, not the
     * cheapest — 6000 (sort 1) wins over the cheaper 5000 (sort 2). This is
     * the other point where P-36 changes behaviour from P-15's "cheapest
     * new" rule.
     */
    public function test_price_falls_back_to_the_first_new_variant_by_sort_when_there_is_no_used_variant(): void
    {
        $product = $this->makeProduct();
        CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => VariantCondition::New,
            'sort' => 1,
            'price' => 6000,
        ]);
        CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => VariantCondition::New,
            'sort' => 2,
            'price' => 5000,
        ]);

        $fresh = $product->fresh();
        $this->assertSame('6000.00', $fresh->price, 'ADR 0023 fallback: first new variant by sort, not the cheapest');
        $this->assertNull($fresh->used_price);
        $this->assertNull($fresh->article);
    }

    /**
     * P-36, ADR 0023: branch 3 of 3 — "варіантів немає". A product with no
     * variants at all shows no price — `null`, never `0` (ADR 0023, "для 5
     * товарів без варіантів ціни немає — і це має бути видно в адмінці як
     * порожнеча з поясненням, а не як нуль").
     */
    public function test_price_is_null_when_the_product_has_no_variants_at_all(): void
    {
        $product = $this->makeProduct();

        $fresh = $product->fresh();
        $this->assertNull($fresh->price);
        $this->assertNull($fresh->used_price);
        $this->assertNull($fresh->article);
    }

    /**
     * P-36 fork the card leaves to the owner (see the task's report): 4 of
     * 183 products with a б/в variant have exactly one, and it has no
     * price. ADR 0023 says the shown price *is* the б/в variant's price —
     * this test locks in the most literal reading, that having a б/в
     * variant at all is what matters, not whether it carries a price: the
     * price is `null` (not a fallback to the priced new variant). Flip
     * this assertion to `'4000.00'` if the owner instead wants "no *priced*
     * б/в variant" to count as "б/в немає" and fall through to the new
     * variant.
     */
    public function test_price_is_null_when_the_only_used_variant_has_no_price(): void
    {
        $product = $this->makeProduct();
        CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => VariantCondition::Used,
            'article' => 'NO-PRICE',
        ]);
        CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => VariantCondition::New,
            'article' => 'HAS-PRICE',
            'price' => 4000,
        ]);

        $fresh = $product->fresh();
        $this->assertNull($fresh->price, 'literal ADR 0023 reading: an unpriced б/в variant does not fall back to a priced new one');
        $this->assertNull($fresh->used_price);
        $this->assertSame('NO-PRICE', $fresh->article, 'P-76: the main variant here is the first one (the б/в), whose article shows whether or not it has a price');
    }

    /**
     * P-15: the edit form displays the derived values (disabled,
     * unsaveable) rather than losing them from the screen. Updated for
     * P-36/ADR 0023: `price` now shows the б/в price (3800), not the
     * cheapest new one (5420). P-37: the owner wants one price only, so
     * there is no separate `used_price` field — asserted absent below, so
     * it cannot come back silently.
     */
    public function test_the_edit_form_displays_the_derived_price_and_article_and_has_no_used_price_field(): void
    {
        $product = $this->makeProduct();
        CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => VariantCondition::New,
            'article' => 'DENALI-70-NEW',
            'price' => 5420,
        ]);
        CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => VariantCondition::Used,
            'article' => 'DENALI-70-BU',
            'price' => 3800,
        ]);

        Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()])
            ->assertFormSet([
                'price' => '3800.00',
                'article' => 'DENALI-70-NEW',
            ])
            ->assertFormFieldDoesNotExist('used_price');
    }

    /**
     * P-37: one price column in the products list — no second, "Ціна б/в".
     */
    public function test_the_products_list_has_a_price_column_and_no_used_price_column(): void
    {
        $this->makeProductWithVariants();

        $livewire = Livewire::test(ListCatalogueProducts::class)
            ->assertCanRenderTableColumn('price');

        $this->assertNull($livewire->instance()->getTable()->getColumn('used_price'));
    }

    /**
     * P-15, "Готово, коли": rendering the products list must not issue more
     * queries as the number of products (and their variants) grows — the
     * risk the card calls out by name: three derived values on 201 rows,
     * computed naively, would be 603 extra queries.
     */
    public function test_the_number_of_queries_to_render_the_list_does_not_depend_on_the_number_of_products(): void
    {
        $this->makeProductWithVariants();
        $this->makeProductWithVariants();
        $this->makeProductWithVariants();

        $smallCount = $this->countQueriesFor(fn () => Livewire::test(ListCatalogueProducts::class));

        for ($i = 0; $i < 27; $i++) {
            $this->makeProductWithVariants();
        }

        $largeCount = $this->countQueriesFor(fn () => Livewire::test(ListCatalogueProducts::class));

        $this->assertGreaterThan(0, $smallCount);
        $this->assertSame(
            $smallCount,
            $largeCount,
            'rendering the products list must issue the same number of queries regardless of how many products (and variants) exist'
        );
    }

    /**
     * P-37: builds the five shapes the ADR 0023 rule must tell apart.
     * Returns products keyed by label. Prices are chosen so that MIN(price)
     * over б/в variants (the old proxy) or over all variants would order
     * them differently from the rule.
     *
     * @return array<string, CatalogueProduct>
     */
    private function makePriceRuleProducts(): array
    {
        $variant = fn (CatalogueProduct $p, VariantCondition $c, ?int $price, int $sort) => CatalogueProductVariant::create([
            'catalogue_product_id' => $p->id, 'condition' => $c, 'price' => $price, 'sort' => $sort,
        ]);

        // б/в 3000, but a cheaper new variant comes first by sort.
        $usedDearerThanNew = $this->makeProduct();
        $variant($usedDearerThanNew, VariantCondition::New, 1000, 0);
        $variant($usedDearerThanNew, VariantCondition::Used, 3000, 1);

        // Only new: the FIRST by sort (6000) wins over the cheaper second (5000).
        $onlyNew = $this->makeProduct();
        $variant($onlyNew, VariantCondition::New, 6000, 0);
        $variant($onlyNew, VariantCondition::New, 5000, 1);

        // A lone unpriced б/в: price is empty, NOT the priced new variant, NOT zero.
        $unpricedUsed = $this->makeProduct();
        $variant($unpricedUsed, VariantCondition::New, 100, 0);
        $variant($unpricedUsed, VariantCondition::Used, null, 1);

        // Plain б/в 2000 with a dearer new one.
        $plainUsed = $this->makeProduct();
        $variant($plainUsed, VariantCondition::New, 4000, 0);
        $variant($plainUsed, VariantCondition::Used, 2000, 1);

        return compact('usedDearerThanNew', 'onlyNew', 'unpricedUsed', 'plainUsed');
    }

    /**
     * P-37: the SQL twin of `price()` agrees with the accessor on every
     * shape (incl. a product with no variants, which sorts as the accessor's
     * null), and ordering by it is ordering by what the column shows.
     */
    public function test_price_sort_subquery_agrees_with_the_accessor_on_every_shape(): void
    {
        $this->makePriceRuleProducts();
        $this->makeProduct(); // no variants at all

        $rows = CatalogueProduct::query()
            ->with('variants')
            ->select('catalogue_products.*')
            ->selectSub(CatalogueProduct::priceSortSubquery(), 'sql_price')
            ->get();

        $this->assertCount(5, $rows);
        foreach ($rows as $row) {
            $this->assertSame(
                $row->price === null ? null : (float) $row->price,
                $row->sql_price === null ? null : (float) $row->sql_price,
                "product {$row->id}: SQL price must equal the accessor price"
            );
        }
    }

    public function test_sorting_by_price_follows_the_adr_0023_rule_both_ways(): void
    {
        $p = $this->makePriceRuleProducts();

        // asc: unpriced (null) first, then 2000, 3000, 6000.
        // Old MIN-over-used proxy would put onlyNew (no used => null) first;
        // MIN over all variants would put usedDearerThanNew (1000) first.
        $asc = [$p['unpricedUsed'], $p['plainUsed'], $p['usedDearerThanNew'], $p['onlyNew']];
        $this->sortedList('asc')->assertCanSeeTableRecords($asc, inOrder: true);
        $this->sortedList('desc')->assertCanSeeTableRecords(array_reverse($asc), inOrder: true);
    }

    public function test_sorting_by_price_does_not_add_queries(): void
    {
        $this->makePriceRuleProducts();
        // Same two round trips (mount + sort) either way; only the sorted column differs.
        $byOtherColumn = $this->countQueriesFor(fn () => $this->listComponent()->sortTable('legacy_id', 'asc'));
        $byPrice = $this->countQueriesFor(fn () => $this->sortedList('asc'));

        $this->assertSame($byOtherColumn, $byPrice, 'sorting by price is an ORDER BY subquery, not extra queries');
    }

    public function test_the_price_column_shows_the_adr_0023_price_for_a_new_only_product(): void
    {
        $p = $this->makePriceRuleProducts();

        $this->listComponent()
            ->assertTableColumnExists('price')
            ->assertTableColumnStateSet('price', '6000.00', $p['onlyNew'])
            ->assertTableColumnStateSet('price', '3000.00', $p['usedDearerThanNew'])
            ->assertTableColumnStateSet('price', null, $p['unpricedUsed']);
    }

    private function listComponent(): Testable
    {
        return Livewire::test(ListCatalogueProducts::class);
    }

    private function sortedList(string $direction): Testable
    {
        return $this->listComponent()->sortTable('price', $direction);
    }

    /**
     * P-37: a real HTTP request (Livewire::test() bypasses the panel's
     * middleware, ADR 0018) shows the column and the ADR 0023 price for a
     * product that has NO б/в variant — the case the old list left blank.
     */
    public function test_a_real_http_request_shows_the_price_column_for_a_new_only_product(): void
    {
        $product = $this->makeProduct();
        CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id, 'condition' => VariantCondition::New, 'price' => 7654,
        ]);

        $response = $this->actingAs(User::factory()->staff()->create())
            ->get(CatalogueProductResource::getUrl('index'));

        $response->assertOk();
        // The header cell itself, not the Livewire comment markers that used to stand before it: Filament 5.12
        // (03.12) builds the table in PHP and those markers moved. Still a HEADER, not the word anywhere.
        $this->assertMatchesRegularExpression('~<th[^>]*>(?:(?!</th>).)*Ціна(?:(?!</th>).)*</th>~su', $response->getContent(), 'the "Ціна" column header');
        $this->assertMatchesRegularExpression('/7 654 грн/u', $response->getContent(), 'the price of the new-only product');
    }

    /**
     * P-114: the class of every body row of the rendered list, by record id.
     * Real markup (`Testable::html()`), not component state: the point is
     * what reaches the page.
     *
     * @return array<int, string>
     */
    private function rowClasses(Testable $list): array
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$list->html());
        $rows = [];
        foreach ((new \DOMXPath($dom))->query('//tr') as $tr) {
            $key = $tr->getAttribute('wire:key');
            if (! str_contains($key, 'table.records.')) {
                continue;
            }
            $id = (int) substr($key, strrpos($key, '.') + 1);
            $rows[$id] = $tr->getAttribute('class');
        }

        return $rows;
    }

    private function hideColumn(Testable $list, string $name): Testable
    {
        $state = collect($list->instance()->getDefaultTableColumnState())
            ->map(fn (array $column) => $column['name'] === $name ? [...$column, 'isToggled' => false] : $column)
            ->all();

        return $list->call('applyTableColumnManager', $state);
    }

    public function test_an_unpublished_product_row_is_dimmed_and_a_published_one_is_not(): void
    {
        $off = $this->makeProduct(['is_published' => false]);
        $on = $this->makeProduct(['is_published' => true]);

        $rows = $this->rowClasses(Livewire::test(ListCatalogueProducts::class));

        $this->assertStringContainsString('adm-row-dimmed', $rows[$off->id]);
        $this->assertStringNotContainsString('adm-row-dimmed', $rows[$on->id]);
    }

    public function test_the_row_stays_dimmed_when_the_published_column_is_hidden(): void
    {
        $off = $this->makeProduct(['is_published' => false]);
        $on = $this->makeProduct(['is_published' => true]);

        $list = $this->hideColumn(Livewire::test(ListCatalogueProducts::class), 'is_published');

        $this->assertTrue($list->instance()->isTableColumnToggledHidden('is_published'));
        $rows = $this->rowClasses($list);
        $this->assertStringContainsString('adm-row-dimmed', $rows[$off->id]);
        $this->assertStringNotContainsString('adm-row-dimmed', $rows[$on->id]);
    }

    public function test_a_published_product_that_is_not_rentable_is_not_dimmed_and_an_unpublished_rentable_one_is(): void
    {
        $notRentable = $this->makeProduct(['is_published' => true, 'is_rentable' => false]);
        $unpublishedRentable = $this->makeProduct(['is_published' => false, 'is_rentable' => true]);
        $unpublishedNotRentable = $this->makeProduct(['is_published' => false, 'is_rentable' => false]);

        $rows = $this->rowClasses(Livewire::test(ListCatalogueProducts::class));

        $this->assertStringNotContainsString('adm-row-dimmed', $rows[$notRentable->id], 'ADR 0024: is_rentable is another axis');
        $this->assertStringContainsString('adm-row-dimmed', $rows[$unpublishedRentable->id]);
        $this->assertStringContainsString('adm-row-dimmed', $rows[$unpublishedNotRentable->id]);
    }

    public function test_the_cross_in_the_published_column_is_still_there_on_a_dimmed_row(): void
    {
        $off = $this->makeProduct(['is_published' => false]);
        $on = $this->makeProduct(['is_published' => true]);

        Livewire::test(ListCatalogueProducts::class)
            ->assertTableColumnStateSet('is_published', false, $off)
            ->assertTableColumnStateSet('is_published', true, $on)
            ->assertSeeHtml('fi-color-danger');
    }

    public function test_dimming_changes_neither_the_query_count_nor_order_nor_filter_nor_search(): void
    {
        $a = $this->makeProduct(['slug' => 'dim-a', 'is_published' => false, 'legacy_id' => 3]);
        $b = $this->makeProduct(['slug' => 'dim-b', 'is_published' => true, 'legacy_id' => 1]);
        $c = $this->makeProduct(['slug' => 'dim-c', 'is_published' => false, 'legacy_id' => 2]);

        $this->listComponent()->sortTable('legacy_id', 'asc')->assertCanSeeTableRecords([$b, $c, $a], inOrder: true);
        $this->listComponent()->sortTable('legacy_id', 'desc')->assertCanSeeTableRecords([$a, $c, $b], inOrder: true);
        $this->listComponent()->filterTable('is_published', false)
            ->assertCanSeeTableRecords([$a, $c])->assertCanNotSeeTableRecords([$b]);
        $this->listComponent()->filterTable('is_published', true)
            ->assertCanSeeTableRecords([$b])->assertCanNotSeeTableRecords([$a, $c]);
        $this->listComponent()->searchTable('dim-a')
            ->assertCanSeeTableRecords([$a])->assertCanNotSeeTableRecords([$b, $c]);

        // Same count with all published and with all unpublished: the row class reads
        // the loaded record, it asks the database for nothing.
        DB::table('catalogue_products')->update(['is_published' => true]);
        $published = $this->countQueriesFor(fn () => Livewire::test(ListCatalogueProducts::class));
        DB::table('catalogue_products')->update(['is_published' => false]);
        $unpublished = $this->countQueriesFor(fn () => Livewire::test(ListCatalogueProducts::class));
        $this->assertSame($published, $unpublished);
    }

    /**
     * P-193: the four states of the two axes (ADR 0024), in the proportions of
     * the real catalogue scaled down: 47 rentable-and-unpublished, 4 published
     * and not rentable (measured 2026-10-10) become 5 and 2.
     *
     * @return array<string, list<CatalogueProduct>>
     */
    private function makeAxisStates(): array
    {
        $states = [];
        foreach ([
            'rentable_unpublished' => [true, false, 5],
            'rentable_published' => [true, true, 3],
            'published_not_rentable' => [false, true, 2],
            'neither' => [false, false, 1],
        ] as $name => [$rentable, $published, $count]) {
            for ($i = 0; $i < $count; $i++) {
                $states[$name][] = $this->makeProduct(['is_rentable' => $rentable, 'is_published' => $published]);
            }
        }

        return $states;
    }

    public function test_both_filters_together_show_exactly_the_rentable_products_that_are_not_on_the_site(): void
    {
        $s = $this->makeAxisStates();

        $list = Livewire::test(ListCatalogueProducts::class)
            ->filterTable('is_rentable', true)
            ->filterTable('is_published', false);

        $list->assertCanSeeTableRecords($s['rentable_unpublished'])
            ->assertCountTableRecords(5)
            ->assertCanNotSeeTableRecords([...$s['rentable_published'], ...$s['published_not_rentable'], ...$s['neither']]);
    }

    public function test_each_axis_filter_is_independent_of_the_other(): void
    {
        $s = $this->makeAxisStates();

        Livewire::test(ListCatalogueProducts::class)->filterTable('is_published', false)->assertCountTableRecords(6);
        Livewire::test(ListCatalogueProducts::class)->filterTable('is_rentable', true)->assertCountTableRecords(8);
        Livewire::test(ListCatalogueProducts::class)
            ->filterTable('is_rentable', false)->filterTable('is_published', true)
            ->assertCanSeeTableRecords($s['published_not_rentable'])->assertCountTableRecords(2);
    }

    public function test_the_list_shows_both_axes_by_default_and_an_unpublished_rentable_row_is_dimmed_over_http(): void
    {
        $s = $this->makeAxisStates();

        $list = Livewire::test(ListCatalogueProducts::class);
        $this->assertFalse($list->instance()->isTableColumnToggledHidden('is_rentable'));
        $this->assertFalse($list->instance()->isTableColumnToggledHidden('is_published'));

        $html = $this->actingAs(User::factory()->staff()->create())
            ->get(CatalogueProductResource::getUrl('index'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/>\s*Прокат\s*</u', $html);
        $this->assertMatchesRegularExpression('/>\s*Опублікований\s*</u', $html);
        // 5 + 1 unpublished rows are dimmed, 5 published ones are not.
        $this->assertSame(6, preg_match_all('/<tr[^>]*adm-row-dimmed/', $html));
    }

    private function makeProductWithVariants(): CatalogueProduct
    {
        $product = $this->makeProduct();
        CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => VariantCondition::New,
            'price' => 1000,
        ]);
        CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => VariantCondition::Used,
            'price' => 700,
        ]);

        return $product;
    }

    private function countQueriesFor(callable $callback): int
    {
        $queries = 0;

        DB::listen(function () use (&$queries) {
            $queries++;
        });

        $callback();

        return $queries;
    }

    /**
     * P-76: the list's article search looks at the same variant the column
     * shows — the main one — not at the б/в variant, not at any variant.
     */
    public function test_the_article_search_matches_the_main_variants_article_only(): void
    {
        $viaLegacy = $this->makeProduct(['slug' => 'search-legacy']);
        $other = CatalogueProductVariant::create(['catalogue_product_id' => $viaLegacy->id, 'condition' => VariantCondition::New, 'article' => 'SRCH-FIRST', 'sort' => 1]);
        $main = CatalogueProductVariant::create(['catalogue_product_id' => $viaLegacy->id, 'condition' => VariantCondition::Used, 'article' => 'SRCH-MAIN', 'sort' => 2]);
        $viaLegacy->update(['main_variant_id' => $main->id]);

        $viaOrder = $this->makeProduct(['slug' => 'search-order']);
        CatalogueProductVariant::create(['catalogue_product_id' => $viaOrder->id, 'condition' => VariantCondition::New, 'article' => 'SRCH-ORDER', 'sort' => 1]);
        CatalogueProductVariant::create(['catalogue_product_id' => $viaOrder->id, 'condition' => VariantCondition::Used, 'article' => 'SRCH-NOT-MAIN', 'sort' => 2]);

        Livewire::test(ListCatalogueProducts::class)
            ->searchTable('SRCH-MAIN')
            ->assertCanSeeTableRecords([$viaLegacy])
            ->assertCanNotSeeTableRecords([$viaOrder]);

        Livewire::test(ListCatalogueProducts::class)
            ->searchTable('SRCH-FIRST')
            ->assertCanNotSeeTableRecords([$viaLegacy, $viaOrder]);

        Livewire::test(ListCatalogueProducts::class)
            ->searchTable('SRCH-ORDER')
            ->assertCanSeeTableRecords([$viaOrder])
            ->assertCanNotSeeTableRecords([$viaLegacy]);

        Livewire::test(ListCatalogueProducts::class)
            ->searchTable('SRCH-NOT-MAIN')
            ->assertCanNotSeeTableRecords([$viaLegacy, $viaOrder]);
    }
}
