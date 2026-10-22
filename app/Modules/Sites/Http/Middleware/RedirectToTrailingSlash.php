<?php

namespace App\Modules\Sites\Http\Middleware;

use App\Modules\Sites\Support\RetiredBlogAddresses;
use App\Modules\Sites\Support\RetiredLandingAddresses;
use App\Modules\Sites\Support\RetiredPageAddresses;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ADR 0006: every storefront address ends with a slash, and the form without it answers 301,
 * never 200 and never 404. Laravel matches `/category/x` and `/category/x/` to the same route
 * (`Request::path()` trims the slash), so without this both forms would answer 200 and double
 * every page in the index.
 *
 * This runs before the router picks a controller, so an unknown address gets its slash too and
 * then its 404 - the same two steps Webasyst takes.
 *
 * Left alone: methods that are not GET/HEAD (a 301 would turn a POST into a GET), and a last
 * segment with an extension (`/robots.txt`, `/favicon.ico`), which is a file and not a page.
 * The query string travels with the redirect. Also left alone: the named retired addresses
 * (P-317, P-318, P-319), which the router sends to their final address in one hop.
 */
class RedirectToTrailingSlash
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethod('GET') && ! $request->isMethod('HEAD')) {
            return $next($request);
        }

        $path = $request->getPathInfo();

        // P-317: a retired address goes to its final address in one hop (the router does it), not
        // first to its own slash form and then on.
        if ($path === '' || str_ends_with($path, '/') || $this->looksLikeAFile($path) || RetiredPageAddresses::targetOf($path) !== null || RetiredBlogAddresses::targetOf($path) !== null || RetiredLandingAddresses::targetOf($path) !== null) {
            return $next($request);
        }

        // P-423: a signed address (the link in a letter) is the one exact string its signature covers; a slash added
        // to it would void it. It is a message, not a page: nothing is indexed under it, so nothing doubles.
        if ($request->query->has('signature')) {
            return $next($request);
        }

        $query = $request->getQueryString();

        return redirect()->to(
            $request->getSchemeAndHttpHost().$request->getBaseUrl().$path.'/'.($query !== null ? '?'.$query : ''),
            301,
        );
    }

    private function looksLikeAFile(string $path): bool
    {
        return str_contains(basename($path), '.');
    }
}
