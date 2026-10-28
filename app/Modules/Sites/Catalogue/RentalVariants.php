<?php

namespace App\Modules\Sites\Catalogue;

use App\Modules\Rental\Catalogue\RentalChoiceSource;
use App\Modules\Rental\Catalogue\VariantsBlockPresenter;
use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;

/**
 * P-494: what a renter is choosing between. Until this card the rental line knew no variant at all - the
 * visitor never picked one - and among the skis and the ski bags the variants differ by SIZE, so the
 * request said nothing about which one was wanted.
 *
 * The choice is offered only where there IS one: the NEW variants whose labels differ. Measured on dev
 * 27.10 of the 147 published rental products - 55 have variants that differ, 22 have one label for all of
 * them, 70 have no label at all. Asking about a choice that does not exist is worse than not asking.
 *
 * The label is NOT built here: {@see VariantsBlockPresenter::variantColumnLabel()} (P-40) already builds
 * «Колір: червоний» and «Розмір: 165 см, Колір: BIEGE», and it is the same code that writes the product
 * page's own table. One assembler, as the card demands.
 *
 * Two variants that read the same are one choice: a visitor cannot tell them apart, so the first of them
 * stands for the label. Which physical piece is handed over is the park's business (ADR 0010), never the
 * storefront's.
 */
class RentalVariants
{
    /**
     * @return list<array{id: int|null, size: string|null, label: string}> empty when there is nothing to choose between;
     *                                                                     for a product read from the park (P-518) `id` is null and `size` is the value, otherwise the reverse
     */
    public static function choices(CatalogueProduct $product, string $locale): array
    {
        // P-518: a product whose park knows sizes is offered what the park can hand over - or nothing. There is no
        // fall to the grid below this line: that is the very mismatch the card exists to end.
        if (self::fromPark($product)) {
            $sizes = RentalChoiceSource::sizes($product);

            return count($sizes) > 1
                ? array_map(fn (string $size): array => ['id' => null, 'size' => $size, 'label' => self::sizeLabel($size, $locale)], $sizes)
                : [];
        }

        $product->loadMissing(['variants.translations']);

        $byLabel = [];
        foreach ($product->variants as $variant) {
            if ($variant->condition !== VariantCondition::New) {
                continue; // P-447: a used piece is bought, not rented, and it is one piece
            }
            $label = VariantsBlockPresenter::variantColumnLabel($variant, $locale);
            if ($label === null || trim($label) === '' || isset($byLabel[$label])) {
                continue;
            }
            $byLabel[$label] = ['id' => (int) $variant->id, 'size' => null, 'label' => $label];
        }

        return count($byLabel) > 1 ? array_values($byLabel) : [];
    }

    public static function fromPark(CatalogueProduct $product): bool
    {
        return RentalChoiceSource::of($product) === RentalChoiceSource::PARK;
    }

    public static function sizeLabel(string $size, string $locale): string
    {
        return __('sites.product.size_label', ['size' => $size], $locale);
    }

    /** P-518: the one size among the park's choices, or null; an unknown size is not a choice. */
    public static function chosenSize(CatalogueProduct $product, string $locale, mixed $size): ?string
    {
        if (! is_string($size) || ! self::fromPark($product)) {
            return null;
        }
        $size = RentalChoiceSource::normalize($size);
        foreach (self::choices($product, $locale) as $choice) {
            if ($size !== null && mb_strtolower($choice['size']) === mb_strtolower($size)) {
                return $choice['size'];
            }
        }

        return null;
    }

    public static function needsChoice(CatalogueProduct $product, string $locale): bool
    {
        return self::choices($product, $locale) !== [];
    }

    /** The one id among the choices, or null: an id of another product's variant is not a choice here. */
    public static function chosen(CatalogueProduct $product, string $locale, mixed $id): ?int
    {
        if (self::fromPark($product)) {
            return null; // P-518: the park's choice is a size, never a catalogue variant
        }
        if (! is_string($id) && ! is_int($id)) {
            return null;
        }
        $id = (int) $id;
        foreach (self::choices($product, $locale) as $choice) {
            if ($choice['id'] === $id) {
                return $id;
            }
        }

        return null;
    }

    /** The label of a variant already chosen - for the cart and the confirmation, by the same code. */
    public static function label(?int $variantId, string $locale): ?string
    {
        if ($variantId === null) {
            return null;
        }
        $variant = CatalogueProductVariant::query()->with('translations')->find($variantId);

        return $variant === null ? null : VariantsBlockPresenter::variantColumnLabel($variant, $locale);
    }
}
