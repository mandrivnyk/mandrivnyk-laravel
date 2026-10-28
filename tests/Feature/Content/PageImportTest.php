<?php

namespace Tests\Feature\Content;

use App\Modules\Content\Etl\PageImporter;
use App\Modules\Content\Etl\PageReconciler;
use App\Modules\Content\Models\StaticPage;
use App\Modules\Content\Models\StaticPageTranslation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Content\FakeLegacyPageSource;
use Tests\TestCase;

/**
 * P-308: transformation rules against fixtures; no real legacy connection.
 */
class PageImportTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): FakeLegacyPageSource
    {
        $html = "<p>Ñandu &amp; Nandu</p>\r\n  <a href=\"/x\">  як є  </a>  \n";

        return (new FakeLegacyPageSource)
            ->add(8, 'ru/*', 'o-nas/', 'О нас', $html, 1, 10)
            ->add(15, '*', 'pro-nas/', 'Про нас', '<p>Про нас</p>', 1, 8, 'Заголовок')
            ->add(22, '*', 'privacy-policy/', 'Політика', '<p>100% _ \\ політика</p>', 1, 10)
            ->add(4, 'ru/*', 'hidden-ru/', 'Скрыта', '<p>x</p>', 0, 2)
            ->add(9, '*', 'hidden-ru/', 'Схована', '<p>y</p>', 0, 2);
    }

    public function test_rows_come_across_as_pairs_with_their_own_slugs_and_hidden_ones_too(): void
    {
        $summary = (new PageImporter($this->fixture()))->import();

        $this->assertSame(3, $summary->pages);
        $this->assertSame(2, $summary->paired);
        $this->assertSame(1, $summary->single);
        $this->assertSame(5, StaticPageTranslation::count());

        $page = StaticPage::where('legacy_id', 8)->first();
        $this->assertTrue($page->is_published);
        $this->assertSame(10, $page->sort);
        $this->assertSame(['o-nas/', 'pro-nas/'], $page->translations()->orderBy('locale')->pluck('slug')->all());
        $this->assertSame(15, (int) $page->translations()->where('locale', 'uk')->value('legacy_id'));
        $this->assertSame('2021-02-02 11:00:00', $page->updated_at->format('Y-m-d H:i:s'));

        $hidden = StaticPage::where('legacy_id', 4)->first();
        $this->assertFalse($hidden->is_published);
        $this->assertSame(2, $hidden->translations()->count());
        $this->assertSame(1, StaticPage::where('legacy_id', 22)->first()->translations()->count());
    }

    public function test_text_comes_across_byte_for_byte(): void
    {
        $source = $this->fixture();
        (new PageImporter($source))->import();

        foreach ($source->pages() as $row) {
            $t = StaticPageTranslation::where('legacy_id', $row->id)->first();
            $this->assertSame($row->content, $t->content);
            $this->assertSame($row->name, $t->name);
            $this->assertSame($row->title, $t->title);
            $this->assertSame($row->url, $t->slug);
        }
    }

    public function test_the_pages_own_description_comes_across_and_an_empty_one_is_stored_as_absent(): void
    {
        $source = $this->fixture()->add(19, '*', 'faq/', 'Часті питання', '<p>x</p>', 1, 3, 'Свій заголовок', description: 'Свій опис ☎ 093');
        $source->add(20, 'ru/*', 'faq/', 'FAQ', '<p>y</p>', 1, 3, description: '');
        (new PageImporter($source))->import();

        $this->assertSame('Свій опис ☎ 093', StaticPageTranslation::where('legacy_id', 19)->value('description'));
        $this->assertNull(StaticPageTranslation::where('legacy_id', 20)->value('description'), 'an empty row of shop_page_params is no description');
        $this->assertNull(StaticPageTranslation::where('legacy_id', 15)->value('description'), 'a page with no such row is none either');
    }

    public function test_updating_a_row_keeps_the_legacy_times_even_when_only_another_field_changed(): void
    {
        $source = $this->fixture()->add(19, '*', 'faq/', 'Часті питання', '<p>x</p>', 1, 3, 'Заголовок', '2020-01-01 10:00:00', '2021-02-02 11:00:00');
        (new PageImporter($source))->import();

        // Only the description changes; legacy's `update_datetime` is the same as before.
        $source->add(19, '*', 'faq/', 'Часті питання', '<p>x</p>', 1, 3, 'Заголовок', '2020-01-01 10:00:00', '2021-02-02 11:00:00', 'Новий опис');
        $summary = (new PageImporter($source))->import();

        $row = StaticPageTranslation::where('legacy_id', 19)->first();
        $this->assertSame(1, $summary->translationsUpdated);
        $this->assertSame('Новий опис', $row->description);
        $this->assertSame('2021-02-02 11:00:00', $row->updated_at->format('Y-m-d H:i:s'), 'the time is legacy\'s, not the time of the import');
        $this->assertSame('2020-01-01 10:00:00', $row->created_at->format('Y-m-d H:i:s'));
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $source = $this->fixture();
        (new PageImporter($source))->import();
        $before = [StaticPage::count(), StaticPageTranslation::count(), StaticPage::orderBy('id')->get()->toJson(), StaticPageTranslation::orderBy('id')->get()->toJson()];

        $second = (new PageImporter($source))->import();

        $this->assertSame($before, [StaticPage::count(), StaticPageTranslation::count(), StaticPage::orderBy('id')->get()->toJson(), StaticPageTranslation::orderBy('id')->get()->toJson()]);
        $this->assertSame([0, 0, 3], [$second->pagesCreated, $second->pagesUpdated, $second->pagesUnchanged]);
        $this->assertSame([0, 0, 5], [$second->translationsCreated, $second->translationsUpdated, $second->translationsUnchanged]);
    }

    public function test_a_changed_source_row_updates_in_place_and_a_gone_row_is_pruned(): void
    {
        $source = $this->fixture();
        (new PageImporter($source))->import();
        $id = StaticPageTranslation::where('legacy_id', 22)->value('id');

        $source->add(22, '*', 'privacy-policy/', 'Політика 2', '<p>new</p>')->remove(9);
        $summary = (new PageImporter($source))->import();

        $this->assertSame('Політика 2', StaticPageTranslation::find($id)->name);
        $this->assertSame(1, $summary->translationsUpdated);
        $this->assertSame(1, $summary->pruned);
        $this->assertSame(4, StaticPageTranslation::count());
    }

    public function test_hand_made_rows_are_left_alone(): void
    {
        $page = StaticPage::create(['is_published' => true, 'sort' => 1]);
        StaticPageTranslation::create(['static_page_id' => $page->id, 'locale' => 'uk', 'slug' => 'own/', 'name' => 'Own', 'content' => 'x']);

        (new PageImporter($this->fixture()))->import();

        $this->assertTrue(StaticPageTranslation::where('slug', 'own/')->exists());
        $this->assertTrue(StaticPage::whereKey($page->id)->exists());
    }

    public function test_a_row_outside_the_list_stops_the_run_naming_the_id(): void
    {
        $source = $this->fixture()->add(77, '*', 'new/', 'Нова', 'x');

        try {
            (new PageImporter($source))->import();
            $this->fail('expected a RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('id 77', $e->getMessage());
        }
        $this->assertSame(0, StaticPage::count());
    }

    public function test_an_unknown_route_stops_the_run(): void
    {
        $source = $this->fixture()->add(1, 'de/*', 'kontakt/', 'Kontakt', 'x');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('id 1: unknown route');
        (new PageImporter($source))->import();
    }

    public function test_the_reconciliation_matches_a_clean_import_and_catches_a_changed_byte(): void
    {
        $source = $this->fixture();
        (new PageImporter($source))->import();

        $ok = (new PageReconciler($source))->run();
        $this->assertTrue($ok->ok, implode("\n", $ok->lines));
        $this->assertStringContainsString('[OK] static_page_translations (COUNT): legacy=5 app=5', implode("\n", $ok->lines));

        // Same letters, one diacritic apart: an accent-blind comparison would not notice.
        StaticPageTranslation::where('legacy_id', 8)->update(['name' => 'О нaс', 'content' => str_replace('Ñ', 'N', $source->pages()->firstWhere('id', 8)->content)]);
        $bad = (new PageReconciler($source))->run();
        $this->assertFalse($bad->ok);
        $this->assertStringContainsString('розбіжність, legacy_id: 8', implode("\n", $bad->lines));
    }

    public function test_a_snapshot_only_address_appearing_in_legacy_turns_the_report_red(): void
    {
        $source = $this->fixture();
        (new PageImporter($source))->import();
        $source->add(88, 'ru/*', 'prokat-na-vykhodnye/', 'Выходные', 'x');

        $report = (new PageReconciler($source))->run();

        $this->assertFalse($report->ok);
        $this->assertStringContainsString('[MISMATCH] адрес знімка', implode("\n", $report->lines));
    }

    public function test_the_named_landings_are_skipped_not_imported_and_do_not_turn_the_guard_red(): void
    {
        $source = $this->fixture()
            ->add(23, '*', 'prokat-sporyadzhennya-dlya-pokhodu/', 'Лендінг', '', 1, 20)
            ->add(26, 'ru/*', 'prokat-snaryazheniya-dlya-pokhoda/', 'Лендинг', '', 1, 20);

        $summary = (new PageImporter($source))->import();

        $this->assertSame([23, 26], $summary->skipped);
        $this->assertSame(5, StaticPageTranslation::count());
        $this->assertFalse(StaticPageTranslation::whereIn('legacy_id', [23, 26])->exists());

        $report = (new PageReconciler($source))->run();
        $this->assertTrue($report->ok, implode("\n", $report->lines));
    }

    public function test_a_named_landing_that_gains_text_stops_the_run(): void
    {
        $source = $this->fixture()->add(23, '*', 'prokat-sporyadzhennya-dlya-pokhodu/', 'Лендінг', '<p>text</p>', 1, 20);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('id 23: listed as skipped');
        (new PageImporter($source))->import();
    }

    public function test_the_retired_ua_route_is_an_unknown_route_now(): void
    {
        $source = $this->fixture()->add(16, 'ua/*', 'kontakti/', 'Контакти', 'x');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('id 16: unknown route');
        (new PageImporter($source))->import();
    }
}
