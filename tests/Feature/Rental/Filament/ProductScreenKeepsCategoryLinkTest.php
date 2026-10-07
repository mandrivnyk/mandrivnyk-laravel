<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Catalogue\CategoryMembership;
use App\Modules\Rental\Catalogue\CategoryTree;
use App\Modules\Rental\Etl\CatalogueImporter;
use App\Modules\Rental\Etl\CatalogueReconciler;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\CatalogueProductResource;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\CreateCatalogueProduct;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\EditCatalogueProduct;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\Rental\FakeLegacyCatalogueSource;
use Tests\TestCase;

/**
 * P-129: the product screen writes the category pivot, so a product made on it can be edited
 * (ADR 0016 invariant: canonical category is among `categories()`).
 */
class ProductScreenKeepsCategoryLinkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->fullAccess()->create());
    }

    private function category(string $slug): CatalogueCategory
    {
        return CatalogueCategory::create(['sort' => 1, 'is_active' => true, 'slug' => $slug]);
    }

    private function create(string $slug, ?CatalogueCategory $category): CatalogueProduct
    {
        Livewire::test(CreateCatalogueProduct::class)
            ->fillForm([
                'slug' => $slug, 'tracks_units' => true, 'catalogue_category_id' => $category?->id, 'servicing_days' => 1,
                'translations' => ['ru' => ['name' => $slug], 'uk' => ['name' => $slug]],
                'tariff' => ['currency' => 'UAH', 'price_next' => 0, 'tier_count' => 14],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        return CatalogueProduct::where('slug', $slug)->firstOrFail();
    }

    private function edit(CatalogueProduct $product, array $state)
    {
        return Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()])
            ->fillForm($state)
            ->call('save')
            ->assertHasNoFormErrors();
    }

    private function pivot(CatalogueProduct $p): array
    {
        return DB::table('catalogue_category_product')->where('catalogue_product_id', $p->id)->pluck('catalogue_category_id')->sort()->values()->all();
    }

    public function test_a_product_made_with_a_category_has_its_pivot_row(): void
    {
        $tents = $this->category('tents');

        $product = $this->create('hunter', $tents);

        $this->assertSame([$tents->id], $this->pivot($product));
    }

    public function test_editing_such_a_product_does_not_throw(): void
    {
        $product = $this->create('hunter', $this->category('tents'));

        $this->edit($product, ['servicing_days' => 7]);

        $this->assertSame(7, $product->fresh()->servicing_days);
    }

    public function test_a_product_made_without_a_category_has_no_pivot_and_edits_fine(): void
    {
        $product = $this->create('plain', null);

        $this->assertSame([], $this->pivot($product));

        $this->edit($product, ['servicing_days' => 4]);

        $this->assertSame(4, $product->fresh()->servicing_days);
        $this->assertSame([], $this->pivot($product));
        $this->assertNull($product->fresh()->catalogue_category_id);
    }

    public function test_changing_the_canonical_category_on_the_edit_screen_keeps_the_invariant(): void
    {
        $tents = $this->category('tents');
        $bags = $this->category('bags');
        $product = $this->create('hunter', $tents);

        $this->edit($product, ['catalogue_category_id' => $bags->id]);

        $fresh = $product->fresh();
        $this->assertSame($bags->id, $fresh->catalogue_category_id);
        $this->assertTrue($fresh->categories()->where('catalogue_categories.id', $bags->id)->exists());
        $this->assertSame([$tents->id, $bags->id], $this->pivot($product), 'the old link is an extra category now, not removed');
    }

    public function test_setting_a_category_on_a_product_that_had_none(): void
    {
        $tents = $this->category('tents');
        $product = $this->create('plain', null);

        $this->edit($product, ['catalogue_category_id' => $tents->id]);

        $this->assertSame([$tents->id], $this->pivot($product));
    }

    public function test_saving_again_does_not_duplicate_the_row_nor_move_its_sort(): void
    {
        $tents = $this->category('tents');
        $product = $this->create('hunter', $tents);
        $other = $this->create('hunter-2', $tents);
        $sortBefore = DB::table('catalogue_category_product')->where('catalogue_product_id', $product->id)->value('sort');

        $this->edit($product, ['servicing_days' => 2]);
        $this->edit($product, ['servicing_days' => 3]);

        $this->assertSame([$tents->id], $this->pivot($product));
        $this->assertSame($sortBefore, DB::table('catalogue_category_product')->where('catalogue_product_id', $product->id)->value('sort'));
        $this->assertGreaterThan($sortBefore, DB::table('catalogue_category_product')->where('catalogue_product_id', $other->id)->value('sort'), 'a new product goes to the end of the category');
    }

    public function test_the_product_is_in_the_category_and_in_the_tree(): void
    {
        $tents = $this->category('tents');
        $product = $this->create('hunter', $tents);

        $this->assertSame([$product->id], $tents->products()->pluck('catalogue_products.id')->all());
        $node = CategoryTree::find(CategoryTree::build(), $tents->id);
        $this->assertSame(1, $node->ownCount);
        $this->assertSame(1, $node->subtreeCount);
    }

    public function test_a_failed_edit_leaves_no_link_behind(): void
    {
        $tents = $this->category('tents');
        $bags = $this->category('bags');
        $product = $this->create('hunter', $tents);

        // A save refused after the link was made (any `saving` failure; a flagged listener stands in
        // for one) must take the link with it. The listener is inert once `$refuse` is off again.
        $refuse = true;
        CatalogueProduct::saving(function () use (&$refuse) {
            if ($refuse) {
                throw new \RuntimeException('refused');
            }
        });

        try {
            Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()])
                ->fillForm(['catalogue_category_id' => $bags->id])
                ->call('save');
            $this->fail('the save should have been refused');
        } catch (\RuntimeException $e) {
            $this->assertSame('refused', $e->getMessage());
        } finally {
            $refuse = false;
        }

        $this->assertSame($tents->id, $product->fresh()->catalogue_category_id);
        $this->assertSame([$tents->id], $this->pivot($product));
    }

    public function test_the_mass_actions_and_the_remove_guard_behave_as_before(): void
    {
        $tents = $this->category('tents');
        $extra = $this->category('extra');
        $product = $this->create('hunter', $tents);

        $added = CategoryMembership::add($extra, [$product->id]);
        $this->assertSame(1, $added->added);
        $this->assertSame([$tents->id, $extra->id], $this->pivot($product));

        $guarded = CategoryMembership::remove($tents, [$product->fresh()]);
        $this->assertCount(1, $guarded->skipped, 'the canonical link is not detached');
        $this->assertSame([$tents->id, $extra->id], $this->pivot($product));

        $removed = CategoryMembership::remove($extra, [$product->fresh()]);
        $this->assertSame(1, $removed->removed);
        $this->edit($product, ['servicing_days' => 5]);
        $this->assertSame([$tents->id], $this->pivot($product));
    }

    public function test_the_edit_screen_opens_over_http_for_such_a_product(): void
    {
        $product = $this->create('hunter', $this->category('tents'));

        $this->get(CatalogueProductResource::getUrl('edit', ['record' => $product]))->assertOk();
    }

    private function legacyFixture(): FakeLegacyCatalogueSource
    {
        return (new FakeLegacyCatalogueSource)
            ->addCategory(1, 0, 'Палатки', true, 'Намети')
            ->addProduct(
                productId: 100, prokatId: 900, categoryId: 1, url: 'tent-a', enabled: true,
                prokatName: 'A', productName: 'A',
                prokatDescription: null, productDescription: null, productSummary: null, prokatExtraInfo: null,
                depositPrice: 0.0, minimumRentalDaysOverride: 0, weekendMode: -1, maximumQuantity: 5, bufferDays: 1,
                prices: [1 => 100], priceNext: 60, productPrice: 950.0,
            )
            ->addCategoryLink(100, 1, 0);
    }

    public function test_the_reconciler_invariant_covers_own_products_and_is_green_for_screen_made_ones(): void
    {
        (new CatalogueImporter($this->legacyFixture()))->import();
        $imported = CatalogueCategory::where('legacy_id', 1)->firstOrFail();
        $own = $this->create('hunter', $imported);
        $this->create('plain', null);

        $report = (new CatalogueReconciler($this->legacyFixture()))->run();
        $this->assertTrue($report->ok, implode("\n", $report->lines));
        $this->assertStringContainsString('[OK] інваріант ADR 0016 (канонічна ∈ звʼязки), порушень: legacy=0 app=0', implode("\n", $report->lines));

        // a hand-made product that lost its link: the check must see it
        DB::table('catalogue_category_product')->where('catalogue_product_id', $own->id)->delete();

        $report = (new CatalogueReconciler($this->legacyFixture()))->run();
        $this->assertFalse($report->ok);
        $this->assertStringContainsString('[MISMATCH] інваріант ADR 0016 (канонічна ∈ звʼязки), порушень: legacy=0 app=1', implode("\n", $report->lines));
    }
}
