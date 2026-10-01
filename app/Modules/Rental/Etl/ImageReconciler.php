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
 * "Готово, коли", extended by docs/tasks/E-08-images-from-derivatives.md,
 * docs/tasks/E-09-images-small-and-gif.md and
 * docs/tasks/E-10-image-source-crosscheck.md. Every expectation is rebuilt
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
 *
 * `checkDerivativeSelection()` (E-10) closes the one gap that discipline
 * still had: for `source = derivative` rows, the `width`/`height` this class
 * itself expected came from `$this->selector->pickWidest()` — the same call
 * `ImageImporter` made — so a bug in the selector's own pick would have
 * passed every check above unnoticed, the column compared against itself.
 * See that method's docblock for the two independent sources it compares
 * the persisted value against instead.
 *
 * `checkNarrowestDerivativeAvailable()` (E-10, "Третя перевірка, додана
 * після P-19") closes a different gap, one `checkDerivatives()` above never
 * claimed to close: that method asks whether a row has AVIF, WebP and JPEG
 * in *some* applicable width, which is enough to prove the derivative
 * pipeline ran but not enough to prove the one file the admin thumbnail
 * actually requests — `ImageDerivativeService::applicableWidths($row->width)[0]`,
 * the narrowest applicable width — exists. See that method's docblock for
 * why the two checks are kept separate rather than folded together.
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

        $deliberate = $this->deliberatelyRemoved($found, $resolutions);
        $live = $found->reject(fn ($row) => $deliberate->has((int) $row->id));
        $liveResolutions = $resolutions->reject(fn ($r, $id) => $deliberate->has((int) $id));

        $this->checkCoverage($report, $images, $found, $missing, $resolutions, $live);
        $this->checkImageRows($report, $live, $liveResolutions, $found->count(), $deliberate);
        $this->checkSourceSplit($report, $liveResolutions);
        $this->checkFilesExistOnDisk($report);
        $this->checkVariantLinks($report, $links->reject(fn ($l) => $deliberate->has((int) $l->image_id)), $live);
        $this->checkDerivativeSelection($report, $live, $liveResolutions, $derivativeMap);
        $this->checkDerivatives($report, $found);
        $this->checkNarrowestDerivativeAvailable($report);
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
                // P-48: the file name ImageImporter::importOriginalRow() gives the copy.
                'file' => basename($legacySourcePath),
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
                'file' => null,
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
            // P-48: the file name ImageImporter::importDerivativeRow() gives the copy.
            'file' => "{$row->id}.".basename($selection->path),
        ];
    }

    /**
     * @param  Collection<int, object>  $images  every legacy row for rental products
     * @param  Collection<int, object>  $found  rows a source (original or derivative) was resolved for
     * @param  Collection<int, object>  $missing  rows neither an original nor a usable copy was resolved for
     * @param  Collection<int, array{source: ?string, width: ?int, height: ?int, size: ?int, original_filename: ?string, is_animated_gif: bool, reason: ?string}>  $resolutions  keyed by shop_product_images.id
     */
    private function checkCoverage(ReconciliationReport $report, Collection $images, Collection $found, Collection $missing, Collection $resolutions, Collection $live): void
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
        // must end up with zero ETL-owned catalogue_images rows too —
        // nothing this importer writes invents a photo it never had. Scoped
        // to whereNotNull('legacy_id') (P-28, docs/tasks/P-28-gallery-editing.md):
        // an admin can add a hand-made photo to any product, including one
        // with no legacy image row at all, and that is not the illness this
        // check exists to catch — see reportUnowned()'s own docblock.
        $productsWithoutAnyRowAppIds = CatalogueProduct::whereIn('legacy_id', $productsWithoutAnyRow)->pluck('id');
        $report->check(
            'catalogue_images рядків з legacy_id для товарів без жодного рядка в легасі (мають бути 0)',
            0,
            DB::table('catalogue_images')->whereNotNull('legacy_id')->whereIn('catalogue_product_id', $productsWithoutAnyRowAppIds)->count(),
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

        // P-48: products whose every photo was removed on purpose drop out of
        // the expected side ($live), same as the rows themselves.
        $report->check(
            'catalogue_images: товарів з ETL-рядком зображення, що мають хоч одне зображення (COUNT)',
            $live->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->count(),
            DB::table('catalogue_images as ci')
                ->join('catalogue_products as cp', 'cp.id', '=', 'ci.catalogue_product_id')
                ->whereNotNull('ci.legacy_id')
                ->distinct()
                ->count('cp.legacy_id'),
        );
    }

    /**
     * @param  Collection<int, object>  $found
     * @param  Collection<int, array{source: ?string, width: ?int, height: ?int, size: ?int, original_filename: ?string}>  $resolutions  keyed by shop_product_images.id
     */
    private function checkImageRows(ReconciliationReport $report, Collection $found, Collection $resolutions, int $foundTotal, Collection $deliberate): void
    {
        $report->info('-- Рядки catalogue_images (лише ті, для яких джерело знайдено) --');
        $report->info(sprintf(
            'Видалено вручну (рядка немає, і жодного файлу на диску немає): %d%s',
            $deliberate->count(),
            $deliberate->isEmpty() ? '' : ' — legacy_id: '.$deliberate->keys()->sort()->implode(', '),
        ));
        $report->info(sprintf('  легасі з джерелом: %d, з них видалено вручну: %d, очікуємо в застосунку: %d', $foundTotal, $deliberate->count(), $found->count()));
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

        // Scoped to whereNotNull('legacy_id') (P-28): an admin-uploaded row
        // contributes its own `size` to the unscoped column, and that is not
        // a discrepancy against legacy — see reportUnowned() below.
        $report->check('сума size (байти)', $sizeSum, (int) DB::table('catalogue_images')->whereNotNull('legacy_id')->sum('size'));

        $this->checkValues($report, 'width', $widths);
        $this->checkValues($report, 'height', $heights);
        $this->checkValues($report, 'size', $sizes);

        // LIKE BINARY: legacy collation utf8mb3_uca1400_ai_ci is
        // diacritic-insensitive (CLAUDE.md) — 6 of the found rows carry
        // Cyrillic original_filename values (measured 2026-09-25), enough
        // to make this check load-bearing rather than vacuous.
        $this->checkText($report, 'original_filename', $filenames);

        $this->reportUnowned($report);
    }

    /**
     * P-48 (owner's decision 2026-10-01: removing a single photo erases its
     * row and all its files). A legacy row with a resolvable source but no
     * `catalogue_images` row is one of two things, told apart by the disk:
     *
     * - no file of it exists anywhere — original and every possible
     *   derivative are gone: the trace `GalleryEditor::deleteImage()` leaves.
     *   Counted and named, never failing;
     * - a file is still there: nobody erased it on purpose, the row was lost
     *   (broken import, mass delete) — stays in the expected set, so the
     *   COUNT check fails as before.
     *
     * Where the files would lie is rebuilt from the legacy data by the very
     * rules `ImageImporter` uses (`resolve()`'s `file` key mirrors
     * `importOriginalRow()` / `importDerivativeRow()`; the product id comes
     * through `catalogue_products.legacy_id`), not from any app row, since
     * there is none. If the product itself is missing the path cannot be
     * built and the row is not treated as deliberate.
     *
     * Known limit: a mass loss that also wipes the files reads as deliberate.
     * That is by design of the rule (it is the only trace); it is shown as a
     * number on every run so a jump is visible.
     *
     * @return Collection<int, true> legacy id => true
     */
    private function deliberatelyRemoved(Collection $found, Collection $resolutions): Collection
    {
        $present = DB::table('catalogue_images')->whereNotNull('legacy_id')->pluck('legacy_id')
            ->map(fn ($id) => (int) $id)->flip();
        $productIdByLegacyId = CatalogueProduct::whereNotNull('legacy_id')->pluck('id', 'legacy_id');
        $disk = Storage::disk($this->disk);

        $deliberate = collect();

        foreach ($found as $row) {
            $legacyId = (int) $row->id;
            if ($present->has($legacyId)) {
                continue;
            }

            $productId = $productIdByLegacyId[(int) $row->product_id] ?? null;
            $resolution = $resolutions[$legacyId];
            if ($productId === null || ($resolution['file'] ?? null) === null) {
                continue;
            }

            $original = "catalogue/{$productId}/{$resolution['file']}";
            $candidates = array_merge(
                [$original],
                $this->derivatives->possibleDerivativePaths($original, $resolution['width']),
            );

            $anyFile = false;
            foreach ($candidates as $path) {
                if ($disk->exists($path)) {
                    $anyFile = true;

                    break;
                }
            }

            if (! $anyFile) {
                $deliberate->put($legacyId, true);
            }
        }

        return $deliberate;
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

        // Scoped to whereNotNull('legacy_id') (P-28): a hand-uploaded or
        // hand-replaced row is always source='original' too
        // (GalleryEditor's own docblock), and counting it here would make
        // the first manual upload/replace fail this check for a reason that
        // has nothing to do with the ETL.
        $report->check(
            "catalogue_images: source='original' (COUNT)",
            $expectedOriginal,
            DB::table('catalogue_images')->whereNotNull('legacy_id')->where('source', CatalogueImage::SOURCE_ORIGINAL)->count(),
        );
        $report->check(
            "catalogue_images: source='derivative' (COUNT)",
            $expectedDerivative,
            DB::table('catalogue_images')->whereNotNull('legacy_id')->where('source', CatalogueImage::SOURCE_DERIVATIVE)->count(),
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

        // P-28 (docs/tasks/P-28-gallery-editing.md): `catalogue_variant_image`
        // carries no legacy_id of its own (the schema document is explicit
        // legacy barely had this link at all — 16 of 199 — so there was
        // nothing to key it by), and the "Варіанти" screen this card adds
        // can now insert a pivot row an admin made by hand — on a
        // hand-uploaded photo, or on an ETL-imported one assigned to one
        // more variant than legacy ever recorded. A bare `COUNT` comparison
        // against the *whole* table (E-07's original check) would fail the
        // moment either happens, for a reason that has nothing to do with
        // the ETL. Checked by membership instead, immune to how many *other*
        // rows the table holds: every expected (legacy) pair is resolved to
        // its app-side ids via the same legacy_id lookups `ImageImporter`
        // itself uses, then its row's existence is asked for directly — the
        // same "per row, not a count" discipline `checkFilesExistOnDisk()`
        // already applies to `catalogue_images`.
        $variantIdByLegacyId = DB::table('catalogue_product_variants')->whereNotNull('legacy_id')->pluck('id', 'legacy_id');
        $imageIdByLegacyId = DB::table('catalogue_images')->whereNotNull('legacy_id')->pluck('id', 'legacy_id');

        $missingSkuIds = [];
        foreach ($creatable as $row) {
            $variantId = $variantIdByLegacyId[(int) $row->sku_id] ?? null;
            $imageId = $imageIdByLegacyId[(int) $row->image_id] ?? null;

            $exists = $variantId !== null && $imageId !== null && DB::table('catalogue_variant_image')
                ->where('catalogue_product_variant_id', $variantId)
                ->where('catalogue_image_id', $imageId)
                ->exists();

            if (! $exists) {
                $missingSkuIds[] = (int) $row->sku_id;
            }
        }

        $report->check(
            'catalogue_variant_image: усі очікувані з легасі звʼязки присутні',
            $creatable->count(),
            $creatable->count() - count($missingSkuIds),
        );
        if ($missingSkuIds !== []) {
            $report->info('  звʼязок відсутній, sku_id: '.implode(', ', $missingSkuIds));
        }

        $actualTotal = DB::table('catalogue_variant_image')->count();
        if ($actualTotal > $creatable->count()) {
            // Not a mismatch — see this method's own docblock note above —
            // just named, same as reportUnowned() does for catalogue_images
            // rows without a legacy_id.
            $report->info(sprintf(
                '  звʼязків понад очікувані з легасі (ручні призначення варіантам): %d',
                $actualTotal - $creatable->count(),
            ));
        }
    }

    /**
     * E-10, docs/tasks/E-10-image-source-crosscheck.md. The gap the card
     * names precisely: for `source = derivative` rows, `resolve()`'s
     * `width`/`height` above comes straight from `$this->selector->pickWidest()`
     * — the exact same call `ImageImporter` made when it wrote the row in
     * the first place. `checkValues('width', ...)` in `checkImageRows()`
     * would stay green even if `LegacyDerivativeSelector` picked something
     * other than the truly widest accepted copy, because both sides of that
     * comparison would be wrong in the same way — the column compared
     * against itself, as the card puts it.
     *
     * These two checks never touch `$selection` or `$resolutions[...]['width']`.
     * Both compare the value actually persisted to `catalogue_images.width`
     * (read back fresh from the app database here) against a source that
     * bypasses the selector entirely:
     *
     * 1. **Widest of the accepted candidates, re-decoded here.** Re-scans
     *    the same copies directory (`$derivativeMap`, from
     *    `LegacyImageDerivativeLocator`, unrelated to `LegacyDerivativeSelector`)
     *    and re-runs `getimagesize()` on every candidate itself
     *    (`maxAcceptedWidth()` below) rather than calling `pickWidest()`.
     *    The accepted-extension list is read from
     *    `LegacyDerivativeSelector::DEFAULT_ACCEPTED_EXTENSIONS`, a public
     *    constant — not from `$this->selector`'s own (possibly
     *    test-narrowed, see `ImageReconcilerTest`'s E-09 case) injected
     *    list, since narrowing that list changes which rows resolve to
     *    `derivative` at all (handled above, in `resolve()`), not what
     *    "widest accepted" means for the rows that still do.
     * 2. **Legacy's own record of the original.** `$row->width` —
     *    `shop_product_images.width` — which `rental-schema.md` ("E-08:
     *    коли оригінал зник") established keeps describing the vanished
     *    original even once only a generated copy survives. Rule is `≤`:
     *    equality is the normal case (true for all 514 rows measured
     *    2026-09-25, because the resize target `.970` was wider than every
     *    one of them), but a copy strictly wider than what legacy recorded
     *    for the original would mean resolution was invented, not restored.
     *
     * A row `$found` resolved to `derivative` but with no matching
     * `catalogue_images` row at all (`$stored === null`) is reported
     * separately, under its own label, and excluded from both checks'
     * denominators rather than folded into "не найширша": that is a
     * different illness — a missing row — which `checkImageRows()`'s
     * `catalogue_images (COUNT)` check above already catches; conflating
     * the two would make "не найширша, legacy_id: …" name rows where there
     * was nothing to compare at all, not rows where the wrong copy was kept.
     *
     * @param  Collection<int, object>  $found
     * @param  Collection<int, array{source: ?string, width: ?int, height: ?int, size: ?int, original_filename: ?string, is_animated_gif: bool, reason: ?string}>  $resolutions
     * @param  array<int, list<string>>  $derivativeMap
     */
    private function checkDerivativeSelection(ReconciliationReport $report, Collection $found, Collection $resolutions, array $derivativeMap): void
    {
        $report->info('-- Вибір копії серед похідних (E-10) --');

        $derivativeRows = $found->filter(
            fn ($row) => $resolutions[(int) $row->id]['source'] === CatalogueImage::SOURCE_DERIVATIVE,
        );

        $report->info(sprintf('Рядків source=derivative до перевірки: %d', $derivativeRows->count()));

        if ($derivativeRows->isEmpty()) {
            return;
        }

        $storedWidths = DB::table('catalogue_images')
            ->whereIn('legacy_id', $derivativeRows->pluck('id'))
            ->pluck('width', 'legacy_id');

        $missingRow = [];
        $notWidest = [];
        $widerThanLegacyOriginal = [];

        foreach ($derivativeRows as $row) {
            $legacyId = (int) $row->id;
            $stored = $storedWidths[$legacyId] ?? null;
            $stored = $stored !== null ? (int) $stored : null;

            // A row with no `catalogue_images` entry at all is a different
            // illness — `checkImageRows()`'s `catalogue_images (COUNT)`
            // above already catches it — not "wrong copy chosen". Keeping it
            // out of $notWidest keeps that label honest: every legacy_id it
            // names really is a case of "a copy exists, just not the
            // widest," not "there was nothing to compare at all."
            if ($stored === null) {
                $missingRow[] = $legacyId;

                continue;
            }

            $maxAccepted = $this->maxAcceptedWidth($derivativeMap[$legacyId] ?? []);

            if ($maxAccepted === null || $stored !== $maxAccepted) {
                $notWidest[] = $legacyId;
            }

            $legacyOriginalWidth = (int) $row->width > 0 ? (int) $row->width : null;
            if ($legacyOriginalWidth !== null && $stored > $legacyOriginalWidth) {
                $widerThanLegacyOriginal[] = $legacyId;
            }
        }

        $comparable = $derivativeRows->count() - count($missingRow);
        $report->check(
            'derivative: збережена ширина = максимальна серед прийнятних копій у теці',
            $comparable,
            $comparable - count($notWidest),
        );
        if ($missingRow !== []) {
            $report->info('  рядка в catalogue_images немає, legacy_id: '.implode(', ', $missingRow));
        }
        if ($notWidest !== []) {
            $report->info('  не найширша, legacy_id: '.implode(', ', $notWidest));
        }

        $report->check(
            'derivative: ширина копії ≤ ширини, записаної легасі для оригіналу',
            $comparable,
            $comparable - count($widerThanLegacyOriginal),
        );
        if ($widerThanLegacyOriginal !== []) {
            $report->info('  ширша за легасі-оригінал, legacy_id: '.implode(', ', $widerThanLegacyOriginal));
        }
    }

    /**
     * Independent re-decode of every candidate copy for one legacy image id
     * — deliberately not `LegacyDerivativeSelector::pickWidest()` (see
     * `checkDerivativeSelection()`'s docblock above for why). Duplicates
     * only the two smallest possible steps of that class's own
     * `decodeCandidates()` (extension filter, `getimagesize()`) rather than
     * calling into it, so a bug in the selector's own pick cannot also hide
     * itself from this check.
     *
     * @param  list<string>  $paths
     */
    private function maxAcceptedWidth(array $paths): ?int
    {
        $widths = [];

        foreach ($paths as $path) {
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if (! in_array($ext, LegacyDerivativeSelector::DEFAULT_ACCEPTED_EXTENSIONS, true)) {
                continue;
            }

            $size = @getimagesize($path);
            if ($size === false) {
                continue;
            }

            $widths[] = (int) $size[0];
        }

        return $widths === [] ? null : max($widths);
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
     * E-10, "Третя перевірка, додана після P-19"
     * (docs/tasks/E-10-image-source-crosscheck.md). `checkDerivatives()`
     * above proves a row has AVIF, WebP and JPEG somewhere among its
     * applicable widths — enough to prove the pipeline ran, not enough to
     * prove the file the admin thumbnail requests exists, because that
     * screen never asks for "some width"; it asks for the *narrowest* one,
     * `ImageDerivativeService::applicableWidths($row->width)[0]` — 160 in
     * the normal case, the row's own width for the E-09 narrow-source
     * fallback (`applicableWidths()` returns `[$originalWidth]` there, so
     * index `[0]` is still correct). A row can pass `checkDerivatives()`
     * while missing exactly this file — e.g. every width has JPEG but only
     * the 400px one also has AVIF and WebP — and that gap is invisible to
     * the "hoc one width" question, which is why this is a separate check
     * rather than a tighter version of that one: the card wants the old
     * question answered too, not replaced, so a regression in "some width
     * at all" still reads as its own line rather than being swallowed by
     * this stricter one.
     *
     * Reads `applicableWidths()` (not touched, per the card's boundary) and
     * `derivativePath()` the same way `checkDerivatives()` does; writes
     * nothing, generates nothing.
     */
    private function checkNarrowestDerivativeAvailable(ReconciliationReport $report): void
    {
        $report->info('-- Найвужча похідна: те, що просить адмінка (E-10) --');

        $rows = DB::table('catalogue_images')->orderBy('id')->get(['id', 'legacy_id', 'path', 'width']);

        $missingRows = [];
        $missingByFormat = [];
        foreach (array_keys(ImageDerivativeService::FORMATS) as $format) {
            $missingByFormat[$format] = [];
        }

        foreach ($rows as $row) {
            $applicableWidths = $this->derivatives->applicableWidths($row->width !== null ? (int) $row->width : null);
            $narrowest = $applicableWidths[0] ?? null;

            if ($narrowest === null) {
                // applicableWidths() never actually returns [] (E-09's own
                // fallback guarantees at least one width), but a row cannot
                // be checked against a width that does not exist.
                $missingRows[] = $row->legacy_id;

                continue;
            }

            $rowIsMissingSomething = false;
            foreach (array_keys(ImageDerivativeService::FORMATS) as $format) {
                $path = $this->derivatives->derivativePath($row->path, $narrowest, $format);
                if (! Storage::disk($this->disk)->exists($path)) {
                    $missingByFormat[$format][] = $row->legacy_id;
                    $rowIsMissingSomething = true;
                }
            }

            if ($rowIsMissingSomething) {
                $missingRows[] = $row->legacy_id;
            }
        }

        $missingRows = array_unique($missingRows);

        $report->check(
            'рядків, що мають файл найвужчої похідної в усіх трьох форматах (AVIF, WebP, JPEG)',
            $rows->count(),
            $rows->count() - count($missingRows),
        );
        if ($missingRows !== []) {
            $report->info('  без файлу найвужчої похідної, legacy_id: '.implode(', ', $missingRows));
        }

        // The card asks to see this "окремо по кожному з трьох форматів" —
        // a row missing only its AVIF and a row missing only its JPEG are
        // both named above, but which format is short is lost the moment
        // the two lists are merged into one.
        foreach ($missingByFormat as $format => $ids) {
            $ids = array_unique($ids);
            if ($ids !== []) {
                $report->info(sprintf('    формат %s відсутній для найвужчої похідної, legacy_id: %s', $format, implode(', ', $ids)));
            }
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

    /**
     * A `catalogue_images` row with `legacy_id IS NULL` was added, or
     * replaced onto, by hand through the gallery-editing screen (P-28,
     * docs/tasks/P-28-gallery-editing.md) — never written or deleted by
     * `ImageImporter` (its own `updateOrCreate()` is always keyed by
     * `legacy_id`), so it must not read as a discrepancy the moment the
     * first person uploads a photo. Same pattern, same reasoning, as
     * `CatalogueReconciler::reportUnowned()` (E-03) for hand-made
     * categories: counted and named, not treated as a mismatch.
     *
     * Card's own worked example, quoted verbatim: "звірка... містить
     * перевірку: `[OK] зображень без legacy_id (мають бути 0): legacy=0
     * app=0`. Щойно людина завантажить перше фото... звірка впаде." This is
     * the fix — the count moves from a `check()` (must equal zero) to an
     * `info()` line (named, never failing).
     */
    private function reportUnowned(ReconciliationReport $report): void
    {
        $count = DB::table('catalogue_images')->whereNull('legacy_id')->count();

        if ($count > 0) {
            $report->info(sprintf('  зображень поза ETL (legacy_id IS NULL, додані чи замінені вручну): %d', $count));
        }
    }
}
