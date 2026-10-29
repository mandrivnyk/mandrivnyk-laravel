<?php

namespace Tests\Feature\Content;

use App\Modules\Content\Etl\PageImporter;
use App\Modules\Content\Etl\PageReconciler;
use App\Modules\Content\Models\StaticPage;
use App\Modules\Content\Models\StaticPageTranslation;
use App\Modules\Content\OurPages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Content\FakeLegacyPageSource;
use Tests\TestCase;

/**
 * docs/tasks/P-550: a page edited in the admin is OURS. The import does not write it and does not delete it; the reconciliation
 * does not compare its status and texts, and says how many pages that is. A page nobody edited is compared as it always was.
 */
class OurPagesTest extends TestCase
{
    use RefreshDatabase;

    /** Ten legacy rows that make nine pages: 1/16, 2/11, 3/12, 4/9, 5/14, 6/10, 7/13, 8/15 and 20/19; plus 22 - ten pages. */
    private function legacy(): FakeLegacyPageSource
    {
        $source = new FakeLegacyPageSource;
        foreach (PageImporter::PAIRS as $ru => $uk) {
            $source->add($ru, 'ru/*', "ru-{$ru}/", "Страница {$ru}", "<p>ru {$ru}</p>\r\n", 1, $ru);
            $source->add($uk, '*', "uk-{$uk}/", "Сторінка {$uk}", "<p>uk {$uk}</p>\r\n", 1, $ru);
        }

        return $source->add(22, '*', 'privacy-policy/', 'Політика', '<p>політика</p>', 1, 30);
    }

    private function edited(int $legacyId, string $text = '<p>НАШ ТЕКСТ</p>'): StaticPage
    {
        $page = StaticPage::where('legacy_id', $legacyId)->firstOrFail();
        $page->translations()->update(['content' => $text, 'name' => 'Наша назва']);
        $page->update(['is_published' => false]);
        OurPages::mark($page);

        return $page->fresh();
    }

    public function test_a_second_import_does_not_overwrite_the_page_we_edited(): void
    {
        $source = $this->legacy();
        (new PageImporter($source))->import();
        $page = $this->edited(6);
        $ours = $page->translations()->orderBy('locale')->get()->map->only(['slug', 'name', 'title', 'description', 'content'])->all();

        // The legacy moves on: the text, the name and the status change in the source.
        $source->add(6, 'ru/*', 'ru-6/', 'Страница 6 НОВАЯ', '<p>legacy moved</p>', 1, 6)->add(10, '*', 'uk-10/', 'Сторінка 10 НОВА', '<p>legacy moved</p>', 1, 6);
        $summary = (new PageImporter($source))->import();

        $this->assertSame(1, $summary->ours);
        $after = $page->fresh();
        $this->assertFalse($after->is_published, 'the status we set stays');
        $this->assertSame($ours, $after->translations()->orderBy('locale')->get()->map->only(['slug', 'name', 'title', 'description', 'content'])->all());
        $this->assertSame(10, StaticPage::count());
        $this->assertSame(19, StaticPageTranslation::count());
    }

    public function test_a_page_nobody_edited_is_still_overwritten_by_the_import(): void
    {
        $source = $this->legacy();
        (new PageImporter($source))->import();
        $this->edited(6);

        $source->add(7, 'ru/*', 'ru-7/', 'Страница 7 НОВАЯ', '<p>moved</p>', 1, 7);
        $summary = (new PageImporter($source))->import();

        $this->assertSame('Страница 7 НОВАЯ', StaticPageTranslation::where('legacy_id', 7)->value('name'));
        $this->assertSame(1, $summary->translationsUpdated);
    }

    public function test_a_page_we_edited_is_not_pruned_when_the_legacy_loses_its_row(): void
    {
        $source = $this->legacy();
        (new PageImporter($source))->import();
        $page = $this->edited(6);

        $source->remove(6)->remove(10)->remove(5);
        $summary = (new PageImporter($source))->import();

        $this->assertTrue(StaticPage::whereKey($page->id)->exists());
        $this->assertSame('<p>НАШ ТЕКСТ</p>', $page->translations()->where('locale', 'ru')->value('content'));
        $this->assertSame(1, $summary->oursGone);
        $this->assertFalse(StaticPage::where('legacy_id', 5)->exists(), 'a page that is not ours is pruned as before');
    }

    public function test_the_reconciliation_does_not_compare_our_page_and_says_how_many_there_are(): void
    {
        $source = $this->legacy();
        (new PageImporter($source))->import();
        $this->edited(6);

        $report = (new PageReconciler($source))->run();
        $text = implode("\n", $report->lines);

        $this->assertTrue($report->ok, $text);
        $this->assertStringContainsString('сторінок: звірено 9 із 10, 1 пропущено', $text);
        $this->assertStringContainsString('legacy id: 6)', $text, 'and which page it is');
        $this->assertStringContainsString('[OK] content: MD5 легасі = MD5 у нашій базі: legacy=17 app=17', $text, 'the 17 rows of the nine other pages were compared');
    }

    public function test_the_line_is_printed_when_nothing_is_ours_too(): void
    {
        $source = $this->legacy();
        (new PageImporter($source))->import();

        $text = implode("\n", (new PageReconciler($source))->run()->lines);

        $this->assertStringContainsString('сторінок: звірено 10 із 10, 0 пропущено', $text);
        $this->assertStringContainsString('[OK] content: MD5 легасі = MD5 у нашій базі: legacy=19 app=19', $text);
    }

    public function test_a_page_without_our_edit_that_differs_still_turns_the_reconciliation_red(): void
    {
        $source = $this->legacy();
        (new PageImporter($source))->import();
        $this->edited(6);
        StaticPageTranslation::where('legacy_id', 7)->update(['content' => '<p>drifted</p>']);
        StaticPage::where('legacy_id', 5)->update(['is_published' => false]);

        $report = (new PageReconciler($source))->run();
        $text = implode("\n", $report->lines);

        $this->assertFalse($report->ok);
        $this->assertStringContainsString('розбіжність, legacy_id: 7', $text);
        $this->assertStringContainsString('[MISMATCH] опубліковані сторінки', $text);
        $this->assertStringContainsString('сторінок: звірено 9 із 10, 1 пропущено', $text);
    }

    public function test_what_an_edit_cannot_move_is_still_compared_for_our_page(): void
    {
        $source = $this->legacy();
        (new PageImporter($source))->import();
        $this->edited(6);
        StaticPageTranslation::where('legacy_id', 6)->update(['slug' => 'moved/']);

        $report = (new PageReconciler($source))->run();

        $this->assertFalse($report->ok);
        $this->assertStringContainsString('slug: рядків збігається байт-у-байт (LIKE BINARY): legacy=19 app=18', implode("\n", $report->lines));
    }
}
