<?php

namespace Tests\Feature\Rental\Etl;

use App\Modules\Rental\Etl\CatalogueImporter;
use App\Modules\Rental\Etl\CatalogueReconciler;
use App\Modules\Rental\Models\CatalogueCategoryTranslation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Rental\FakeLegacyCatalogueSource;
use Tests\TestCase;

/**
 * docs/tasks/P-112-category-texts.md: description, seo_title and
 * seo_description of a category reach the translation rows, ru from the
 * `shop_category` columns and uk from `mylang`; `summary` has no source and
 * stays NULL; a missing uk name creates no uk row.
 */
class CategoryTextsImportTest extends TestCase
{
    use RefreshDatabase;

    private const HTML = "<p>Палатки &amp; «намети» Ñ</p>\n<ul><li>раз</li></ul>\r\n<p>два</p>";

    private function fixture(): FakeLegacyCatalogueSource
    {
        $s = new FakeLegacyCatalogueSource;

        // 1: everything, both languages; the uk description is 8000 chars of HTML,
        // the uk meta description is the measured 292-character maximum.
        $s->addCategory(1, 0, 'Прокат', true, 'Прокат uk');
        $s->setCategoryTexts(1, self::HTML, 'Заголовок Ñ', 'Опис Ñ');
        $s->addCategoryUkText('description', 1, str_repeat('<p>Довгий опис.</p>', 421))
            ->addCategoryUkText('meta_title', 1, 'Заголовок uk')
            ->addCategoryUkText('meta_description', 1, str_repeat('ї', 292));

        // 2: ru only, no uk name at all.
        $s->addCategory(2, 1, 'Намети', true);
        $s->setCategoryTexts(2, 'Опис 2', 'Заголовок 2', 'Мета 2');

        // 3: nothing written in ru (null, blank, whitespace); uk row exists with name only.
        $s->addCategory(3, 1, 'Рюкзаки', true, 'Рюкзаки uk');
        $s->setCategoryTexts(3, '', '   ', null);

        // 4: uk texts but no uk name -> no uk row can exist.
        $s->addCategory(4, 1, 'Спальники', true);
        $s->addCategoryUkText('description', 4, 'Осиротілий опис');

        // Out of scope store category with a uk text must not matter.
        $s->addCategoryUkText('description', 99, 'Магазин');

        return $s;
    }

    private function tr(int $legacyId, string $locale): ?CatalogueCategoryTranslation
    {
        return CatalogueCategoryTranslation::query()
            ->whereHas('category', fn ($q) => $q->where('legacy_id', $legacyId))
            ->where('locale', $locale)
            ->first();
    }

    public function test_texts_are_carried_in_both_languages(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $ru = $this->tr(1, 'ru');
        $this->assertSame(self::HTML, $ru->description);
        $this->assertSame('Заголовок Ñ', $ru->seo_title);
        $this->assertSame('Опис Ñ', $ru->seo_description);

        $uk = $this->tr(1, 'uk');
        $this->assertSame(str_repeat('<p>Довгий опис.</p>', 421), $uk->description);
        $this->assertSame('Заголовок uk', $uk->seo_title);
    }

    public function test_a_292_character_meta_description_arrives_whole(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $this->assertSame(str_repeat('ї', 292), $this->tr(1, 'uk')->seo_description);
    }

    public function test_html_is_byte_for_byte(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $this->assertSame(md5(self::HTML), md5($this->tr(1, 'ru')->description));
    }

    public function test_missing_uk_name_creates_no_uk_row_and_no_empty_row(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $this->assertNull($this->tr(2, 'uk'));
        $this->assertNull($this->tr(4, 'uk'));
        $this->assertSame(2, CatalogueCategoryTranslation::where('locale', 'uk')->count());
        $this->assertSame(4, CatalogueCategoryTranslation::where('locale', 'ru')->count());
    }

    public function test_empty_in_legacy_stays_null_never_an_empty_string(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        foreach (['description', 'seo_title', 'seo_description'] as $column) {
            $this->assertNull($this->tr(3, 'ru')->{$column}, "3/ru {$column}");
            $this->assertNull($this->tr(3, 'uk')->{$column}, "3/uk {$column}");
            $this->assertSame(0, CatalogueCategoryTranslation::where($column, '')->count(), $column);
        }
    }

    public function test_summary_stays_empty_everywhere(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $this->assertSame(6, CatalogueCategoryTranslation::count());
        $this->assertSame(0, CatalogueCategoryTranslation::whereNotNull('summary')->count());
    }

    public function test_keywords_from_the_other_importer_survive_a_rerun(): void
    {
        (new CatalogueImporter($this->fixture()))->import();
        $this->tr(1, 'ru')->update(['seo_keywords' => 'палатки, намети']);

        (new CatalogueImporter($this->fixture()))->import();

        $this->assertSame('палатки, намети', $this->tr(1, 'ru')->seo_keywords);
    }

    public function test_second_run_changes_nothing(): void
    {
        (new CatalogueImporter($this->fixture()))->import();
        $before = CatalogueCategoryTranslation::orderBy('id')->get()->toArray();

        (new CatalogueImporter($this->fixture()))->import();

        $this->assertSame($before, CatalogueCategoryTranslation::orderBy('id')->get()->toArray());
    }

    public function test_reconciliation_is_green_and_says_what_should_arrive(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $report = (new CatalogueReconciler($this->fixture()))->run();

        $text = implode("\n", $report->lines);
        $this->assertTrue($report->ok, $text);
        $this->assertStringContainsString('категорія, description, ru: має приїхати (COUNT)', $text);
        $this->assertStringContainsString('категорія, seo_description, uk: має приїхати (COUNT)', $text);
        $this->assertStringContainsString('uk description категорій: у легасі 3, поза зоною імпорту 1, без українського імені (не перенесено) 1', $text);
    }

    public function test_reconciliation_fails_on_lost_invented_and_diacritic_swapped_text(): void
    {
        (new CatalogueImporter($this->fixture()))->import();
        $this->tr(2, 'ru')->update(['description' => null]);
        $this->tr(1, 'ru')->update(['seo_description' => 'Опис N']);
        $this->tr(3, 'uk')->update(['seo_title' => 'Вигадано']);
        $this->tr(1, 'ru')->update(['summary' => 'Анонс']);

        $report = (new CatalogueReconciler($this->fixture()))->run();

        $text = implode("\n", $report->lines);
        $this->assertFalse($report->ok);
        $this->assertStringContainsString('[MISMATCH] категорія, description, ru', $text);
        $this->assertStringContainsString('[MISMATCH] категорія, seo_description, ru', $text);
        $this->assertStringContainsString('[MISMATCH] категорія, seo_title, uk', $text);
        $this->assertStringContainsString('[MISMATCH] категорія, summary заповнено', $text);
    }
}
