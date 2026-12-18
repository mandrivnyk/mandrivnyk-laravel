<?php

namespace App\Modules\Rental\Filament\Support;

use App\Modules\Rental\Catalogue\VariantEditor;
use App\Modules\Rental\Catalogue\VariantPriceImpact;
use App\Modules\Rental\Deletion\DeletionGuard;
use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Support\LanguageNames;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;

/**
 * docs/tasks/P-64-create-variant.md: create, edit and delete a variant from
 * the product card's "Варіанти" block. Filament wiring only; the writes are
 * `VariantEditor`'s, the "what will this do to the product's price" sentence
 * is `VariantPriceImpact`'s. Wired the way `ManagesProductGallery` is: the
 * block's own buttons call `mountAction('createVariant')`,
 * `mountAction('editVariant', { variant: 5 })` — `{name}Action()` methods
 * Filament resolves by name.
 *
 * Only variants without `legacy_id` can be edited or deleted (owner's choice
 * on the card; see `VariantEditor`). The block draws no buttons on imported
 * rows, and this trait refuses them as well: `$arguments['variant']` comes
 * back from the browser, so `ownedVariant()` re-fetches the row scoped to
 * this product **and** to `legacy_id IS NULL` rather than trusting an id
 * that only the template filtered.
 *
 * Uses `galleryEagerLoads()` from `ManagesProductGallery` to reload what the
 * block reads, so the two blocks of the card never read different lists.
 */
trait ManagesProductVariants
{
    private function variantEditor(): VariantEditor
    {
        return app(VariantEditor::class);
    }

    private function ownedVariant(mixed $id): ?CatalogueProductVariant
    {
        if ($id === null) {
            return null;
        }

        return CatalogueProductVariant::query()
            ->where('id', (int) $id)
            ->where('catalogue_product_id', $this->record->id)
            ->whereNull('legacy_id')
            ->first();
    }

    /**
     * Reloads the block's relations and refreshes the product form's two
     * read-only derived fields (`price`, `article`) in place — only those
     * keys, so whatever the person has typed in the rest of the form and not
     * yet saved is left alone.
     */
    private function refreshVariantRelations(): void
    {
        $this->record->load($this->galleryEagerLoads());

        data_set($this->data, 'price', $this->record->price);
        data_set($this->data, 'article', $this->record->article);
    }

    private function refuseImportedVariant(): void
    {
        Notification::make()
            ->danger()
            ->title(__('Цей варіант не редагується'))
            ->body(__('Варіанти, перенесені з легасі, приходять з ETL і лише читаються; змінювати й видаляти можна тільки створені вручну.'))
            ->send();
    }

    /**
     * @return array<int, Component>
     */
    private function variantFormSchema(?CatalogueProductVariant $editing): array
    {
        $product = $this->record;

        return [
            Select::make('condition')
                ->label(fn () => __('Стан'))
                ->options([
                    VariantCondition::Used->value => __('Б/в — здається в прокат'),
                    VariantCondition::New->value => __('Новий'),
                ])
                ->required()
                ->native(false)
                ->live(),
            // P-674: one field per language of `config('locales.content')`. The helper text hangs on the
            // LAST of them, where it reads as a note about the whole group, as it did when there were two.
            ...array_values(array_map(
                fn (string $locale, string $endonym) => TextInput::make('names.'.$locale)
                    ->label(fn () => __('Назва').' · '.$endonym)
                    ->maxLength(255)
                    // The note hangs under the last language, as it hung under Russian when there were two.
                    ->helperText($locale === array_key_last(LanguageNames::content())
                        ? __('Колір і розмір живуть у назві. Порожня мова — без назви цією мовою.')
                        : null),
                array_keys(LanguageNames::content()),
                array_values(LanguageNames::content()),
            )),
            TextInput::make('article')
                ->label(fn () => __('Артикул'))
                ->maxLength(64)
                ->live(onBlur: true),
            TextInput::make('barcode')
                ->label(fn () => __('Штрихкод'))
                ->maxLength(64),
            TextInput::make('price')
                ->label(fn () => __('Ціна, грн'))
                ->numeric()
                ->minValue(0)
                ->maxValue(9999999999999)
                ->live(onBlur: true),
            TextInput::make('sort')
                ->label(fn () => __('Порядок'))
                ->helperText(__('Менше — вище. Серед нових перший за порядком дає ціну товару, коли б/в-варіанта немає.'))
                ->required()
                ->numeric()
                ->integer()
                ->minValue(0)
                ->maxValue(4294967295)
                ->default(0)
                ->live(onBlur: true),
            Text::make(fn (Get $get): string => VariantPriceImpact::previewSentence($product, $editing, [
                'condition' => $get('condition'),
                'article' => $get('article'),
                'price' => $get('price'),
                'sort' => $get('sort'),
            ]))->color('warning'),
        ];
    }

