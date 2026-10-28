<?php

namespace Tests\Feature\Rental\Etl;

use App\Models\User;
use App\Modules\Rental\Etl\CatalogueImporter;
use App\Modules\Rental\Etl\CatalogueReconciler;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\Pages\CreateCatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Rental\FakeLegacyCatalogueSource;
use Tests\TestCase;

/**
 * P-130, docs/tasks/P-130-reconciler-own-categories.md: the P-128 narrowing, done for categories.
 * A category with an empty `legacy_id` (ADR 0029, "Звуження") is made by hand and has no legacy
 * counterpart, so its rows — and its translations — must not be counted against an expectation built
 * from legacy alone. Own categories here are made the one way a person makes them: the category screen.
 */
class OwnCategoryReconciliationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->fullAccess()->create());
    }

    private function legacy(): FakeLegacyCatalogueSource
    {
        return (new FakeLegacyCatalogueSource)
            ->addCategory(1, 0, 'Палатки', true, 'Намети')
            ->addCategory(2, 1, 'Рюкзаки', true, 'Рюкзаки uk')
            ->setCategoryTexts(1, '<p>Опис ru</p>', 'Заголовок ru', 'Мета ru')
            ->addCategoryUkText('description', 1, '<p>Опис uk</p>')
            ->addCategoryUkText('meta_title', 1, 'Заголовок uk')
            ->addProduct(
                productId: 100, prokatId: 900, categoryId: 1, url: 'tent-a', enabled: true,
                prokatName: 'A', productName: 'A', prokatDescription: null, productDescription: null,
                productSummary: null, prokatExtraInfo: null, depositPrice: 0.0, minimumRentalDaysOverride: 0,
                weekendMode: -1, maximumQuantity: 5, bufferDays: 1, prices: [1 => 100], priceNext: 60, productPrice: 950.0,
            )
            ->addCategoryLink(100, 1, 0);
    }

    /** Our category with only a name, as people most often make one: the blank fields must be NULL, not '' (the one check left wide). */
    public function test_a_name_only_own_category_stores_blanks_as_null_so_the_wide_empty_string_check_stays_green(): void
    {
        $this->imported();
        Livewire::test(CreateCatalogueCategory::class)
            ->fillForm(['slug' => 'name-only', 'sort' => 9, 'is_active' => true, 'translations' => ['ru' => ['name' => 'Тільки назва'], 'uk' => ['name' => 'Лише назва']]])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(0, DB::table('catalogue_category_translations')->where('seo_title', '')->orWhere('description', '')->orWhere('seo_description', '')->orWhere('summary', '')->count());
        $this->assertSame([], $this->mismatchLabels());
    }

    /** A hand-made category with every translated field filled, in both languages — the widest own footprint. */
    private function ownCategory(string $slug, ?int $parentId = null): CatalogueCategory
    {
        $fields = fn (string $l) => ['name' => "Own {$slug} {$l}", 'summary' => "Анонс {$l}", 'description' => "Опис {$l}", 'seo_title' => "SEO {$l}"];

        Livewire::test(CreateCatalogueCategory::class)
            ->fillForm(['slug' => $slug, 'sort' => 9, 'is_active' => true, 'parent_id' => $parentId,
                'translations' => ['ru' => $fields('ru'), 'uk' => $fields('uk')]])
            ->call('create')
            ->assertHasNoFormErrors();

        $category = CatalogueCategory::where('slug', $slug)->firstOrFail();
        DB::table('catalogue_category_translations')->where('catalogue_category_id', $category->id)->update(['seo_description' => 'Мета own']);

        return $category;
    }

    /** @return list<string> the labels of every red check, the numbers cut off. */
    private function mismatchLabels(): array
    {
        $report = (new CatalogueReconciler($this->legacy()))->run();

        return collect(preg_grep('/^\[MISMATCH\]/', $report->lines))
            ->map(fn (string $l) => preg_replace('/: legacy=.*$/u', '', $l))->sort()->values()->all();
    }

    private function imported(): void
    {
        (new CatalogueImporter($this->legacy()))->import();
        $this->assertSame([], $this->mismatchLabels(), 'the premise: green before our own category appears');
    }

    public function test_one_own_category_with_both_translations_makes_no_check_red(): void
    {
        $this->imported();
        $own = $this->ownCategory('hand-made');

        $this->assertNull($own->legacy_id);
        $this->assertSame(2, DB::table('catalogue_category_translations')->where('catalogue_category_id', $own->id)->count(), 'the premise: both locales are stored');
        $this->assertSame([], $this->mismatchLabels());
        $this->assertTrue((new CatalogueReconciler($this->legacy()))->run()->ok);
    }

    public function test_two_own_categories_make_no_check_red(): void
    {
        $this->imported();
        $first = $this->ownCategory('hand-made');
        $this->ownCategory('hand-made-2', $first->id);

        $this->assertSame([], $this->mismatchLabels());
    }

    /** An ETL-owned product may be linked by hand to our category: that pair is ours, not legacy's. */
    public function test_a_legacy_product_linked_to_an_own_category_makes_no_check_red(): void
    {
        $this->imported();
        $own = $this->ownCategory('hand-made');
        DB::table('catalogue_category_product')->insert([
            'catalogue_product_id' => DB::table('catalogue_products')->where('legacy_id', 100)->value('id'),
            'catalogue_category_id' => $own->id, 'sort' => 0,
        ]);

        $this->assertSame([], $this->mismatchLabels());
    }

    /**
     * The proof that the narrowing did not switch the checks off: our own categories are present AND one
     * legacy-owned value is changed by hand. Each narrowed group must still go red.
     *
     * @return array<string, array{0: \Closure, 1: string}>
     */
    public static function legacyDivergences(): array
    {
        $tr = fn (int $legacyId, string $locale) => DB::table('catalogue_category_translations')
            ->where('locale', $locale)
            ->whereIn('catalogue_category_id', DB::table('catalogue_categories')->where('legacy_id', $legacyId)->select('id'));

        return [
            'translation deleted (ru)' => [fn () => $tr(2, 'ru')->delete(), '[MISMATCH] catalogue_category_translations, locale=ru (COUNT)'],
            'translation deleted (uk)' => [fn () => $tr(2, 'uk')->delete(), '[MISMATCH] catalogue_category_translations, locale=uk (COUNT)'],
            'name text, same length' => [fn () => $tr(2, 'ru')->update(['name' => 'Рюкзакі']), '[MISMATCH] назва категорії, ru: значень збігається'],
            'name length' => [fn () => $tr(2, 'uk')->update(['name' => 'Рюкзаки uk!!']), '[MISMATCH] назва категорії, uk: сума довжин'],
            'description COUNT' => [fn () => $tr(1, 'ru')->update(['description' => null]), '[MISMATCH] категорія, description, ru: має приїхати (COUNT)'],
            'description text, same length' => [fn () => $tr(1, 'uk')->update(['description' => '<p>Опис uh</p>']), '[MISMATCH] категорія, description, uk: значень збігається'],
            'seo_title length' => [fn () => $tr(1, 'ru')->update(['seo_title' => 'Заголовок ru!']), '[MISMATCH] категорія, seo_title, ru: сума довжин'],
            'seo_description COUNT' => [fn () => $tr(1, 'uk')->update(['seo_description' => 'з нізвідки']), '[MISMATCH] категорія, seo_description, uk: має приїхати (COUNT)'],
            'summary on a legacy category' => [fn () => $tr(1, 'ru')->update(['summary' => 'вигадано']), '[MISMATCH] категорія, summary заповнено (немає джерела; має бути 0)'],
            'empty string instead of NULL' => [fn () => $tr(2, 'ru')->update(['seo_title' => '']), '[MISMATCH] категорія, seo_title, ru: порожніх рядків (мають бути 0)'],
            'legacy category deleted' => [fn () => DB::table('catalogue_categories')->where('legacy_id', 2)->delete(), '[MISMATCH] catalogue_categories (COUNT)'],
            'pair of a legacy product deleted' => [fn () => DB::table('catalogue_category_product')->delete(), '[MISMATCH] категорій на товар=1 (COUNT)'],
        ];
    }

    #[DataProvider('legacyDivergences')]
    public function test_a_divergence_from_legacy_still_turns_the_report_red_with_own_categories_present(\Closure $break, string $label): void
    {
        $this->imported();
        $first = $this->ownCategory('hand-made');
        $this->ownCategory('hand-made-2', $first->id);
        $this->assertSame([], $this->mismatchLabels(), 'green before the change');

        $break();

        $this->assertContains($label, $this->mismatchLabels());
    }
}
