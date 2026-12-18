<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\CreateCatalogueProduct;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\EditCatalogueProduct;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * P-668: the «Категорії» field of the product form writes the product's membership in
 * `catalogue_category_product` - the pivot the catalogue tree and the storefront read - while the
 * canonical category stays a member whatever the field sends (ADR 0016).
 */
class ProductExtraCategoriesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // P-673/P-679: the labels are `__()` now, and a Livewire test builds the screen without a
        // request, so no middleware pins the language and `app.locale` - `en`, the state nobody is
        // ever in - would answer instead. Over HTTP the panel pins it itself (SetAdminLocale).
        app()->setLocale((string) config('locales.default'));

        $this->actingAs(User::factory()->create());
    }

    private function category(string $slug, string $name): CatalogueCategory
    {
        $category = CatalogueCategory::create(['slug' => $slug, 'is_active' => true, 'sort' => 0]);
        $category->translations()->create(['locale' => 'uk', 'name' => $name]);

        return $category;
    }

    private function tent(CatalogueCategory $canonical): CatalogueProduct
    {
        $product = CatalogueProduct::create([
            'slug' => 'p668-tent', 'is_rentable' => true, 'servicing_days' => 1,
            'catalogue_category_id' => $canonical->id,
        ]);
        $product->translations()->create(['locale' => 'uk', 'name' => 'Намет зимовий']);
        $product->translations()->create(['locale' => 'ru', 'name' => 'Палатка зимняя']);
        $product->categories()->attach($canonical->id, ['sort' => 0]);

        return $product;
    }

    /** @return list<int> */
    private function membership(CatalogueProduct $product): array
    {
        return DB::table('catalogue_category_product')
            ->where('catalogue_product_id', $product->id)
            ->orderBy('catalogue_category_id')
            ->pluck('catalogue_category_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    public function test_the_field_opens_with_the_current_membership_and_adds_a_second_category(): void
    {
        $winter = $this->category('p668-winter', 'Прокат зимових наметів');
        $four = $this->category('p668-four', '4-м намети');
        $product = $this->tent($winter);

        Livewire::test(EditCatalogueProduct::class, ['record' => $product->getKey()])
            ->assertFormFieldExists('categories')
            ->assertFormSet(['categories' => [$winter->id]])
            ->fillForm(['categories' => [$winter->id, $four->id]])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame([$winter->id, $four->id], $this->membership($product));
        // The canonical column itself is the Select above the field, and it did not move.
        $this->assertSame($winter->id, $product->fresh()->catalogue_category_id);
    }

    public function test_the_canonical_category_cannot_be_dropped_in_this_field(): void
    {
        $winter = $this->category('p668-winter', 'Прокат зимових наметів');
        $four = $this->category('p668-four', '4-м намети');
        $product = $this->tent($winter);
        $product->categories()->attach($four->id, ['sort' => 1]);

        // Both unchecked: the extra one goes, the canonical one stays - ADR 0016 does not depend on
        // what the form sent, because a pivot operation fires no `saving` event to police it.
        Livewire::test(EditCatalogueProduct::class, ['record' => $product->getKey()])
            ->fillForm(['categories' => []])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame([$winter->id], $this->membership($product));
        $this->assertSame($winter->id, $product->fresh()->catalogue_category_id);
    }

    public function test_an_extra_category_is_detached_when_it_is_unchecked(): void
    {
        $winter = $this->category('p668-winter', 'Прокат зимових наметів');
        $four = $this->category('p668-four', '4-м намети');
        $product = $this->tent($winter);
        $product->categories()->attach($four->id, ['sort' => 1]);

        Livewire::test(EditCatalogueProduct::class, ['record' => $product->getKey()])
            ->assertFormSet(['categories' => [$winter->id, $four->id]])
            ->fillForm(['categories' => [$winter->id]])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame([$winter->id], $this->membership($product));
    }

    public function test_the_membership_of_a_category_keeps_its_place_at_the_end_of_the_list(): void
    {
        $winter = $this->category('p668-winter', 'Прокат зимових наметів');
        $four = $this->category('p668-four', '4-м намети');
        $neighbour = $this->tent($winter);
        $four->products()->attach($neighbour->id, ['sort' => 7]);

        $product = CatalogueProduct::create([
            'slug' => 'p668-second', 'is_rentable' => true, 'servicing_days' => 1,
            'catalogue_category_id' => $winter->id,
        ]);
        $product->translations()->create(['locale' => 'uk', 'name' => 'Намет інший']);
        $product->categories()->attach($winter->id, ['sort' => 1]);

        Livewire::test(EditCatalogueProduct::class, ['record' => $product->getKey()])
            ->fillForm(['categories' => [$winter->id, $four->id]])
            ->call('save')
            ->assertHasNoFormErrors();

        // `CategoryMembership::add()` places a new member after the category's current maximum (P-09),
        // so the product lands at the end of «4-м намети» instead of jumping to its front with sort 0.
        $this->assertSame(8, (int) DB::table('catalogue_category_product')
            ->where('catalogue_product_id', $product->id)
            ->where('catalogue_category_id', $four->id)
            ->value('sort'));
    }

    public function test_a_new_product_is_created_with_the_chosen_categories_and_its_canonical_one(): void
    {
        $winter = $this->category('p668-winter', 'Прокат зимових наметів');
        $four = $this->category('p668-four', '4-м намети');

        Livewire::test(CreateCatalogueProduct::class)
            ->fillForm([
                'slug' => 'p668-new',
                'servicing_days' => 0,
                'catalogue_category_id' => $winter->id,
                'categories' => [$four->id],
                'translations.uk.name' => 'Намет новий',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $product = CatalogueProduct::where('slug', 'p668-new')->firstOrFail();
        $this->assertSame([$winter->id, $four->id], $this->membership($product));
    }

    /**
     * The field must not be a Filament relationship field: that saves with `sync()`, which deletes and
     * re-inserts every pivot row of the product - the canonical one included - with no `saving` event
     * to catch it. The membership of this screen goes through `CategoryMembership` only.
     */
    public function test_the_screen_writes_the_pivot_through_the_helper_and_never_syncs_it(): void
    {
        $sources = file_get_contents(app_path('Modules/Rental/Filament/Resources/CatalogueProducts/CatalogueProductResource.php'))
            .file_get_contents(app_path('Modules/Rental/Filament/Support/SyncsExtraCategories.php'))
            .file_get_contents(app_path('Modules/Rental/Filament/Resources/CatalogueProducts/Pages/EditCatalogueProduct.php'))
            .file_get_contents(app_path('Modules/Rental/Filament/Resources/CatalogueProducts/Pages/CreateCatalogueProduct.php'));

        $this->assertStringNotContainsString("relationship('categories'", $sources);
        $this->assertStringNotContainsString('categories()->sync', $sources);
        $this->assertStringContainsString('CategoryMembership::add', $sources);
        $this->assertStringContainsString('CategoryMembership::remove', $sources);
    }

    /**
     * P-679 (the owner, 17.12). The two fields were next to each other in the CODE and diagonal on
     * the SCREEN: the section lays its children out two per row, so the canonical category fell into
     * the right-hand cell of one row and the extra ones into the left-hand cell of the next.
     *
     * So what this holds is not «the code has them adjacent» - it already had - but the three facts
     * the eye checks: the field is called «Додаткові категорії»; the two of them are in a container
     * of their own, one column wide, so they stack; and that container occupies ONE cell of the
     * section, which is what keeps `is_published` from being left alone in its row with a hole
     * beside it.
     */
    public function test_the_extra_categories_stand_directly_under_the_canonical_one(): void
    {
        $canonical = $this->category('p679-tents', 'Прокат наметів');
        $product = $this->tent($canonical);

        $components = Livewire::test(EditCatalogueProduct::class, ['record' => $product->getKey()])
            ->assertSeeInOrder(['Категорія', 'Додаткові категорії'])
            ->instance()->getSchema('form')->getComponents();

        $main = collect($components)->first(fn ($c) => $c instanceof Section && $c->getHeading() === 'Основне');
        $this->assertNotNull($main);
        $this->assertSame(2, $main->getColumns('lg'), 'the section is still two columns wide');

        $pair = collect($main->getChildSchema()->getComponents())
            ->first(fn ($c) => $c instanceof Grid);
        $this->assertNotNull($pair, 'the two category fields live in a container of their own');

        $this->assertSame(
            ['catalogue_category_id', 'categories'],
            collect($pair->getChildSchema()->getComponents())->map(fn ($c) => $c->getName())->all(),
            'the extra categories come straight after the canonical one, with nothing between them'
        );

        $this->assertSame(1, $pair->getColumns('lg'), 'one column, so they stack instead of sitting side by side');
        $this->assertSame(1, $pair->getColumnSpan('default'), 'and the pair takes one cell of the section, leaving no hole beside it');
    }

    public function test_the_field_is_named_the_additional_categories(): void
    {
        $canonical = $this->category('p679-name', 'Прокат наметів');
        $product = $this->tent($canonical);

        Livewire::test(EditCatalogueProduct::class, ['record' => $product->getKey()])
            ->assertSee('Додаткові категорії');
    }
}
