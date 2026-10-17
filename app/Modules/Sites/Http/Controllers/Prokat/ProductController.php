<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use App\Modules\Rental\Models\CatalogueProduct;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `/product/<slug>/`. The frame only: the heading. Deliberately reads nothing about the fleet,
 * stock or bookings - ADR 0010; `AvailabilityStaysBehindTheBackendTest` keeps it that way.
 */
class ProductController extends CatalogueRecordController
{
    protected const KIND = 'product';

    protected function visible(): Builder
    {
        return CatalogueProduct::query()->with('translations')->where('is_published', true);
    }

    protected function render(Request $request, Model $record, array $data): Response
    {
        return $this->page($request, 'sites.prokat.product', 'product/'.$record->slug, [
            'name' => $this->translated($record->translations, 'name') ?? $record->slug,
        ]);
    }
}
