<?php

namespace App\Modules\Rental\Catalogue;

use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Support\LanguageNames;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * docs/tasks/P-64-create-variant.md: hand-made variants. The write logic of
 * the product card's variants block, kept apart from the Filament wiring
 * (`ManagesProductVariants`) the same way `GalleryEditor` is.
 *
 * Only a variant without `legacy_id` can be changed or deleted here —
 * the owner's choice on P-64: an imported one is rewritten by the next
 * `rental:catalogue:variants:import`, so a hand edit of it would not
 * survive, and the editor refuses it instead of pretending. Created rows
 * carry no `legacy_id` and the importer never reads or writes such rows.
 *
 * The name is a translation, not a column: one `catalogue_variant_translations`
 * row per locale that has a name (`uk`, `ru`), none invented from the other
 * — the rule the product's own translations follow.
 */
class VariantEditor
{
    /**
     * P-674: the languages the content is kept in - `config('locales.content')`, uk/ru/de/en. It was a
     * literal pair here, so a German name reaching this class was dropped without a word.
     *
     * @return list<string>
     */
    public static function locales(): array
    {
        return array_keys(LanguageNames::content());
    }

    /**
     * @param  array{condition: string|VariantCondition, names?: array<string, ?string>, article?: ?string, barcode?: ?string, price?: mixed, sort?: mixed}  $data
     */
    public function create(CatalogueProduct $product, array $data): CatalogueProductVariant
    {
        return DB::transaction(function () use ($product, $data): CatalogueProductVariant {
            $variant = CatalogueProductVariant::create([
                'catalogue_product_id' => $product->id,
                'legacy_id' => null,
                ...$this->columns($data),
            ]);

            $this->syncNames($variant, $data['names'] ?? []);

            return $variant;
        });
    }

    /**
     * @param  array{condition: string|VariantCondition, names?: array<string, ?string>, article?: ?string, barcode?: ?string, price?: mixed, sort?: mixed}  $data
     */
    public function update(CatalogueProductVariant $variant, array $data): CatalogueProductVariant
    {
        $this->assertManual($variant);

        return DB::transaction(function () use ($variant, $data): CatalogueProductVariant {
            $variant->update($this->columns($data));
            $this->syncNames($variant, $data['names'] ?? []);

            return $variant;
        });
    }

    public function delete(CatalogueProductVariant $variant): void
    {
        $this->assertManual($variant);

        $variant->delete();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function columns(array $data): array
    {
        $price = $data['price'] ?? null;

        return [
            'condition' => $data['condition'] instanceof VariantCondition
                ? $data['condition']
                : VariantCondition::from((string) $data['condition']),
            'article' => $this->blankToNull($data['article'] ?? null),
            'barcode' => $this->blankToNull($data['barcode'] ?? null),
            'price' => ($price === null || $price === '') ? null : $price,
            'sort' => (int) ($data['sort'] ?? 0),
        ];
    }

    /**
     * @param  array<string, ?string>  $names  locale => name
     */
    private function syncNames(CatalogueProductVariant $variant, array $names): void
    {
        foreach (self::locales() as $locale) {
            $name = $this->blankToNull($names[$locale] ?? null);

            if ($name === null) {
                $variant->translations()->where('locale', $locale)->delete();

                continue;
            }

            $variant->translations()->updateOrCreate(['locale' => $locale], ['name' => $name]);
        }
    }

    private function assertManual(CatalogueProductVariant $variant): void
    {
        if (! $variant->isManual()) {
            throw new LogicException(
                "Variant {$variant->id} comes from the ETL (legacy_id={$variant->legacy_id}); only hand-made variants can be changed here."
            );
        }
    }

    private function blankToNull(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
