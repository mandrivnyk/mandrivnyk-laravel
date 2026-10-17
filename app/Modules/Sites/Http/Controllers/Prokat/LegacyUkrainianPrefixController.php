<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Step 17 of the SEO plan moved Ukrainian from `/ua/` to the root. Legacy's last rule,
 * `^ua/(.+)$ -> /$1`, is reproduced: `/ua/` -> `/`, `/ua/faq/` -> `/faq/`, anything deeper the
 * same way. These are the two 301 records of the snapshot.
 *
 * NOT here: legacy's eight rules *before* that one, which send a few old `/ua/` pages to
 * differently named static pages (`/ua/contact/` -> `/kontakti/`). They need the static pages to
 * exist and belong to the card that adds them; until then `/ua/contact/` goes to `/contact/`.
 */
class LegacyUkrainianPrefixController extends StorefrontController
{
    public function __invoke(Request $request, string $rest = ''): RedirectResponse
    {
        $query = $request->getQueryString();
        // The router hands over `faq` for `/ua/faq/` (it trims the slash before matching), so the
        // trailing slash of the target is put back here.
        $rest = trim($rest, '/');
        $path = $rest === '' ? '/' : '/'.implode('/', array_map('rawurlencode', explode('/', $rest))).'/';

        return redirect()->to(
            $request->getSchemeAndHttpHost().$path.($query !== null ? '?'.$query : ''),
            301,
        );
    }
}
