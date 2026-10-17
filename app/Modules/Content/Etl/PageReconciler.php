<?php

namespace App\Modules\Content\Etl;

use App\Modules\Rental\Etl\ReconciliationReport;
use Illuminate\Support\Facades\DB;

/**
 * `content:pages:verify` — docs/tasks/P-308-the-static-pages-have-no-table.md.
 *
 * Expectations are built from the legacy rows and the pairing list, never from what the
 * importer wrote. Text is compared with `LIKE BINARY` (the app collation ignores case and
 * diacritics) and by MD5: the legacy server's own MD5 of `content`, the MD5 of what PHP read,
 * and the MD5 the app database computes must be one value. There is no money on a page.
 *
 * Lines that are not checks (differences of order inside a pair, hand-made rows) are `info`.
 */
class PageReconciler
{
    /** Addresses the 2026-09-22 snapshot has and the 2026-09-14 dump does not (step 18 landings). */
    public const SNAPSHOT_ONLY = [
        'prokat-na-vykhidni/', 'prokat-sporyadzhennya-dlya-grup/', 'prokat-sporyadzhennya-dlya-pokhodu/',
        'prokat-na-vykhodnye/', 'prokat-snaryazheniya-dlya-grupp/', 'prokat-snaryazheniya-dlya-pokhoda/',
    ];

    private const ROUTES = PageImporter::ROUTES;

    public function __construct(private readonly LegacyPageSource $legacy) {}

    public function run(): ReconciliationReport
    {
        $report = new ReconciliationReport;
        $all = $this->legacy->pages()->keyBy(fn ($r) => (int) $r->id);
        $rows = $all->except(array_keys(PageImporter::SKIPPED));

        $this->scope($report, $all, $rows);
        $this->counts($report, $rows);
        $this->pairs($report, $rows);
        $this->texts($report, $rows);

        return $report;
    }

    private function scope(ReconciliationReport $report, $all, $rows): void
    {
        $report->info('-- Замір легасі (не перевірки) --');
        $skipped = $all->only(array_keys(PageImporter::SKIPPED));
        $report->info(sprintf(
            'свідомо пропущено (PageImporter::SKIPPED, обслуговується P-321): %d рядків, legacy id %s; з непорожнім content: %d',
            $skipped->count(),
            $skipped->keys()->implode(', ') ?: '-',
            $skipped->filter(fn ($r) => (string) $r->content !== '')->count(),
        ));
        $report->info(sprintf(
            'shop_page: %d рядків, опублікованих %d, схованих %d; доменів %d; рядків з parent_id %d; url != full_url: %d',
            $rows->count(),
            $rows->where('status', 1)->count(),
            $rows->where('status', 0)->count(),
            $rows->pluck('domain')->unique()->count(),
            $rows->filter(fn ($r) => $r->parent_id !== null)->count(),
            $rows->filter(fn ($r) => $r->url !== $r->full_url)->count(),
        ));

        $expected = [];
        foreach (PageImporter::PAIRS as $ru => $uk) {
            $expected[$ru] = 'ru';
            $expected[$uk] = 'uk';
        }
        foreach (PageImporter::SINGLES as $id => $locale) {
            $expected[$id] = $locale;
        }
        $outside = $rows->keys()->filter(fn ($id) => ! isset($expected[$id]))->values()->all();
        $badRoute = $all->filter(fn ($r) => ! isset(self::ROUTES[$r->route]))->keys()->all();
        $report->check('рядків легасі поза списком пар (id: '.($outside === [] ? '-' : implode(', ', $outside)).')', 0, count($outside));
        $report->check('рядків легасі з невідомим route (id: '.($badRoute === [] ? '-' : implode(', ', $badRoute)).')', 0, count($badRoute));

        // Sentinel: the six addresses of the snapshot that the dump lacks. Red the day a fresh dump has them.
        // Since P-330 the six landings are in the dump and are named in SKIPPED; what turns red now
        // is a snapshot address under an id nobody has named.
        $present = $rows->filter(fn ($r) => in_array($r->url, self::SNAPSHOT_ONLY, true))->count();
        $report->check('адрес знімка під непойменованим id (мають лишатися 0; поява = потрібен огляд)', 0, $present);
        $report->check('пропущених рядків з непорожнім content (мають бути 0; текст = це вже не лендинг)', 0, $skipped->filter(fn ($r) => (string) $r->content !== '')->count());
    }

