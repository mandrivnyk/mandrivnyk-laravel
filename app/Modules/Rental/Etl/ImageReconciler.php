<?php

namespace App\Modules\Rental\Etl;

use App\Modules\Rental\Images\ImageDerivativeService;
use App\Modules\Rental\Models\CatalogueProduct;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * `rental:catalogue:images:verify` — docs/tasks/E-07-product-images-etl.md,
 * "Готово, коли". Every expectation is rebuilt from the legacy database (via
 * `LegacyImageSource`) and the legacy filesystem (via
 * `LegacyImageFileLocator`) independently of what `ImageImporter` wrote —
 * same discipline as `VariantReconciler`.
 *
 * The card's головний criterion: "кожен рядок має файл на диску: перевір
 * існування файлу, а не лише наявність шляху в колонці" —
 * `checkFilesExistOnDisk()` below does not trust `catalogue_images.path` at
 * all; it asks `Storage::disk($this->disk)->exists()` for every single row
 * loaded from the app database (`chunkById`, not a sample) and reports every
 * failing row's `legacy_id`.
 */
class ImageReconciler
{
    public function __construct(
        private readonly LegacyImageSource $legacy,
        private readonly LegacyImageFileLocator $locator,
        private readonly ImageDerivativeService $derivatives,
        private readonly string $disk = 'public',
    ) {}

    public function run(): ReconciliationReport
    {
        $report = new ReconciliationReport;

        $images = $this->legacy->images();
        $fileMap = $this->locator->locate();
        $links = $this->legacy->variantImageLinks();

        $found = $images->filter(fn ($row) => isset($fileMap[(int) $row->id]));
        $missing = $images->filter(fn ($row) => ! isset($fileMap[(int) $row->id]));

        $this->checkCoverage($report, $images, $found, $missing);
        $this->checkImageRows($report, $found);
        $this->checkFilesExistOnDisk($report);
        $this->checkVariantLinks($report, $links, $found);
        $this->checkDerivatives($report, $found);

        return $report;
    }

    /**
     * @param  Collection<int, object>  $images  every legacy row for rental products
     * @param  Collection<int, object>  $found  rows a file was located for
     * @param  Collection<int, object>  $missing  rows no file was located for
     */
    private function checkCoverage(ReconciliationReport $report, Collection $images, Collection $found, Collection $missing): void
    {
        $report->info('-- Покриття --');
        $report->info(sprintf('Рядків shop_product_images для прокатних товарів (легасі): %d', $images->count()));
        $report->info(sprintf('З них файл знайдено на диску: %d', $found->count()));
        $report->info(sprintf(
            'З них файлу на диску немає (рядок вказував би в нікуди — не переносимо): %d',
            $missing->count(),
        ));

        $rentalProductLegacyIds = CatalogueProduct::whereNotNull('legacy_id')->pluck('legacy_id')
            ->map(fn ($id) => (int) $id);
        $productIdsWithAnyRow = $images->pluck('product_id')->map(fn ($id) => (int) $id)->unique();
        $productsWithoutAnyRow = $rentalProductLegacyIds->diff($productIdsWithAnyRow)->sort()->values();

        $report->info(sprintf('Товарів із хоча б одним рядком у легасі: %d', $productIdsWithAnyRow->count()));
        $report->info(sprintf('Товарів без жодного рядка в легасі (нормально, не помилка): %d', $productsWithoutAnyRow->count()));
        if ($productsWithoutAnyRow->isNotEmpty()) {
            $report->info('  товари без жодного рядка в легасі, legacy_id: '.$productsWithoutAnyRow->implode(', '));
        }

        // Cross-check against the app side: a product with zero legacy rows
        // must end up with zero catalogue_images rows too — nothing invents
        // a photo it never had.
        $productsWithoutAnyRowAppIds = CatalogueProduct::whereIn('legacy_id', $productsWithoutAnyRow)->pluck('id');
        $report->check(
            'catalogue_images рядків для товарів без жодного рядка в легасі (мають бути 0)',
            0,
            DB::table('catalogue_images')->whereIn('catalogue_product_id', $productsWithoutAnyRowAppIds)->count(),
        );

        // Not part of the card's original numbers — a fact about the mirror
        // mounted into this container, measured 2026-09-25: of 1 220 legacy
        // rows only 706 have a file, and the fuller-looking protected.tar.gz
        // turned out to be a strict subset of the mirror. The owner accepted
        // 112 products with photos and decided the gap is *reported*, not a
        // failure (2026-09-25). Do not turn these lines into checks.
        $productIdsWithFoundRow = $found->pluck('product_id')->map(fn ($id) => (int) $id)->unique();
        $productsWithRowsButNoFile = $productIdsWithAnyRow->diff($productIdsWithFoundRow)->sort()->values();
        $report->info(sprintf(
            'Товарів, де рядки в легасі є, але жодного файлу на диску не знайдено (COUNT): %d',
            $productsWithRowsButNoFile->count(),
        ));
        if ($productsWithRowsButNoFile->isNotEmpty()) {
            $report->info('  legacy_id: '.$productsWithRowsButNoFile->implode(', '));
        }

        $report->check(
            'catalogue_images: товарів, що мають хоч одне зображення (COUNT)',
            $productIdsWithFoundRow->count(),
            DB::table('catalogue_images as ci')
                ->join('catalogue_products as cp', 'cp.id', '=', 'ci.catalogue_product_id')
                ->distinct()
                ->count('cp.legacy_id'),
        );
    }

