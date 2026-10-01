<?php

namespace App\Modules\Rental\Etl;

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
        $withFile = $rows->filter(fn ($row) => $resolutions[(int) $row->id]['source'] !== null);
        $withoutFile = $rows->filter(fn ($row) => $resolutions[(int) $row->id]['source'] === null);

        $appRows = DB::table('catalogue_category_images as i')
            ->join('catalogue_categories as c', 'c.id', '=', 'i.catalogue_category_id')
            ->select([
                'i.id', 'i.legacy_id as image_legacy_id', 'i.path', 'i.ext', 'i.width', 'i.height', 'i.size',
                'i.source', 'c.legacy_id as category_legacy_id',
            ])
            ->get();

        $report->info('-- Зображення категорій --');
        $report->info('Грошових полів у цій таблиці немає: сум не рахуємо.');

        $total = $this->legacy->totalRows();
        $report->check('зображень категорій у скоупі, з файлом', $withFile->count(), $appRows->count());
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
        $this->checkRows($report, $withFile, $resolutions, $appRows->keyBy('image_legacy_id'));

        return $report;
    }

    private function checkOnePerCategory(ReconciliationReport $report, $appRows): void
    {
        $perCategory = $appRows->groupBy('category_legacy_id');
        $moreThanOne = $perCategory->filter(fn ($group) => $group->count() > 1)->keys();

        $report->check('категорій із двома й більше зображеннями', 0, $moreThanOne->count());
        $report->check('різних категорій з зображенням = рядків', $appRows->count(), $perCategory->count());
        if ($moreThanOne->isNotEmpty()) {
            $report->info('  legacy_id категорій: '.$moreThanOne->implode(', '));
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

            if ((int) $app->category_legacy_id !== (int) $row->category_id) {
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