    private function counts(ReconciliationReport $report, $rows): void
    {
        $report->info('-- Кількості --');
        $report->check('static_page_translations (COUNT)', $rows->count(), DB::table('static_page_translations')->whereNotNull('legacy_id')->count());

        foreach (['ru', 'uk'] as $locale) {
            $report->check(
                "static_page_translations, locale={$locale} (COUNT)",
                $rows->filter(fn ($r) => (self::ROUTES[$r->route] ?? null) === $locale)->count(),
                DB::table('static_page_translations')->whereNotNull('legacy_id')->where('locale', $locale)->count(),
            );
        }

        $pages = collect(PageImporter::PAIRS)->filter(fn ($uk, $ru) => $rows->has($ru) || $rows->has($uk))->count()
            + collect(PageImporter::SINGLES)->filter(fn ($l, $id) => $rows->has($id))->count();
        $report->check('static_pages (COUNT)', $pages, DB::table('static_pages')->whereNotNull('legacy_id')->count());

        $primary = $this->primaryStatus($rows);
        $report->check('опубліковані сторінки (is_published = 1)', count(array_filter($primary)), DB::table('static_pages')->whereNotNull('legacy_id')->where('is_published', 1)->count());
        $report->check('сховані сторінки (is_published = 0)', count($primary) - count(array_filter($primary)), DB::table('static_pages')->whereNotNull('legacy_id')->where('is_published', 0)->count());

        $dupes = DB::table('static_page_translations')->select('locale', 'slug')->groupBy('locale', 'slug')->havingRaw('COUNT(*) > 1')->count();
        $report->check('повторів слага в межах мови (мають бути 0)', 0, $dupes);

        $unowned = DB::table('static_pages')->whereNull('legacy_id')->count() + DB::table('static_page_translations')->whereNull('legacy_id')->count();
        if ($unowned > 0) {
            $report->info(sprintf('  рядків поза ETL (legacy_id IS NULL), не звіряються: %d', $unowned));
        }
    }

    /** @return array<int, bool> primary legacy id => published */
    private function primaryStatus($rows): array
    {
        $out = [];
        foreach (PageImporter::PAIRS as $ru => $uk) {
            $primary = $rows[$ru] ?? $rows[$uk] ?? null;
            if ($primary !== null) {
                $out[(int) $primary->id] = (int) $primary->status === 1;
            }
        }
        foreach (PageImporter::SINGLES as $id => $locale) {
            if (isset($rows[$id])) {
                $out[$id] = (int) $rows[$id]->status === 1;
            }
        }

        return $out;
    }

