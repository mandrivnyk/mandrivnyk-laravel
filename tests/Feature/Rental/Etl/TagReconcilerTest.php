<?php

namespace Tests\Feature\Rental\Etl;

use App\Modules\Rental\Etl\ReconciliationReport;
use App\Modules\Rental\Etl\TagImporter;
use App\Modules\Rental\Etl\TagReconciler;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueTag;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\Rental\FakeLegacyTagSource;
use Tests\TestCase;

/**
 * docs/tasks/P-92-product-tags-keywords.md, "звірка зелена, очікування
 * виведене з легасі" (P-47). A reconciliation that cannot fail proves nothing,
 * so most of these break the imported data one way and expect a red line.
 */
class TagReconcilerTest extends TestCase
{
    use RefreshDatabase;

    private function product(int $legacyId): void
    {
        $category = CatalogueCategory::create(['sort' => $legacyId, 'is_active' => true]);
        CatalogueProduct::create([
            'catalogue_category_id' => $category->id, 'slug' => "product-{$legacyId}", 'is_rentable' => true,
            'max_quantity' => 1, 'servicing_days' => 0, 'legacy_id' => $legacyId,
        ]);
    }

    private function imported(): FakeLegacyTagSource
    {
        $this->product(100);
        $this->product(101);
        $this->product(102);

        $source = (new FakeLegacyTagSource)
            ->addTag(1, 'палатки Tramp')->addTag(2, 'Палатки TRAMP')->addTag(3, 'Ñandu')
            ->addLink(100, 1)->addLink(100, 2)->addLink(101, 3)
            ->addUk(1, 'намети Tramp')->addUk(3, 'Ñанду')->addUk(99, 'сирота');
        (new TagImporter($source))->import();

        return $source;
    }

    private function report(FakeLegacyTagSource $source): ReconciliationReport
    {
        return (new TagReconciler($source))->run();
    }

    private function text(ReconciliationReport $r): string
    {
        return implode("\n", $r->lines);
    }

    public function test_it_is_green_on_a_faithful_import_and_counts_both_sides(): void
    {
        $r = $this->report($this->imported());

        $this->assertTrue($r->ok, $this->text($r));
        $this->assertStringContainsString('[OK] catalogue_tags (COUNT): legacy=3 app=3', $this->text($r));
        $this->assertStringContainsString('[OK] catalogue_product_tag (COUNT): legacy=3 app=3', $this->text($r));
        $this->assertStringContainsString('[OK] catalogue_tag_translations, locale=uk (COUNT): legacy=2 app=2', $this->text($r));
        $this->assertStringContainsString('[OK] товарів без тегів (COUNT): legacy=1 app=1', $this->text($r));
    }

    public function test_it_measures_case_differences_and_orphan_ukrainian_names_without_failing(): void
    {
        $r = $this->report($this->imported());

        $this->assertStringContainsString('різняться лише регістром: 1 груп (2 рядків)', $this->text($r));
        $this->assertStringContainsString('на тегах поза зоною або без тега взагалі: 1 (tag id: 99)', $this->text($r));
        $this->assertTrue($r->ok);
    }

    public function test_it_catches_a_diacritic_swapped_by_the_collation(): void
    {
        $source = $this->imported();
        // Same length, differs from legacy by a diacritic only: `=` would say equal.
        DB::table('catalogue_tag_translations')->where('name', 'Ñandu')->update(['name' => 'Nandu']);

        $r = $this->report($source);

        $this->assertFalse($r->ok);
        $this->assertStringContainsString('[MISMATCH] назва тега, ru: значень збігається', $this->text($r));
    }

    public function test_it_catches_a_lost_ukrainian_name(): void
    {
        $source = $this->imported();
        DB::table('catalogue_tag_translations')->where('locale', 'uk')->limit(1)->delete();

        $r = $this->report($source);

        $this->assertFalse($r->ok);
        $this->assertStringContainsString('[MISMATCH] catalogue_tag_translations, locale=uk (COUNT)', $this->text($r));
    }

    public function test_it_catches_an_empty_translation_row(): void
    {
        $source = $this->imported();
        $tag = CatalogueTag::where('legacy_id', 2)->first();
        $tag->translations()->create(['locale' => 'uk', 'name' => '']);

        $r = $this->report($source);

        $this->assertFalse($r->ok);
        $this->assertStringContainsString('[MISMATCH] рядків перекладу з порожньою назвою', $this->text($r));
    }

    public function test_it_catches_a_swapped_link_even_when_the_totals_agree(): void
    {
        $source = $this->imported();
        // Move product 101's tag onto product 102: count unchanged, pair wrong.
        DB::table('catalogue_product_tag')
            ->where('catalogue_product_id', CatalogueProduct::where('legacy_id', 101)->value('id'))
            ->update(['catalogue_product_id' => CatalogueProduct::where('legacy_id', 102)->value('id')]);

        $r = $this->report($source);

        $this->assertFalse($r->ok);
        $this->assertStringContainsString('[OK] catalogue_product_tag (COUNT)', $this->text($r));
        $this->assertStringContainsString('[MISMATCH] звʼязки товар:тег: збігаються', $this->text($r));
        $this->assertStringContainsString('101:3', $this->text($r));
    }

    public function test_it_catches_a_tag_an_empty_product_should_not_have(): void
    {
        $source = $this->imported();
        DB::table('catalogue_product_tag')->insert([
            'catalogue_product_id' => CatalogueProduct::where('legacy_id', 102)->value('id'),
            'catalogue_tag_id' => CatalogueTag::where('legacy_id', 1)->value('id'),
        ]);

        $r = $this->report($source);

        $this->assertFalse($r->ok);
        $this->assertStringContainsString('[MISMATCH] товарів без тегів (COUNT)', $this->text($r));
    }

    public function test_it_goes_red_the_day_legacy_gets_a_product_keyword(): void
    {
        $source = $this->imported();
        $this->assertTrue($this->report($source)->ok);

        $source->addKeywords(100, 'щось');

        $r = $this->report($source);
        $this->assertFalse($r->ok);
        $this->assertStringContainsString('[MISMATCH] товарів зони з непорожніми meta_keywords', $this->text($r));
        // Content is never printed.
        $this->assertStringNotContainsString('щось', $this->text($r));
    }
}
