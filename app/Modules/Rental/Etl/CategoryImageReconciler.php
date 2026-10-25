<?php

namespace App\Modules\Rental\Etl;

use App\Modules\Rental\Enums\ImageSource;
use App\Modules\Rental\Images\ImageDerivativeService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * `rental:catalogue:category-images:verify` — P-51, docs/tasks/P-51-category-image.md.
 *
 * Expectations are rebuilt from the legacy database and the legacy files, not
 * from what `CategoryImageImporter` wrote. There are no money fields here; the
 * checks are counts, the one-picture-per-category rule, `file_name` compared
 * with `LIKE BINARY` (the app collation ignores diacritics), and, per row, the
 * source (original or copy), the measured dimensions and size, the bytes of the
 * stored file against the legacy file (sha1), and the derivatives on disk.
 *
 * The 20 legacy rows of categories we do not carry over are named on a line of
 * their own, so that 43 against 63 does not read as a loss. A legacy row with
 * no usable file is not excused silently either: it is named with a reason, and
 * it is not counted among the rows expected in the app.
 */
class CategoryImageReconciler
{
    public function __construct(
        private readonly LegacyCategoryImageSource $legacy,
        private readonly LegacyCategoryImageFiles $files,
        private readonly ImageDerivativeService $derivatives,
        private readonly string $disk = 'public',
    ) {}

    public function run(): ReconciliationReport
    {
        $report = new ReconciliationReport;

        $rows = $this->legacy->rows();
        $resolutions = $rows->mapWithKeys(fn ($row) => [(int) $row->id => $this->files->resolve($row)]);
        $allWithFile = $rows->filter(fn ($row) => $resolutions[(int) $row->id]['source'] !== null);
        $removed = $this->deliberatelyRemoved($allWithFile);
        $withFile = $allWithFile->reject(fn ($row) => $removed->has((int) $row->id));
        $withoutFile = $rows->filter(fn ($row) => $resolutions[(int) $row->id]['source'] === null);

        $appRows = DB::table('catalogue_category_images as i')
            ->join('catalogue_categories as c', 'c.id', '=', 'i.catalogue_category_id')
            ->select([
                'i.id', 'i.catalogue_category_id', 'i.legacy_id as image_legacy_id', 'i.path', 'i.ext', 'i.width', 'i.height', 'i.size',
                'i.source', 'c.legacy_id as category_legacy_id', 'c.slug as category_slug',
            ])
            ->get();

        $report->info('-- Зображення категорій --');
        $report->info('Грошових полів у цій таблиці немає: сум не рахуємо.');

        $total = $this->legacy->totalRows();
        // P-57: only rows the ETL owns. A hand-uploaded one has no legacy_id and
        // is named by reportUnowned(), not counted against legacy.
        $owned = $appRows->whereNotNull('image_legacy_id');
        $report->check('зображень категорій у скоупі, з файлом', $withFile->count(), $owned->count());
        if ($removed->isNotEmpty()) {
            $report->info('Свідомо видалені вручну (є слід, не втрата): '.$removed->count().', legacy_id: '.$removed->keys()->implode(', '));
        }
        $report->info(sprintf(
            'Поза скоупом (категорії, яких ми не переносимо): %d; у скоупі: %d; усього в легасі: %d. Це не втрата.',
            $total - $rows->count(), $rows->count(), $total,
        ));
        if ($withoutFile->isNotEmpty()) {
            $report->info('У скоупі, але без придатного файла (не перенесені), legacy_id: '.$withoutFile->pluck('id')->implode(', '));
            foreach ($withoutFile as $row) {
                $report->info('  '.$row->id.': '.$resolutions[(int) $row->id]['reason']);
            }
        }

        $this->checkOnePerCategory($report, $appRows);
        $this->checkRows($report, $withFile, $resolutions, $owned->keyBy('image_legacy_id'));
        $this->reportUnowned($report);

        return $report;
    }

    /**
     * P-57, same rule as products (P-52): a legacy row with a usable file and
     * no app row is a deliberate removal only if its id is in the trace with
     * source `category`. Anything else stays expected, so the COUNT check
     * fails on a real loss. A row that is traced but still present is not
     * "removed".
     *
     * @return \Illuminate\Support\Collection<int, true> legacy id => true
     */
    private function deliberatelyRemoved($withFile)
    {
        $present = DB::table('catalogue_category_images')->whereNotNull('legacy_id')->pluck('legacy_id')
            ->map(fn ($id) => (int) $id)->flip();
        $traced = DB::table('catalogue_image_removals')->where('source', ImageSource::Category->value)->pluck('legacy_id')
            ->map(fn ($id) => (int) $id)->flip();

        return $withFile
            ->map(fn ($row) => (int) $row->id)
            ->filter(fn ($id) => $traced->has($id) && ! $present->has($id))
            ->mapWithKeys(fn ($id) => [$id => true])
            ->sortKeys();
    }

