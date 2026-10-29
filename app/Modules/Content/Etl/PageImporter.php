<?php

namespace App\Modules\Content\Etl;

use App\Modules\Content\Models\StaticPage;
use App\Modules\Content\Models\StaticPageTranslation;
use App\Modules\Content\OurPages;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * `content:pages:import` — docs/tasks/P-308-the-static-pages-have-no-table.md.
 *
 * A legacy row is a language: `route '*'` = uk, `route 'ru/*'` = ru (production moved Ukrainian to
 * the root and Russian under /ru/ in step 17 of its SEO plan; before the 2026-09-18 dump it was
 * the other way round: `'*'` = ru, `'ua/*'` = uk — P-330). The ids did not move, only the route
 * column did, so the language of every legacy id is the same as before. Nothing in the data says
 * which two rows are the same page (`sort` is not the key: `o-nas/` is 10, `pro-nas/` 8),
 * so PAIRS is a list read by a person from the names of the rows (2026-10-17). A row that is
 * neither in PAIRS, SINGLES nor SKIPPED, and a route that is neither of the two, stop the run
 * naming the id: nothing is skipped silently. SKIPPED is the named list of rows that are not
 * static pages by the owner's decision (intent landings, P-321).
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

    /**
     * Rows deliberately not imported, id => reason. The intent landings (step 18 of the production
     * SEO plan) are served by P-321: their body is generated from the tariffs and `content` is
     * empty by design, so they are not text pages (owner, 2026-10-17). Each one still has to
     * carry a known route and an empty `content`: a landing that gains text is not what the
     * reason says, and stops the run.
     */
    public const SKIPPED = [
        23 => 'serviced by P-321 (uk, prokat-sporyadzhennya-dlya-pokhodu/)',
        24 => 'serviced by P-321 (uk, prokat-na-vykhidni/)',
        25 => 'serviced by P-321 (uk, prokat-sporyadzhennya-dlya-grup/)',
        26 => 'serviced by P-321 (ru, prokat-snaryazheniya-dlya-pokhoda/)',
        27 => 'serviced by P-321 (ru, prokat-na-vykhodnye/)',
        28 => 'serviced by P-321 (ru, prokat-snaryazheniya-dlya-grupp/)',
    ];

    public const ROUTES = ['*' => 'uk', 'ru/*' => 'ru'];

    public function __construct(private readonly LegacyPageSource $legacy) {}

    public function import(): PageImportSummary
    {
        $summary = new PageImportSummary;
        $rows = $this->legacy->pages()->keyBy(fn ($r) => (int) $r->id);

        $this->assertKnown($rows);
        $summary->skipped = array_keys(array_intersect_key(self::SKIPPED, $rows->all()));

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
                if ($page->ours_since !== null) {
                    // P-550: edited here, so it is ours. Written by nobody but the admin; its rows are not pruned below.
                    $summary->ours++;
                    foreach ($members as $row) {
                        $translationIds[] = (int) $row->id;
                    }

                    continue;
                }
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
                        // P-346: the page's own meta description; an empty one is stored as absent.
                        'description' => ($row->description ?? '') === '' ? null : $row->description,
                        'content' => $row->content,
                        'created_at' => $row->create_datetime,
                        'updated_at' => $row->update_datetime,
                    ]);
                    $this->save($translation, $summary, 'translations');
                    $summary->translations++;
                    $translationIds[] = (int) $row->id;
                }
            }

            // Rows legacy no longer carries; the hand-made ones (legacy_id NULL) stay, and so do the pages that are ours
            // (P-550): a page edited here is not deleted because the legacy lost its row - that is for a person to decide,
            // and the reconciliation turns red on it.
            $ours = OurPages::ids();
            $summary->pruned += StaticPageTranslation::whereNotNull('legacy_id')->whereNotIn('legacy_id', $translationIds)->whereNotIn('static_page_id', $ours)->delete();
            $gone = StaticPage::whereNotNull('legacy_id')->whereNotIn('legacy_id', array_keys($groups));
            $summary->oursGone = (clone $gone)->whereIn('id', $ours)->count();
            $summary->pruned += $gone->whereNotIn('id', $ours)->delete();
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
            if (isset(self::SKIPPED[$id])) {
                if (! isset(self::ROUTES[$row->route])) {
                    $bad[] = "id {$id}: unknown route";
                } elseif ((string) $row->content !== '') {
                    $bad[] = "id {$id}: listed as skipped (".self::SKIPPED[$id].') but now has content';
                }

                continue;
            }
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
        // The times are legacy's and are always given (see import()). Eloquent's own stamping would put
        // now() into `updated_at` whenever a row changes but legacy's time is the one already stored
        // (the column is then not dirty): found when P-346 first updated an existing row.
        $model->timestamps = false;
        $model->save();

        $suffix = $created ? 'Created' : ($changed ? 'Updated' : 'Unchanged');
        $summary->{$kind.$suffix}++;
    }
}
