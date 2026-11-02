<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Sites\Catalogue\ProductCards;
use App\Modules\Sites\Seo\NoindexRule;
use App\Modules\Sites\Support\GuestLists;
use App\Modules\Sites\Support\StorefrontUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;

/**
 * P-590 («Переглянуті»), P-591 («Вибране»): a page of one guest list.
 *
 * One controller for both, because they are one pattern and not two pages: the list is a cookie of product ids that
 * a script in the visitor's browser keeps ({@see GuestLists}), and the page is the catalogue's own card
 * ({@see ProductCards}) printed in the order the cookie holds. Which list is a route default, so the address and
 * the node of the bottom bar are the same word.
 *
 * The SERVER draws the list. A script that drew it would have to know what a product costs and what it is called,
 * and that is the catalogue's knowledge; here the cookie carries ids and nothing else. An id of a product that has
 * gone off the site, or was never published, simply does not appear - the page does not explain a thing it has no
 * record of, and does not rewrite the visitor's cookie behind his back either (the script takes a thing off when the
 * visitor asks; nothing else writes).
 *
 * Nothing is written down anywhere (E-06 stands): the list is in the browser. No session either - this is a
 * catalogue page, and a visitor with no cookie gets an empty one.
 *
 * Kept out of search on purpose (`noindex,follow`): the page's content is the visitor's own cookie, so a crawler
 * would index an empty list under an address every visitor sees differently. That is OUR decision for OUR page -
 * {@see NoindexRule} stays the port of legacy's two addresses and is not touched.
 */
class GuestListController extends StorefrontController
{
    public function __invoke(Request $request, string $list): Response
    {
        $cookie = GuestLists::cookieOf($list);
        if ($cookie === null) {
            return NotFoundController::response($request);
        }

        $locale = app()->getLocale();
        $ids = new Collection(GuestLists::ids($cookie, $request));
        $loaded = $ids->isEmpty() ? new Collection : ProductCards::load($ids);
        // Only what is published, and only what is still there. `whereIn` keeps no order, so the order is the
        // cookie's - newest first, as the script writes it.
        $shown = $ids->filter(fn (int $id) => ($loaded[$id] ?? null) instanceof CatalogueProduct && $loaded[$id]->is_published)->values();

        return $this->page($request, 'sites.prokat.guest-list', $list, [
            'list' => $list,
            'metaTitle' => __('sites.lists.'.$list.'.title'),
            'metaDescription' => __('sites.lists.'.$list.'.description'),
            'heading' => __('sites.lists.'.$list.'.h1'),
            'empty' => __('sites.lists.'.$list.'.empty'),
            'products' => $shown->isEmpty() ? [] : ProductCards::of($shown, $locale, $loaded),
            'homeUrl' => StorefrontUrl::path($locale),
            'noindex' => 'noindex,follow',
        ]);
    }
}