    /**
     * @param  Collection<int, object>  $found
     */
    private function checkImageRows(ReconciliationReport $report, Collection $found): void
    {
        $report->info('-- Рядки catalogue_images (лише ті, для яких файл знайдено) --');
        $report->check('catalogue_images (COUNT)', $found->count(), DB::table('catalogue_images')->whereNotNull('legacy_id')->count());

        $sizeSum = 0;
        $widths = [];
        $heights = [];
        $sizes = [];
        $filenames = [];

        foreach ($found as $row) {
            $sizeSum += (int) ($row->size ?? 0);
            $widths[(int) $row->id] = (int) $row->width > 0 ? (string) ((int) $row->width) : null;
            $heights[(int) $row->id] = (int) $row->height > 0 ? (string) ((int) $row->height) : null;
            $sizes[(int) $row->id] = $row->size !== null ? (string) ((int) $row->size) : null;
            $filenames[(int) $row->id] = (string) ($row->original_filename ?? '');
        }

        $report->check('сума size (байти)', $sizeSum, (int) DB::table('catalogue_images')->sum('size'));

        $this->checkValues($report, 'width', $widths);
        $this->checkValues($report, 'height', $heights);
        $this->checkValues($report, 'size', $sizes);

        // LIKE BINARY: legacy collation utf8mb3_uca1400_ai_ci is
        // diacritic-insensitive (CLAUDE.md) — 6 of the found rows carry
        // Cyrillic original_filename values (measured 2026-09-25), enough
        // to make this check load-bearing rather than vacuous.
        $this->checkText($report, 'original_filename', $filenames);

        $report->check('зображень без legacy_id (мають бути 0)', 0, DB::table('catalogue_images')->whereNull('legacy_id')->count());
    }

    /**
     * The card's central requirement: every `catalogue_images` row must
     * point at a file that really exists on `$this->disk`, checked one row
     * at a time (`chunkById`, not a COUNT-only sample) — a path is worse
     * than no row at all.
     */
    private function checkFilesExistOnDisk(ReconciliationReport $report): void
    {
        $report->info('-- Існування файлів на диску (перевірено рядок за рядком) --');

        $checked = 0;
        $missingFile = [];
        $wrongSize = [];

        DB::table('catalogue_images')->orderBy('id')->chunkById(200, function ($rows) use (&$checked, &$missingFile, &$wrongSize) {
            foreach ($rows as $row) {
                $checked++;

                if (! Storage::disk($this->disk)->exists($row->path)) {
                    $missingFile[] = $row->legacy_id;

                    continue;
                }

                if ($row->size !== null && Storage::disk($this->disk)->size($row->path) !== (int) $row->size) {
                    $wrongSize[] = $row->legacy_id;
                }
            }
        });

        $report->info(sprintf('Перевірено рядків: %d', $checked));
        $report->check('рядків, чий файл дійсно існує на диску', $checked, $checked - count($missingFile));
        if ($missingFile !== []) {
            $report->info('  файл відсутній на диску, legacy_id: '.implode(', ', $missingFile));
        }

        $report->check('рядків, чий розмір файлу на диску збігається з size', $checked, $checked - count($wrongSize));
        if ($wrongSize !== []) {
            $report->info('  розмір файлу на диску не збігається з size, legacy_id: '.implode(', ', $wrongSize));
        }
    }

    /**
     * @param  Collection<int, object>  $links  every shop_product_skus.image_id link for rental SKUs
     * @param  Collection<int, object>  $found  legacy image rows a file was located for
     */
    private function checkVariantLinks(ReconciliationReport $report, Collection $links, Collection $found): void
    {
        $report->info('-- Зв\'язки варіант → зображення --');

        $foundImageIds = $found->pluck('id')->map(fn ($id) => (int) $id)->flip();
        $creatable = $links->filter(fn ($row) => $foundImageIds->has((int) $row->image_id));
        $notCreatable = $links->filter(fn ($row) => ! $foundImageIds->has((int) $row->image_id));

        $report->info(sprintf('shop_product_skus.image_id, усього рядків (легасі): %d', $links->count()));
        if ($notCreatable->isNotEmpty()) {
            $report->info(sprintf(
                '  з них image_id без файлу на диску (пивот неможливий): %d, sku_id: %s',
                $notCreatable->count(),
                $notCreatable->pluck('sku_id')->implode(', '),
            ));
        }

        $report->check('catalogue_variant_image (COUNT)', $creatable->count(), DB::table('catalogue_variant_image')->count());
    }

