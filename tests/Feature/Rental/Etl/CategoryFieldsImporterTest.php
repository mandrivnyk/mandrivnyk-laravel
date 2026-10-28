<?php

namespace Tests\Feature\Rental\Etl;

use App\Modules\Rental\Enums\AttributeStatus;
use App\Modules\Rental\Enums\AttributeValueType;
use App\Modules\Rental\Etl\CatalogueImporter;
use App\Modules\Rental\Etl\CategoryFieldsImporter;
use App\Modules\Rental\Etl\CategoryFieldsReconciler;
use App\Modules\Rental\Etl\KnownFilterOrder;
use App\Modules\Rental\Models\CatalogueAttribute;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategoryTranslation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\Rental\FakeLegacyCatalogueSource;
use Tests\Support\Rental\FakeLegacyCategoryFieldsSource;
use Tests\TestCase;

/**
 * P-90, docs/tasks/P-90-category-fields.md. Transformation rules against
 * fixtures; no connection to the real legacy database.
 */
class CategoryFieldsImporterTest extends TestCase
{
    use RefreshDatabase;

    private const NINE = [120, 55, 94, 96, 95, 97, 98, 119, 2];

    private function attributes(): void
    {
        foreach ([...self::NINE, 77] as $legacyId) {
            CatalogueAttribute::create([
                'code' => "attr-{$legacyId}", 'value_type' => AttributeValueType::Varchar, 'is_selectable' => false,
                'is_multiple' => false, 'status' => AttributeStatus::Public, 'sort' => $legacyId, 'legacy_id' => $legacyId,
            ]);
        }
    }

    private function categories(): void
    {
        (new CatalogueImporter((new FakeLegacyCatalogueSource)
            ->addCategory(40, 0, 'Палатки', true, 'Намети')
            ->addCategory(41, 40, 'Ñandu', true)
            ->addCategory(42, 40, 'Nandu', true, 'Нанду')
        ))->import();
    }

    /**
     * 40: the nine-filter category, kept in legacy's order (not sorted by id),
     * ru + uk keywords, listing switch and homepage on. 41: a keyword that
     * differs from 42's only by a diacritic, a one-item filter. 42: nothing at all, uk keywords without ru ones.
     */
    private function source(): FakeLegacyCategoryFieldsSource
    {
        return (new FakeLegacyCategoryFieldsSource)
            ->addCategory(40, includeSub: true, filter: implode(',', self::NINE), keywords: 'намети, Ñandu', homepageParam: '1', showMainPage: 1, ukKeywords: 'намети укр')
            ->addCategory(41, filter: '77', keywords: 'Ñandu', homepageParam: '0')
            ->addCategory(42, ukKeywords: 'Nandu укр')
            ->addOutOfScopeCategories(3);
    }

    private function importWith(?FakeLegacyCategoryFieldsSource $source = null)
    {
        return (new CategoryFieldsImporter($source ?? $this->source()))->import();
    }

