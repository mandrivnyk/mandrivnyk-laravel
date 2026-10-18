<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use App\Modules\Sites\Seo\Sitemap;
use App\Modules\Sites\Support\RobotsTxt;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

/** P-336: `/sitemap.xml` (see {@see Sitemap}) and `/robots.txt` (see {@see RobotsTxt}), on the storefront host. */
class SitemapController extends Controller
{
    public function sitemap(Request $request): Response
    {
        return response(Sitemap::xml($request->getSchemeAndHttpHost()), 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }

    public function robots(Request $request): Response
    {
        return response(RobotsTxt::render($request->getSchemeAndHttpHost()), 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
