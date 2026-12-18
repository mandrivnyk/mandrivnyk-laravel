<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use App\Modules\Sites\Support\ContentLocale;
use App\Modules\Sites\Support\Hreflang;
use App\Modules\Sites\Support\SocialCard;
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
        $paths = array_map(static fn (string $path) => $path.$suffix, StorefrontUrl::inEveryLocale($tail));

        return $this->pageAt($request, $view, $paths, $data);
    }

    /**
     * A page whose address differs from language to language (P-312: a static page has its own
     * slug in each). Only the languages the page exists in are given; none is invented.
     *
     * @param  array<string, string>  $paths  language => path of this same page
     * @param  array<string, mixed>  $data
     * @param  bool  $hreflang  false: the page prints no `hreflang` at all (P-320: a blog post has no pair)
     */
    protected function pageAt(Request $request, string $view, array $paths, array $data, bool $hreflang = true): Response
    {
        $locale = app()->getLocale();
        $root = $request->getSchemeAndHttpHost();

        // P-337: a controller hands over the picture (`socialPicture`), the frame needs its address.
        $picture = $data['socialPicture'] ?? null;
        unset($data['socialPicture']);

        // P-676: a borrowing language (de, en) is not among `$paths` - it is not advertised - so its
        // canonical is the page in the language it actually serves, the default one. This is the
        // «canonical на uk» the card of P-677 expects to inherit; P-677 may change what these pages
        // say to an index, and nothing else here depends on the choice.
        $canonicalOf = ContentLocale::borrows($locale) ? ContentLocale::default() : $locale;
        $canonical = $paths[$canonicalOf] ?? $paths[$locale] ?? reset($paths);

        return response()->view($view, $data + [
            'socialImage' => SocialCard::imageUrl($picture, $root),
            'canonical' => $root.$canonical,
            'alternates' => $hreflang ? Hreflang::for($paths, $root) : null,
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
        $row = ContentLocale::row($translations);

        return $row?->{$field};
    }
}
