<?php

namespace App\Modules\Orders\Labels;

use App\Modules\Orders\Filament\OrderFormPresenter;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Support\LocalizedName;

/**
 * P-226: a product's name in words, moved out of the form presenter so that
 * actions do not depend on Filament. {@see OrderFormPresenter::productName()}
 * calls it.
 *
 * P-670: this one was Ukrainian-first before the card, while thirteen admin screens were not. The
 * order now lives in {@see LocalizedName} alone, so there is nothing left here to drift.
 */
final class ProductNameLabel
{
    public static function of(CatalogueProduct $product): string
    {
        $product->loadMissing('translations');

        return LocalizedName::of($product->translations) ?? $product->slug;
    }
}
