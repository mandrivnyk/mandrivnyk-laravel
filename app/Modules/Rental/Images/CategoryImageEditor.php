<?php

namespace App\Modules\Rental\Images;

use App\Modules\Rental\Enums\ImageSource;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategoryImage;
use Illuminate\Http\UploadedFile;
use LogicException;

/**
 * docs/tasks/P-57-category-image-editing.md: the three hand-editing actions
 * for a category's one picture — upload, replace, remove. No order and no
 * variants: the table is UNIQUE on `catalogue_category_id`.
 *
 * Deliberately thin. Every rule that `GalleryEditor` also applies — store and
 * measure the real file, derivatives, `source = original` on upload and
 * replacement, remove row and files, write the trace — lives in
 * `ImageFileStore`, which both call. Only what is specific to a category's
 * single slot is here: the one-per-category guard, the storage directory
 * (`catalogue/categories/{category}`), and the trace source (`category`).
 *
 * Like the product gallery, a replaced file's old bytes stay on disk
 * unreferenced, and a hand-uploaded row has `legacy_id = null`.
 */
class CategoryImageEditor
{
    public function __construct(private readonly ImageFileStore $files) {}

    public function upload(CatalogueCategory $category, UploadedFile $file): CatalogueCategoryImage
    {
        if (CatalogueCategoryImage::where('catalogue_category_id', $category->id)->exists()) {
            throw new LogicException("Category {$category->id} already has a picture; replace it instead.");
        }

        $image = CatalogueCategoryImage::create([
            'catalogue_category_id' => $category->id,
            'path' => '',
            'original_filename' => $file->getClientOriginalName(),
            'ext' => $this->files->extension($file),
            'source' => CatalogueCategoryImage::SOURCE_ORIGINAL,
        ]);

        $this->files->persistUpload($image, $file, "catalogue/categories/{$category->id}");

        return $image;
    }

    public function replace(CatalogueCategoryImage $image, UploadedFile $file): CatalogueCategoryImage
    {
        $this->files->persistUpload($image, $file, "catalogue/categories/{$image->catalogue_category_id}");

        return $image;
    }

    public function delete(CatalogueCategoryImage $image): void
    {
        $this->files->remove($image, ImageSource::Category, CatalogueCategoryImage::query());
    }
}
