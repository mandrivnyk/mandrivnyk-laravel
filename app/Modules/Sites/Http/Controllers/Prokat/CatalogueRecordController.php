<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use App\Modules\Sites\Support\StorefrontUrl;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Category and product pages share one question: which record does this slug name?
 *
 * **The decision on letter case (P-304).** Slugs keep their capitals (`arenda-letnego-spalnika-Kiev`):
 * 27 product and 23 category slugs of the production snapshot have them, and the snapshot's
 * `canonical` is the capitalised form on all 451 of 451 pages. The slug column is
 * `utf8mb4_uca1400_ai_ci`, which is blind to case and to diacritics, so a plain
 * `WHERE slug = ?` finds the record for `KIEV`, `kiev` and even `Kiev` with a different letter
 * alike - and the storefront would answer 200 on dozens of spellings of one page, the very
 * duplicates ADR 0006 exists to prevent.
 *
 * So: look it up the way the column looks things up, then compare the requested slug with the
 * stored one byte for byte. Equal - answer 200. Different - 301 to the stored spelling. Slugs
 * are never lower-cased and no capitalised address is redirected away: that would break 50 live,
 * indexed addresses which our data serves byte for byte.
 */
abstract class CatalogueRecordController extends StorefrontController
{
    protected const KIND = '';

    /** @return Builder<Model> */
    abstract protected function visible(): Builder;

    /**
     * @param  array<string, mixed>  $data
     */
    abstract protected function render(Request $request, Model $record, array $data): Response|RedirectResponse;

    /**
     * A record that exists but is not to be served as a page of its own (P-305: a category under
     * an inactive parent, or one of the two closed empty categories). Asked before the letter-case
     * check, so a closed address goes straight to its target and not through a second redirect.
     * `null` - carry on.
     */
    protected function intercept(Request $request, Model $record): Response|RedirectResponse|null
    {
        return null;
    }

    public function __invoke(Request $request, string $slug): Response|RedirectResponse
    {
        $record = $this->visible()->where('slug', $slug)->first();

        if ($record === null) {
            $moved = $this->movedTo($slug);

            return $moved !== null
                ? $this->redirectToSlug($request, $moved)
                : ($this->retired($request, $slug) ?? NotFoundController::response($request));
        }

        $intercepted = $this->intercept($request, $record);
        if ($intercepted !== null) {
            return $intercepted;
        }

        if ($record->slug !== $slug) {
            return $this->redirectToSlug($request, $record->slug);
        }

        return $this->render($request, $record, []);
    }

    /**
     * A retired spelling that is not a case variant of the stored slug (P-310: spaces, a double
     * hyphen, a Cyrillic letter), so the column cannot find it. A named list, never a general
     * normalisation. `null` - there is no such retired form.
     */
    protected function movedTo(string $slug): ?string
    {
        return null;
    }

    /**
     * P-345: a record that exists but is not served (a hidden product, a closed category) and that
     * production sends elsewhere with a 301 - legacy's `frontend_error` and `product` handlers of the
     * plugin `prokat`. Asked only when no served record has the slug. `null` - there is none.
     */
    protected function retired(Request $request, string $slug): ?RedirectResponse
    {
        return null;
    }

    private function redirectToSlug(Request $request, string $slug): RedirectResponse
    {
        $query = $request->getQueryString();

        return redirect()->to(
            $request->getSchemeAndHttpHost()
                .StorefrontUrl::catalogue(app()->getLocale(), static::KIND, $slug)
                .($query !== null ? '?'.$query : ''),
            301,
        );
    }
}
