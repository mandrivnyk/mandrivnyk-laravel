<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use App\Modules\Sites\Catalogue\ProductComparison;
use App\Modules\Sites\Support\GuestLists;
use App\Modules\Sites\Support\StorefrontUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;

/**
 * P-592: `/compare/` - the things of the guest list «Порівняння», side by side.
 *
 * A page of its own and not {@see GuestListController}'s, because this one is not a listing: it is a table whose
 * rows are characteristics and whose columns are products ({@see ProductComparison}). The list itself is the same
 * cookie as the other two and is read the same way.
 *
 * Writes nothing, keeps nothing, has no session - a catalogue page (ADR 0004, E-06). Out of search for the same
 * reason the other lists are: the content is the visitor's own cookie.
 */
class ComparisonController extends StorefrontController
{
    public function __invoke(Request $request): Response
    {
        $locale = app()->getLocale();
        $ids = new Collection(GuestLists::ids(GuestLists::COMPARE, $request));
        $table = ProductComparison::of($ids, $locale);

        return $this->page($request, 'sites.prokat.comparison', 'compare', [
            'metaTitle' => __('sites.lists.compare.title'),
            'metaDescription' => __('sites.lists.compare.description'),
            'heading' => __('sites.lists.compare.h1'),
            'products' => $table['products'],
            'rows' => $table['rows'],
            // How many are on the list against how many stand in the table: the page says when it is showing the
            // newest few of a longer list, instead of silently dropping the rest.
            'marked' => $ids->count(),
            'columns' => ProductComparison::COLUMNS,
            'homeUrl' => StorefrontUrl::path($locale),
            'noindex' => 'noindex,follow',
        ]);
    }
}
