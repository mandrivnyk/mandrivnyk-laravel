<?php

namespace App\Modules\Content\Etl;

use App\Modules\Content\Models\StaticPage;
use App\Modules\Content\Models\StaticPageTranslation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * `content:pages:import` — docs/tasks/P-308-the-static-pages-have-no-table.md.
 *
 * A legacy row is a language: `route '*'` = ru, `route 'ua/*'` = uk. Nothing in the data says
 * which two rows are the same page (`sort` is not the key: `o-nas/` is 10, `pro-nas/` 8),
 * so PAIRS is a list read by a person from the names of the rows (2026-10-17). A row that is
 * neither in PAIRS nor in SINGLES, and a route that is neither of the two, stop the run
 * naming the id: nothing is skipped silently.
 *
 * Nothing is cleaned: slugs, names, titles and HTML come across byte for byte, the hidden
 * rows (`status 0`) too. The page takes status, order and time from its primary row (the
 * Russian one, as ADR 0009 has the ETL fill `ru`); what the Ukrainian row says differently
 * about status or order is counted by `PageReconciler`, not decided here.
 *
 * Idempotent: translations are matched by their own `legacy_id`, pages by the primary row's.
 * Rows with `legacy_id IS NULL` are hand-made and never touched.
 */
class PageImporter
{
    /** Russian legacy id => Ukrainian legacy id of the same page. */
    public const PAIRS = [
        1 => 16,   // contact/ - kontakti/
        2 => 11,   // dostavka-i-oplata/ - dostavka-ta-oplata/
        3 => 12,   // garantiya/ - garantya/
        4 => 9,    // kak-vzyat-naprokat-... (same slug; hidden)
        5 => 14,   // sposoby-oplaty/ - sposobi-oplati/ (hidden)
        6 => 10,   // pravila-prokata-i-kompensatsiya/ - pravila-prokatu-ta-kompensatsya/
        7 => 13,   // snaryazhenie-dlya-turizma-bu/ - sporyadzhennya-dlya-turizmu-bv/
        8 => 15,   // o-nas/ - pro-nas/
        20 => 19,  // faq/ - faq/
    ];

    /** Legacy ids that are a page of one language by design. */
    public const SINGLES = [
        22 => 'uk',  // privacy-policy/, no Russian row
    ];

    private const ROUTES = ['*' => 'ru', 'ua/*' => 'uk'];

    public function __construct(private readonly LegacyPageSource $legacy) {}

    public function import(): PageImportSummary
    {
        $summary = new PageImportSummary;
        $rows = $this->legacy->pages()->keyBy(fn ($r) => (int) $r->id);

        $this->assertKnown($rows);

        DB::transaction(function () use ($rows, $summary) {
            $groups = [];   // primary legacy id => [locale => row]
            $inPairs = [];
            foreach (self::PAIRS as $ru => $uk) {
                $inPairs[$ru] = $inPairs[$uk] = true;
                $members = array_filter(['ru' => $rows[$ru] ?? null, 'uk' => $rows[$uk] ?? null]);
                if ($members !== []) {
                    $primary = isset($members['ru']) ? $ru : $uk;
                    $groups[$primary] = $members;
                }
            }
            foreach (self::SINGLES as $id => $locale) {
                if (isset($rows[$id])) {
                    $groups[$id] = [$locale => $rows[$id]];
                }
            }

            $translationIds = [];
            foreach ($groups as $primaryId => $members) {
                $primary = $members['ru'] ?? $members['uk'];
                $page = StaticPage::firstOrNew(['legacy_id' => $primaryId]);
                $page->fill([
                    'is_published' => (int) $primary->status === 1,
                    'sort' => (int) $primary->sort,
                    'created_at' => $primary->create_datetime,
                    'updated_at' => $primary->update_datetime,
                ]);
                $this->save($page, $summary, 'pages');
                $summary->pages++;
                count($members) === 2 ? $summary->paired++ : $summary->single++;

                foreach ($members as $locale => $row) {
                    $translation = StaticPageTranslation::firstOrNew(['legacy_id' => (int) $row->id]);
                    $translation->fill([
                        'static_page_id' => $page->id,
                        'locale' => $locale,
                        'slug' => $row->url,
                        'name' => $row->name,
                        'title' => $row->title,
                        'content' => $row->content,
                        'created_at' => $row->create_datetime,
                        'updated_at' => $row->update_datetime,
                    ]);
                    $this->save($translation, $summary, 'translations');
                    $summary->translations++;
                    $translationIds[] = (int) $row->id;
                }
            }

            // Rows legacy no longer carries; the hand-made ones (legacy_id NULL) stay.
            $summary->pruned += StaticPageTranslation::whereNotNull('legacy_id')->whereNotIn('legacy_id', $translationIds)->delete();
            $summary->pruned += StaticPage::whereNotNull('legacy_id')->whereNotIn('legacy_id', array_keys($groups))->delete();
        });

        return $summary;
    }

    private function assertKnown($rows): void
    {
        $bad = [];
        $expectedLocale = [];
        foreach (self::PAIRS as $ru => $uk) {
            $expectedLocale[$ru] = 'ru';
            $expectedLocale[$uk] = 'uk';
        }
        foreach (self::SINGLES as $id => $locale) {
            $expectedLocale[$id] = $locale;
        }

        foreach ($rows as $id => $row) {
            $locale = self::ROUTES[$row->route] ?? null;
            if ($locale === null) {
                $bad[] = "id {$id}: unknown route";

                continue;
            }
            if (! isset($expectedLocale[$id])) {
                $bad[] = "id {$id}: not in PAIRS or SINGLES";
            } elseif ($expectedLocale[$id] !== $locale) {
                $bad[] = "id {$id}: route says {$locale}, the list says {$expectedLocale[$id]}";
            }
        }

        if ($bad !== []) {
            throw new RuntimeException('shop_page rows outside the list, nothing imported: '.implode('; ', $bad));
        }
    }

    private function save(Model $model, PageImportSummary $summary, string $kind): void
    {
        $created = ! $model->exists;
        $changed = $model->isDirty();
        $model->save();

        $suffix = $created ? 'Created' : ($changed ? 'Updated' : 'Unchanged');
        $summary->{$kind.$suffix}++;
    }
}
