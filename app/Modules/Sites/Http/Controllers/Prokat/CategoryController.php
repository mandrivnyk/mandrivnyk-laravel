<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use App\Modules\Rental\Models\CatalogueCategory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `/category/<slug>/`. The frame only: the heading, nothing of the catalogue (the listing is its
 * own card). A category is visible when it is active; legacy's "published" is `is_active` here.
 */
class CategoryController extends CatalogueRecordController
{
    protected const KIND = 'category';

    protected function visible(): Builder
    {
        return CatalogueCategory::query()->with('translations')->where('is_active', true);
    }

    protected function render(Request $request, Model $record, array $data): Response
    {
        return $this->page($request, 'sites.prokat.category', 'category/'.$record->slug, [
            'name' => $this->translated($record->translations, 'name') ?? $record->slug,
        ]);
    }
}
