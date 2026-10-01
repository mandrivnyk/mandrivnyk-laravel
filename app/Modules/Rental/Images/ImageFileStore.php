<?php

namespace App\Modules\Rental\Images;

use App\Modules\Rental\Enums\ImageSource;
use App\Modules\Rental\Models\CatalogueImageRemoval;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * P-57. The mechanics every hand-edited picture shares, in one place: store
 * the uploaded bytes, measure the real file, generate the derivatives, and
 * remove a row together with its files and leave the removal trace.
 *
 * Extracted from `GalleryEditor` (P-28/P-48/P-52) so that the product gallery
 * and the category's single picture (`CategoryImageEditor`) cannot drift
 * apart: both `catalogue_images` and `catalogue_category_images` rows carry
 * `path`, `original_filename`, `ext`, `width`, `height`, `size`, `source`,
 * `legacy_id`, and this class works on those columns of whichever model it is
 * handed. What belongs to one owner only (sort, variant links, the one-slot
 * rule) stays in that owner's editor.
 *
 * Rules, unchanged from `GalleryEditor`:
 * - an upload or replacement is always `source = original`;
 * - a replaced file's old bytes are left on disk, unreferenced;
 * - removal deletes the row and every file of it, except paths another row of
 *   the same table still references;
 * - a row from legacy (`legacy_id` set) leaves a `catalogue_image_removals`
 *   record, with the `source` the caller names, in the same transaction.
 */
class ImageFileStore
{
    public function __construct(
        private readonly ImageDerivativeService $derivatives,
        private readonly string $disk = 'public',
    ) {}

    /**
     * Stores `$file` under `{$directory}/{id}-{slug}.{ext}` (an id prefix that
     * cannot collide), measures the stored file rather than trusting the
     * upload's declared size, writes the columns on `$image`, saves it and
     * (re)generates the derivatives. `$image` must already exist (its id names
     * the file).
     */
    public function persistUpload(Model $image, UploadedFile $file, string $directory): void
    {
        $extension = $this->extension($file);
        $slug = Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)) ?: 'photo';
        $path = "{$directory}/{$image->getKey()}-{$slug}.{$extension}";

        Storage::disk($this->disk)->put($path, file_get_contents($file->getRealPath()));

        $dimensions = @getimagesize($file->getRealPath());

        $image->fill([
            'original_filename' => $file->getClientOriginalName(),
            'path' => $path,
            'ext' => $extension,
            'width' => $dimensions !== false ? (int) $dimensions[0] : null,
            'height' => $dimensions !== false ? (int) $dimensions[1] : null,
            'size' => Storage::disk($this->disk)->size($path),
            'source' => 'original',
        ])->save();

        $this->derivatives->generate($path, $this->disk);
    }

    public function extension(UploadedFile $file): string
    {
        return strtolower($file->getClientOriginalExtension() ?: ($file->extension() ?: 'jpg'));
    }

    /**
     * Deletes the row and every file of it (original and each possible
     * derivative). `$others` is the query over the same table that finds
     * other rows by `path`; any path one of them references is skipped, so an
     * original named like another row's derivative is never taken with it.
     * The trace is written in the same transaction as the delete, only for a
     * row with a `legacy_id`; `removed_by` is `Auth::id()` (null without a
     * session, ADR 0013).
     */
    public function remove(Model $image, ImageSource $source, Builder $others): void
    {
        $candidates = array_merge(
            [$image->path],
            $this->derivatives->possibleDerivativePaths($image->path, $image->width),
        );

        $referencedElsewhere = $others
            ->where($image->getKeyName(), '!=', $image->getKey())
            ->whereIn('path', $candidates)
            ->pluck('path')
            ->all();

        DB::transaction(function () use ($image, $source): void {
            if ($image->legacy_id !== null) {
                CatalogueImageRemoval::firstOrCreate(
                    ['source' => $source, 'legacy_id' => $image->legacy_id],
                    ['removed_at' => now(), 'removed_by' => Auth::id()],
                );
            }

            $image->delete();
        });

        $disk = Storage::disk($this->disk);
        foreach (array_diff($candidates, $referencedElsewhere) as $path) {
            if ($path !== '' && $disk->exists($path)) {
                $disk->delete($path);
            }
        }
    }
}