    private function snapshot(): array
    {
        return [
            'categories' => CatalogueCategory::orderBy('id')->get(['legacy_id', 'includes_subcategory_products', 'show_on_homepage'])->toArray(),
            'translations' => CatalogueCategoryTranslation::orderBy('id')->get(['catalogue_category_id', 'locale', 'name', 'seo_keywords'])->toArray(),
            'filters' => DB::table('catalogue_category_filter')->orderBy('catalogue_category_id')->orderBy('sort')->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }

    public function test_fields_come_across_with_legacy_rules(): void
    {
        $this->attributes();
        $this->categories();
        $s = $this->importWith();

        $this->assertSame(3, $s->categoriesUpdated);
        $this->assertSame(1, $s->includesSubcategoryProducts);
        $this->assertSame(1, $s->showOnHomepage, 'param "0" is off, show_main_page is not a source');
        $this->assertSame(2, $s->keywordsRu);
        $this->assertSame(2, $s->keywordsUk);
        $this->assertSame([], $s->unresolvedFilterTokens);
        $this->assertSame([], $s->skippedNoTranslation);

        $c40 = CatalogueCategory::where('legacy_id', 40)->first();
        $this->assertTrue($c40->includes_subcategory_products);
        $this->assertTrue($c40->show_on_homepage);
        $this->assertFalse(CatalogueCategory::where('legacy_id', 41)->first()->show_on_homepage);
        $this->assertFalse(CatalogueCategory::where('legacy_id', 42)->first()->includes_subcategory_products);
    }

    /**
     * P-460 (owner, 25.10): the order is the LEGACY's, with the one named swap of «Кількість місць» and
     * «Кількість входів» on category 40 ({@see KnownFilterOrder}) - and the importer applies it, so the next
     * import does not undo what the owner asked for. Everything else keeps the legacy's own order, not ours.
     */
    public function test_the_order_of_nine_filters_is_legacys_order_with_the_one_named_swap(): void
    {
        $this->attributes();
        $this->categories();
        $this->importWith();

        $c40 = CatalogueCategory::where('legacy_id', 40)->first();
        $this->assertSame([120, 55, 96, 94, 95, 97, 98, 119, 2], KnownFilterOrder::applied(40, self::NINE), 'the list says what it swaps');
        $this->assertSame(
            KnownFilterOrder::applied(40, self::NINE),
            $c40->filters()->get()->pluck('legacy_id')->map(fn ($v) => (int) $v)->all(),
        );
        $this->assertSame(range(0, 8), $c40->filters()->get()->pluck('pivot.sort')->map(fn ($v) => (int) $v)->all());
        $this->assertSame([77], CatalogueCategory::where('legacy_id', 41)->first()->filters()->pluck('legacy_id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_a_missing_ukrainian_original_creates_no_row_and_no_empty_keywords(): void
    {
        $this->attributes();
        $this->categories();
        // 41 has no uk name in the fixture, so no uk translation row exists.
        $before = CatalogueCategoryTranslation::where('locale', 'uk')->count();
        $this->importWith((new FakeLegacyCategoryFieldsSource)->addCategory(41, ukKeywords: 'є переклад ключових')->addCategory(40)->addCategory(42));

        $this->assertSame($before, CatalogueCategoryTranslation::where('locale', 'uk')->count(), 'no uk row is created');
        $this->assertSame(0, CatalogueCategoryTranslation::where('seo_keywords', '')->count(), 'no empty string is stored');
        $this->assertSame(0, CatalogueCategoryTranslation::where('locale', 'ru')->whereNotNull('seo_keywords')->count());
    }

    public function test_a_keyword_with_nowhere_to_go_is_named_not_invented(): void
    {
        $this->attributes();
        $this->categories();
        $s = $this->importWith((new FakeLegacyCategoryFieldsSource)->addCategory(41, ukKeywords: 'x')->addCategory(40)->addCategory(42));

        $this->assertSame(['41:uk'], $s->skippedNoTranslation);
    }

    public function test_second_run_changes_nothing(): void
    {
        $this->attributes();
        $this->categories();
        $this->importWith();
        $first = $this->snapshot();

        $second = $this->importWith();

        $this->assertSame($first, $this->snapshot());
        $this->assertSame(0, $second->filterLinksPruned);
    }

    public function test_a_filter_dropped_in_legacy_is_dropped_here(): void
    {
        $this->attributes();
        $this->categories();
        $this->importWith();

        $this->importWith((new FakeLegacyCategoryFieldsSource)->addCategory(40, filter: '55,120')->addCategory(41)->addCategory(42));

        $this->assertSame([55, 120], CatalogueCategory::where('legacy_id', 40)->first()->filters()->pluck('legacy_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(0, DB::table('catalogue_category_filter')->where('catalogue_category_id', CatalogueCategory::where('legacy_id', 41)->value('id'))->count());
    }

    public function test_a_category_made_by_hand_is_left_alone(): void
    {
        $this->attributes();
        $this->categories();
        $hand = CatalogueCategory::create(['sort' => 0, 'is_active' => true, 'show_on_homepage' => true]);
        $hand->filters()->attach(CatalogueAttribute::where('legacy_id', 55)->value('id'), ['sort' => 0]);

        $this->importWith();

        $this->assertTrue($hand->fresh()->show_on_homepage);
        $this->assertSame(1, $hand->filters()->count());
    }

    public function test_reconciliation_is_green_and_reads_legacy_not_the_importer(): void
    {
        $this->attributes();
        $this->categories();
        $source = $this->source();
        $this->importWith($source);

        $report = (new CategoryFieldsReconciler($source))->run();
        $this->assertTrue($report->ok, implode("\n", $report->lines));
        // P-460: the check reads the legacy WITH the owner's named swaps applied, and the report says which they are -
        // green because it knows about them, not because it stopped looking.
        $this->assertStringContainsString('[OK] порядок фільтрів: збігається по категоріях (з відомими перестановками): legacy=3 app=3', implode("\n", $report->lines));
        $this->assertStringContainsString('свідома перестановка (власник, зміряно '.KnownFilterOrder::MEASURED.'): категорія 40, характеристики 94 <-> 96', implode("\n", $report->lines));
    }

    public function test_a_price_item_has_no_characteristic_and_turns_the_reconciliation_red(): void
    {
        $this->attributes();
        $this->categories();
        $source = (new FakeLegacyCategoryFieldsSource)->addCategory(40)->addCategory(41, filter: 'price,77')->addCategory(42);
        $s = $this->importWith($source);

        $this->assertSame(['41:price'], $s->unresolvedFilterTokens);
        $this->assertSame([77], CatalogueCategory::where('legacy_id', 41)->first()->filters()->pluck('legacy_id')->map(fn ($v) => (int) $v)->all());

        $report = (new CategoryFieldsReconciler($source))->run();
        $this->assertFalse($report->ok);
        $this->assertStringContainsString('[MISMATCH] елементів фільтра без характеристики', implode("\n", $report->lines));
    }

    public function test_reconciliation_catches_swapped_filters_diacritics_and_changed_premises(): void
    {
        $this->attributes();
        $this->categories();
        $source = $this->source();
        $this->importWith($source);

        // Two filters swapped.
        $id = CatalogueCategory::where('legacy_id', 40)->value('id');
        DB::table('catalogue_category_filter')->where('catalogue_category_id', $id)->where('sort', 0)->update(['sort' => 99]);
        DB::table('catalogue_category_filter')->where('catalogue_category_id', $id)->where('sort', 1)->update(['sort' => 0]);
        DB::table('catalogue_category_filter')->where('catalogue_category_id', $id)->where('sort', 99)->update(['sort' => 1]);
        // A keyword changed only by a diacritic: the ai_ci collation cannot see it, LIKE BINARY can.
        CatalogueCategoryTranslation::where('catalogue_category_id', CatalogueCategory::where('legacy_id', 41)->value('id'))
            ->where('locale', 'ru')->update(['seo_keywords' => 'Nandu']);
        // The premise of one left-behind field changes in legacy.
        $source->sentinels['sort_products_filled'] = 2;

        $report = (new CategoryFieldsReconciler($source))->run();
        $text = implode("\n", $report->lines);

        $this->assertFalse($report->ok);
        $this->assertStringContainsString('[MISMATCH] порядок фільтрів: збігається по категоріях', $text);
        $this->assertStringContainsString('[MISMATCH] ключові слова, ru: значень збігається (LIKE BINARY)', $text);
        $this->assertStringContainsString('[MISMATCH] легасі: sort_products_filled', $text);
    }
}
