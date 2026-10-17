<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use App\Modules\Rental\Etl\RenamedProductSlugs;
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

    /** P-310: the two spellings production retired on 2026-09-22 answer 301 to the current ones. */
    protected function movedTo(string $slug): ?string
    {
        $to = RenamedProductSlugs::movedTo($slug);

        return $to !== null && $this->visible()->where('slug', $to)->exists() ? $to : null;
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