    private function pairs(ReconciliationReport $report, $rows): void
    {
        $report->info('-- Пари uk/ru --');
        $both = 0;
        $statusDiffers = [];
        $sortDiffers = [];
        $wrongPage = [];
        foreach (PageImporter::PAIRS as $ru => $uk) {
            if (! $rows->has($ru) || ! $rows->has($uk)) {
                continue;
            }
            $both++;
            if ((int) $rows[$ru]->status !== (int) $rows[$uk]->status) {
                $statusDiffers[] = "{$ru}/{$uk}";
            }
            if ((int) $rows[$ru]->sort !== (int) $rows[$uk]->sort) {
                $sortDiffers[] = "{$ru}/{$uk}";
            }
            $pages = DB::table('static_page_translations')->whereIn('legacy_id', [$ru, $uk])->pluck('static_page_id')->unique()->count();
            if ($pages !== 1) {
                $wrongPage[] = "{$ru}/{$uk}";
            }
        }

        $report->check('сторінок з парою uk+ru у легасі та в нас: на одній сторінці', $both, $both - count($wrongPage));
        $withTwo = DB::table('static_page_translations')->whereNotNull('legacy_id')->select('static_page_id')->groupBy('static_page_id')->havingRaw('COUNT(*) = 2')->get()->count();
        $report->check('сторінок з двома мовами (COUNT)', $both, $withTwo);
        $single = DB::table('static_page_translations')->whereNotNull('legacy_id')->select('static_page_id')->groupBy('static_page_id')->havingRaw('COUNT(*) = 1')->get()->count();
        $singleSlugs = DB::table('static_page_translations')->whereNotNull('legacy_id')->whereIn('static_page_id', function ($q) {
            $q->select('static_page_id')->from('static_page_translations')->groupBy('static_page_id')->havingRaw('COUNT(*) = 1');
        })->pluck('slug', 'locale');
        $report->info(sprintf('сторінок з однією мовою: %d (%s)', $single, $singleSlugs->map(fn ($s, $l) => "{$l}: {$s}")->implode(', ')));
        $report->check('пар зі статусом, що різниться між мовами (сторінка бере статус ru; має бути 0)', 0, count($statusDiffers));
        $report->info(sprintf('пар з різним sort між мовами (сторінка бере sort ru): %d (ru/uk legacy id: %s)', count($sortDiffers), $sortDiffers === [] ? '-' : implode(', ', $sortDiffers)));
    }

    private function texts(ReconciliationReport $report, $rows): void
    {
        $report->info('-- Тексти --');
        $fields = ['slug' => 'url', 'name' => 'name', 'title' => 'title', 'content' => 'content'];

        foreach ($fields as $column => $source) {
            $legacyLength = 0;
            $bad = [];
            foreach ($rows as $id => $row) {
                $legacyLength += mb_strlen($row->{$source});
                $ok = DB::table('static_page_translations')
                    ->where('legacy_id', $id)
                    ->whereRaw("{$column} LIKE BINARY ?", [$this->escapeLike($row->{$source})])
                    ->exists();
                if (! $ok) {
                    $bad[] = $id;
                }
            }
            $appLength = (int) DB::table('static_page_translations')->whereNotNull('legacy_id')->sum(DB::raw("CHAR_LENGTH({$column})"));
            $report->check("{$column}: сума довжин (символів)", $legacyLength, $appLength);
            $report->check("{$column}: рядків збігається байт-у-байт (LIKE BINARY)", $rows->count(), $rows->count() - count($bad));
            if ($bad !== []) {
                $report->info('  розбіжність, legacy_id: '.implode(', ', $bad));
            }
        }

        $report->check(
            'content: сума довжин (байтів)',
            $rows->sum(fn ($r) => strlen($r->content)),
            (int) DB::table('static_page_translations')->whereNotNull('legacy_id')->sum(DB::raw('LENGTH(content)')),
        );

        $transport = [];
        $hash = [];
        foreach ($rows as $id => $row) {
            if (md5($row->content) !== $row->content_md5) {
                $transport[] = $id;
            }
            $app = DB::table('static_page_translations')->where('legacy_id', $id)->value(DB::raw('MD5(content)'));
            if ($app !== $row->content_md5) {
                $hash[] = $id;
            }
        }
        $report->check('content: MD5 на сервері легасі = MD5 того, що прочитав PHP (читання без спотворень)', $rows->count(), $rows->count() - count($transport));
        $report->check('content: MD5 легасі = MD5 у нашій базі', $rows->count(), $rows->count() - count($hash));
        if ($transport !== [] || $hash !== []) {
            $report->info('  розбіжність MD5, legacy_id: '.implode(', ', array_unique([...$transport, ...$hash])));
        }

        $dates = 0;
        foreach ($rows as $id => $row) {
            $t = DB::table('static_page_translations')->where('legacy_id', $id)->first(['created_at', 'updated_at']);
            if ($t === null || $t->created_at !== $row->create_datetime || $t->updated_at !== $row->update_datetime) {
                $dates++;
            }
        }
        $report->check('час створення й зміни рядків збігається', $rows->count(), $rows->count() - $dates);
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $value);
    }
}
