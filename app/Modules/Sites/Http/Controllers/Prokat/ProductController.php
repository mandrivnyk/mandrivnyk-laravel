<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Sites\Catalogue\ProductPage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `/product/<slug>/` (P-306): gallery, variants, type and characteristics, tags, price and the
 * tariff table - see {@see ProductPage}. Deliberately reads nothing about the fleet, stock or
 * bookings - ADR 0010; `AvailabilityStaysBehindTheBackendTest` keeps it that way.
 */
class ProductController extends CatalogueRecordController
{
    protected const KIND = 'product';

    protected function visible(): Builder
    {
        return CatalogueProduct::query()->with(ProductPage::relations())->where('is_published', true);
    }

    protected function render(Request $request, Model $record, array $data): Response
    {
        $page = new ProductPage($record, app()->getLocale());

        return $this->page($request, 'sites.prokat.product', 'product/'.$record->slug, [
            'name' => $page->name(),
            'images' => $page->images(),
            'price' => $page->price(),
            'variants' => $page->variants(),
            'attributes' => $page->attributes(),
            'tags' => $page->tags(),
            'tariff' => $page->tariff(),
        ]);
    }
}
