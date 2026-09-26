<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Deletion\DeletionGuard;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\Pages\EditCatalogueCategory;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\Pages\ListCatalogueCategories;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-24-delete-guards.md, "Категорія": three different relations
 * with three different fates — `catalogue_products.catalogue_category_id`
 * (RESTRICT, blocks), `catalogue_category_product` (CASCADE, warns),
 * `parent_id` (SET NULL, warns). docs/tasks/P-23-delete-product.md already
 * measured 75 categories on dev, 47 of them canonical for a product.
 */
class CatalogueCategoryDeletionGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
    }

    private static int $sequence = 0;

    private function makeCategory(array $overrides = []): CatalogueCategory
    {
        self::$sequence++;

        return CatalogueCategory::create(array_merge([
            'sort' => self::$sequence,
            'is_active' => true,
        ], $overrides));
    }

    private function makeProduct(array $overrides = []): CatalogueProduct
    {
        self::$sequence++;

        return CatalogueProduct::create(array_merge([
            'slug' => 'product-'.self::$sequence,
            'status' => 'enabled',
            'max_quantity' => 5,
            'servicing_days' => 1,
        ], $overrides));
    }

    public function test_a_category_canonical_for_a_product_is_not_deleted_and_the_card_names_the_count(): void
    {
        $category = $this->makeCategory();
        $this->makeProduct(['catalogue_category_id' => $category->id]);

        Livewire::test(EditCatalogueCategory::class, ['record' => $category->getRouteKey()])
            ->callAction('delete')
            ->assertActionHalted('delete')
            ->assertNotified(
                Notification::make()
                    ->danger()
                    ->title('Неможливо видалити категорію')
                    ->body('Товарів, для яких ця категорія канонічна: 1.')
            );

        $this->assertDatabaseHas('catalogue_categories', ['id' => $category->id]);
    }

    /**
     * docs/tasks/P-24-delete-guards.md, "Готово, коли": "категорія без
     * товарів, але зі звʼязками в pivot, видаляється — і в підтвердженні
     * було сказано, що звʼязки розірвуться". The category is not canonical
     * for anything (its own `catalogue_category_id` on the product points
     * elsewhere), only linked through the many-to-many pivot — CASCADE, not
     * RESTRICT, so nothing blocks the delete, and the pre-confirmation text
     * must still name the two things that break silently otherwise.
     */
    public function test_a_category_with_only_pivot_links_is_deleted_and_the_confirmation_warns_about_broken_links(): void
    {
        $canonicalElsewhere = $this->makeCategory();
        $category = $this->makeCategory();
        $child = $this->makeCategory(['parent_id' => $category->id]);
        $product = $this->makeProduct(['catalogue_category_id' => $canonicalElsewhere->id]);
        $category->products()->attach($product->id, ['sort' => 0]);

        // Filament's action modals load their content lazily (`wire:partial`)
        // — `Livewire::test()->mountAction()->assertSee()` cannot see it
        // without simulating the browser's own follow-up request. Asserting
        // the exact function `modalDescription()` is wired to is the direct
        // way to check "у підтвердженні було сказано" (see
        // `EditCatalogueCategory::deletionModalDescription()`'s own docblock).
        $this->assertSame(
            'Категорію буде видалено без блокування, але це не безслідно: '
            .'Звʼязків із товарами буде розірвано: 1. Підкатегорій підніметься в корінь: 1.',
            EditCatalogueCategory::deletionModalDescription($category)
        );

        Livewire::test(EditCatalogueCategory::class, ['record' => $category->getRouteKey()])
            ->callAction('delete');

        $this->assertDatabaseMissing('catalogue_categories', ['id' => $category->id]);
        $this->assertDatabaseMissing('catalogue_category_product', ['catalogue_category_id' => $category->id]);
        $this->assertNull($child->fresh()->parent_id);
    }

    /**
     * P-24, "Рішення після ревʼю": `warningsSentence()` promised `null`
     * when there is nothing to warn about and never delivered it — the two
     * warnings were always present, just zeroed — so 18 of the 28 deletable
     * categories on dev were told deletion "не безслідно" and then shown two
     * zeros. A warning that fires on an empty field teaches people to skip
     * the one that matters.
     */
    public function test_a_category_with_no_consequences_says_nothing_instead_of_warning_about_zeros(): void
    {
        $category = $this->makeCategory();

        $this->assertNull(
            EditCatalogueCategory::deletionModalDescription($category),
            'a delete with no consequences must add nothing to the default confirmation'
        );
    }

    /**
     * P-24, same decision at the aggregate: a bulk selection with nothing
     * blocked, no links to cut and no children to reparent adds nothing to
     * the confirmation either.
     */
    public function test_the_bulk_confirmation_says_nothing_when_the_selection_has_no_consequences(): void
    {
        $categories = CatalogueCategory::whereIn('id', [
            $this->makeCategory()->id,
            $this->makeCategory()->id,
        ])->get();

        $this->assertNull(DeletionGuard::categoryBulkWarnings($categories)->sentence());
    }

    /**
     * P-24, same decision: a real consequence is still named — and only the
     * real one. A category with pivot links but no children must not be
     * told about zero children.
     */
    public function test_only_the_non_zero_consequence_is_named(): void
    {
        $category = $this->makeCategory();
        $product = $this->makeProduct(['catalogue_category_id' => $this->makeCategory()->id]);
        $product->categories()->attach($category->id, ['sort' => 0]);

        $description = EditCatalogueCategory::deletionModalDescription($category);

        $this->assertSame(
            'Категорію буде видалено без блокування, але це не безслідно: '
            .'Звʼязків із товарами буде розірвано: 1.',
            $description
        );
        $this->assertStringNotContainsString('Підкатегорій', (string) $description);
    }

    public function test_the_categories_bulk_delete_action_reports_deleted_and_skipped_counts_with_reasons(): void
    {
        $free = $this->makeCategory();
        $blocked = $this->makeCategory();
        $this->makeProduct(['catalogue_category_id' => $blocked->id]);

        Livewire::test(ListCatalogueCategories::class)
            ->callTableBulkAction('delete', [$free, $blocked])
            ->assertNotified(
                Notification::make()
                    ->title('Видалення категорій')
                    ->body('Видалено: 1. Пропущено: 1. Причина: Товарів, для яких ця категорія канонічна — 1.')
            );

        $this->assertDatabaseMissing('catalogue_categories', ['id' => $free->id]);
        $this->assertDatabaseHas('catalogue_categories', ['id' => $blocked->id]);
    }

    /**
     * docs/tasks/P-24-delete-guards.md, "щонайменше один тест справжнім
     * HTTP-запитом на кожну з трьох сутностей".
     */
    public function test_a_real_http_request_opens_the_edit_page_of_a_canonical_category_without_error(): void
    {
        $user = User::factory()->staff()->create();
        $category = $this->makeCategory();
        $this->makeProduct(['catalogue_category_id' => $category->id]);

        $response = $this->actingAs($user)->get(
            EditCatalogueCategory::getUrl(['record' => $category->getRouteKey()])
        );

        $response->assertOk();
    }
}