    public function createVariantAction(): Action
    {
        return Action::make('createVariant')
            ->label(fn () => __('Додати варіант'))
            ->modalHeading(__('Новий варіант'))
            ->modalDescription(__('Варіант, створений тут, не має зв’язку з легасі й імпорт його не чіпає.'))
            ->fillForm(fn (): array => [
                'sort' => $this->record->variants->isEmpty() ? 0 : ((int) $this->record->variants->max('sort')) + 1,
            ])
            ->schema(fn (): array => $this->variantFormSchema(null))
            ->action(function (array $data): void {
                $this->variantEditor()->create($this->record, $data);
                $this->refreshVariantRelations();

                Notification::make()
                    ->success()
                    ->title(__('Варіант додано'))
                    ->body(VariantPriceImpact::currentSentence($this->record))
                    ->send();
            });
    }

    public function editVariantAction(): Action
    {
        return Action::make('editVariant')
            ->label(fn () => __('Змінити'))
            ->modalHeading(__('Змінити варіант'))
            ->fillForm(function (array $arguments): array {
                $variant = $this->ownedVariant($arguments['variant'] ?? null);

                if ($variant === null) {
                    return [];
                }

                return [
                    'condition' => $variant->condition->value,
                    'names' => collect(array_keys(LanguageNames::content()))
                        ->mapWithKeys(fn (string $locale) => [$locale => $variant->translations->firstWhere('locale', $locale)?->name])
                        ->all(),
                    'article' => $variant->article,
                    'barcode' => $variant->barcode,
                    'price' => $variant->price,
                    'sort' => $variant->sort,
                ];
            })
            ->schema(fn (array $arguments): array => $this->variantFormSchema($this->ownedVariant($arguments['variant'] ?? null)))
            ->action(function (array $arguments, array $data): void {
                $variant = $this->ownedVariant($arguments['variant'] ?? null);

                if ($variant === null) {
                    $this->refuseImportedVariant();

                    return;
                }

                $this->variantEditor()->update($variant, $data);
                $this->refreshVariantRelations();

                Notification::make()
                    ->success()
                    ->title(__('Варіант збережено'))
                    ->body(VariantPriceImpact::currentSentence($this->record))
                    ->send();
            });
    }

    public function deleteVariantAction(): Action
    {
        return Action::make('deleteVariant')
            ->label(fn () => __('Видалити'))
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(__('Видалити варіант'))
            ->modalDescription(function (array $arguments): string {
                $variant = $this->ownedVariant($arguments['variant'] ?? null);

                return $variant === null
                    ? __('Варіант не знайдено серед створених вручну.')
                    : __('Разом із варіантом зникнуть його назви, наявність у постачальників і вибір фото.').' '
                        .VariantPriceImpact::deletionSentence($this->record, $variant);
            })
            ->action(function (array $arguments): void {
                $variant = $this->ownedVariant($arguments['variant'] ?? null);

                if ($variant === null) {
                    $this->refuseImportedVariant();

                    return;
                }

                $check = DeletionGuard::forVariant($variant);

                if ($check->isBlocked()) {
                    Notification::make()
                        ->danger()
                        ->title(__('Неможливо видалити варіант'))
                        ->body($check->blockersSentence())
                        ->send();

                    return;
                }

                $this->variantEditor()->delete($variant);
                $this->refreshVariantRelations();

                Notification::make()
                    ->success()
                    ->title(__('Варіант видалено'))
                    ->body(VariantPriceImpact::currentSentence($this->record))
                    ->send();
            });
    }
}
