<?php

namespace App\Modules\Rental\Filament\Support;

use App\Modules\Rental\Catalogue\VariantsBlockPresenter;
use App\Modules\Rental\Images\GalleryEditor;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProductVariant;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * docs/tasks/P-28-gallery-editing.md: the five hand-editing actions behind
 * the "Зображення" section's own buttons
 * (resources/views/filament/rental/catalogue/gallery.blade.php) — upload,
 * replace, remove, reorder, assign/unassign to a variant. Used by
 * `EditCatalogueProduct`; write logic itself lives in `GalleryEditor`
 * (App\Modules\Rental\Images), so this trait is Filament wiring only: build
 * the modal schema, read `$arguments`/`$data`, call the editor, refresh the
 * eager-loaded relations the page's schema reads from.
 *
 * Every action method here is named `{name}Action()` on purpose — Filament's
 * own `InteractsWithActions::resolveAction()` finds an action this way when
 * `mountAction('{name}', $arguments)` is called and the name is not already
 * registered elsewhere (e.g. via `getHeaderActions()`), which is how these
 * are triggered: plain `wire:click="mountAction('replaceImage', { image:
 * 5 })"` buttons in the Blade partial, not a `->recordActions()` table or a
 * `->headerActions()` list. That keeps every one of the five actions wired
 * the same way, including `uploadImages`, which has no per-row `$arguments`
 * at all.
 *
 * `$arguments['image']`/`$arguments['variant']` are client-controllable —
 * Livewire ships them back over the wire on every `mountAction()` call —
 * so `ownedImage()` re-fetches the row scoped to `$this->record->id` rather
 * than trusting an id looked up from an already-loaded collection. A crafted
 * id pointing at another product's `catalogue_images` row must resolve to
 * nothing, not to that other product's photo.
 */
trait ManagesProductGallery
{
    private function galleryEditor(): GalleryEditor
    {
        return app(GalleryEditor::class);
    }

    /**
     * Every relation the "Зображення" and "Варіанти" sections read, in one
     * place — used both by `EditCatalogueProduct::mutateFormDataBeforeFill()`
     * (initial load) and `refreshGalleryRelations()` below (after a write),
     * so the two lists cannot drift apart the way a hand-duplicated pair
     * would.
     *
     * `images.variants.translations`, not just `images.variants`: the
     * "Зображення" section's per-thumbnail "Варіанти" note (P-28,
     * `image-viewer.blade.php`'s `$editable` branch) calls
     * `VariantsBlockPresenter::variantColumnLabel()` on each of
     * `$image->variants`, which reads that variant's own `translations` —
     * a `CatalogueImage::variants()` pivot load produces `CatalogueProductVariant`
     * instances distinct from the ones `variants.translations` below eager-loads
     * on `CatalogueProduct::variants()`, so skipping this would lazy-load one
     * query per image that has an assigned variant (caught by
     * `test_the_number_of_queries_does_not_depend_on_the_number_of_variants_or_images`,
     * P-18's own query-count guard).
     *
     * @return array<int, string>
     */
    protected function galleryEagerLoads(): array
    {
        return [
            'translations', 'tariff.tiers', 'images.variants.translations',
            'variants.translations', 'variants.supplierStocks.supplier', 'variants.images',
        ];
    }

    private function refreshGalleryRelations(): void
    {
        $this->record->load($this->galleryEagerLoads());
    }

    private function ownedImage(mixed $id): ?CatalogueImage
    {
        if ($id === null) {
            return null;
        }

        return CatalogueImage::query()
            ->where('id', (int) $id)
            ->where('catalogue_product_id', $this->record->id)
            ->first();
    }

    /**
     * "Додати фотографії до галереї товару" — the card's first action.
     * `storeFiles(false)` hands the action raw `TemporaryUploadedFile`
     * objects instead of letting Filament move them to a directory of its
     * own choosing first: `GalleryEditor::addImage()` needs the real upload
     * to measure and to name the stored file after the row's own id.
     */
    public function uploadImagesAction(): Action
    {
        return Action::make('uploadImages')
            ->label('Завантажити фото')
            ->modalHeading('Завантажити фотографії')
            ->schema([
                FileUpload::make('images')
                    ->label('Файли')
                    ->image()
                    ->multiple()
                    ->storeFiles(false)
                    ->required(),
            ])
            ->action(function (array $data): void {
                foreach ((array) ($data['images'] ?? []) as $file) {
                    if ($file instanceof TemporaryUploadedFile) {
                        $this->galleryEditor()->addImage($this->record, $file);
                    }
                }

                $this->refreshGalleryRelations();

                Notification::make()->title('Фото завантажено')->success()->send();
            });
    }

