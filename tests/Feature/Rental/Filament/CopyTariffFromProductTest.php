<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Catalogue\TariffCopySource;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\EditCatalogueProduct;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\RentalTariff;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * P-664 (docs/tasks/P-664-copy-tariff-from-product.md): the "Скопіювати тариф з товару…" action offers only
 * products of the mother category and its direct subcategories (with a tariff, not the product itself) and
 * FILLS the form; it writes nothing, and the source tariff stays as it was.
 */
class CopyTariffFromProductTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
    }

    private function category(?CatalogueCategory $parent = null): CatalogueCategory
    {
        $this->n++;

        return CatalogueCategory::create(['parent_id' => $parent?->id, 'slug' => "cat-{$this->n}"]);
    }

    private function product(?CatalogueCategory $category, bool $withTariff = true, array $tariff = []): CatalogueProduct
    {
        $this->n++;
        $product = CatalogueProduct::create([
            'slug' => "prod-{$this->n}",
            'catalogue_category_id' => $category?->id,
            'is_rentable' => true,
            'servicing_days' => 1,
        ]);
        if ($withTariff) {
            $t = RentalTariff::create(array_merge(
                ['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 50, 'tier_count' => 14],
                $tariff,
            ));
            $t->tiers()->create(['day' => 1, 'price' => 100]);
            $t->tiers()->create(['day' => 2, 'price' => 180]);
        }

        return $product;
    }

    public function test_candidates_are_the_mother_category_and_its_direct_children_with_a_tariff_without_itself(): void
    {
        $mother = $this->category();
        $sub = $this->category($mother);
        $sister = $this->category($mother);
        $grandchild = $this->category($sub);
        $otherBranch = $this->category();
        $otherChild = $this->category($otherBranch);

        $current = $this->product($sub);
        $inMother = $this->product($mother);
        $inSister = $this->product($sister);
        $inSame = $this->product($sub);
        $noTariff = $this->product($sub, false);
        $inGrandchild = $this->product($grandchild);
        $inOther = $this->product($otherChild);
        $uncategorised = $this->product(null);

        $ids = TariffCopySource::candidates($sub->id, $current->id)->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$inMother->id, $inSister->id, $inSame->id], $ids);
        $this->assertNotContains($current->id, $ids);
        $this->assertNotContains($noTariff->id, $ids);
        $this->assertNotContains($inGrandchild->id, $ids);
        $this->assertNotContains($inOther->id, $ids);
        $this->assertNotContains($uncategorised->id, $ids);
    }

    public function test_a_root_category_takes_itself_and_its_direct_children(): void
    {
        $root = $this->category();
        $child = $this->category($root);
        $other = $this->category();

        $current = $this->product($root);
        $inChild = $this->product($child);
        $inRoot = $this->product($root);
        $this->product($other);

        $this->assertEqualsCanonicalizing(
            [$inChild->id, $inRoot->id],
            TariffCopySource::candidates($root->id, $current->id)->pluck('id')->all(),
        );
        $this->assertSame([], TariffCopySource::candidates(null, null)->pluck('id')->all());
    }

    public function test_the_action_fills_the_form_and_saving_persists_it_while_the_source_is_unchanged(): void
    {
        $mother = $this->category();
        $sub = $this->category($mother);
        $current = $this->product($sub, true, ['price_next' => 10, 'tier_count' => 3, 'currency' => 'UAH']);
        $source = $this->product($mother, true, ['price_next' => 77, 'tier_count' => 5, 'weekend_mode' => 'enabled']);
        $source->tariff->tiers()->create(['day' => 3, 'price' => 250]);
        $before = $source->tariff->fresh()->load('tiers')->toArray();

        $page = Livewire::test(EditCatalogueProduct::class, ['record' => $current->getRouteKey()])
            ->callAction(TestAction::make('copyTariff')->schemaComponent('tariff-copy'), ['source_id' => $source->id])
            ->assertHasNoActionErrors()
            ->assertFormSet([
                'tariff.price_next' => 77,
                'tariff.tier_count' => 5,
                'tariff.weekend_mode' => 'enabled',
                'tariff_tiers.1' => '100.00',
                'tariff_tiers.2' => '180.00',
                'tariff_tiers.3' => '250.00',
            ]);

        // Nothing written yet.
        $this->assertSame(10.0, (float) $current->tariff->fresh()->price_next);

        $page->call('save')->assertHasNoFormErrors();

        $saved = $current->tariff()->with('tiers')->first();
        $this->assertSame(77.0, (float) $saved->price_next);
        $this->assertSame(5, (int) $saved->tier_count);
        $this->assertSame([1 => 100.0, 2 => 180.0, 3 => 250.0], $saved->tiers->pluck('price', 'day')->map(fn ($p) => (float) $p)->all());
        $this->assertEquals($before, $source->tariff()->first()->load('tiers')->toArray());
    }

    public function test_a_product_outside_the_branch_is_refused(): void
    {
        $mother = $this->category();
        $sub = $this->category($mother);
        $current = $this->product($sub);
        $foreign = $this->product($this->category(), true, ['price_next' => 999]);

        $this->assertFalse(TariffCopySource::isAllowed($foreign->id, $sub->id, $current->id));

        Livewire::test(EditCatalogueProduct::class, ['record' => $current->getRouteKey()])
            ->callAction(TestAction::make('copyTariff')->schemaComponent('tariff-copy'), ['source_id' => $foreign->id])
            ->assertFormSet(['tariff.price_next' => 50]);
    }
}
