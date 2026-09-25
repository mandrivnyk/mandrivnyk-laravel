<?php

namespace App\Modules\Rental\Etl;

use App\Modules\Rental\Images\ImageDerivativeService;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * `rental:catalogue:images:verify` — docs/tasks/E-07-product-images-etl.md,
 * "Готово, коли", extended by docs/tasks/E-08-images-from-derivatives.md and
 * docs/tasks/E-09-images-small-and-gif.md. Every expectation is rebuilt
 * independently of what `ImageImporter` wrote: from the legacy database
 * (`LegacyImageSource`), the legacy `wa-data/protected` mount
 * (`LegacyImageFileLocator`), the legacy `wa-data/public` mount
 * (`LegacyImageDerivativeLocator`), and the same widest-copy selection rule
 * the importer uses (`LegacyDerivativeSelector`, constructor-injected here
 * too — a test can narrow its accepted extensions to prove the reconciler
 * catches a row the importer resolved but the narrower rule wouldn't) —
 * same discipline as `VariantReconciler`.
 *
 * The card's головний criterion: "кожен рядок має файл на диску: перевір
 * існування файлу, а не лише наявність шляху в колонці" —
 * `checkFilesExistOnDisk()` below does not trust `catalogue_images.path` at
 * all; it asks `Storage::disk($this->disk)->exists()` for every single row
 * loaded from the app database (`chunkById`, not a sample) and reports every
 * failing row's `legacy_id`. That check is source-agnostic — it runs the
 * same way whether a row's `source` is `original` or `derivative`, which is
 * also how E-08's own requirement "звірка вміє не зійтися: прибери один
 * файл-копію" is satisfied without any extra code here.
 */
class ImageReconciler
{
    public function __construct(
        private readonly LegacyImageSource $legacy,
        private readonly LegacyImageFileLocator $locator,
        private readonly LegacyImageDerivativeLocator $derivativeLocator,
        private readonly LegacyDerivativeSelector $selector,
        private readonly ImageDerivativeService $derivatives,
        private readonly string $disk = 'public',
    ) {}

    public function run(): ReconciliationReport
    {
        $report = new ReconciliationReport;

        $images = $this->legacy->images();
        $fileMap = $this->locator->locate();
        $derivativeMap = $this->derivativeLocator->locate();
        $links = $this->legacy->variantImageLinks();

        $resolutions = $images->mapWithKeys(
            fn ($row) => [(int) $row->id => $this->resolve($row, $fileMap, $derivativeMap)],
        );

        $found = $images->filter(fn ($row) => $resolutions[(int) $row->id]['source'] !== null);
        $missing = $images->filter(fn ($row) => $resolutions[(int) $row->id]['source'] === null);

        $this->checkCoverage($report, $images, $found, $missing, $resolutions);
        $this->checkImageRows($report, $found, $resolutions);
        $this->checkSourceSplit($report, $resolutions);
        $this->checkFilesExistOnDisk($report);
        $this->checkVariantLinks($report, $links, $found);
        $this->checkDerivatives($report, $found);
        $this->checkAnimatedGifs($report, $resolutions);

        return $report;
    }

    /**
     * The same resolution `ImageImporter` performs: a surviving original in
     * `wa-data/protected` always wins; only when there is none does a
     * legacy-generated copy in `wa-data/public` (widest, by the injected
     * `LegacyDerivativeSelector`'s own accepted-extension/priority rules)
     * become the source. Returns `source => null` for a row neither can
     * resolve, with `reason` naming why (`LegacyDerivativeSelector::describeRejection()`)
     * — E-09, docs/tasks/E-09-images-small-and-gif.md: "звітується з
     * legacy_id і причиною," not just counted.
     *
     * @param  array<int, string>  $fileMap
     * @param  array<int, list<string>>  $derivativeMap
     * @return array{source: ?string, width: ?int, height: ?int, size: ?int, original_filename: ?string, is_animated_gif: bool, reason: ?string}
     */
    private function resolve(object $row, array $fileMap, array $derivativeMap): array
    {
        $legacySourcePath = $fileMap[(int) $row->id] ?? null;

        if ($legacySourcePath !== null) {
            return [
                'source' => CatalogueImage::SOURCE_ORIGINAL,
                'width' => (int) $row->width > 0 ? (int) $row->width : null,
                'height' => (int) $row->height > 0 ? (int) $row->height : null,
                'size' => $row->size !== null ? (int) $row->size : null,
                'original_filename' => (string) ($row->original_filename ?? basename($legacySourcePath)),
                'is_animated_gif' => false,
                'reason' => null,
            ];
        }

        $candidates = $derivativeMap[(int) $row->id] ?? [];
        $selection = $this->selector->pickWidest($candidates);

        if ($selection === null) {
            return [
                'source' => null,
                'width' => null,
                'height' => null,
                'size' => null,
                'original_filename' => null,
                'is_animated_gif' => false,
                'reason' => $this->selector->describeRejection($candidates),
            ];
        }

        return [
            'source' => CatalogueImage::SOURCE_DERIVATIVE,
            'width' => $selection->width,
            'height' => $selection->height,
            'size' => $selection->size,
            'original_filename' => (string) ($row->original_filename ?? basename($selection->path)),
            'is_animated_gif' => $selection->isAnimatedGif,
            'reason' => null,
        ];
    }

    /**
     * @param  Collection<int, object>  $images  every legacy row for rental products
     * @param  Collection<int, object>  $found  rows a source (original or derivative) was resolved for
     * @param  Collection<int, object>  $missing  rows neither an original nor a usable copy was resolved for
     * @param  Collection<int, array{source: ?string, width: ?int, height: ?int, size: ?int, original_filename: ?string, is_animated_gif: bool, reason: ?string}>  $resolutions  keyed by shop_product_images.id
     */
    private function checkCoverage(ReconciliationReport $report, Collection $images, Collection $found, Collection $missing, Collection $resolutions): void
    {
        $report->info('-- Покриття --');
        $report->info(sprintf('Рядків shop_product_images для прокатних товарів (легасі): %d', $images->count()));
        $report->info(sprintf('З них джерело знайдено (оригінал або копія): %d', $found->count()));
        $report->info(sprintf(
            'З них джерела немає зовсім — ні оригіналу, ні жодної придатної копії за правилами LegacyDerivativeSelector (рядок вказував би в нікуди — не переносимо): %d',
            $missing->count(),
        ));
        if ($missing->isNotEmpty()) {
            $report->info('  legacy_id: '.$missing->pluck('id')->sort()->implode(', '));
            // E-09: "звітується з legacy_id і причиною" — one line per row,
            // not just the id list above.
            foreach ($missing->sortBy('id') as $row) {
                $reason = $resolutions[(int) $row->id]['reason'] ?? '—';
                $report->info(sprintf('    %d: %s', $row->id, $reason));
            }
        }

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

        // E-08: unlike E-07, a product losing individual rows to the "no
        // usable source at all" bucket is now a real check, not just
        // reported — every product measured 2026-09-25 that still has any
        // legacy row also has at least one resolvable (original or
        // derivative) row, so this is expected to hold at 0.
        $productIdsWithFoundRow = $found->pluck('product_id')->map(fn ($id) => (int) $id)->unique();
        $productsWithRowsButNoSource = $productIdsWithAnyRow->diff($productIdsWithFoundRow)->sort()->values();
        $report->check(
            'товарів, де рядки в легасі є, але жодного джерела (оригінал/копія) не знайдено (мають бути 0)',
            0,
            $productsWithRowsButNoSource->count(),
        );
        if ($productsWithRowsButNoSource->isNotEmpty()) {
            $report->info('  legacy_id: '.$productsWithRowsButNoSource->implode(', '));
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
     * @param  Collection<int, array{source: ?string, width: ?int, height: ?int, size: ?int, original_filename: ?string}>  $resolutions  keyed by shop_product_images.id
     */
    private function checkImageRows(ReconciliationReport $report, Collection $found, Collection $resolutions): void
    {
        $report->info('-- Рядки catalogue_images (лише ті, для яких джерело знайдено) --');
        $report->check('catalogue_images (COUNT)', $found->count(), DB::table('catalogue_images')->whereNotNull('legacy_id')->count());

        $sizeSum = 0;
        $widths = [];
        $heights = [];
        $sizes = [];
        $filenames = [];

        foreach ($found as $row) {
            $resolution = $resolutions[(int) $row->id];
            $sizeSum += (int) ($resolution['size'] ?? 0);
            $widths[(int) $row->id] = $resolution['width'] !== null ? (string) $resolution['width'] : null;
            $heights[(int) $row->id] = $resolution['height'] !== null ? (string) $resolution['height'] : null;
            $sizes[(int) $row->id] = $resolution['size'] !== null ? (string) $resolution['size'] : null;
            $filenames[(int) $row->id] = (string) ($resolution['original_filename'] ?? '');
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
     * E-08's own contribution: `source` must be `original` exactly for rows
     * `LegacyImageFileLocator` resolves and `derivative` exactly for the
     * rest of `$found` — computed independently here, not read back from
     * what `ImageImporter` wrote.
     *
     * @param  Collection<int, array{source: ?string, width: ?int, height: ?int, size: ?int, original_filename: ?string}>  $resolutions
     */
    private function checkSourceSplit(ReconciliationReport $report, Collection $resolutions): void
    {
        $report->info('-- Джерело (E-08) --');

        $expectedOriginal = $resolutions->filter(fn (array $r) => $r['source'] === CatalogueImage::SOURCE_ORIGINAL)->count();
        $expectedDerivative = $resolutions->filter(fn (array $r) => $r['source'] === CatalogueImage::SOURCE_DERIVATIVE)->count();

        $report->check(
            "catalogue_images: source='original' (COUNT)",
            $expectedOriginal,
            DB::table('catalogue_images')->where('source', CatalogueImage::SOURCE_ORIGINAL)->count(),
        );
        $report->check(
            "catalogue_images: source='derivative' (COUNT)",
            $expectedDerivative,
            DB::table('catalogue_images')->where('source', CatalogueImage::SOURCE_DERIVATIVE)->count(),
        );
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
     * @param  Collection<int, object>  $found  legacy image rows a source (original or derivative) was resolved for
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
     * Informational only — E-09: "якщо колись трапиться анімований GIF ...
     * legacy_id іде у звіт. Падати через це не треба." Never calls
     * `$report->check()` or `$report->fail()`, so this can never be the
     * reason reconciliation fails.
     *
     * @param  Collection<int, array{source: ?string, width: ?int, height: ?int, size: ?int, original_filename: ?string, is_animated_gif: bool, reason: ?string}>  $resolutions
     */
    private function checkAnimatedGifs(ReconciliationReport $report, Collection $resolutions): void
    {
        $animated = $resolutions->filter(fn (array $r) => $r['is_animated_gif'])->keys()->sort()->values();

        if ($animated->isEmpty()) {
            return;
        }

        $report->info('-- GIF-джерела з кількома кадрами (взято перший кадр) --');
        $report->info('  legacy_id: '.$animated->implode(', '));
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