    /**
     * @param  Collection<int, object>  $found
     */
    private function checkDerivatives(ReconciliationReport $report, Collection $found): void
    {
        $report->info('-- Похідні --');

        $rows = DB::table('catalogue_images')->orderBy('id')->get(['id', 'legacy_id', 'path', 'width']);

        $rowsMissingAnyFormat = [];
        $totalDerivativeFiles = 0;

        foreach ($rows as $row) {
            $applicableWidths = $this->derivatives->applicableWidths($row->width !== null ? (int) $row->width : null);
            $formatsPresent = [];

            foreach ($applicableWidths as $width) {
                foreach (array_keys(ImageDerivativeService::FORMATS) as $format) {
                    $path = $this->derivatives->derivativePath($row->path, $width, $format);
                    if (Storage::disk($this->disk)->exists($path)) {
                        $totalDerivativeFiles++;
                        $formatsPresent[$format] = true;
                    }
                }
            }

            // "для кожного оригіналу існують AVIF, WebP і JPEG принаймні в
            // одній ширині" — the card's own wording, checked per format,
            // not per (width, format) pair.
            foreach (array_keys(ImageDerivativeService::FORMATS) as $format) {
                if (! isset($formatsPresent[$format])) {
                    $rowsMissingAnyFormat[] = $row->legacy_id;

                    break;
                }
            }
        }

        $report->info(sprintf('Похідних файлів на диску, усього: %d', $totalDerivativeFiles));
        $report->check(
            'рядків, що мають AVIF, WebP і JPEG принаймні в одній ширині',
            $rows->count(),
            $rows->count() - count(array_unique($rowsMissingAnyFormat)),
        );
        if ($rowsMissingAnyFormat !== []) {
            $report->info('  без повного набору форматів, legacy_id: '.implode(', ', array_unique($rowsMissingAnyFormat)));
        }
    }

    /**
     * Row-by-row comparison of one scalar column, keyed by `legacy_id` —
     * same reasoning as `VariantReconciler::checkValues()`: counts and sums
     * alone do not catch a swap between two rows.
     *
     * @param  array<int, string|null>  $expected  legacy_id => expected value
     */
    private function checkValues(ReconciliationReport $report, string $column, array $expected): void
    {
        $actual = DB::table('catalogue_images')
            ->whereNotNull('legacy_id')
            ->pluck($column, 'legacy_id')
            ->all();

        $mismatches = [];

        foreach ($expected as $legacyId => $value) {
            if (! array_key_exists($legacyId, $actual)) {
                $mismatches[] = $legacyId;

                continue;
            }

            $stored = $actual[$legacyId];
            $stored = $stored === null ? null : (string) $stored;

            if ($stored !== $value) {
                $mismatches[] = $legacyId;
            }
        }

        $report->check("{$column}: значень збігається", count($expected), count($expected) - count($mismatches));
        if ($mismatches !== []) {
            $report->info('  розбіжність, legacy_id: '.implode(', ', $mismatches));
        }
    }

    /**
     * `LIKE BINARY`, because the app collation is diacritic-insensitive
     * (CLAUDE.md) — same shape as `VariantReconciler::checkText()`.
     *
     * @param  array<int, string>  $expected  legacy_id => expected value
     */
    private function checkText(ReconciliationReport $report, string $column, array $expected): void
    {
        $legacyLength = 0;
        $mismatches = [];

        foreach ($expected as $legacyId => $value) {
            $legacyLength += mb_strlen($value);

            $matches = DB::table('catalogue_images')
                ->where('legacy_id', $legacyId)
                ->whereRaw("{$column} LIKE BINARY ?", [$this->escapeLike($value)])
                ->exists();

            if (! $matches) {
                $mismatches[] = $legacyId;
            }
        }

        $appLength = (int) DB::table('catalogue_images')->whereNotNull('legacy_id')->sum(DB::raw("CHAR_LENGTH({$column})"));

        $report->check("{$column}: сума довжин", $legacyLength, $appLength);
        $report->check("{$column}: значень збігається (LIKE BINARY)", count($expected), count($expected) - count($mismatches));
        if ($mismatches !== []) {
            $report->info('  розбіжність, legacy_id: '.implode(', ', $mismatches));
        }
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $value);
    }
}
