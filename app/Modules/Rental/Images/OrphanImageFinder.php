<?php

namespace App\Modules\Rental\Images;

use App\Modules\Rental\Models\CatalogueCategoryImage;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use Illuminate\Support\Facades\Storage;

/**
 * P-228. Finds the files under `catalogue/` that no row speaks for, and removes exactly those on request.
 * This is the "separate command" the docblock of {@see CatalogueImage} promised: deleting a product
 * cascades its `catalogue_images` rows in the database but, by P-53's stated decision, not its files.
 * Nothing here touches the database except to read it.
 *
 * Two kinds of litter, kept apart:
 * - a numeric directory `catalogue/<n>` to which no product (and no image row) belongs — all of it;
 * - a file lying directly in a directory that is alive which no image row accounts for.
 *
 * What a row accounts for is not guessed: its `path` plus every path
 * {@see ImageDerivativeService::possibleDerivativePaths()} could have written for it — the very method
 * that removal of a single photo uses to find what to delete (widths 160/400/800/1600 and the row's own
 * width, times avif/webp/jpg). Rows of `catalogue_category_images` count too, so a category picture that
 * ever lands in a numeric directory is safe. Non-numeric entries (`catalogue/categories`) and loose files
 * in `catalogue/` itself are never looked at; sub-directories of a live directory are left alone.
 */
class OrphanImageFinder
{
    public const ROOT = 'catalogue';

    public function __construct(
        private readonly ImageDerivativeService $derivatives,
        private readonly string $disk = 'public',
    ) {}

    /**
     * @return array{
     *     directories: array<string, array<string, int>>,
     *     files: array<string, array<string, int>>
     * } `directories`: orphan directory => [path => bytes] (every file inside, recursively);
     *   `files`: live directory => [path => bytes] (stray files directly inside it)
     */
    public function find(): array
    {
        $disk = Storage::disk($this->disk);
        $live = $this->livePaths();
        $products = CatalogueProduct::query()->pluck('id')->flip()->all();
        $dirsWithRows = [];
        foreach (array_keys($live) as $path) {
            $dirsWithRows[$this->firstSegment($path)] = true;
        }

        $directories = [];
        $files = [];
        foreach ($disk->directories(self::ROOT) as $dir) {
            $name = basename($dir);
            if (! ctype_digit($name)) {
                continue;
            }

            if (! isset($products[(int) $name]) && ! isset($dirsWithRows[$name])) {
                $directories[$dir] = $this->sized($disk->allFiles($dir), $live);

                continue;
            }

            $stray = $this->sized($disk->files($dir), $live);
            if ($stray !== []) {
                $files[$dir] = $stray;
            }
        }

        ksort($directories, SORT_NATURAL);
        ksort($files, SORT_NATURAL);

        return ['directories' => $directories, 'files' => $files];
    }

    /**
     * Removes what {@see find()} reports now (it is recomputed, not trusted from an earlier call) and an
     * orphan directory only once nothing is left in it. Returns the paths of the files removed.
     *
     * @return list<string>
     */
    public function delete(): array
    {
        $disk = Storage::disk($this->disk);
        $found = $this->find();
        $removed = [];

        foreach ($found['files'] as $paths) {
            foreach (array_keys($paths) as $path) {
                $disk->delete($path);
                $removed[] = $path;
            }
        }
        foreach ($found['directories'] as $dir => $paths) {
            foreach (array_keys($paths) as $path) {
                $disk->delete($path);
                $removed[] = $path;
            }
            if ($disk->allFiles($dir) === []) {
                $disk->deleteDirectory($dir);
            }
        }

        return $removed;
    }

    /** @return array<string, true> every path some row accounts for */
    private function livePaths(): array
    {
        $live = [];
        $rows = CatalogueImage::query()->select(['path', 'width'])->toBase()->get()
            ->concat(CatalogueCategoryImage::query()->select(['path', 'width'])->toBase()->get());
        foreach ($rows as $row) {
            $path = (string) $row->path;
            if ($path === '') {
                continue;
            }
            $live[$path] = true;
            foreach ($this->derivatives->possibleDerivativePaths($path, $row->width === null ? null : (int) $row->width) as $derivative) {
                $live[$derivative] = true;
            }
        }

        return $live;
    }

    /**
     * @param  list<string>  $paths
     * @param  array<string, true>  $live
     * @return array<string, int>
     */
    private function sized(array $paths, array $live): array
    {
        $disk = Storage::disk($this->disk);
        $out = [];
        foreach ($paths as $path) {
            if (! isset($live[$path])) {
                $out[$path] = (int) $disk->size($path);
            }
        }
        ksort($out, SORT_NATURAL);

        return $out;
    }

    private function firstSegment(string $path): string
    {
        $parts = explode('/', $path);

        return ($parts[0] === self::ROOT && isset($parts[1])) ? $parts[1] : '';
    }
}
