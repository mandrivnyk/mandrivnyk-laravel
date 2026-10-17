<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use App\Modules\Sites\Support\Hreflang;
use App\Modules\Sites\Support\StorefrontUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Collection;

/**
 * What every storefront page shares: the page frame data (canonical, hreflang, language
 * switch) and the 404 page.
 */
abstract class StorefrontController extends Controller
{
    /**
     * @param  array<string, mixed>  $data
     * @param  string  $suffix  appended to every address of the page - the canonical, the hreflang set
     *                          and the language switch alike (P-305: `?page=2` on a category page)
     */
    protected function page(Request $request, string $view, string $tail, array $data, string $suffix = ''): Response
    {
        $locale = app()->getLocale();
        $paths = array_map(static fn (string $path) => $path.$suffix, StorefrontUrl::inEveryLocale($tail));
        $root = $request->getSchemeAndHttpHost();

        return response()->view($view, $data + [
            'canonical' => $root.$paths[$locale],
            'alternates' => Hreflang::for($paths, $root),
            'switch' => array_map(static fn (string $path) => $root.$path, $paths),
        ]);
    }

    /**
     * The name in the page's language; when that language has no translation yet, any other one,
     * so a half-translated record still answers instead of vanishing (ADR 0009: translations
     * arrive later than the rows).
     *
     * @param  Collection<int, object>  $translations
     */
    protected function translated(Collection $translations, string $field): ?string
    {
        $row = $translations->firstWhere('locale', app()->getLocale()) ?? $translations->first();

        return $row?->{$field};
    }
}
