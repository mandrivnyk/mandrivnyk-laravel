<?php

namespace App\Modules\Content;

use App\Modules\Content\Etl\PageImporter;
use App\Modules\Content\Etl\PageReconciler;
use App\Modules\Content\Models\StaticPage;
use Illuminate\Support\Facades\DB;

/**
 * P-550: THE place that names which static pages are ours. A page a person has edited in the admin has
 * `static_pages.ours_since` set; from then on the legacy no longer owns it. The two readers of the legacy ask this
 * place and nowhere else (the same shape as P-527's `SyncOwnedColumns` for the price-list application):
 *
 * - {@see PageImporter} does not write such a page, and does not delete it either;
 * - {@see PageReconciler} does not compare its status and texts with the legacy, and SAYS how many
 *   pages that is, so that a green reconciliation cannot be silent about what it did not look at.
 *
 * The whole page is ours, both languages: the page carries the status, and the owner edits a page, not a language.
 * The mark is set once, at the first edit, and is never cleared by the application: giving a page back to the legacy
 * would be a decision, and nothing here makes it.
 */
final class OurPages
{
    /** @return list<int> `static_pages.id` of the pages that are ours */
    public static function ids(): array
    {
        return DB::table('static_pages')->whereNotNull('ours_since')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Legacy ids of the PRIMARY rows of the pages that are ours, as the importer keys its pages by them.
     * A hand-made page (no legacy id) is not in the list: nobody compares it with the legacy anyway.
     *
     * @return list<int>
     */
    public static function legacyIds(): array
    {
        return DB::table('static_pages')->whereNotNull('ours_since')->whereNotNull('legacy_id')->orderBy('legacy_id')->pluck('legacy_id')->map(fn ($id) => (int) $id)->all();
    }

    /** Marks the page as ours, at the moment of the first edit; a later edit leaves the moment where it was. */
    public static function mark(StaticPage $page): void
    {
        if ($page->ours_since === null) {
            $page->forceFill(['ours_since' => now()])->save();
        }
    }
}