    /**
     * P-57: a picture with no legacy_id (uploaded by hand) is counted and named, never a discrepancy.
     */
    private function reportUnowned(ReconciliationReport $report): void
    {
        $count = DB::table('catalogue_category_images')->whereNull('legacy_id')->count();

        if ($count > 0) {
            $report->info(sprintf('  зображень категорій поза ETL (legacy_id IS NULL, додані вручну): %d', $count));
        }
    }

    private function checkOnePerCategory(ReconciliationReport $report, $appRows): void
    {
        // By our own id: a hand-made category has no legacy_id, and all of them would share one null key.
        $perCategory = $appRows->groupBy('catalogue_category_id');
        $moreThanOne = $perCategory->filter(fn ($group) => $group->count() > 1)->keys();

        $report->check('категорій із двома й більше зображеннями', 0, $moreThanOne->count());
        $report->check('різних категорій з зображенням = рядків', $appRows->count(), $perCategory->count());
        if ($moreThanOne->isNotEmpty()) {
            $report->info('  id категорій: '.$moreThanOne->implode(', '));
        }
    }

    /**
     * @param  \Illuminate\Support\Collection<int, object>  $withFile
     * @param  \Illuminate\Support\Collection<int, array>  $resolutions
     * @param  \Illuminate\Support\Collection<int, object>  $appByLegacyId
     */
    private function checkRows(ReconciliationReport $report, $withFile, $resolutions, $appByLegacyId): void
    {
        $bad = ['відсутній рядок' => [], 'категорія' => [], 'file_name' => [], 'джерело' => [], 'розміри' => [], 'розмір файла' => [], 'файла немає на диску' => [], 'байти не збігаються' => [], 'похідних бракує' => []];
        $disk = Storage::disk($this->disk);
        $legacyOriginal = 0;
        $legacyCopy = 0;

        foreach ($withFile as $row) {
            $id = (int) $row->id;
            $expected = $resolutions[$id];
            $expected['source'] === 'original' ? $legacyOriginal++ : $legacyCopy++;

            $app = $appByLegacyId[$id] ?? null;
            if ($app === null) {
                $bad['відсутній рядок'][] = $id;

                continue;
            }

            // P-462: the hand-made repair category has no legacy_id; its twin is 58 by slug.
            $categoryLegacyId = $app->category_legacy_id ?? (
                $app->category_slug === RepairServiceCategory::SLUG ? RepairServiceCategory::LEGACY_ID : null
            );
            if ($categoryLegacyId === null || (int) $categoryLegacyId !== (int) $row->category_id) {
                $bad['категорія'][] = $id;
            }

            $nameMatches = DB::table('catalogue_category_images')
                ->where('legacy_id', $id)
                ->whereRaw('original_filename LIKE BINARY ?', [$this->escapeLike((string) $row->file_name)])
                ->exists();
            if (! $nameMatches) {
                $bad['file_name'][] = $id;
            }

            if ($app->source !== $expected['source']) {
                $bad['джерело'][] = $id;
            }
            if ((int) $app->width !== $expected['width'] || (int) $app->height !== $expected['height']) {
                $bad['розміри'][] = $id;
            }
            if ((int) $app->size !== $expected['size']) {
                $bad['розмір файла'][] = $id;
            }

            if (! $disk->exists($app->path)) {
                $bad['файла немає на диску'][] = $id;

                continue;
            }
            if (sha1((string) $disk->get($app->path)) !== sha1_file($expected['path'])) {
                $bad['байти не збігаються'][] = $id;
            }

            foreach ($this->derivatives->applicableWidths((int) $app->width) as $width) {
                foreach (array_keys(ImageDerivativeService::FORMATS) as $format) {
                    if (! $disk->exists($this->derivatives->derivativePath($app->path, $width, $format))) {
                        $bad['похідних бракує'][] = $id;
                        break 2;
                    }
                }
            }
        }

        $report->check('джерело: оригіналів', $legacyOriginal, $appByLegacyId->where('source', 'original')->count());
        $report->check('джерело: копій (derivative)', $legacyCopy, $appByLegacyId->where('source', 'derivative')->count());

        foreach ($bad as $what => $ids) {
            $report->check("рядків без розбіжності: {$what}", $withFile->count(), $withFile->count() - count($ids));
            if ($ids !== []) {
                $report->info('  розбіжність, legacy_id: '.implode(', ', $ids));
            }
        }
    }

    private function escapeLike(string $value): string
    {
        return addcslashes($value, '\\%_');
    }
}
