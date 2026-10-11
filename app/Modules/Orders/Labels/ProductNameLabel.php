<?php

namespace App\Modules\Orders\Labels;

use App\Modules\Orders\Filament\OrderFormPresenter;
use App\Modules\Rental\Models\CatalogueProduct;

/**
 * P-226: a product's name in words, moved out of the form presenter so that
 * actions do not depend on Filament. {@see OrderFormPresenter::productName()}
 * calls it.
 */
final class ProductNameLabel
{
    public static function of(CatalogueProduct $product): string
    {
        $product->loadMissing('translations');

        return $product->translations->firstWhere('locale', 'uk')?->name
            ?? $product->translations->firstWhere('locale', 'ru')?->name
            ?? $product->slug;
    }
}
