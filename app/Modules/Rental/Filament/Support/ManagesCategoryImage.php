<?php

namespace App\Modules\Rental\Filament\Support;

use App\Modules\Rental\Images\CategoryImageEditor;
use App\Modules\Rental\Models\CatalogueCategoryImage;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * docs/tasks/P-57-category-image-editing.md: upload, replace, remove for the
 * category's one picture, behind the buttons in
 * resources/views/filament/rental/catalogue/category-image.blade.php. Filament
 * wiring only; the rules are in `CategoryImageEditor` (and `ImageFileStore`
 * under it), the same ones the product gallery uses.
 *
 * No action takes an image id. The category has one picture, so every action
 * re-reads it by `$this->record->id` and a client-supplied id has nothing to
 * point at (contrast `ManagesProductGallery::ownedImage()`).
 */
trait ManagesCategoryImage
{
    private function categoryImageEditor(): CategoryImageEditor
    {
        return app(CategoryImageEditor::class);
    }

    private function currentCategoryImage(): ?CatalogueCategoryImage
    {
        return CatalogueCategoryImage::where('catalogue_category_id', $this->record->id)->first();
    }

    private function refreshCategoryImage(): void
    {
        $this->record->unsetRelation('image');
        $this->record->load('image');
    }

    public function uploadCategoryImageAction(): Action
    {
        return Action::make('uploadCategoryImage')
            ->label(fn () => __('Завантажити зображення'))
            ->modalHeading(__('Завантажити зображення категорії'))
            ->schema([
                FileUpload::make('file')->label(fn () => __('Файл'))->image()->storeFiles(false)->required(),
            ])
            ->action(function (array $data): void {
                if (! ($data['file'] instanceof TemporaryUploadedFile)) {
                    return;
                }

                if ($this->currentCategoryImage() !== null) {
                    Notification::make()->title(__('У категорії вже є зображення: замініть його'))->warning()->send();

                    return;
                }

                $this->categoryImageEditor()->upload($this->record, $data['file']);
                $this->refreshCategoryImage();

                Notification::make()->title(__('Зображення завантажено'))->success()->send();
            });
    }

    /**
     * The row keeps its place; `source` becomes `original` and the derivatives
     * are regenerated (P-28 rule), which matters for the copies whose original
     * was lost in legacy.
     */
    public function replaceCategoryImageAction(): Action
    {
        return Action::make('replaceCategoryImage')
            ->label(fn () => __('Замінити'))
            ->modalHeading(__('Замінити зображення категорії'))
            ->schema([
                FileUpload::make('file')->label(fn () => __('Новий файл'))->image()->storeFiles(false)->required(),
            ])
            ->action(function (array $data): void {
                $image = $this->currentCategoryImage();

                if ($image === null || ! ($data['file'] instanceof TemporaryUploadedFile)) {
                    return;
                }

                $this->categoryImageEditor()->replace($image, $data['file']);
                $this->refreshCategoryImage();

                Notification::make()->title(__('Зображення замінено'))->success()->send();
            });
    }

    public function deleteCategoryImageAction(): Action
    {
        return Action::make('deleteCategoryImage')
            ->label(fn () => __('Прибрати'))
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(__('Прибрати зображення категорії'))
            ->modalDescription(__('Зображення буде видалено повністю: рядок і всі його файли на диску. Якщо знадобиться — завантажте його заново.'))
            ->action(function (): void {
                $image = $this->currentCategoryImage();

                if ($image === null) {
                    return;
                }

                $this->categoryImageEditor()->delete($image);
                $this->refreshCategoryImage();

                Notification::make()->title(__('Зображення прибрано'))->success()->send();
            });
    }
}