    /**
     * "Замінити файл конкретного зображення, зберігши його місце в галереї
     * й привʼязки до варіантів" — the card's second action, and the one
     * "Рішення, ухвалені наперед" singles out: a `derivative`-sourced row
     * becomes `original` the moment a real file replaces it
     * (`GalleryEditor::replaceImage()`).
     */
    public function replaceImageAction(): Action
    {
        return Action::make('replaceImage')
            ->label('Замінити')
            ->modalHeading('Замінити фото')
            ->schema([
                FileUpload::make('file')
                    ->label('Новий файл')
                    ->image()
                    ->storeFiles(false)
                    ->required(),
            ])
            ->action(function (array $arguments, array $data): void {
                $image = $this->ownedImage($arguments['image'] ?? null);

                if ($image === null || ! ($data['file'] instanceof TemporaryUploadedFile)) {
                    return;
                }

                $this->galleryEditor()->replaceImage($image, $data['file']);
                $this->refreshGalleryRelations();

                Notification::make()->title('Фото замінено')->success()->send();
            });
    }

    /**
     * "Прибрати зображення з галереї" — the card's third action.
     * `GalleryEditor::deleteImage()` is P-16's standing choice restated: the
     * row goes, the file stays on disk.
     */
    public function deleteImageAction(): Action
    {
        return Action::make('deleteImage')
            ->label('Прибрати')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Прибрати фото з галереї')
            ->modalDescription('Рядок галереї буде видалено. Файл на диску лишиться — так само, як при видаленні товару (P-16).')
            ->action(function (array $arguments): void {
                $image = $this->ownedImage($arguments['image'] ?? null);

                if ($image === null) {
                    return;
                }

                $this->galleryEditor()->deleteImage($image);
                $this->refreshGalleryRelations();

                Notification::make()->title('Фото прибрано з галереї')->success()->send();
            });
    }

    /**
     * "Призначити зображення варіантові й зняти призначення" — the card's
     * fifth action, done as one screen rather than two: a checkbox list of
     * every variant the product has, pre-checked with whatever this image
     * is already assigned to. Saving calls
     * `GalleryEditor::syncVariantAssignments()`, which both assigns newly
     * checked variants and unassigns unchecked ones in a single
     * `sync()` — the pivot this writes (`catalogue_variant_image`) is the
     * same one `CatalogueProductVariant::images()` reads, so the "Варіанти"
     * table's own row starts showing this image immediately (the card's own
     * "Готово, коли": "у рядка зʼявляються власні мініатюри замість «як у
     * товару»"), with no change needed on that table's side at all.
     */
    public function assignVariantsAction(): Action
    {
        return Action::make('assignVariants')
            ->label('Варіанти')
            ->modalHeading('Показувати це фото у варіантів')
            ->schema(function (array $arguments) {
                $image = $this->ownedImage($arguments['image'] ?? null);
                $selected = $image?->variants->pluck('id')->all() ?? [];

                return [
                    CheckboxList::make('variant_ids')
                        ->label('Варіанти')
                        ->options(fn () => $this->record->variants->mapWithKeys(
                            fn (CatalogueProductVariant $variant) => [$variant->id => $this->variantOptionLabel($variant)]
                        ))
                        ->default($selected)
                        ->bulkToggleable(),
                ];
            })
            ->action(function (array $arguments, array $data): void {
                $image = $this->ownedImage($arguments['image'] ?? null);

                if ($image === null) {
                    return;
                }

                $variantIds = array_map('intval', $data['variant_ids'] ?? []);
                $this->galleryEditor()->syncVariantAssignments($this->record, $image, $variantIds);
                $this->refreshGalleryRelations();

                Notification::make()->title('Варіанти оновлено')->success()->send();
            });
    }

    /**
     * "Змінити порядок" — the card's fourth action, and the only one with
     * no modal: the gallery's own drag-and-drop (SortableJS, already loaded
     * panel-wide by `filament/support` — see the Blade partial) calls this
     * directly over the wire (`$wire.call('reorderImages', order)`) once a
     * drag ends, rather than mounting a Filament action with nothing to
     * show the user.
     *
     * @param  array<int, int|string>  $order  every image id on the page, in the new order
     */
    public function reorderImages(array $order): void
    {
        $ids = array_map('intval', $order);
        $this->galleryEditor()->reorderImages($this->record, $ids);
        $this->refreshGalleryRelations();
    }

    private function variantOptionLabel(CatalogueProductVariant $variant): string
    {
        return VariantsBlockPresenter::variantColumnLabel($variant) ?? $variant->article ?? "Варіант #{$variant->id}";
    }
}
